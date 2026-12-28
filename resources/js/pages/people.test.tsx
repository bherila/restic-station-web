import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import type { Change, People as PeopleData } from '../api/client';
import { People } from './people';

vi.mock('../navigate', () => ({ leaveFor: vi.fn() }));

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });
const done = () => new Response(null, { status: 204 });
const change = vi.fn<(method: string, address: string, body?: unknown) => Response>();

const alex = { id: 1, name: 'Alex Rivera', email: 'alex@example.com', manager: true, looksAfter: [], computers: 1 };
const robin = { id: 2, name: 'Robin Rivera', email: 'robin@example.com', manager: false, looksAfter: [3], computers: 0 };
const sam = { id: 3, name: 'Sam Rivera', email: 'sam@example.com', manager: false, looksAfter: [], computers: 2 };
const forSam: PeopleData = {
    seenBy: [{ id: 1, name: 'Alex Rivera', manager: true, looksAfterYou: true }, { id: 2, name: 'Robin Rivera', manager: false, looksAfterYou: true }],
    looksAfter: [], everyone: null,
};
const forAlex: PeopleData = { seenBy: [], looksAfter: [], everyone: [alex, robin, sam] };

let people: PeopleData;
let changes: Change[];

beforeEach(() => {
    changes = [];
    change.mockReset().mockImplementation(done);
    vi.stubGlobal('fetch', async (address: string, { method, body }: RequestInit) => {
        if (method !== 'GET') {
            return change(method!, address, typeof body === 'string' ? JSON.parse(body) : undefined);
        }

        return json(address.startsWith('/api/v1/changes') ? { data: changes, next: null } : { data: people });
    });
});
afterEach(cleanup);

async function show(data: PeopleData) {
    people = data;
    render(<People />);
    await screen.findByRole('heading', { name: 'Who can see your computers' });
}
const rows = (label: string) => within(screen.getByRole('list', { name: label })).getAllByRole('listitem').map((item) => item.textContent);
const edit = (name: string) => fireEvent.click(screen.getByRole('button', { name: `Change what ${name} can see` }));

test('everyone sees who can see their computers, and what those people can do', async () => {
    await show(forSam);

    expect(rows('Who can see your computers')).toEqual([
        'Alex RiveraA manager. Sees how your backups go, can disconnect your computers, and decides who else sees them.',
        'Robin RiveraLooks after you. Sees how your backups go.Stop sharing',
    ]);
    expect(screen.queryByRole('heading', { name: 'Everyone' })).toBeNull();
    expect(screen.queryByText(/There is no manager yet/)).toBeNull();
    cleanup();

    await show({ ...forSam, seenBy: [], looksAfter: [{ id: 4, name: 'Kim' }, { id: 5, name: 'Lee' }] });
    expect(rows('Who can see your computers')).toEqual(['Only you.']);
    expect(screen.getByRole('heading', { name: 'You look after' }).nextElementSibling!.textContent).toBe('Kim, Lee');
    expect(screen.getByText(/There is no manager yet/).textContent).toContain('php artisan people:manager');
});

test('someone can end that another person looks after them, after a question', async () => {
    await show(forSam);
    fireEvent.click(screen.getByRole('button', { name: 'Stop sharing' }));
    expect(screen.getByText('Stop Robin Rivera from seeing your computers? Only a manager can allow it again.')).toBeTruthy();
    expect(document.activeElement!.textContent).toBe('Keep sharing');
    expect(change).not.toHaveBeenCalled();

    people = { ...forSam, seenBy: forSam.seenBy.slice(0, 1) };
    fireEvent.click(screen.getByRole('button', { name: 'Stop sharing' }));

    await waitFor(() => expect(screen.queryByText('Robin Rivera')).toBeNull());
    expect(change.mock.calls).toEqual([['DELETE', '/api/v1/people/2/care', undefined]]);
    // The button is gone, so the keyboard goes on from the heading.
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('heading', { name: 'Who can see your computers' })));
});

test('someone who meanwhile became a manager still sees them, and the page says so', async () => {
    await show(forSam);
    change.mockImplementation(() => json({}, 404));
    people = { ...forSam, seenBy: forSam.seenBy.map((other) => ({ ...other, manager: true, looksAfterYou: false })) };
    fireEvent.click(screen.getByRole('button', { name: 'Stop sharing' }));
    fireEvent.click(screen.getByRole('button', { name: 'Stop sharing' }));

    await waitFor(() => expect(rows('Who can see your computers')[1]).toMatch(/^Robin RiveraA manager/));
});

test('a manager sees everyone with their role', async () => {
    await show(forAlex);

    expect(rows('Everyone')).toEqual([
        'Alex Riveraalex@example.com · 1 computerManagerChange',
        'Robin Riverarobin@example.com · 0 computersLooks after Sam RiveraChange',
        'Sam Riverasam@example.com · 2 computersUses their own computersChange',
    ]);
    expect(screen.queryByText(/There is no manager yet/)).toBeNull();
});

test('a manager changes a role, with what it was based on', async () => {
    await show(forAlex);
    edit('Robin Rivera');
    const form = within(screen.getByRole('form', { name: 'What Robin Rivera can see' }));
    expect(form.getAllByRole<HTMLInputElement>('checkbox').map((box) => box.checked)).toEqual([false, false, true]);
    fireEvent.click(form.getByLabelText(/^Alex Rivera/));
    fireEvent.click(form.getByLabelText(/^Sam Rivera/));

    people = { ...forAlex, everyone: [alex, { ...robin, looksAfter: [1] }, sam] };
    changes = [{ id: 1, what: 'looked_after', madeAt: new Date().toISOString(), madeBy: { id: 1, name: 'Alex Rivera', you: true },
        person: { id: 1, name: 'Alex Rivera', you: true }, carer: { id: 2, name: 'Robin Rivera', you: false }, computer: null }];
    fireEvent.click(form.getByRole('button', { name: 'Save' }));

    await screen.findByText('Robin Rivera started looking after you');
    await screen.findByText('Looks after Alex Rivera');
    expect(change.mock.calls).toEqual([['PUT', '/api/v1/people/2/role', { now: { manager: false, looksAfter: [1] }, before: { manager: false, looksAfter: [3] } }]]);
    expect(screen.queryByRole('form')).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Change what Robin Rivera can see' }));
});

test('the only manager stays one, and another one can stop', async () => {
    await show(forAlex);
    edit('Alex Rivera');
    const only = screen.getByLabelText<HTMLInputElement>(/There has to be at least one/);
    fireEvent.click(only);
    expect(only.checked).toBe(true);
    cleanup();

    await show({ ...forAlex, everyone: [alex, { ...robin, manager: true }, sam] });
    edit('Alex Rivera');
    fireEvent.click(screen.getByLabelText(/^Manager/));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(change.mock.calls[0]![2]).toEqual({ now: { manager: false, looksAfter: [] }, before: { manager: true, looksAfter: [] } }));
});

test('says why a change was refused, and keeps what was chosen', async () => {
    change.mockImplementation(() => json({}, 409));
    await show(forAlex);
    edit('Sam Rivera');
    fireEvent.click(screen.getByLabelText(/^Manager/));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect((await screen.findByRole('alert')).textContent).toMatch(/^Someone else changed this meanwhile/);
    expect(screen.getByLabelText<HTMLInputElement>(/^Manager/).checked).toBe(true);
});

test('the log says who changed what', async () => {
    const [me, kim, gone] = [{ id: 1, name: 'Alex', you: true }, { id: 2, name: 'Kim', you: false }, { id: 3, name: '', you: false }];
    const madeAt = new Date().toISOString();
    changes = [
        { id: 8, what: 'closed', madeBy: null, person: gone, carer: null, computer: null, madeAt },
        { id: 7, what: 'manager', madeBy: null, person: me, carer: null, computer: null, madeAt },
        { id: 6, what: 'not_manager', madeBy: me, person: kim, carer: null, computer: null, madeAt },
        { id: 5, what: 'not_looked_after', madeBy: kim, person: gone, carer: me, computer: null, madeAt },
        { id: 4, what: 'connected', madeBy: kim, person: kim, carer: null, computer: 'kims-laptop', madeAt },
        { id: 3, what: 'disconnected', madeBy: null, person: gone, carer: null, computer: '<b>x</b>', madeAt },
        { id: 2, what: 'disconnected', madeBy: gone, person: me, carer: null, computer: 'laptop', madeAt },
        { id: 1, what: 'toString', madeBy: gone, person: gone, carer: null, computer: null, madeAt },
    ];
    await show(forAlex);
    await screen.findByText('You became a manager');

    expect(rows('Changes').map((text) => text!.replace(/( · )?Today, .*/, ''))).toEqual([
        'An account was deleted',
        'You became a manageron the server',
        'Kim stopped being a managerby you',
        'You stopped looking after a deleted accountby Kim',
        'kims-laptop was connectedKim’s computer · by Kim',
        '<b>x</b> was disconnectedfrom a deleted account · on the computer itself',
        'laptop was disconnectedby a deleted account',
        'Something changed that this page doesn’t know yetby a deleted account',
    ]);
    expect(document.querySelector('b')).toBeNull();
});

test.each([[403, 'You aren’t a manager any more.'], [404, 'They aren’t here any more.']])('a change that can’t be made at all says why: %i', async (status, why) => {
    await show(forAlex);
    edit('Sam Rivera');
    change.mockImplementation(() => json({}, status));
    people = { ...forAlex, everyone: null };
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect((await screen.findByRole('alert')).textContent).toBe(why);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.getByRole('alert').textContent).toBe(why);
});

test('someone who was ticked and then deleted doesn’t block the change', async () => {
    await show(forAlex);
    edit('Robin Rivera');
    fireEvent.click(screen.getByLabelText(/^Alex Rivera/));
    change.mockImplementation(() => json({}, 422));
    people = { ...forAlex, everyone: [robin, sam] };
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(screen.queryByLabelText(/^Alex Rivera/)).toBeNull());

    change.mockImplementation(done);
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(change.mock.calls[1]![2]).toEqual({ now: { manager: false, looksAfter: [3] }, before: { manager: false, looksAfter: [3] } }));
});

test('someone who became the only manager meanwhile can tick it again', async () => {
    await show({ ...forAlex, everyone: [alex, { ...robin, manager: true }, sam] });
    edit('Alex Rivera');
    fireEvent.click(screen.getByLabelText(/^Manager/));
    change.mockImplementation(() => json({}, 422));
    people = forAlex;
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    const manager = await screen.findByLabelText<HTMLInputElement>(/There has to be at least one/);
    fireEvent.click(manager);
    expect(manager.checked).toBe(true);
    fireEvent.click(manager);
    expect(manager.checked).toBe(true);
});

test('a refresh that fails keeps an open form, but shows nothing old', async () => {
    await show(forAlex);
    edit('Sam Rivera');
    fireEvent.click(screen.getByLabelText(/^Manager/));
    const answering = globalThis.fetch;
    vi.stubGlobal('fetch', async () => { throw new TypeError('offline'); });
    fireEvent(document, new Event('visibilitychange'));
    expect((await screen.findByRole('alert')).textContent).toContain('The server didn’t answer');
    expect(screen.queryByRole('heading', { name: 'Everyone' })).toBeNull();

    vi.stubGlobal('fetch', answering);
    fireEvent(document, new Event('visibilitychange'));
    await screen.findByRole('heading', { name: 'Everyone' });
    expect(screen.getByLabelText<HTMLInputElement>(/^Manager/).checked).toBe(true);
});

test('an answer that comes late leaves another form open, and nothing is cancelled halfway', async () => {
    await show(forAlex);
    const answering = globalThis.fetch;
    let answer = () => {};
    vi.stubGlobal('fetch', (address: string, init: RequestInit) => init.method === 'GET' ? answering(address, init)
        : new Promise((resolve) => { answer = () => resolve(done()); }));
    edit('Sam Rivera');
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(screen.getByRole('form', { name: 'What Sam Rivera can see' })).toBeTruthy();

    edit('Robin Rivera');
    fireEvent.click(screen.getByLabelText(/^Manager/));
    answer();
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.getByRole('form', { name: 'What Robin Rivera can see' })).toBeTruthy();
    expect(screen.getByLabelText<HTMLInputElement>(/^Manager/).checked).toBe(true);
});
