import type { Activity, Change, ComputerDetails } from './api/client';

type Schedule = ComputerDetails['sets'][number]['schedule'];
export type Keep = NonNullable<ComputerDetails['sets'][number]['settings']>['keep'];

/** Null for a word that this version doesn't know, also when JavaScript would find it on every object. */
function find<T>(words: Record<string, T>, word: string): T | null {
    return Object.hasOwn(words, word) ? words[word]! : null;
}

const platforms: Record<string, string> = { macos: 'macOS', linux: 'Linux' };

export function platformName(platform: string): string {
    return find(platforms, platform) ?? platform;
}

export const removing = {
    403: 'Only a manager can remove it.',
    404: 'It isn’t here any more. Someone may just have removed it.',
    409: 'It is connected. Disconnect it first.',
};

export function removeQuestion(name: string): string {
    return `Remove ${name} and its history here? This can’t be undone. Its backups stay where they are.`;
}

/** Whose computer it is, unless it's the reader's own. */
export function withOwner(name: string, owner: { name: string } | null): string {
    return owner?.name ? `${name} (${owner.name})` : name;
}

const problems: Record<string, string> = {
    storage_full: 'the storage is full',
    destination_offline: 'the destination couldn’t be reached',
    password_missing: 'the repository password is missing on the computer',
    password_unreadable: 'the repository password couldn’t be read on the computer',
    password_wrong: 'the repository password is wrong',
    repository_locked: 'the repository is locked',
    repository_missing: 'there is no repository at the destination',
    files_unreadable: 'some files couldn’t be read',
    interrupted: 'it was interrupted',
    repository_errors: 'the repository may be damaged, or part of it couldn’t be read',
};

/** Null for "other", and for a category from a computer that is newer than this console. */
export function problemText(problem: string | null): string | null {
    return problem === null ? null : find(problems, problem);
}

const steps: [Intl.RelativeTimeFormatUnit, number][] = [['day', 86400], ['hour', 3600], ['minute', 60]];

/** A few minutes are normal between two clocks. */
export function isAhead(time: string, now = Date.now()): boolean {
    return Date.parse(time) - now > 10 * 60_000;
}

export function ago(time: string, now = Date.now()): string {
    const seconds = Math.round((now - Date.parse(time)) / 1000);
    if (isAhead(time, now)) {
        return `on ${new Intl.DateTimeFormat('en', { dateStyle: 'medium' }).format(Date.parse(time))}, by a clock that was wrong`;
    }
    const step = steps.find(([, size]) => seconds >= size);

    return step ? new Intl.RelativeTimeFormat('en', { numeric: 'auto' }).format(-Math.floor(seconds / step[1]), step[0]) : 'just now';
}

const clock = (options: Intl.DateTimeFormatOptions = {}) => new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit', ...options });

/** Like "Yesterday, 22:41" or "Tomorrow, 21:00", in the time zone of whoever looks. */
export function dayAndTime(time: string, now = Date.now(), names = ['Yesterday', 'Today', 'Tomorrow']): string {
    const [then, today] = [new Date(time), new Date(now)];
    const named = names.find((_, index) => {
        const day = new Date(now);
        day.setDate(today.getDate() + index - 1);

        return day.toDateString() === then.toDateString();
    });
    const year = then.getFullYear() === today.getFullYear() ? undefined : 'numeric';

    return `${named ?? new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', year }).format(then)}, ${clock().format(then)}`;
}

/** When something happened. That can't be tomorrow, whatever a clock that is a little ahead says. */
export function when(time: string, now = Date.now()): string {
    return isAhead(time, now) ? ago(time, now).replace('on ', '') : dayAndTime(time, now, ['Yesterday', 'Today']);
}

/** When each of the last 14 days began for whoever looks, today last. */
export function dayStarts(now = new Date()): number[] {
    return Array.from({ length: 14 }, (_, index) => new Date(now.getFullYear(), now.getMonth(), now.getDate() - 13 + index).getTime() / 1000);
}

/** Like "Every day at 21:00", in the computer's time zone. */
export function scheduleText({ kind, minutes, minute, hour, weekday }: Schedule): string {
    const valid = (value: number | null, from: number, to: number): value is number => value !== null && value >= from && value <= to;
    const inZone = { timeZone: 'UTC' };
    const at = valid(hour, 0, 23) && valid(minute, 0, 59) ? clock(inZone).format(Date.UTC(2023, 0, 1, hour, minute)) : null;
    // 1 January 2023 was a Sunday, which is 1 here.
    const day = valid(weekday, 1, 7) ? new Intl.DateTimeFormat('en', { weekday: 'long', ...inZone }).format(Date.UTC(2023, 0, weekday)) : null;

    return (kind === 'everyMinutes' && valid(minutes, 1, Infinity) && (minutes === 1 ? 'Every minute' : `Every ${minutes} minutes`))
        || (kind === 'hourly' && valid(minute, 0, 59) && (minute === 0 ? 'Every hour, on the hour' : `Every hour, ${minute} minutes past`))
        || (kind === 'daily' && at && `Every day at ${at}`)
        || (kind === 'weekly' && at && day && `Every ${day} at ${at}`)
        || 'On a schedule that this version doesn’t know';
}

export const kindsToKeep = ['last', 'hourly', 'daily', 'weekly', 'monthly', 'yearly'] as const;

/** Like "7 daily and 12 monthly backups". */
export function keepText(keep: Keep): string {
    const kinds = kindsToKeep.filter((kind) => keep[kind] !== null);
    const one = kinds.length === 1 && keep[kinds[0]!] === 1;
    if (one && keep.last === 1) {
        return 'The last backup';
    }

    return kinds.length === 0 ? 'Every backup' : `${new Intl.ListFormat('en-GB').format(kinds.map((kind) => (kind === 'last' ? `the last ${keep.last}` : `${keep[kind]} ${kind}`)))} backup${one ? '' : 's'}`
        .replace(/^t/, 'T');
}

/** Whether the computer would delete backups that it keeps now. */
export function keepsFewer(now: Keep, wanted: Keep): boolean {
    const every = (keep: Keep) => kindsToKeep.every((kind) => keep[kind] === null);

    return !every(wanted) && (every(now) || kindsToKeep.some((kind) => (now[kind] ?? 0) > (wanted[kind] ?? 0)));
}

/** More backups in the same time push older ones out sooner, unless every backup is kept. An unknown schedule counts as a rare one. */
export function deletesSooner(now: Schedule, wanted: Schedule, keep: Keep): boolean {
    const minutes = ({ kind, minutes }: Schedule) => find({ everyMinutes: minutes ?? 0, hourly: 60, daily: 1440, weekly: 10080 }, kind) ?? Infinity;

    return kindsToKeep.some((kind) => keep[kind] !== null) && minutes(wanted) < minutes(now);
}

const refusals: Record<string, string> = {
    changed_there: 'the settings were changed on the computer meanwhile',
    said_no: 'someone at the computer said no',
    not_changeable: 'this can only be changed on the computer',
    not_valid: 'the computer can’t use these settings',
    no_such_set: 'the computer doesn’t have this backup set any more',
    turned_off: 'the computer takes no changes from here any more',
};

export function refusalText(reason: string | null): string {
    return (reason && find(refusals, reason)) ?? 'for a reason that this page doesn’t know';
}

/** In steps of 1000, as macOS counts. */
export function size(bytes: number): string {
    const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte', 'petabyte'];
    // From 999.5 on it would be rounded to 1000 of the smaller one.
    const step = units.findIndex((_, index) => index === units.length - 1 || bytes < 999.5 * 1000 ** index);

    return new Intl.NumberFormat('en', { style: 'unit', unit: units[step], unitDisplay: step === 0 ? 'long' : 'short', maximumSignificantDigits: 3 })
        .format(bytes / 1000 ** step);
}

export function runTitle({ kind, set, destination }: Activity): { title: string; detail: string | null } {
    const what = set ?? 'an unknown set';
    const where = destination ?? 'an unknown destination';

    return find({
        backup: { title: `Backup of ${what}`, detail: `to ${where}` },
        copy: { title: `Copy of ${what}`, detail: `to ${where}` },
        check: { title: `Check of ${where}`, detail: set },
        prune: { title: `Cleanup of ${where}`, detail: set },
        purge: { title: `Removal of excluded files from ${where}`, detail: set },
        restore: { title: `Restore from ${where}`, detail: set },
        init: { title: `Setup of ${where}`, detail: set },
    }, kind) ?? { title: `Something else at ${where}`, detail: set };
}

export function runResult({ kind, status, problem }: Activity): string {
    const text = find({
        success: kind === 'check' ? 'No errors found' : 'Done',
        warning: 'Done, with a warning',
        failed: 'Failed',
        skipped: 'Skipped',
    }, status) ?? 'Didn’t finish';
    const why = status === 'success' ? null : problemText(problem);

    return why ? `${text}: ${why}` : text;
}

type Named = { name: string; you: boolean };

const named = (person: Named, you = 'you', deleted = 'a deleted account') => (person.you ? you : person.name || deleted);
const first = (person: Named | null) => (person ? named(person, 'You', 'A deleted account') : 'Someone');

/** A line of the log. Told as something that happened, because it may have changed again since. */
export function changeText({ what, madeAt, madeBy, person, carer, computer }: Change): { title: string; detail: string } {
    const words: Record<string, string> = {
        manager: `${first(person)} became a manager`,
        not_manager: `${first(person)} stopped being a manager`,
        looked_after: `${first(carer)} started looking after ${named(person)}`,
        not_looked_after: `${first(carer)} stopped looking after ${named(person)}`,
        connected: `${computer} was connected`,
        disconnected: `${computer} was disconnected`,
        closed: 'An account was deleted',
        joined: `${first(person)} joined`,
        removed: `${computer} was removed with its history`,
        settings_asked: `${computer} was asked to change its settings`,
        settings_applied: `${computer} changed its settings as asked`,
        settings_refused: `${computer} didn’t change its settings`,
        settings_withdrawn: `${computer} was no longer asked to change its settings`,
    };
    return {
        title: find(words, what) ?? 'Something changed that this page doesn’t know yet',
        detail: [
            computer && !person.you && (person.name ? `${person.name}’s computer` : 'from a deleted account'),
            madeBy ? `${what === 'joined' ? 'invited ' : ''}by ${named(madeBy)}` : computer ? 'on the computer itself' : !['joined', 'closed'].includes(what) && 'on the server',
            dayAndTime(madeAt),
        ].filter(Boolean).join(' · '),
    };
}
