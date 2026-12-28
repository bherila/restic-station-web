import { cleanup, fireEvent, render, screen, within, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import type { ComputerDetails } from '../api/client';
import { dayStarts, scheduleText, when } from '../words';
import { ComputerPage } from './computer';

vi.mock('../navigate', () => ({ leaveFor: vi.fn() }));

const id = '6f9619ff-8b86-d011-b42d-00c04fc964ff';
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });
const hoursAgo = (hours: number) => new Date(Date.now() - hours * 3600_000).toISOString();
const answers = vi.fn<(method: string, address: string) => Response>();

type Details = ComputerDetails['sets'][number];
const good = { status: 'success', startedAt: hoursAgo(2), problem: null };
const destination: Details['destinations'][number] = {
    id: 'a', label: 'Office', primary: true, reachable: true, last: good, lastGoodAt: good.startedAt, lastCheck: null,
};
const details: Details = {
    schedule: { kind: 'daily', minutes: null, minute: 0, hour: 21, weekday: null }, nextDue: hoursAgo(-5),
    days: ['unknown', ...Array<'good'>(12).fill('good'), 'not_good'],
    settings: null, change: null, destinations: [destination],
};
const computer: ComputerDetails['computer'] = {
    id, name: 'sams-laptop', owner: null, mayDisconnect: true, mayRemove: false, platform: 'macos', version: '0.1.7', state: 'connected', moreRuns: false, overdueKnown: true, partialConfiguration: false, silentAfterDays: null,
    connectedAt: hoursAgo(100), lastSeenAt: hoursAgo(1), needsAttention: false,
    sets: [{ id: 'b', name: 'Documents', needsAttention: false, running: false, overdue: [], failing: [], lastBackup: good }],
};
const run = (number: number) => ({
    id: number, computer: { id, name: 'sams-laptop', owner: null }, kind: 'backup', set: `Set ${number}`, destination: 'Office', status: 'success', problem: null,
    startedAt: hoursAgo(1), bytesAdded: null,
});

beforeEach(() => {
    answers.mockReset();
    vi.stubGlobal('fetch', async (address: string, { method }: RequestInit) => answers(method!, address));
});
afterEach(cleanup);

async function show(changes: Partial<typeof computer> = {}, sets: Details[] = [details], runs = [run(1)], remoteChanges: boolean | null = null) {
    answers.mockImplementation((_, address) => address.startsWith('/api/v1/activity') ? json({ data: runs, next: null }) : json({ data: { computer: { ...computer, ...changes }, remoteChanges, sets } }));
    render(<MemoryRouter initialEntries={[`/computers/${id}`]}><Routes><Route path="/computers/:id" element={<ComputerPage />} /></Routes></MemoryRouter>);
    await screen.findByRole('heading', { level: 1, name: changes.name ?? 'sams-laptop' });
}
const destinations = () => within(screen.getByRole('list', { name: 'Destinations of Documents' })).getAllByRole('listitem').map((item) => item.textContent);

test('shows schedule, next backup, days, destinations and what happened last', async () => {
    await show({}, [details], Array.from({ length: 12 }, (_, index) => run(index)));

    expect(screen.getByText(/^Every day at 9:00 PM/).textContent).toMatch(/Next backup: (Today|Tomorrow), /);
    const today = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long' }).format(new Date());
    expect(screen.getByRole('img').getAttribute('aria-label')).toBe(`Last 14 days: 12 backed up, 1 didn’t go well (${today}), 1 not heard from`);
    expect(destinations()).toEqual(['OfficeBackups go hereLast good backup 2 hours agoNot checked yet']);
    expect(within(screen.getByRole('list', { name: 'Recent activity' })).getAllByRole('listitem')).toHaveLength(10);
    expect(screen.getByRole('link', { name: 'All activity of this computer' }).getAttribute('href')).toBe(`/activity?computer=${id}`);
    expect(answers.mock.calls.map(([, address]) => address)).toEqual([
        `/api/v1/computers/${id}?dayStarts=${encodeURIComponent(dayStarts().join(','))}`, `/api/v1/activity?computer=${id}`,
    ]);
});

test('says what is wrong with a destination', async () => {
    await show({}, [{ ...details, destinations: [
        { ...destination, id: '1', primary: false, reachable: false, last: { status: 'skipped', startedAt: hoursAgo(1), problem: 'destination_offline' }, lastGoodAt: hoursAgo(50) },
        { ...destination, id: '2', reachable: false, last: { status: 'something_new', startedAt: hoursAgo(1), problem: null }, lastGoodAt: null, lastCheck: good },
        { ...destination, id: '3', lastCheck: { status: 'failed', startedAt: hoursAgo(30), problem: 'repository_errors' } },
    ] }]);

    expect(destinations()).toEqual([
        'OfficeGets a copyLast good copy 2 days agoThe last one was skipped: the destination couldn’t be reachedNot checked yet',
        'OfficeBackups go hereNo good backup yetThe last one didn’t go wellNot reachable when the computer last reportedChecked 2 hours ago, no errors found',
        'OfficeBackups go hereLast good backup 2 hours agoThe check yesterday didn’t go well: the repository may be damaged, or part of it couldn’t be read',
    ]);
});

test('a silent computer promises nothing', async () => {
    await show({ state: 'silent', lastSeenAt: hoursAgo(200) });

    expect(screen.getByText(/Silent. Last contact 8 days ago/)).toBeTruthy();
    expect(screen.queryByText(/Next backup/)).toBeNull();
    cleanup();

    await show({ partialConfiguration: true });
    expect(screen.queryByText(/Next backup/)).toBeNull();
});

test('each set has its own details', async () => {
    const [set] = computer.sets;
    await show({ sets: [set!, { ...set!, id: 'c', name: 'Photos' }] }, [details, { ...details, schedule: { ...details.schedule, kind: 'hourly', minute: 20 } }]);

    const cards = within(screen.getByRole('list', { name: 'Backup sets' })).getAllByRole('heading').map((name) => name.closest('li')!.textContent);
    expect(cards[0]).toMatch(/^Documents.*Every day at 9:00 PM/);
    expect(cards[1]).toMatch(/^Photos.*Every hour, 20 minutes past/);
});

test('a success by a clock that was wrong is not reassuring', async () => {
    const ahead = { ...good, startedAt: hoursAgo(-500) };
    await show({}, [{ ...details, destinations: [{ ...destination, last: ahead, lastGoodAt: ahead.startedAt, lastCheck: ahead }] }]);

    expect(screen.getByText(/^Last good backup on .*, by a clock that was wrong$/).className).toContain('text-ui-alert');
    expect(screen.getByText(/^Checked on .*, by a clock that was wrong, no errors found$/).className).toContain('text-ui-alert');
});

test('a backup that is due says since when, and one that runs says that', async () => {
    await show({}, [{ ...details, nextDue: hoursAgo(1) }]);
    expect(screen.getByText(/Due since: /)).toBeTruthy();
    cleanup();

    await show({ sets: [{ ...computer.sets[0]!, running: true }] }, [{ ...details, nextDue: hoursAgo(1) }]);
    expect(screen.queryByText(/Due since: /)).toBeNull();
    expect(screen.getByText(/Backing up now/)).toBeTruthy();
});

test('text from a computer is only ever text', async () => {
    const name = '<img src=x>';
    await show({ name, sets: [{ ...computer.sets[0]!, name }] }, [{ ...details, destinations: [{ ...destination, label: name }] }], [{ ...run(1), set: name }]);

    expect(screen.getAllByText(name)).toHaveLength(3);
    expect(document.querySelector('img')).toBeNull();
});

test('a computer without a report says so', async () => {
    await show({ state: 'new', lastSeenAt: null, sets: [] }, [], []);

    expect(screen.getByText('They show up here with its first report.')).toBeTruthy();
    expect(screen.getByText('Nothing yet.')).toBeTruthy();
});

test('sets that couldn’t be read aren’t reported as none', async () => {
    await show({ partialConfiguration: true, sets: [] }, [], []);
    expect(screen.getByText('Its last report lists none.')).toBeTruthy();
    expect(screen.queryByText('It reported none.')).toBeNull();
    cleanup();

    await show({ sets: [] }, [], []);
    expect(screen.getByText('It reported none.')).toBeTruthy();
});

test('someone else’s computer is not shown', async () => {
    answers.mockImplementation(() => json({}, 404));
    render(<MemoryRouter initialEntries={['/computers/x']}><Routes><Route path="/computers/:id" element={<ComputerPage />} /></Routes></MemoryRouter>);

    expect((await screen.findByRole('alert')).textContent).toContain('You can’t see this computer, or it doesn’t exist.');
});

test('disconnecting asks first', async () => {
    await show();
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect this computer' }));
    expect(answers).toHaveBeenCalledTimes(2);
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Keep it' }));

    answers.mockImplementationOnce(() => json({}, 500));
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect' }));
    await screen.findByRole('alert');
    fireEvent.click(screen.getByRole('button', { name: 'Keep it' }));
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Disconnect this computer' }));
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect this computer' }));
    expect(screen.queryByRole('alert')).toBeNull();

    answers.mockImplementation((method, address) => method === 'DELETE' ? new Response(null, { status: 204 })
        : address.startsWith('/api/v1/activity') ? json({ data: [], next: null }) : json({ data: { computer: { ...computer, state: 'disconnected' }, sets: [details] } }));
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect' }));

    await screen.findByText('Disconnected. It no longer reports here.');
    expect(answers.mock.calls[3]).toEqual(['DELETE', `/api/v1/computers/${id}`]);
    expect(screen.queryByRole('button')).toBeNull();
});

const schedule = (kind: string, changes: Partial<Details['schedule']>) => ({ kind, minutes: null, minute: null, hour: null, weekday: null, ...changes });
test.each<[Details['schedule'], string]>([
    [schedule('everyMinutes', { minutes: 30 }), 'Every 30 minutes'],
    [schedule('everyMinutes', { minutes: 1 }), 'Every minute'],
    [schedule('hourly', { minute: 15 }), 'Every hour, 15 minutes past'],
    [schedule('hourly', { minute: 0 }), 'Every hour, on the hour'],
    [schedule('daily', { hour: 0, minute: 5 }), 'Every day at 12:05 AM'],
    [schedule('weekly', { weekday: 1, hour: 9, minute: 0 }), 'Every Sunday at 9:00 AM'],
    [schedule('weekly', { weekday: 7, hour: 9, minute: 0 }), 'Every Saturday at 9:00 AM'],
    ...[schedule('daily', { hour: 24, minute: 0 }), schedule('daily', {}), schedule('weekly', { weekday: 8, hour: 9, minute: 0 }), schedule('everyMinutes', { minutes: 0 }), schedule('constructor', {})]
        .map((one): [Details['schedule'], string] => [one, 'On a schedule that this version doesn’t know']),
])('says when a set runs: %#', (one, text) => {
    expect(scheduleText(one)).toBe(text);
});

test('days begin at midnight here, and what happened is never tomorrow', () => {
    const now = new Date(2026, 2, 15, 23, 57);
    const starts = dayStarts(now);
    expect(starts).toHaveLength(14);
    expect([starts[0], starts[13]]).toEqual([new Date(2026, 2, 2).getTime() / 1000, new Date(2026, 2, 15).getTime() / 1000]);

    expect(when(new Date(2026, 2, 16, 0, 3).toISOString(), now.getTime())).toBe('16 March, 12:03 AM');
});

test('a computer that never reported stands out after a day', async () => {
    for (const [hours, red] of [[23, false], [25, true]] as const) {
        await show({ state: 'new', lastSeenAt: null, connectedAt: hoursAgo(hours), sets: [] }, []);
        expect(screen.getByText(/no report yet/).className.includes('text-ui-alert')).toBe(red);
        cleanup();
    }
});

test('says whose computer it is, and offers only what the reader may do', async () => {
    await show({ owner: { id: 2, name: 'Kim Example' }, mayDisconnect: false });
    expect(screen.getByText(/^Kim Example’s computer · macOS/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Disconnect this computer' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Who can see your computers' })).toBeNull();
    cleanup();

    await show({ owner: { id: 2, name: 'Kim Example' }, mayDisconnect: true });
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect this computer' }));
    expect(screen.getByText(/^Disconnect sams-laptop \(Kim Example\)\?/)).toBeTruthy();
    cleanup();

    await show();
    expect(screen.getByRole('link', { name: 'Who can see your computers' }).getAttribute('href')).toBe('/people');
});

test('a manager removes a disconnected computer, and goes back to the list', async () => {
    await show({ state: 'disconnected', mayRemove: true });
    fireEvent.click(screen.getByRole('button', { name: 'Remove this computer' }));
    screen.getByText(/^Remove sams-laptop and its history here\?/);
    answers.mockImplementation(() => new Response(null, { status: 204 }));
    fireEvent.click(screen.getByRole('button', { name: 'Remove for good' }));

    await waitFor(() => expect(screen.queryByRole('heading', { level: 1 })).toBeNull());
    expect(answers.mock.calls.at(-1)).toEqual(['DELETE', `/api/v1/computers/${id}/history`]);
});

const settings: Details['settings'] = {
    version: 'a'.repeat(64), folders: ['/home/sam/Documents', '/home/sam/Letters'], changeable: ['name', 'folders'],
    keep: { last: null, hourly: null, daily: 7, weekly: null, monthly: 12, yearly: null },
};
const change: NonNullable<Details['change']> = {
    id: 7, status: 'open', reason: null, askedAt: hoursAgo(1), askedBy: { name: 'Alex Rivera', you: false }, answeredAt: null, name: 'Papers', folders: null, schedule: null, keep: null,
};

test('settings are shown, and can be changed where the computer allows it', async () => {
    await show({}, [{ ...details, settings }], [], true);
    expect(screen.getByText('/home/sam/Documents, /home/sam/Letters')).toBeTruthy();
    expect(screen.getByText('7 daily and 12 monthly backups')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Change settings of Documents' }).getAttribute('href')).toBe(`/computers/${id}/sets/b`);
    expect(screen.queryByText(/remote-changes allow/)).toBeNull();
    cleanup();

    await show({ state: 'disconnected' }, [{ ...details, settings }], [], true);
    expect(screen.queryByRole('link', { name: /Change settings/ })).toBeNull();
    cleanup();

    await show({}, [details], [], false);
    expect(screen.getByText('restic-station-helper remote-changes allow')).toBeTruthy();
    expect(screen.queryByRole('link', { name: /Change settings/ })).toBeNull();
    cleanup();

    // An older version doesn't know that command.
    await show({}, [details], [], null);
    expect(screen.queryByText(/remote-changes allow/)).toBeNull();
});

test.each<[Partial<typeof change>, string[], boolean]>([
    [{}, ['Alex Rivera asked for other settings, 1 hour ago', 'Name: Papers', 'picks it up at its next contact'], true],
    [{ status: 'waiting', askedBy: { name: 'Alex Rivera', you: true } }, ['You asked for other settings', 'Someone at the computer has to say yes'], true],
    [{ status: 'refused', reason: 'said_no' }, ['asked for other settings', 'Nothing changed: someone at the computer said no.'], false],
    [{ status: 'refused', reason: 'something_new' }, ['Nothing changed: for a reason that this page doesn’t know.'], false],
    [{ status: 'applied', answeredAt: hoursAgo(3), askedBy: { name: '', you: false } }, ['Someone whose account was deleted changed the settings, 3 hours ago'], false],
])('says what became of a change %#', async (part, texts, open) => {
    await show({}, [{ ...details, settings, change: { ...change, ...part } }], [], true);

    const card = screen.getByRole('link', { name: 'Change settings of Documents' }).closest('li')!.textContent;
    texts.forEach((text) => expect(card).toContain(text));
    expect(screen.queryByRole('button', { name: 'Take it back' }) !== null).toBe(open);
});

test('a change can be taken back, after a question', async () => {
    await show({}, [{ ...details, settings, change }], [], true);
    fireEvent.click(screen.getByRole('button', { name: 'Take it back' }));
    expect(screen.getByText('Take back the change of Documents?')).toBeTruthy();
    answers.mockImplementationOnce(() => new Response(null, { status: 204 }));
    fireEvent.click(screen.getByRole('button', { name: 'Take it back' }));

    await waitFor(() => expect(answers).toHaveBeenCalledWith('DELETE', `/api/v1/computers/${id}/sets/b/change/7`));
});
