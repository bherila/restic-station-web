import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import type { ComputerDetails } from '../api/client';
import { howRare, keepsFewer, keepText } from '../words';
import { SettingsPage } from './settings';

vi.mock('../navigate', () => ({ leaveFor: vi.fn() }));

type Details = ComputerDetails['sets'][number];
type Keep = NonNullable<Details['settings']>['keep'];
const none: Keep = { last: null, hourly: null, daily: null, weekly: null, monthly: null, yearly: null };
const keep = { ...none, daily: 7, monthly: 12 };
const settings: NonNullable<Details['settings']> = { version: 'a'.repeat(64), folders: ['/home/sam/Documents', '/home/sam/Letters'], keep, changeable: ['name', 'folders', 'schedule', 'keep'] };
const details = { schedule: { kind: 'daily', minutes: null, minute: 0, hour: 21, weekday: null }, settings, change: null } as unknown as Details;
const change: NonNullable<Details['change']> = {
    id: 7, status: 'open', reason: null, askedAt: '2026-03-01T12:00:00Z', askedBy: { name: 'Alex Rivera', you: false }, answeredAt: null, name: 'Papers', folders: null, schedule: null, keep: null,
};
const answer = vi.fn<(method: string, address: string, body: unknown) => Response>();
let set: Details;

beforeEach(() => {
    set = details;
    answer.mockReset().mockImplementation((method) => method === 'GET'
        ? new Response(JSON.stringify({ data: { computer: { name: 'sams-laptop', sets: [{ id: 'B', name: 'Documents' }] }, remoteChanges: true, sets: [set] } }))
        : new Response(null, { status: 204 }));
    vi.stubGlobal('fetch', async (address: string, { method, body }: RequestInit) => answer(method!, address, body && JSON.parse(body as string)));
});
afterEach(() => { cleanup(); vi.useRealTimers(); });

async function show(changes: Partial<Details> = {}) {
    set = { ...details, ...changes };
    render(<MemoryRouter initialEntries={['/computers/one/sets/b']}><Routes>
        <Route path="/computers/:id/sets/:set" element={<SettingsPage />} />
        <Route path="/computers/:id" element={<p>The computer’s page</p>} />
    </Routes></MemoryRouter>);
    await screen.findByRole('heading', { level: 1, name: /Settings of|^Settings$/ });
    await waitFor(() => expect(screen.queryByText('Loading…')).toBeNull());
}
const type = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const changes = () => screen.getByRole('region', { name: 'Your changes' }).textContent;
const send = () => fireEvent.click(screen.getByRole('button', { name: 'Send changes' }));
const sent = () => answer.mock.calls.filter(([method]) => method === 'PUT').map(([, address, body]) => [address, body]);

test('backing up more often, or at another time, needs a yes', async () => {
    const each = (kind: 'hourly' | 'daily') => ({ ...details.schedule, kind });
    expect([howRare(each('daily'), each('hourly')), howRare(each('hourly'), each('daily')), howRare(each('daily'), each('daily')), howRare({ ...details.schedule, kind: 'lunar' }, each('weekly' as 'daily'))])
        .toEqual([-1, 1, 0, -1]);
    await show();
    type('Name of the backup set', 'Papers');
    expect(changes()).toContain('The computer does this by itself. It');
    fireEvent.change(screen.getByLabelText('Repeat'), { target: { value: 'hourly' } });
    expect(changes()).toContain('Backing up more often can delete older backups sooner.Someone at the computer has to say yes first.');
    fireEvent.change(screen.getByLabelText('Repeat'), { target: { value: 'daily' } });
    expect(changes()).not.toContain('yes');
    type('At', '22:15');
    expect(changes()).toContain('10:15 PMSomeone at the computer has to say yes first.');
});

test('sends only what someone changed, and goes back to the computer', async () => {
    await show();
    expect(changes()).toBe('Your changesNone yet.');
    type('Name of the backup set', ' Papers ');
    fireEvent.change(screen.getByLabelText('Repeat'), { target: { value: 'weekly' } });
    fireEvent.change(screen.getByLabelText('On'), { target: { value: '2' } });
    type('At', '20:30');
    type('Daily', '14');

    expect(changes()).toContain('Name: not any more: Documents Papers');
    expect(changes()).toContain('When: not any more: Every day at 9:00 PM Every Monday at 8:30 PM');
    expect(changes()).toContain('Keeps: not any more: 7 daily and 12 monthly backups 14 daily and 12 monthly backups');
    expect(changes()).toContain('The computer does this by itself, unless the next backup would come sooner than planned.');
    expect(changes()).not.toContain('for good');
    send();

    await screen.findByText('The computer’s page');
    expect(sent()).toEqual([['/api/v1/computers/one/sets/b/change', {
        basedOn: 'a'.repeat(64), name: 'Papers', schedule: { kind: 'weekly', minute: 30, hour: 20, weekday: 2 }, keep: { ...keep, daily: 14 },
    }]]);
});

test('says before it is sent that fewer backups are deleted, and who has to agree', async () => {
    await show();
    type('Monthly', '6');
    expect(changes()).toContain('Keeping fewer backups deletes older ones for good.Someone at the computer has to say yes first.');
    type('Monthly', '12');
    expect(changes()).toBe('Your changesNone yet.');
    send();
    expect(screen.getByRole('alert').textContent).toBe('You haven’t changed anything.');
    expect(sent()).toEqual([]);
});

test('folders can be added and removed', async () => {
    await show();
    const add = (folder: string) => { type('Another folder', folder); fireEvent.click(screen.getByRole('button', { name: 'Add folder' })); };
    for (const wrong of ['', 'Pictures', '~/Pictures', '/home/../etc']) {
        add(wrong);
        expect(screen.getByRole('alert').textContent).toContain('Type the whole path');
    }
    add('/home/sam/Letters');
    expect(screen.getByRole('alert').textContent).toBe('This folder is there already.');
    type('Another folder', '/home/sam/Pictures');
    send();
    expect(screen.getAllByRole('alert').at(-1)!.textContent).toBe('Add the folder that you typed too, or empty that field.');
    expect(sent()).toEqual([]);
    fireEvent.keyDown(screen.getByLabelText('Another folder'), { key: 'Enter' });
    expect(screen.queryByText(/Type the whole path|is there already/)).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Remove /home/sam/Letters' }));

    expect(within(screen.getByRole('list', { name: 'Folders' })).getAllByRole('listitem').map((item) => item.textContent)).toEqual(['/home/sam/DocumentsRemove', '/home/sam/PicturesRemove']);
    expect(changes()).toContain('Also backs up /home/sam/Pictures');
    expect(changes()).toContain('No longer backs up /home/sam/Letters. Earlier backups keep it.');
    expect(changes()).toContain('Someone at the computer has to say yes first.');
    send();
    await screen.findByText('The computer’s page');
    expect(sent()[0]![1]).toEqual({ basedOn: 'a'.repeat(64), folders: ['/home/sam/Documents', '/home/sam/Pictures'] });
});

test('the same folders in another order are no change', async () => {
    await show();
    fireEvent.click(screen.getByRole('button', { name: 'Remove /home/sam/Documents' }));
    expect(document.activeElement).toBe(screen.getByRole('list', { name: 'Folders' }));
    type('Another folder', '/home/sam/Documents');
    fireEvent.click(screen.getByRole('button', { name: 'Add folder' }));
    expect(changes()).toBe('Your changesNone yet.');
});

test('numbers that the computer has already do not stop other changes', async () => {
    await show({ schedule: { kind: 'everyMinutes', minutes: 1, minute: null, hour: null, weekday: null }, settings: { ...settings, folders: [], keep: { ...none, daily: 0 } } });
    type('Name of the backup set', 'Papers');
    expect((screen.getByRole('button', { name: 'Send changes' }).closest('form')!).checkValidity()).toBe(true);
    type('Minutes between backups', '2');
    expect((screen.getByRole('button', { name: 'Send changes' }).closest('form')!).checkValidity()).toBe(false);
    type('Minutes between backups', '1');
    send();
    await screen.findByText('The computer’s page');
    expect(sent()[0]![1]).toEqual({ basedOn: settings.version, name: 'Papers' });
});

test('says what is wrong with a name that cannot be used', async () => {
    await show();
    type('Name of the backup set', 'Family 👨‍👩‍👧');
    send();
    expect(screen.getByRole('alert').textContent).toContain('The name has a character that can’t be used.');
    expect(sent()).toEqual([]);
});

test('a set without a folder is not sent', async () => {
    await show({ settings: { ...settings, folders: ['/home'] } });
    fireEvent.click(screen.getByRole('button', { name: 'Remove /home' }));
    send();
    expect(screen.getByRole('alert').textContent).toBe('A backup set needs at least one folder.');
    expect(sent()).toEqual([]);
});

test('begins with what was asked for before', async () => {
    await show({ change });
    expect((screen.getByLabelText('Name of the backup set') as HTMLInputElement).value).toBe('Papers');
    expect(screen.getByText(/Sending replaces it/)).toBeTruthy();
    expect(changes()).toContain('Papers');
    cleanup();

    await show({ change: { ...change, status: 'refused', reason: 'said_no' } });
    expect((screen.getByLabelText('Name of the backup set') as HTMLInputElement).value).toBe('Documents');
});

test('news from the server never takes away what someone typed', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    await show();
    type('Name of the backup set', 'Papers');
    set = { ...details, settings: { ...settings, version: 'b'.repeat(64) } };
    await vi.advanceTimersByTimeAsync(60_000);
    answer.mockImplementationOnce(() => new Response('{}', { status: 500 }));
    await vi.advanceTimersByTimeAsync(60_000);
    expect(answer).toHaveBeenCalledTimes(3);
    expect((screen.getByLabelText('Name of the backup set') as HTMLInputElement).value).toBe('Papers');
    send();
    await screen.findByText('The computer’s page');
    // It was made for the settings that they saw.
    expect(sent()[0]![1]).toEqual({ basedOn: 'a'.repeat(64), name: 'Papers' });
});

test('a refusal keeps what someone typed', async () => {
    await show();
    type('Name of the backup set', 'Papers');
    answer.mockImplementationOnce(() => new Response('{}', { status: 409 }));
    send();
    expect((await screen.findByRole('alert')).textContent).toContain('The settings were changed on the computer meanwhile');
    expect((screen.getByLabelText('Name of the backup set') as HTMLInputElement).value).toBe('Papers');
    send();
    await screen.findByText('The computer’s page');
});

test('shows what only the computer can change', async () => {
    await show({ settings: { ...settings, changeable: ['schedule'] } });
    expect(screen.queryByLabelText('Name of the backup set')).toBeNull();
    expect(screen.queryByRole('button', { name: /Remove/ })).toBeNull();
    expect(screen.queryByLabelText('Daily')).toBeNull();
    expect(screen.getAllByText('This can only be changed on the computer.')).toHaveLength(2);
    cleanup();

    await show({ settings: null });
    expect(screen.getByText('The settings of this backup set can only be changed on the computer.')).toBeTruthy();
});

test('knows which rules delete backups', () => {
    expect([none, keep, { ...none, last: 1 }, { ...none, last: 5 }].map(keepText)).toEqual(['Every backup', '7 daily and 12 monthly backups', 'The last backup', 'The last 5 backups']);
    const fewer: [Keep, Keep, boolean][] = [
        [none, none, false], [none, keep, true], [keep, none, false], [keep, keep, false], [keep, { ...keep, daily: 6 }, true],
        [keep, { ...keep, daily: 8 }, false], [keep, { ...keep, yearly: 1 }, false], [keep, { ...none, daily: 7 }, true], [keep, { ...keep, daily: 6, monthly: 20 }, true],
    ];
    fewer.forEach(([now, wanted, expected], index) => expect(keepsFewer(now, wanted), String(index)).toBe(expected));
});
