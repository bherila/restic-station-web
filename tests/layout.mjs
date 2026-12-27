// After pnpm build, run with Node and Playwright (Chromium) available.
// Uses the compiled app against synthetic fixtures, with no network or real console.
import { chromium } from 'playwright';
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const root = 'public/build/';
const assets = JSON.parse(readFileSync(root + 'manifest.json', 'utf8'));
const script = assets['resources/js/app.tsx'].file;
const css = assets['resources/css/app.css'].file;
const name = 'Text'.repeat(50);
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
try {
    for (const width of [320, 375]) {
        const page = await browser.newPage({ viewport: { width, height: 740 } });
        await page.route('**/*', async (route) => {
            const path = new URL(route.request().url()).pathname;
            if (['/', '/activity', '/computers/one'].includes(path)) return route.fulfill({ contentType: 'text/html', body:
                `<!doctype html><link rel="stylesheet" href="/${css}"><div id="app"></div><script type="module" src="/${script}"></script>` });
            if (path === '/api/v1/me') return route.fulfill({ json: { data: { name: 'Sam' } } });
            if (path === '/api/v1/computers') return route.fulfill({ json: { data: [{
                name: 'Laptop', platform: 'linux', version: '1', id: 'one', state: 'connected', lastSeenAt: new Date(),
                sets: ['success', 'failed'].map((status) => ({
                    id: status, name, overdue: [], lastBackup: { status, startedAt: new Date(), problem: 'password_unreadable' },
                })),
            }] } });
            const last = { status: 'failed', startedAt: new Date(), problem: 'repository_errors' };
            if (path === '/api/v1/computers/one') return route.fulfill({ json: { data: {
                computer: { name, platform: 'linux', version: '1', id: 'one', state: 'connected', connectedAt: new Date(), lastSeenAt: new Date(),
                    sets: [{ id: 'set', name, lastBackup: last, overdue: [{ kind: 'backup', destination: name, lastSuccessAt: null }] }] },
                sets: [{ schedule: { kind: 'daily', hour: 1, minute: 0 }, nextDue: new Date(),
                    days: ['good', 'not_good', 'none', 'unknown', ...Array(10).fill('good')].map((state, day) => ({ date: `2026-03-${day + 10}`, state })),
                    destinations: [{ id: 'one', label: name, primary: true, reachable: false, last, lastGoodAt: null, lastCheck: last }] }],
            } } });
            if (path === '/api/v1/activity') return route.fulfill({ json: { next: 1, data: ['success', 'failed'].map((status, id) => ({
                id, computer: { id: 'one', name }, kind: 'backup', set: name, destination: name, status, problem: 'repository_errors',
                startedAt: new Date(), bytesAdded: 38_000_000,
            })) } });
            if (path.startsWith('/assets/')) return route.fulfill({ path: root + path.slice(1) });
            return route.abort();
        });
        await page.goto('https://console.example.test/');
        await page.getByText(/couldn’t be read/).waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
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

        await page.goto('https://console.example.test/computers/one');
        await page.getByRole('link', { name: 'All activity of this computer' }).waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
        // The four kinds of day differ in height, not only in colour.
        const heights = await page.getByRole('img').locator('span').evaluateAll((bars) => bars.slice(0, 4).map((bar) => bar.getBoundingClientRect().height));
        assert.equal(new Set(heights).size, 4);
        await page.close();
    }
} finally {
    await browser.close();
}
