// After pnpm build, run with pnpm test:layout. It needs Playwright's Chromium, or another one in CHROMIUM_PATH.
// Uses the compiled app against synthetic fixtures, with no network or real console.
import { chromium } from 'playwright';
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const root = 'public/build/';
const assets = JSON.parse(readFileSync(root + 'manifest.json', 'utf8'));
const script = assets['resources/js/app.tsx'].file;
const css = assets['resources/css/app.css'].file;
const name = 'Text'.repeat(50);
const alerts = { email: 'sam@example.com', emailProblem: 'not_set_up', choices: { backupFailed: true, silent: true, damaged: true, silentAfterDays: 3 } };
const people = {
    seenBy: [{ id: 1, name, manager: true, looksAfterYou: false }, { id: 2, name, manager: false, looksAfterYou: true }],
    looksAfter: [{ id: 2, name }],
    everyone: [1, 2, 3].map((id) => ({ id, name, email: `${name}${id}@example.com`, manager: id === 1, looksAfter: id === 2 ? [1, 3] : [], computers: id })),
    invitations: [{ id: 1, email: `${name}@example.com`, expiresAt: new Date(Date.now() + 86_400_000), invitedBy: name }],
    leftBehind: [{ id: 'old', name, lastSeenAt: new Date() }],
};
const themeScript = readFileSync('public/theme.js', 'utf8');

/** Every text on the page, in a field too, that is harder to read than 4.5:1, and every field whose edge is below 3:1. */
const tooFaint = () => {
    const canvas = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true });
    const over = (colors) => {
        canvas.clearRect(0, 0, 1, 1);
        for (const color of colors) {
            canvas.fillStyle = color;
            canvas.fillRect(0, 0, 1, 1);
        }
        return [...canvas.getImageData(0, 0, 1, 1).data];
    };
    const light = ([red, green, blue]) => [red, green, blue].map((part) => part / 255)
        .reduce((sum, part, index) => sum + [0.2126, 0.7152, 0.0722][index] * (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4), 0);
    const ratio = (one, two) => {
        const [high, low] = [light(one), light(two)].sort((a, b) => b - a);
        return (high + 0.05) / (low + 0.05);
    };
    const behind = (element) => {
        const colors = [];
        for (let up = element; up; up = up.parentElement) colors.unshift(getComputedStyle(up).backgroundColor);
        return colors;
    };
    // How much of its own colour an element shows. Close enough: what is behind it counts as solid.
    const opacity = (element) => {
        let product = 1;
        for (let up = element; up; up = up.parentElement) product *= Number(getComputedStyle(up).opacity);
        return product;
    };
    const seen = (color, back, element) => {
        const [below, above] = [over(back), over([...back, color])];
        return below.map((part, index) => part + (above[index] - part) * opacity(element));
    };
    const faint = [];
    const texts = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    let read = 0;
    while (texts.nextNode()) {
        const element = texts.currentNode.parentElement;
        if (!texts.currentNode.data.trim() || !element.checkVisibility() || element.closest('script, noscript')) continue;
        read++;
        const back = behind(element);
        const contrast = ratio(seen(getComputedStyle(element).color, back, element), over(back));
        if (contrast < 4.5) faint.push([texts.currentNode.data.slice(0, 40), contrast.toFixed(2)]);
    }
    for (const field of document.querySelectorAll('input:not([type=checkbox]), select')) {
        const back = behind(field.parentElement);
        const contrast = ratio(over([...back, getComputedStyle(field).borderTopColor]), over(back));
        if (contrast < 3) faint.push([field.outerHTML.slice(0, 60), contrast.toFixed(2)]);
        const inside = behind(field);
        for (const part of [undefined, ...(field.placeholder ? ['::placeholder'] : [])]) {
            const inner = ratio(seen(getComputedStyle(field, part).color, inside, field), over(inside));
            if (inner < 4.5) faint.push([part ?? 'text', field.outerHTML.slice(0, 60), inner.toFixed(2)]);
        }
    }
    return { read, faint, page: over([getComputedStyle(document.body).backgroundColor]) };
};

/** Whether the control that has the keyboard's focus shows it: a line of 2 pixels that stands out from what is around it. */
const showsFocus = () => {
    const canvas = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true });
    const light = (colors) => {
        for (const color of colors) {
            canvas.fillStyle = color;
            canvas.fillRect(0, 0, 1, 1);
        }
        return [...canvas.getImageData(0, 0, 1, 1).data].slice(0, 3).map((part) => part / 255)
            .reduce((sum, part, index) => sum + [0.2126, 0.7152, 0.0722][index] * (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4), 0);
    };
    const element = document.activeElement;
    const { outlineStyle, outlineWidth, outlineOffset, outlineColor } = getComputedStyle(element);
    // Inside the control its own background is around the line, and outside it the page's.
    const inside = parseFloat(outlineOffset) < 0;
    const back = [];
    for (let up = inside ? element : element.parentElement; up; up = up.parentElement) back.unshift(getComputedStyle(up).backgroundColor);
    const [high, low] = [light(back), light([...back, outlineColor])].sort((a, b) => b - a);
    return {
        name: `${element.tagName} ${element.textContent.slice(0, 30)}`, body: element === document.body,
        shown: outlineStyle === 'solid' && parseFloat(outlineWidth) >= 2 && Math.abs(parseFloat(outlineOffset)) >= 2 && (high + 0.05) / (low + 0.05) >= 3,
    };
};

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
try {
    // At the same time, because each takes a while.
    await Promise.all([320, 375].map(async (width) => {
        const page = await browser.newPage({ viewport: { width, height: 740 } });
        await page.route('**/*', async (route) => {
            const path = new URL(route.request().url()).pathname;
            if (['/', '/activity', '/alerts', '/people', '/computers/one', '/computers/one/sets/set', '/computers/add'].includes(path)) return route.fulfill({ contentType: 'text/html', body:
                `<!doctype html><html data-accent="amber"><script src="/theme.js"></script><link rel="stylesheet" href="/${css}">`
                + `<body class="bg-page text-ui-fg"><div id="app"></div><script type="module" src="/${script}"></script>` });
            if (path === '/theme.js') return route.fulfill({ contentType: 'text/javascript', body: themeScript });
            if (path === '/api/v1/alerts') return route.fulfill({ json: { data: alerts } });
            if (path === '/api/v1/people/2/role') return route.fulfill({ status: 409, json: {} });
            if (path === '/api/v1/invitations') return route.fulfill({ json: { data: { link: `https://auth.example.com/${name}`, emailSent: true } } });
            if (path === '/api/v1/people') return route.fulfill({ json: { data: people } });
            if (path === '/api/v1/changes') return route.fulfill({ json: { next: 1, data: [{
                id: 2, what: 'looked_after', madeAt: new Date(), madeBy: { id: 1, name, you: false }, person: { id: 2, name, you: false }, carer: { id: 1, name, you: false }, computer: null,
            }, { id: 1, what: 'disconnected', madeAt: new Date(), madeBy: null, person: { id: 2, name, you: false }, carer: null, computer: name }] } });
            if (path === '/api/v1/me') return route.fulfill({ json: { data: { name: 'Sam' } } });
            if (path === '/api/v1/computers') return route.fulfill({ json: { data: [{
                name: 'Laptop', owner: { id: 1, name }, mayDisconnect: true, mayRemove: true, platform: 'linux', version: '1', id: 'one', state: 'connected', lastSeenAt: new Date(),
                sets: ['success', 'failed'].map((status) => ({
                    id: status, name, overdue: [], failing: [{ kind: 'copy', destination: name, status, startedAt: new Date(), problem: 'storage_full' }], lastBackup: { status, startedAt: new Date(), problem: 'password_unreadable' },
                    days: ['good', 'not_good', 'none', 'unknown', ...Array(10).fill('good')],
                })),
            }, { name: 'Good', owner: null, mayDisconnect: true, mayRemove: true, platform: 'linux', version: '1', id: 'two', state: 'connected', overdueKnown: false, lastSeenAt: new Date(), sets: [] }] } });
            const last = { status: 'failed', startedAt: new Date(), problem: 'repository_errors' };
            if (path === '/api/v1/computers/one') return route.fulfill({ json: { data: {
                computer: { name, owner: { id: 1, name }, mayDisconnect: true, mayRemove: true, platform: 'linux', version: '1', id: 'one', state: 'connected', connectedAt: new Date(), lastSeenAt: new Date(),
                    sets: [{ id: 'set', name, lastBackup: last, failing: [], overdue: [{ kind: 'backup', destination: name, lastSuccessAt: null }] }] },
                remoteChanges: true, sets: [{ schedule: { kind: 'weekly', hour: 1, minute: 0, weekday: 1 }, nextDue: new Date(),
                    settings: { version: 'a', folders: [`/${name}`, '/home'], keep: { last: null, hourly: null, daily: 7, weekly: 4, monthly: 12, yearly: null }, changeable: ['name', 'folders', 'schedule', 'keep'] },
                    change: { id: 7, status: 'open', reason: null, askedAt: new Date(), askedBy: { name, you: false }, answeredAt: null, name: `New ${name}`, folders: ['/home'], schedule: { kind: 'hourly', minute: 5 }, keep: { daily: 3 } },
                    days: ['good', 'not_good', 'none', 'unknown', ...Array(10).fill('good')],
                    destinations: [{ id: 'one', label: name, primary: true, reachable: false, last, lastGoodAt: null, lastCheck: last }] }],
            } } });
            if (path === '/api/v1/activity') return route.fulfill({ json: { next: 1, data: ['success', 'failed'].map((status, id) => ({
                id, computer: { id: 'one', name, owner: { id: 1, name } }, kind: 'backup', set: name, destination: name, status, problem: 'repository_errors',
                startedAt: new Date(), bytesAdded: 38_000_000,
            })) } });
            if (path.startsWith('/assets/')) return route.fulfill({ path: root + path.slice(1) });
            return route.abort();
        });
        await page.goto('https://console.example.test/');
        await page.getByText(/couldn’t be read/).waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
        assert.deepEqual(await page.locator('h2').allTextContents(), ['Needs attention', 'Other computers']);
        const rows = page.getByText(name, { exact: true });
        assert.equal(await rows.count(), 2);
        for (const item of await rows.all()) {
            assert.ok(await item.evaluate((label) => {
                const status = label.nextElementSibling.getBoundingClientRect();
                return status.width > 0 && status.right <= innerWidth && status.top >= label.getBoundingClientRect().bottom;
            }));
        }

        await page.goto('https://console.example.test/activity');
        await page.getByRole('button', { name: 'Show older' }).waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
        const chosen = page.getByRole('button', { name: 'Any result', pressed: true });
        assert.ok(await chosen.evaluate((button) => getComputedStyle(button).color !== getComputedStyle(button).backgroundColor));

        // High contrast replaces every background, and the chosen one still has to look chosen.
        await page.emulateMedia({ forcedColors: 'active' });
        const colors = await page.locator('button[aria-pressed]').evaluateAll((buttons) => buttons.map((button) => getComputedStyle(button).backgroundColor));
        assert.equal(colors.length, 3);
        assert.ok(colors[0] !== colors[1] && colors[1] === colors[2], colors.join(' '));
        await chosen.focus();
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Tab');
        assert.ok((await page.evaluate(showsFocus)).shown);
        await page.emulateMedia({ forcedColors: null });

        await page.goto('https://console.example.test/computers/one');
        await page.getByRole('link', { name: 'All activity of this computer' }).waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
        // Side by side they would read as one, on a wide screen too.
        await page.setViewportSize({ width: 1280, height: 740 });
        const bottom = await page.getByRole('link', { name: 'All activity of this computer' }).evaluate((link) => link.getBoundingClientRect().bottom);
        assert.ok(await page.getByRole('button', { name: 'Disconnect this computer' }).evaluate((button) => button.getBoundingClientRect().top) >= bottom + 16);
        await page.setViewportSize({ width, height: 740 });
        // The four kinds of day differ in height, not only in colour.
        const heights = await page.getByRole('img').locator('span').evaluateAll((bars) => bars.slice(0, 4).map((bar) => bar.getBoundingClientRect().height));
        assert.equal(new Set(heights).size, 4);

        await page.goto('https://console.example.test/people');
        await page.getByRole('button', { name: `Change what ${name} can see` }).nth(1).click();
        await page.getByRole('button', { name: 'Save' }).press('Enter');
        await page.getByText('Someone else changed this meanwhile').waitFor();
        // The page has asked again by now, and the keyboard is still next to the reason.
        await page.waitForTimeout(100);
        assert.equal(await page.evaluate(() => document.activeElement.textContent), 'Save');
        await page.getByRole('button', { name: 'Stop sharing' }).click();
        await page.getByRole('button', { name: /^Remove / }).click();
        await page.getByRole('button', { name: 'Remove for good' }).waitFor();
        await page.getByLabel('Their email address').fill('kim@example.com');
        await page.getByRole('button', { name: 'Invite', exact: true }).click();
        await page.getByLabel('Link for kim@example.com').waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);

        // Someone can make the text twice as large.
        for (const [address, text] of [['/', 'Last 14 days'], ['/people', 'What each role can do'], ['/computers/one', 'Recent activity'], ['/computers/one/sets/set', 'Your changes']]) {
            await page.goto('https://console.example.test' + address);
            await page.getByText(text).first().waitFor();
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width, address);
            await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width, address);
        }

        // Every screen in both themes, and paper is always light.
        for (const colorScheme of ['light', 'dark']) {
            await page.emulateMedia({ colorScheme });
            for (const [address, text] of [['/', 'Last 14 days'], ['/activity', 'Show older'], ['/alerts', 'Send a test'], ['/people', 'Show older'], ['/computers/one', 'Recent activity'], ['/computers/one/sets/set', 'Your changes'], ['/computers/add', 'Find computer']]) {
                await page.goto('https://console.example.test' + address);
                await page.getByText(text).first().waitFor();
                const { read, faint, page: back } = await page.evaluate(tooFaint);
                assert.deepEqual(faint, [], `${colorScheme} ${address}`);
                assert.ok(read > 8);
                assert.equal(back[0] > 128, colorScheme === 'light');

                const found = [];
                // Backwards too, and in a low window, where nearly every control is scrolled to.
                for (const [key, height] of [['Tab', 740], ['Shift+Tab', 740], ['Tab', 300], ['Shift+Tab', 300]]) {
                    await page.setViewportSize({ width, height });
                    const controls = [];
                    await page.evaluate(() => { window.first = null; });
                    // Once round. The browser may pass its own controls on the way, or not.
                    for (let presses = 0; ; presses++) {
                        assert.ok(presses < 60);
                        await page.keyboard.press(key);
                        const { name: control, shown, body } = await page.evaluate(showsFocus);
                        if (body) continue;
                        if (await page.evaluate(() => document.activeElement === (window.first ??= document.activeElement)) && controls.length) break;
                        controls.push(control);
                        const where = `${colorScheme} ${address} ${key} ${height}: ${control}`;
                        // The first link of all has a frame of its own.
                        if (control !== 'A Skip to main content') assert.ok(shown, where);
                        // The line around it is in the window too, after the keyboard has scrolled there.
                        assert.ok(await page.evaluate(() => {
                            const { top, bottom } = document.activeElement.getBoundingClientRect();
                            return top >= 4 && bottom <= innerHeight - 4;
                        }), `${where} is at the edge`);
                    }
                    found.push(controls.length);
                }
                assert.ok(found[0] > 4 && found.every((count) => count === found[0]), found.join());
                await page.setViewportSize({ width, height: 740 });
            }
        }
        assert.ok(await page.evaluate(() => {
            const dark = () => document.documentElement.classList.contains('dark');
            const before = dark();
            dispatchEvent(new Event('beforeprint'));
            const printing = dark();
            dispatchEvent(new Event('afterprint'));
            return before && !printing && dark();
        }));
        await page.close();
    }));

    // A real print on a dark device, whose theme Playwright doesn't set: Chromium then reports a light one halfway.
    const onDark = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH, args: ['--blink-settings=preferredColorScheme=0'] });
    try {
        const page = await (await onDark.newContext({ colorScheme: null })).newPage();
        await page.route('**/*', (route) => route.fulfill(route.request().url().endsWith('.js')
            ? { contentType: 'text/javascript', body: themeScript } : { contentType: 'text/html', body: '<!doctype html><script src="/theme.js"></script>' }));
        await page.goto('https://console.example.test/');
        await page.evaluate(() => {
            localStorage.setItem('theme', 'dark');
            window.printed = [];
            const note = () => window.printed.push(document.documentElement.className);
            addEventListener('beforeprint', note);
            matchMedia('(prefers-color-scheme: dark)').addEventListener('change', ({ matches }) => matches || note());
        });
        await page.pdf();
        assert.deepEqual(await page.evaluate(() => window.printed), ['', '']);
        await page.waitForFunction(() => document.documentElement.className === 'dark');
    } finally {
        await onDark.close();
    }
} finally {
    await browser.close();
}
