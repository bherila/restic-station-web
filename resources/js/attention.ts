import type { Computer } from './api/client';
import { isAhead } from './words';

type Set = Computer['sets'][number];

/** Whether its last backup went well, as far as we know. */
export function isGood(set: Set): boolean {
    return set.lastBackup?.status === 'success' && !set.needsAttention && !isAhead(set.lastBackup.startedAt);
}

/** Whether we should have heard from it. One that was just connected gets a day for its first report. */
export function isQuiet({ state, connectedAt }: Computer, now = Date.now()): boolean {
    return state === 'silent' || (state === 'new' && now - Date.parse(connectedAt) > 86_400_000);
}

/**
 * Whether someone should look at it: exactly when its card marks something as wrong. Nothing about a computer
 * that someone disconnected can change any more, so an old failure there doesn't count.
 */
export function needsAttention(computer: Computer): boolean {
    return computer.state !== 'disconnected'
        && (isQuiet(computer) || computer.needsAttention || computer.sets.some((set) => !isGood(set) || set.overdue.length > 0));
}
