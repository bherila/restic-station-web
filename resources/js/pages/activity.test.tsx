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
    id, computer: { id: laptop, name: 'sams-laptop', owner: null }, kind: 'backup', set: `Set ${id}`, destination: 'Office', status: 'success', problem: null,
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

const Address = () => <p data-testid="address">{useLocation().search}</p>;
const show = (address = '/activity') => render(<MemoryRouter initialEntries={[address]}><Activity /><Address /></MemoryRouter>);
const answer = (runs: Run[], next: number | null = null) => activity.mockImplementation(() => json({ data: runs, next }));
const shown = () => screen.queryAllByRole('listitem').map((item) => /Set (\d+)/.exec(item.textContent!)?.[1]);

test('shows what happened, where and how it ended', async () => {
    answer([run(1, { bytesAdded: 38_000_000 }), run(2, { kind: 'copy', status: 'skipped', problem: 'destination_offline' })]);
    show();

    const [done, skipped] = await screen.findAllByRole('listitem');
    expect(done!.textContent).toMatch(/^Backup of Set 1sams-laptop · to Office.*, .*Done38 MB added$/);
    expect(skipped!.textContent).toMatch(/Skipped: the destination couldn’t be reached$/);
    expect([done, skipped].map((row) => row!.querySelector('.text-ui-alert') !== null)).toEqual([false, true]);
});

test('a clock that was ahead is marked, and what it finished is still done', async () => {
    answer([run(1, { startedAt: '2099-01-05T00:00:00Z' })]);
    show();

    const row = await screen.findByRole('listitem');
    expect(row.querySelector('.text-ui-alert')?.textContent).toMatch(/2099, by a clock that was wrong$/);
    expect(row.textContent).toMatch(/Done$/);
});

test('text from a computer is only ever text', async () => {
    answer([run(1, { set: '<img src=x>', destination: '<b>x</b>', computer: { id: laptop, name: '<i>y</i>', owner: { id: 2, name: '<u>z</u>' } } })]);
    show();

    expect((await screen.findByRole('listitem')).textContent).toContain('Backup of <img src=x><i>y</i> (<u>z</u>) · to <b>x</b>');
    expect(document.querySelector('img, b, i, u')).toBeNull();
});

test('the filters are in the address, and the list follows them', async () => {
    answer([run(1)]);
    show(`/activity?computer=${laptop}`);
    await screen.findByRole('option', { name: 'sams-laptop (disconnected)' });
    expect(screen.getByRole<HTMLSelectElement>('combobox').value).toBe(laptop);
    expect(activity.mock.lastCall).toEqual([`computer=${laptop}`]);

    answer([]);
    fireEvent.click(screen.getByRole('button', { name: 'Not good' }));
    // What another filter found is gone at once.
    expect(shown()).toEqual([]);
    await screen.findByText('Nothing matches.');
    expect(activity.mock.lastCall).toEqual([`computer=${laptop}&result=not_good`]);
    expect(screen.getByTestId('address').textContent).toBe(`?computer=${laptop}&result=not_good`);
    expect(screen.getByRole('button', { name: 'Not good' }).getAttribute('aria-pressed')).toBe('true');

    fireEvent.change(screen.getByRole('combobox'), { target: { value: '' } });
    fireEvent.click(screen.getByRole('button', { name: 'Any result' }));
    await screen.findByText(/Nothing yet/);
    expect(activity.mock.lastCall).toEqual(['']);
});

/** Answers like the server does, two at a time. */
const serve = (runs: () => Run[]) => activity.mockImplementation((search) => {
    const before = new URLSearchParams(search).get('before');
    const from = before === null ? 0 : runs().findIndex(({ id }) => id === Number(before)) + 1;

    return json({ data: runs().slice(from, from + 2), next: runs().length > from + 2 ? runs()[from + 1]!.id : null });
});

test('older ones are added below, and every refresh asks for all that is shown', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    let runs = [9, 8, 7, 6, 5].map((id) => run(id, { status: 'failed' }));
    serve(() => runs);
    show('/activity?result=not_good');
    await waitFor(() => expect(shown()).toEqual(['9', '8']));
    expect(activity).toHaveBeenCalledTimes(1);

    const older = screen.getByRole('button', { name: 'Show older' });
    older.focus();
    fireEvent.click(older);
    expect(older.textContent).toBe('Loading…');
    expect(older.getAttribute('aria-disabled')).toBe('true');
    expect(shown()).toEqual(['9', '8']);
    await waitFor(() => expect(shown()).toEqual(['9', '8', '7', '6']));
    expect(activity.mock.lastCall).toEqual(['result=not_good&before=8']);
    expect(document.activeElement).toBe(older);
    expect(screen.getByRole('status').textContent).toBe('4 shown');

    // Two new ones, and two that the computer corrected: they don't belong here any more.
    runs = [run(11), run(10), ...runs.filter(({ id }) => id !== 9 && id !== 7)];
    await act(() => vi.advanceTimersByTimeAsync(60_000));
    expect(shown()).toEqual(['11', '10', '8', '6']);

    fireEvent.click(screen.getByRole('button', { name: 'Show older' }));
    await waitFor(() => expect(shown()).toEqual(['11', '10', '8', '6', '5']));
    expect(screen.queryByRole('button', { name: 'Show older' })).toBeNull();
    expect(document.activeElement?.textContent).toBe('That’s everything.');
});

test('it stops asking once nobody looks at it any more', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    answer([run(1)]);
    show().unmount();
    activity.mockClear();
    await act(() => vi.advanceTimersByTimeAsync(180_000));

    expect(activity).not.toHaveBeenCalled();
});

test('older ones that never arrive end in an error', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    answer([run(9)], 9);
    show();
    const older = await screen.findByRole('button', { name: 'Show older' });
    activity.mockImplementation(() => new Promise(() => {}));
    fireEvent.click(older);
    await act(() => vi.advanceTimersByTimeAsync(20_000));

    // Not all of it again: that may be what took too long.
    answer([run(10)], 10);
    activity.mockClear();
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await waitFor(() => expect(shown()).toEqual(['10']));
    expect(activity).toHaveBeenCalledTimes(1);
});

test('a failure is explained and can be tried again', async () => {
    activity.mockImplementation(() => json({}, 500));
    show();
    const again = await screen.findByRole('button', { name: 'Try again' });
    answer([run(9)]);
    fireEvent.click(again);
    await waitFor(() => expect(shown()).toEqual(['9']));
});

test.each([404, 422])('an address with someone else’s computer says so: %s', async (status) => {
    activity.mockImplementation(() => json({}, status));
    show('/activity?computer=x');

    expect((await screen.findByRole('alert')).textContent).toContain('You can’t see this computer, or it doesn’t exist.');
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
