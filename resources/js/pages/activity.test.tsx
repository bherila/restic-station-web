import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import type { Activity as Run } from '../api/client';
import { runResult, runTitle, size, when } from '../words';
import { Activity } from './activity';

vi.mock('../navigate', () => ({ leaveFor: vi.fn() }));

const laptop = '6f9619ff-8b86-d011-b42d-00c04fc964ff';
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });
const run = (id: number, changes: Partial<Run> = {}): Run => ({
    id, computer: { id: laptop, name: 'sams-laptop' }, kind: 'backup', set: `Set ${id}`, destination: 'Office', status: 'success', problem: null,
    startedAt: new Date(Date.now() - 3600_000).toISOString(), bytesAdded: null, ...changes,
});
const activity = vi.fn<(search: string) => Response | Promise<Response>>();

beforeEach(() => {
    activity.mockReset();
    vi.stubGlobal('fetch', async (address: string) => {
        const [path, search = ''] = address.split('?');

        return path === '/api/v1/activity' ? activity(search) : json({ data: [{ id: laptop, name: 'sams-laptop', state: 'disconnected' }] });
    });
});
afterEach(() => { cleanup(); vi.useRealTimers(); });

const Address = () => <output>{useLocation().search}</output>;
const show = (address = '/activity') => render(<MemoryRouter initialEntries={[address]}><Activity /><Address /></MemoryRouter>);
const answer = (runs: Run[], next: number | null = null) => activity.mockImplementation(() => json({ data: runs, next }));
const shown = () => screen.queryAllByRole('listitem').map((item) => /Set (\d+)/.exec(item.textContent!)?.[1]);

test('shows what happened, where and how it ended', async () => {
    answer([run(1, { bytesAdded: 38_000_000 }), run(2, { kind: 'copy', status: 'skipped', problem: 'destination_offline' })]);
    show();

    const [done, skipped] = await screen.findAllByRole('listitem');
    expect(done!.textContent).toMatch(/^Backup of Set 1sams-laptop · to Office.*, .*Done38 MB added$/);
    expect(skipped!.textContent).toMatch(/Skipped: the destination couldn’t be reached$/);
    expect([done, skipped].map((row) => row!.querySelector('.text-red-800') !== null)).toEqual([false, true]);
});

test('a clock that was ahead is marked, and what it finished is still done', async () => {
    answer([run(1, { startedAt: '2099-01-05T00:00:00Z' })]);
    show();

    const row = await screen.findByRole('listitem');
    expect(row.querySelector('.text-red-800')?.textContent).toMatch(/2099, by a clock that was wrong$/);
    expect(row.textContent).toMatch(/Done$/);
});

test('text from a computer is only ever text', async () => {
    answer([run(1, { set: '<img src=x>', destination: '<b>x</b>', computer: { id: laptop, name: '<i>y</i>' } })]);
    show();

    expect((await screen.findByRole('listitem')).textContent).toContain('Backup of <img src=x><i>y</i> · to <b>x</b>');
    expect(document.querySelector('img, b, i')).toBeNull();
});

test('the filters are in the address, and the list follows them', async () => {
    answer([run(1)]);
    show(`/activity?computer=${laptop}`);
    await screen.findByRole('option', { name: 'sams-laptop (disconnected)' });
    expect(screen.getByRole<HTMLSelectElement>('combobox').value).toBe(laptop);
    expect(activity.mock.lastCall).toEqual([`computer=${laptop}`]);

    answer([]);
    fireEvent.click(screen.getByRole('button', { name: 'Not good' }));
    await screen.findByText('Nothing matches.');
    expect(activity.mock.lastCall).toEqual([`computer=${laptop}&result=not_good`]);
    expect(screen.getByRole('status').textContent).toBe(`?computer=${laptop}&result=not_good`);
    expect(screen.getByRole('button', { name: 'Not good' }).getAttribute('aria-pressed')).toBe('true');

    fireEvent.change(screen.getByRole('combobox'), { target: { value: '' } });
    fireEvent.click(screen.getByRole('button', { name: 'Any result' }));
    await screen.findByText(/Nothing yet/);
    expect(activity.mock.lastCall).toEqual(['']);
});

test('older ones are added below, and a refresh adds newer ones above', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    answer([run(9), run(8)], 8);
    show();
    await waitFor(() => expect(shown()).toEqual(['9', '8']));

    answer([run(7), run(6)], 6);
    fireEvent.click(screen.getByRole('button', { name: 'Show older' }));
    await waitFor(() => expect(shown()).toEqual(['9', '8', '7', '6']));
    expect(activity.mock.lastCall).toEqual(['before=8']);

    answer([run(10), run(9)], 9);
    await act(() => vi.advanceTimersByTimeAsync(60_000));
    expect(shown()).toEqual(['10', '9', '8', '7', '6']);
    answer([run(5)]);
    fireEvent.click(screen.getByRole('button', { name: 'Show older' }));
    await waitFor(() => expect(shown()).toEqual(['10', '9', '8', '7', '6', '5']));
    expect(activity.mock.lastCall).toEqual(['before=6']);
    expect(screen.queryByRole('button', { name: 'Show older' })).toBeNull();

    // More new ones than fit in one answer: what lies between is unknown, so it starts over.
    answer([run(99), run(98)], 98);
    await act(() => vi.advanceTimersByTimeAsync(60_000));
    expect(shown()).toEqual(['99', '98']);
});

test('older ones that arrive after the list started over are not added', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    answer([run(9)], 9);
    show();
    let finish!: (response: Response) => void;
    activity.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
    fireEvent.click(await screen.findByRole('button', { name: 'Show older' }));
    answer([run(99)], 99);
    await act(() => vi.advanceTimersByTimeAsync(60_000));
    await act(async () => finish(json({ data: [run(8)], next: null })));

    expect(shown()).toEqual(['99']);
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Show older' }).disabled).toBe(false);
});

test('a failure is explained and can be tried again', async () => {
    activity.mockImplementation(() => json({}, 500));
    show();
    const again = await screen.findByRole('button', { name: 'Try again' });
    answer([run(9)], 9);
    fireEvent.click(again);
    await waitFor(() => expect(shown()).toEqual(['9']));

    activity.mockImplementation(() => json({}, 500));
    fireEvent.click(screen.getByRole('button', { name: 'Show older' }));
    await screen.findByRole('alert');
    expect(shown()).toEqual(['9']);
});

test.each([404, 422])('an address with someone else’s computer says so: %s', async (status) => {
    activity.mockImplementation(() => json({}, status));
    show('/activity?computer=x');

    expect((await screen.findByRole('alert')).textContent).toContain('This computer isn’t one of yours.');
});

test.each([
    [{ kind: 'check', status: 'success' }, 'Check of Office', 'No errors found'],
    [{ kind: 'check', status: 'failed', problem: 'repository_errors' }, 'Check of Office', 'Failed: the repository may be damaged, or part of it couldn’t be read'],
    [{ kind: 'backup', status: 'warning', problem: 'files_unreadable' }, 'Backup of Set 1', 'Done, with a warning: some files couldn’t be read'],
    [{ kind: 'backup', status: 'failed', problem: 'other' }, 'Backup of Set 1', 'Failed'],
    [{ kind: 'backup', set: null, destination: null }, 'Backup of an unknown set', 'Done'],
    [{ kind: 'defrost', status: 'postponed', problem: 'too_warm' }, 'Something else at Office', 'Didn’t finish'],
    // Every JavaScript object has something by these names.
    [{ kind: 'constructor', status: 'constructor', problem: 'constructor' }, 'Something else at Office', 'Didn’t finish'],
])('says what a run was: %#', (changes, title, result) => {
    expect([runTitle(run(1, changes)).title, runResult(run(1, changes))]).toEqual([title, result]);
});

test('says when in the words people use', () => {
    const at = (year: number, month: number, day: number, hour = 0) => new Date(year, month - 1, day, hour);
    const said = (then: Date) => when(then.toISOString(), at(2026, 3, 1, 12).getTime()).split(', ')[0];

    expect([at(2026, 3, 1), at(2026, 2, 28, 23), at(2026, 2, 27, 23), at(2025, 12, 22), at(2025, 3, 1, 12)].map(said))
        .toEqual(['Today', 'Yesterday', '27 February', '22 December 2025', '1 March 2025']);
    expect(when(at(2036, 1, 5).toISOString(), at(2026, 3, 1).getTime())).toBe('Jan 5, 2036, by a clock that was wrong');
});

test.each([[0, '0 bytes'], [1, '1 byte'], [999, '999 bytes'], [999_499, '999 kB'], [999_500, '1 MB'], [38_400_000, '38.4 MB'], [1_234_000_000, '1.23 GB'], [5e18, '5,000 PB']])('%d bytes', (bytes, text) => {
    expect(size(bytes)).toBe(text);
});
