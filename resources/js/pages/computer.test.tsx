import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import type { ComputerDetails } from '../api/client';
import { scheduleText } from '../words';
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
    days: Array.from({ length: 14 }, (_, index) => ({ date: `2026-03-${10 + index}`, state: index === 13 ? 'not_good' : index === 0 ? 'unknown' : 'good' })),
    destinations: [destination],
};
const computer: ComputerDetails['computer'] = {
    id, name: 'sams-laptop', platform: 'macos', version: '0.1.7', state: 'connected', moreRuns: false, partialConfiguration: false, silentAfterDays: null,
    connectedAt: hoursAgo(100), lastSeenAt: hoursAgo(1), needsAttention: false,
    sets: [{ id: 'b', name: 'Documents', needsAttention: false, running: false, overdue: [], lastBackup: good }],
};
const run = (number: number) => ({
    id: number, computer: { id, name: 'sams-laptop' }, kind: 'backup', set: `Set ${number}`, destination: 'Office', status: 'success', problem: null,
    startedAt: hoursAgo(1), bytesAdded: null,
});

beforeEach(() => {
    answers.mockReset();
    vi.stubGlobal('fetch', async (address: string, { method }: RequestInit) => answers(method!, address));
});
afterEach(cleanup);

async function show(changes: Partial<typeof computer> = {}, sets: Details[] = [details], runs = [run(1)]) {
    answers.mockImplementation((_, address) => address.startsWith('/api/v1/activity') ? json({ data: runs, next: null }) : json({ data: { computer: { ...computer, ...changes }, sets } }));
    render(<MemoryRouter initialEntries={[`/computers/${id}`]}><Routes><Route path="/computers/:id" element={<ComputerPage />} /></Routes></MemoryRouter>);
    await screen.findByRole('heading', { level: 1, name: changes.name ?? 'sams-laptop' });
}
const destinations = () => within(screen.getByRole('list', { name: 'Destinations of Documents' })).getAllByRole('listitem').map((item) => item.textContent);

test('shows schedule, next backup, days, destinations and what happened last', async () => {
    await show({}, [details], Array.from({ length: 12 }, (_, index) => run(index)));

    expect(screen.getByText(/^Every day at 9:00 PM/).textContent).toMatch(/Next backup: (Today|Tomorrow), /);
    expect(screen.getByRole('img').getAttribute('aria-label')).toBe('Last 14 days: 12 backed up, 1 didn’t go well, 1 not heard from');
    expect(destinations()).toEqual(['OfficeBackups go hereLast good backup 2 hours agoNot checked yet']);
    expect(within(screen.getByRole('list', { name: 'Recent activity' })).getAllByRole('listitem')).toHaveLength(10);
    expect(screen.getByRole('link', { name: 'All activity of this computer' }).getAttribute('href')).toBe(`/activity?computer=${id}`);
    const { timeZone } = Intl.DateTimeFormat().resolvedOptions();
    expect(answers.mock.calls.map(([, address]) => address)).toEqual([
        `/api/v1/computers/${id}?${new URLSearchParams({ timeZone })}`, `/api/v1/activity?computer=${id}`,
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

test('someone else’s computer is not shown', async () => {
    answers.mockImplementation(() => json({}, 404));
    render(<MemoryRouter initialEntries={['/computers/x']}><Routes><Route path="/computers/:id" element={<ComputerPage />} /></Routes></MemoryRouter>);

    expect((await screen.findByRole('alert')).textContent).toContain('This computer isn’t one of yours.');
});

test('disconnecting asks first', async () => {
    await show();
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect this computer' }));
    expect(answers).toHaveBeenCalledTimes(2);

    answers.mockImplementationOnce(() => json({}, 500));
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect' }));
    await screen.findByRole('alert');
    fireEvent.click(screen.getByRole('button', { name: 'Keep it' }));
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
