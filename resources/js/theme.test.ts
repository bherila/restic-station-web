import { readdirSync, readFileSync } from 'node:fs';
import { beforeEach, expect, test, vi } from 'vitest';

const script = readFileSync('public/theme.js', 'utf8');
const dark = () => document.documentElement.classList.contains('dark');
let device: { matches: boolean; addEventListener: (name: string, change: () => void) => void };
let changed: () => void;

/** What the browser does with it at the top of a page. */
function load(deviceIsDark: boolean) {
    device = { matches: deviceIsDark, addEventListener: (_, change) => { changed = change; } };
    vi.stubGlobal('matchMedia', (query: string) => {
        expect(query).toBe('(prefers-color-scheme: dark)');

        return device;
    });
    new Function(script)();
}

beforeEach(() => {
    document.documentElement.className = '';
    document.cookie = 'theme=; max-age=0';
    localStorage.clear();
});

test('follows the device, also when that changes', () => {
    load(false);
    expect(dark()).toBe(false);

    device.matches = true;
    changed();
    expect(dark()).toBe(true);
});

test.each([
    ['dark', null, true], ['light', null, false], ['system', null, true], ['nonsense', null, true],
    [null, 'dark', true], [null, 'light', false], ['dark', 'light', false], ['light', 'system', true], ['light', 'nonsense', false],
])('kept here: %s, in the cookie: %s', (kept, cookie, expected) => {
    if (kept) { localStorage.setItem('theme', kept); }
    if (cookie) { document.cookie = `theme=${cookie}`; }

    // With "dark" chosen the device is light, so that each choice is what decides.
    load((cookie ?? kept) !== 'dark');

    expect(dark()).toBe(expected);
});

test('works where the browser keeps nothing', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked'); });
    load(true);

    expect(dark()).toBe(true);
});

test('follows a choice in another tab or on the sign-in pages', () => {
    load(false);
    localStorage.setItem('theme', 'dark');
    window.dispatchEvent(new Event('storage'));
    expect(dark()).toBe(true);

    localStorage.setItem('theme', 'light');
    window.dispatchEvent(new Event('pageshow'));
    expect(dark()).toBe(false);
});

test('paper is always light', () => {
    localStorage.setItem('theme', 'dark');
    load(true);
    window.dispatchEvent(new Event('beforeprint'));
    expect(dark()).toBe(false);
    // Chromium says that the device is light while it prints.
    changed();
    expect(dark()).toBe(false);

    window.dispatchEvent(new Event('afterprint'));
    expect(dark()).toBe(true);
});

test('no screen names a colour that stays the same in dark mode', () => {
    const files = ['resources/js', 'resources/views'].flatMap((folder) => readdirSync(folder, { recursive: true, encoding: 'utf8' })
        .filter((file) => /\.(tsx?|php)$/.test(file) && !/\.test\.tsx?$|schema\.d\.ts$/.test(file)).map((file) => `${folder}/${file}`));
    expect(files.length).toBeGreaterThan(20);
    const fixed = /(?:^|[\s:'"`])(?:dark:\S+|!?(?:bg|text|border(?:-[xytrblse])?|outline|accent|fill|stroke|(?:inset-)?ring(?:-offset)?|divide|decoration|placeholder|caret|(?:inset-)?shadow|from|via|to)-(?:black|white|[a-z]+-\d{2,3}|\[(?:color:|#|[a-z]+\]|(?:rgb|hsl|hwb|lab|lch|oklab|oklch|color)a?\()[^\s'"`]*)|\[(?:[a-z-]*color|background|fill|stroke):|style=)/g;

    expect(files.flatMap((file) => (readFileSync(file, 'utf8').match(fixed) ?? []).map((match) => `${file}: ${match.trim()}`))).toEqual([]);
});
