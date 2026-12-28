import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import type { Alerts as AlertsData, Computer } from '../api/client';
import { Alerts } from './alerts';

vi.mock('../navigate', () => ({ leaveFor: vi.fn() }));

const answers = vi.fn<(method: string, address: string, body?: unknown) => Response>();
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });
const done = () => new Response(null, { status: 204 });

const alerts: AlertsData = {
    email: 'sam@example.com', emailProblem: null, choices: { backupFailed: true, silent: true, damaged: true, silentAfterDays: 3 },
};
const laptop: Computer = {
    id: '6f9619ff-8b86-d011-b42d-00c04fc964ff', name: 'sams-laptop', owner: null, mayDisconnect: true, mayRemove: false, platform: 'macos', version: '0.1.7', state: 'connected', moreRuns: false, overdueKnown: true, partialConfiguration: false, silentAfterDays: 14,
    connectedAt: '2026-03-01T12:00:00Z', lastSeenAt: '2026-03-01T12:00:00Z', needsAttention: false, sets: [],
};

async function show(changes: Partial<AlertsData> = {}, change: () => Response = done) {
    const gone: Computer = { ...laptop, id: '6f9619ff-8b86-d011-b42d-00c04fc964f0', name: 'gone', state: 'disconnected' };
    // Someone who looks after Kim sees this one, but only Kim gets emails about it.
    const kims: Computer = { ...laptop, id: '6f9619ff-8b86-d011-b42d-00c04fc964f2', name: 'kims-laptop', owner: { id: 2, name: 'Kim' } };
    answers.mockImplementation((method, address) => method !== 'GET' ? change()
        : json({ data: address.endsWith('/alerts') ? { ...alerts, ...changes } : [laptop, gone, kims] }));
    render(<Alerts />);
    await screen.findByRole('button', { name: 'Save' });
}

beforeEach(() => {
    answers.mockReset();
    vi.stubGlobal('fetch', async (address: string, { method, body }: RequestInit) =>
        answers(method!, address, typeof body === 'string' ? JSON.parse(body) : undefined));
});
afterEach(cleanup);

test('shows what is chosen, and saves only what was changed for a computer', async () => {
    await show();
    expect(screen.getAllByRole<HTMLInputElement>('checkbox').map((box) => box.checked)).toEqual([true, true, true]);
    expect(screen.getByLabelText<HTMLSelectElement>('sams-laptop').value).toBe('14');
    expect(screen.queryByLabelText('gone')).toBeNull();
    expect(screen.queryByLabelText('kims-laptop')).toBeNull();

    fireEvent.click(screen.getByRole('checkbox', { name: /A backup fails twice/ }));
    fireEvent.change(screen.getByLabelText('Email me about silence after'), { target: { value: '7' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await screen.findByText('Saved.');
    expect(answers.mock.calls.slice(2)).toEqual([
        ['PUT', '/api/v1/alerts', { backupFailed: false, silent: true, damaged: true, silentAfterDays: 7 }],
    ]);

    fireEvent.change(screen.getByLabelText('sams-laptop'), { target: { value: '' } });
    expect(screen.queryByText('Saved.')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await screen.findByText('Saved.');
    expect(answers.mock.lastCall).toEqual(['PATCH', `/api/v1/computers/${laptop.id}`, { silentAfterDays: null }]);
});

test('a save that fails says so and keeps the choices', async () => {
    await show({}, () => json({}, 500));
    fireEvent.click(screen.getByRole('checkbox', { name: /A computer goes silent/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect((await screen.findByRole('alert')).textContent).toBe('The server didn’t answer. Try again.');
    expect(screen.queryByText('Saved.')).toBeNull();
    expect(screen.getByRole<HTMLInputElement>('checkbox', { name: /A computer goes silent/ }).checked).toBe(false);
});

test('a test email says where it went, and that an earlier problem is over', async () => {
    await show({ emailProblem: 'failing' });
    expect(screen.getByRole('alert').textContent).toContain('couldn’t be sent');
    fireEvent.click(screen.getByRole('button', { name: 'Send a test email' }));

    await screen.findByText(/^Sent to sam@example.com/);
    expect(answers.mock.lastCall).toEqual(['POST', '/api/v1/alerts/test', undefined]);
    expect(screen.queryByRole('alert')).toBeNull();
});

test('a test email that could not be sent is no success', async () => {
    await show({}, () => json({}, 503));
    fireEvent.click(screen.getByRole('button', { name: 'Send a test email' }));

    expect((await screen.findByRole('alert')).textContent).toContain('couldn’t be sent');
    expect(screen.queryByText(/^Sent to/)).toBeNull();
});

test('a server without mail settings says that no alerts go out', async () => {
    await show({ emailProblem: 'not_set_up' });

    expect(screen.getByRole('alert').textContent).toContain('no alerts go out');
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Send a test email' }).disabled).toBe(true);
});

test('loading that fails can be tried again', async () => {
    answers.mockImplementation(() => json({}, 500));
    render(<Alerts />);
    const again = await screen.findByRole('button', { name: 'Try again' });
    answers.mockImplementation((_, address) => json({ data: address.endsWith('/alerts') ? alerts : [] }));
    fireEvent.click(again);

    await screen.findByRole('button', { name: 'Save' });
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.queryByText('Another time for a single computer')).toBeNull();
});

test('saving defaults leaves previously saved overrides alone', async () => {
    await show();
    const select = screen.getByLabelText<HTMLSelectElement>('sams-laptop');
    fireEvent.change(select, { target: { value: '7' } });
    fireEvent.click(screen.getByText('Save'));
    await screen.findByText('Saved.');
    expect(select.value).toBe('7');

    fireEvent.change(screen.getByLabelText('Email me about silence after'), { target: { value: '14' } });
    fireEvent.click(screen.getByText('Save'));
    await screen.findByText('Saved.');
    expect(answers.mock.calls.filter(([method]) => method === 'PATCH')).toEqual([
        ['PATCH', `/api/v1/computers/${laptop.id}`, { silentAfterDays: 7 }],
    ]);
});

test('a partial retry sends only unsaved changes, including a reset to the default', async () => {
    const other = { ...laptop, id: 'other', name: 'desktop' };
    let fail = true;
    answers.mockImplementation((method, address) => {
        if (method === 'GET') return json({ data: address.endsWith('/alerts') ? alerts : [laptop, other] });
        return fail && address.endsWith('/other') ? json({}, 500) : done();
    });
    render(<Alerts />);
    fireEvent.change(await screen.findByLabelText('sams-laptop'), { target: { value: '' } });
    fireEvent.change(screen.getByLabelText('desktop'), { target: { value: '7' } });
    fireEvent.click(screen.getByText('Save'));
    await screen.findByRole('alert');
    expect(screen.getByLabelText<HTMLSelectElement>('sams-laptop').value).toBe('');
    expect(screen.getByText(/Unsaved: desktop/)).toBeTruthy();
    fail = false;
    fireEvent.click(screen.getByText('Save'));
    await screen.findByText('Saved.');
    expect(answers.mock.calls.slice(2)).toEqual([
        ['PATCH', `/api/v1/computers/${laptop.id}`, { silentAfterDays: null }],
        ['PATCH', '/api/v1/computers/other', { silentAfterDays: 7 }],
        ['PATCH', '/api/v1/computers/other', { silentAfterDays: 7 }],
    ]);
});
