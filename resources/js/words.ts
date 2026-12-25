const platforms: Record<string, string> = { macos: 'macOS', linux: 'Linux' };

export function platformName(platform: string): string {
    return platforms[platform] ?? platform;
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
};

/** Null for "other", and for a category from a computer that is newer than this console. */
export function problemText(problem: string | null): string | null {
    return problem === null ? null : problems[problem] ?? null;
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
