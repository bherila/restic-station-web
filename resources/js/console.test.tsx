import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import { Console } from './console';
import { leaveFor } from './navigate';

vi.mock('./navigate', () => ({ leaveFor: vi.fn() }));

const person = { data: { name: 'Alex Rivera', email: 'alex@example.com' } };
const answers = vi.fn<(address: string, options: RequestInit) => Response>();
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });

function show(address: string) {
    return render(<MemoryRouter initialEntries={[address]}><Console /></MemoryRouter>);
}

beforeEach(() => {
    vi.mocked(leaveFor).mockReset();
    answers.mockReset().mockImplementation((address) => json(address.endsWith('/me') ? person : { data: [] }));
    vi.stubGlobal('fetch', async (address: string, options: RequestInit) => answers(address, options));
    document.cookie = 'XSRF-TOKEN=a%3Db';
});
afterEach(cleanup);

test('shows who is signed in and the computers page', async () => {
    show('/');

    expect(await screen.findByText('Alex Rivera')).toBeTruthy();
    expect(screen.getByRole('heading', { level: 1, name: 'Computers' })).toBeTruthy();
});

test('an unknown address has its own page, and its link stays inside the app', async () => {
    show('/no/such/page');

    fireEvent.click(await screen.findByRole('link', { name: 'See your computers' }));

    expect(screen.getByRole('heading', { level: 1, name: 'Computers' })).toBeTruthy();
    expect(answers.mock.calls.filter(([address]) => address.endsWith('/me'))).toHaveLength(1);
});

test('goes to the sign-in page when the session has ended', async () => {
    answers.mockImplementation(() => json({ message: 'Unauthenticated.' }, 401));
    show('/');

    await waitFor(() => expect(leaveFor).toHaveBeenCalledWith('/sign-in'));
});

test('a server error can be tried again', async () => {
    answers.mockImplementationOnce(() => json({}, 500));
    show('/');

    fireEvent.click(await screen.findByRole('button', { name: 'Try again' }));

    expect(await screen.findByText('Alex Rivera')).toBeTruthy();
});

test('signing out sends the CSRF token and follows the address in the answer', async () => {
    show('/');
    const button = await screen.findByRole('button', { name: 'Sign out' });
    answers.mockImplementation(() => json({ data: { redirect: 'https://auth.example.com/end' } }));
    fireEvent.click(button);

    await waitFor(() => expect(leaveFor).toHaveBeenCalledWith('https://auth.example.com/end'));
    const [, options] = answers.mock.calls.find(([address]) => address === '/api/v1/sign-out')!;
    expect(options.method).toBe('POST');
    expect(options.headers).toMatchObject({ 'X-XSRF-TOKEN': 'a=b' });
});
