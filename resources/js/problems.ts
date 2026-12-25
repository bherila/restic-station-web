import { ApiError } from './api/client';
import { leaveFor } from './navigate';

/** What to show when a request fails. Someone who is signed out goes to the sign-in page instead. */
export function explain(error: unknown, byStatus: Record<number, string> = {}): string {
    if (error instanceof ApiError) {
        if (error.signedOut) {
            leaveFor('/sign-in');
        }
        const known = byStatus[error.status];
        if (known) {
            return known;
        }
        if (error.status === 429) {
            return 'Too many tries. Wait a minute, then try again.';
        }
    }

    return 'The server didn’t answer. Try again.';
}
