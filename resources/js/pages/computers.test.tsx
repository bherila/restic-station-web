import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import type { Computer, Connection } from '../api/client';
import { leaveFor } from '../navigate';
import { dayStarts } from '../words';
import { AddComputer } from './add-computer';
import { Computers } from './computers';

vi.mock('../navigate', () => ({ leaveFor: vi.fn() }));

const answers = vi.fn<(method: string, address: string, body?: unknown) => Response | Promise<Response>>();
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });
const hoursAgo = (hours: number) => new Date(Date.now() - hours * 3600_000).toISOString();

const laptop: Computer = {
    id: '6f9619ff-8b86-d011-b42d-00c04fc964ff', name: 'sams-laptop', owner: null, mayDisconnect: true, mayRemove: false, platform: 'macos', version: '0.1.7', state: 'connected', moreRuns: false, overdueKnown: true, partialConfiguration: false,
    silentAfterDays: null,
    connectedAt: hoursAgo(100), lastSeenAt: hoursAgo(1), needsAttention: false, sets: [],
};
const set = (changes: Partial<Computer['sets'][number]>): Computer['sets'][number] => ({
    id: '6f9619ff-8b86-d011-b42d-00c04fc964f0', name: 'Documents', needsAttention: false, running: false, overdue: [], failing: [],
    lastBackup: { status: 'success', startedAt: hoursAgo(2), problem: null }, ...changes,
});
const connection: Connection = {
    id: '6f9619ff-8b86-d011-b42d-00c04fc964f1', name: 'grans-macbook', platform: 'macos', version: '0.1.7', askedAt: hoursAgo(0), status: 'waiting',
};

beforeEach(() => {
    vi.mocked(leaveFor).mockReset();
    answers.mockReset();
    vi.stubGlobal('fetch', async (address: string, { method, body }: RequestInit) =>
        answers(method!, address, typeof body === 'string' ? JSON.parse(body) : undefined));
});
afterEach(() => { cleanup(); vi.useRealTimers(); });

async function showComputers(...computers: Computer[]) {
    answers.mockImplementation(() => json({ data: computers }));
    render(<MemoryRouter><Computers /></MemoryRouter>);
    await screen.findAllByRole('listitem');
}

test('shows how the last 14 days of each set went', async () => {
    const days = [...Array<'good'>(11).fill('good'), 'none' as const, 'not_good' as const, 'unknown' as const];
    // The second is from a server that doesn't send them yet, during an update.
    await showComputers({ ...laptop, sets: [set({ days }), set({ id: 'b', name: 'Photos' })] });

    const yesterday = new Date();
    yesterday.setDate(yesterday.getDate() - 1);
    const name = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long' }).format(yesterday);
    expect(screen.getAllByRole('img').map((bars) => bars.getAttribute('aria-label'))).toEqual([
        `Last 14 days: 11 backed up, 1 didn’t go well (${name}), 1 no backup, 1 not heard from`,
    ]);
    expect(screen.getByText('Last 14 days, today on the right:').parentElement!.textContent).toMatch(/backed up.*didn’t go well.*no backup.*not heard from$/);
    expect(new Set([...document.querySelectorAll('p span[class*="w-2.5"]')].map((bar) => bar.className)).size).toBe(4);
    expect(answers.mock.calls.map(([, address]) => address)).toEqual([`/api/v1/computers?dayStarts=${encodeURIComponent(dayStarts().join(','))}`]);
    cleanup();

    // Nothing to explain without any bars.
    await showComputers({ ...laptop, sets: [set({})] });
    expect(screen.queryByText(/Last 14 days/)).toBeNull();
});

const names = (title: string) => within(screen.getByRole('region', { name: title })).getAllByRole('heading', { level: 3 }).map((name) => name.textContent);

test('what needs attention comes first, and otherwise the order stays', async () => {
    await showComputers(
        { ...laptop, id: '1', name: 'a-fine', sets: [set({})] }, { ...laptop, id: '2', name: 'b-silent', state: 'silent' },
        { ...laptop, id: '3', name: 'c-new', state: 'new', lastSeenAt: null, connectedAt: hoursAgo(1) },
        { ...laptop, id: '4', name: 'd-failed', sets: [set({}), set({ id: 'x', lastBackup: { status: 'failed', startedAt: hoursAgo(2), problem: null } })] },
    );

    expect(screen.getAllByRole('heading', { level: 2 }).map((title) => title.textContent)).toEqual(['Needs attention', 'Other computers']);
    expect([names('Needs attention'), names('Other computers')]).toEqual([['b-silent', 'd-failed'], ['a-fine', 'c-new']]);
    cleanup();

    await showComputers({ ...laptop, state: 'silent' });
    expect(screen.getAllByRole('region')).toHaveLength(1);
    cleanup();

    await showComputers(laptop);
    expect([screen.getAllByRole('region').length, names('All computers')]).toEqual([1, ['sams-laptop']]);
});

test.each<[string, boolean, Partial<Computer>]>([
    ['good', false, { sets: [set({})] }],
    ['no sets', false, {}],
    ['backing up now', false, { sets: [set({ running: true })] }],
    ['history still arriving', false, { moreRuns: true, sets: [set({})] }],
    ['very many sets', false, { partialConfiguration: true, sets: [set({})] }],
    ['just connected', false, { state: 'new', lastSeenAt: null, connectedAt: hoursAgo(23) }],
    ['connected, but no report', true, { state: 'new', lastSeenAt: null, connectedAt: hoursAgo(25) }],
    ['silent', true, { state: 'silent', sets: [set({})] }],
    ['the computer says so', true, { needsAttention: true, sets: [set({})] }],
    ['a set says so', true, { sets: [set({ needsAttention: true })] }],
    ['no backup yet', true, { sets: [set({ lastBackup: null })] }],
    ['a warning', true, { sets: [set({ lastBackup: { status: 'warning', startedAt: hoursAgo(2), problem: null } })] }],
    ['an unknown result', true, { sets: [set({ lastBackup: { status: 'something_new', startedAt: hoursAgo(2), problem: null } })] }],
    ['a clock ahead', true, { sets: [set({ lastBackup: { status: 'success', startedAt: hoursAgo(-90), problem: null } })] }],
    ['a copy that failed', true, { sets: [set({ failing: [{ kind: 'copy', destination: 'Spare', status: 'failed', startedAt: hoursAgo(1), problem: null }] })] }],
    ['a check that found errors', true, { sets: [set({ failing: [{ kind: 'check', destination: 'Office', status: 'failed', startedAt: hoursAgo(1), problem: 'repository_errors' }] })] }],
    ['a bad day before', false, { sets: [set({ days: [...Array<'good'>(12).fill('good'), 'not_good', 'good'] })] }],
    ['a copy overdue', true, { sets: [set({ overdue: [{ kind: 'copy', destination: 'Spare', lastSuccessAt: null }] })] }],
])('needs attention exactly when its card marks something: %s', async (_, expected, changes) => {
    await showComputers({ ...laptop, ...changes });

    const card = within(screen.getByRole('region', { name: expected ? 'Needs attention' : 'All computers' })).getAllByRole('list')[0]!;
    expect(card.querySelector('.text-ui-alert') !== null).toBe(expected);
});

test('a refresh keeps the focus, also when another computer changes groups', async () => {
    const [one, two] = [{ ...laptop, id: '1', name: 'one' }, { ...laptop, id: '2', name: 'two' }];
    await showComputers(one, two);
    const link = screen.getByRole('link', { name: 'one' });
    link.focus();

    for (const [state, title, className] of [['silent', 'Other computers', 'text-lg font-semibold'], ['connected', 'All computers', 'sr-only']] as const) {
        answers.mockImplementation(() => json({ data: [one, { ...two, state }] }));
        act(() => { document.dispatchEvent(new Event('visibilitychange')); });
        expect((await screen.findByRole('heading', { level: 2, name: title })).className).toBe(className);
        expect(document.activeElement).toBe(link);
    }
});

test('a good backup doesn’t hide a copy that failed or a damaged repository', async () => {
    await showComputers({ ...laptop, sets: [set({ failing: [
        { kind: 'copy', destination: 'Spare', status: 'failed', startedAt: hoursAgo(3), problem: 'storage_full' },
        { kind: 'check', destination: 'Office', status: 'failed', startedAt: hoursAgo(50), problem: 'repository_errors' },
    ] })] });

    expect(screen.getByText('The copy to Spare 3 hours ago didn’t go well: the storage is full.')).toBeTruthy();
    expect(screen.getByText('The check of Office 2 days ago found errors: the repository may be damaged, or part of it couldn’t be read.')).toBeTruthy();
    expect(screen.getByText('Backed up 2 hours ago').querySelector('svg')).toBeNull();
});

test('nobody has to look at a computer that was disconnected', async () => {
    await showComputers({ ...laptop, state: 'disconnected', needsAttention: true, sets: [set({ needsAttention: true, lastBackup: null })] });

    expect(names('All computers')).toEqual(['sams-laptop']);
});

test('silence never reads as a good backup', async () => {
    await showComputers({ ...laptop, state: 'silent', lastSeenAt: hoursAgo(200), sets: [set({})] });

    expect(screen.getByText(/Silent. Last contact 8 days ago/).textContent).toContain('may be out of date');
});

test.each(['connected', 'silent', 'disconnected'] as const)('only a computer that reports gets a check mark: %s', async (state) => {
    await showComputers({ ...laptop, state, sets: [set({ running: true })] });

    const status = screen.getByText('Documents').nextElementSibling!;
    expect([status.querySelector('svg') !== null, status.textContent!.includes('Backing up now')]).toEqual(Array(2).fill(state === 'connected'));
});

test('a good backup gets no check mark when a missing one would go unnoticed', async () => {
    const overdue = /Newly overdue backups go unnoticed now/;
    await showComputers({ ...laptop, overdueKnown: false, sets: [set({ lastBackup: { status: 'success', startedAt: hoursAgo(9000), problem: null } })] });
    expect(screen.getByText('Documents').nextElementSibling!.querySelector('svg')).toBeNull();
    expect(screen.getByText(overdue)).toBeTruthy();
    cleanup();

    // These say why themselves.
    for (const changes of [{ moreRuns: true }, { partialConfiguration: true }, { state: 'silent' as const }]) {
        await showComputers({ ...laptop, overdueKnown: false, ...changes });
        expect(screen.queryByText(overdue)).toBeNull();
        cleanup();
    }
});

test('what was overdue before is still listed when nothing new can be noticed', async () => {
    await showComputers({ ...laptop, overdueKnown: false, sets: [set({ overdue: [{ kind: 'backup', destination: 'Office', lastSuccessAt: hoursAgo(9000) }] })] });

    expect(screen.getByText(/Newly overdue backups go unnoticed now/)).toBeTruthy();
    expect(screen.getByText(/Backup to Office is overdue/)).toBeTruthy();
});

test('a server that doesn’t know this field yet changes nothing', async () => {
    const { overdueKnown: _, ...before } = laptop;
    await showComputers({ ...before, sets: [set({})] } as unknown as typeof laptop);

    expect(screen.queryByText(/go unnoticed/)).toBeNull();
    expect(screen.getByText('Documents').nextElementSibling!.querySelector('svg')).not.toBeNull();
});

test('a computer without backup sets says so, once it has reported', async () => {
    const none = 'It reported no backup sets.';
    await showComputers(laptop);
    expect(screen.getByText(none)).toBeTruthy();
    cleanup();

    for (const changes of [{ sets: [set({})] }, { state: 'new' as const, lastSeenAt: null }, { partialConfiguration: true }]) {
        await showComputers({ ...laptop, ...changes });
        expect(screen.queryByText(none)).toBeNull();
        cleanup();
    }
});

test('the page refreshes itself, and a failure replaces what it showed', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    await showComputers(laptop);
    answers.mockImplementation(() => json({ data: [{ ...laptop, name: 'renamed' }] }));
    await vi.advanceTimersByTimeAsync(60_000);
    await screen.findByText('renamed');

    const calls = answers.mock.calls.length;
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
    await vi.advanceTimersByTimeAsync(600_000);
    expect(answers.mock.calls.length).toBe(calls);
    hidden.mockRestore();
    fireEvent(document, new Event('visibilitychange'));
    expect(answers.mock.calls.length).toBe(calls + 1);

    answers.mockImplementation(() => json({}, 500));
    await vi.advanceTimersByTimeAsync(60_000);
    await screen.findByRole('alert');
    expect(screen.queryByText('renamed')).toBeNull();
});

test('a backup from the future is not a good one', async () => {
    await showComputers({ ...laptop, sets: [set({ lastBackup: { status: 'success', startedAt: hoursAgo(-90_000), problem: null } })] });

    const status = screen.getByText('Documents').nextElementSibling!;
    expect(status.textContent).toMatch(/^Backed up on .*, by a clock that was wrong$/);
    expect(status.className).toContain('text-ui-alert');
});

test.each([
    [set({}), 'Backed up 2 hours ago'],
    [set({ lastBackup: null }), 'No backup yet'],
    [set({ needsAttention: true }), 'Backed up 2 hours ago. Needs attention on the computer.'],
    [set({ lastBackup: { status: 'failed', startedAt: hoursAgo(2), problem: 'storage_full' } }), 'Failed 2 hours ago: the storage is full'],
    [set({ lastBackup: { status: 'failed', startedAt: hoursAgo(2), problem: 'something_new' } }), 'Failed 2 hours ago'],
    [set({ lastBackup: { status: 'something_new', startedAt: hoursAgo(2), problem: null } }), 'Didn’t finish 2 hours ago'],
])('says how a set is doing: %#', async (one, text) => {
    await showComputers({ ...laptop, sets: [one] });

    expect(screen.getByText('Documents').nextSibling?.textContent).toBe(text);
});

test('a computer can need attention although its sets are fine', async () => {
    await showComputers({ ...laptop, needsAttention: true, sets: [set({})] });

    expect(screen.getByText(/Something on this computer needs attention/)).toBeTruthy();
});

test('text from a computer is only ever text', async () => {
    await showComputers({ ...laptop, name: '<img src=x onerror=alert(1)>' });

    expect(screen.getByRole('heading', { level: 3 }).textContent).toBe('<img src=x onerror=alert(1)>');
    expect(document.querySelector('img')).toBeNull();
});

test('each computer leads to its page', async () => {
    await showComputers(laptop);

    expect(screen.getByRole('link', { name: 'sams-laptop' }).getAttribute('href')).toBe(`/computers/${laptop.id}`);
});

test('says what was removed, and begins there', async () => {
    answers.mockImplementation(() => json({ data: [] }));
    const State = () => <output>{JSON.stringify(useLocation().state)}</output>;
    render(<MemoryRouter initialEntries={[{ pathname: '/', state: { removed: 'sams-laptop' } }]}><Computers /><State /></MemoryRouter>);
    expect(document.activeElement?.textContent).toBe('sams-laptop and its history were removed.');
    await screen.findByText('No computers yet');
    screen.getByText('sams-laptop and its history were removed.');
    // So it isn't said again after a reload.
    expect(screen.getByText('null')).toBeTruthy();
});

test('a failed request can be tried again', async () => {
    answers.mockImplementationOnce(() => json({}, 500));
    render(<MemoryRouter><Computers /></MemoryRouter>);
    const again = await screen.findByRole('button', { name: 'Try again' });
    answers.mockImplementation(() => json({ data: [] }));
    fireEvent.click(again);

    await screen.findByText('No computers yet');
    expect(screen.queryByRole('alert')).toBeNull();
});

async function findComputer() {
    render(<MemoryRouter><AddComputer /></MemoryRouter>);
    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'ktrm bqxd' } });
    fireEvent.click(screen.getByRole('button', { name: 'Find computer' }));
    // Until the answer is here, so the computer that is shown is the one that gets added.
    expect(screen.getByRole<HTMLInputElement>('textbox').disabled).toBe(true);
}

test('adding a computer: look, claim, wait for its yes', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    answers.mockImplementation(() => json({ data: connection }));
    await findComputer();
    const check = within(await screen.findByRole('region', { name: 'Check that it’s the right one' }));
    expect(check.getByText('grans-macbook')).toBeTruthy();
    expect(answers.mock.calls).toEqual([['POST', '/api/v1/connections/find', { code: 'ktrm bqxd' }]]);

    answers.mockImplementation(() => json({ data: { ...connection, status: 'claimed' } }));
    fireEvent.click(check.getByRole('button', { name: 'Add this computer' }));
    await screen.findByText('3. Say yes on grans-macbook');
    expect(answers.mock.lastCall).toEqual(['POST', '/api/v1/connections/claim', { code: 'ktrm bqxd' }]);

    // One failed look doesn't end it.
    answers.mockImplementationOnce(() => json({}, 500)).mockImplementation(() => json({ data: { ...connection, status: 'connected' } }));
    await vi.advanceTimersByTimeAsync(3000);
    expect(screen.getByText('3. Say yes on grans-macbook')).toBeTruthy();
    await vi.advanceTimersByTimeAsync(3000);
    await screen.findByText('grans-macbook is connected');
});

test('adding a computer: someone there said no', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    answers.mockImplementation(() => json({ data: { ...connection, status: 'claimed' } }));
    await findComputer();
    await screen.findByText('3. Say yes on grans-macbook');

    answers.mockImplementation(() => json({}, 404));
    await vi.advanceTimersByTimeAsync(3000);
    await screen.findByText('grans-macbook wasn’t connected');
});

test('changing the code forgets the computer that was found with the old one', async () => {
    answers.mockImplementation(() => json({ data: connection }));
    await findComputer();
    await screen.findByRole('button', { name: 'Add this computer' });
    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'XXXX' } });

    expect(screen.queryByRole('button', { name: 'Add this computer' })).toBeNull();
});

test('an unknown code and a lost session are explained', async () => {
    answers.mockImplementation(() => json({}, 404));
    await findComputer();
    expect((await screen.findByRole('alert')).textContent).toContain('No computer is waiting with this code');

    answers.mockImplementation(() => json({}, 401));
    fireEvent.click(screen.getByRole('button', { name: 'Find computer' }));
    await waitFor(() => expect(leaveFor).toHaveBeenCalledWith('/sign-in'));
});

test('a history in transit never claims success or a live backup', async () => {
    await showComputers({ ...laptop, moreRuns: true, sets: [set({ running: true })] });
    expect(screen.getByText(/History is still arriving/)).toBeTruthy();
    const status = screen.getByText('Documents').nextElementSibling!;
    expect(status.querySelector('svg')).toBeNull();
    expect(status.textContent).not.toContain('Backing up now');
});

test.each([true, false])('a delayed refresh cannot undo a newer answer, old success %s', async (oldSuccess) => {
    await showComputers(laptop);
    let finish!: (response: Response) => void;
    answers.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
    fireEvent(document, new Event('visibilitychange'));
    answers.mockImplementation(() => oldSuccess ? json({}, 500) : json({ data: [{ ...laptop, state: 'silent' }] }));
    fireEvent(document, new Event('visibilitychange'));
    if (oldSuccess) await screen.findByRole('alert');
    else await screen.findByText(/Silent/);
    await act(async () => finish(oldSuccess ? json({ data: [laptop] }) : json({}, 500)));
    if (oldSuccess) expect(screen.getByRole('alert')).toBeTruthy();
    else expect(screen.getByText(/Silent/)).toBeTruthy();
});

test('a stuck refresh expires before the next poll', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    await showComputers(laptop);
    answers.mockReturnValueOnce(new Promise(() => {}));
    fireEvent(document, new Event('visibilitychange'));
    await act(async () => { await vi.advanceTimersByTimeAsync(30_000); });
    expect(screen.getByRole('alert')).toBeTruthy();
    expect(screen.queryByText(laptop.name)).toBeNull();
});

test('a partial inventory warns that a set can be missing', async () => {
    await showComputers({ ...laptop, partialConfiguration: true, sets: [set({})] });
    expect(screen.getByText(/Some backup sets or destinations may be missing/)).toBeTruthy();
    expect(screen.getByText('Documents').nextElementSibling!.querySelector('svg')).toBeNull();
});

test('overdue work shows the last success and identifies the affected mirror', async () => {
    await showComputers({ ...laptop, sets: [set({ overdue: [
        { kind: 'copy', destination: 'Spare', lastSuccessAt: hoursAgo(48) },
        { kind: 'backup', destination: 'Office', lastSuccessAt: null },
    ] })] });
    expect(screen.getByText(/Copy to Spare is overdue. Last success 2 days ago/)).toBeTruthy();
    expect(screen.getByText(/Backup to Office is overdue. No success reported/)).toBeTruthy();
    expect(screen.getByText('Documents').nextElementSibling!.querySelector('svg')).toBeNull();
});

test('says whose computer it is, except for the reader’s own', async () => {
    await showComputers(laptop, { ...laptop, id: 'b', name: 'kims-laptop', owner: { id: 2, name: 'Kim Example' } });

    expect(screen.getAllByText(/Restic Station 0/).map((line) => line.textContent)).toEqual(['macOS · Restic Station 0.1.7', 'Kim Example · macOS · Restic Station 0.1.7']);
});
