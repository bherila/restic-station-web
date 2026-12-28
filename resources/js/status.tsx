import { Icon } from 'bwh-ui';

import type { Computer } from './api/client';
import { isGood, isQuiet } from './attention';
import { ago, problemText } from './words';

type Set = Computer['sets'][number];

function contact({ state, lastSeenAt, connectedAt }: Computer): string {
    const seen = lastSeenAt === null ? '' : ago(lastSeenAt);

    return {
        new: `Connected ${ago(connectedAt)}, no report yet`,
        connected: `Last contact ${seen}`,
        silent: `Silent. Last contact ${seen}, so what it says below may be out of date.`,
        disconnected: 'Disconnected. It no longer reports here.',
    }[state];
}

/** Whether the computer still reports, and whether what it said is all there is. */
export function ComputerStatus({ computer }: { computer: Computer }) {
    return (
        <>
            <p className={`mt-3 ${isQuiet(computer) ? 'font-semibold text-ui-alert' : ''}`}>{contact(computer)}</p>
            {computer.partialConfiguration && <p className="mt-3 font-semibold">Some backup sets or destinations may be missing from this report.</p>}
            {computer.moreRuns && <p className="mt-3">History is still arriving. These results may be out of date.</p>}
            {computer.state === 'connected' && computer.overdueKnown === false && !computer.moreRuns && !computer.partialConfiguration && (
                <p className="mt-3">Newly overdue backups go unnoticed now: this computer’s clock is wrong, or it didn’t say when it reports next.</p>
            )}
            {computer.needsAttention && computer.state !== 'disconnected' && !computer.sets.some((set) => set.needsAttention) && (
                <p className="mt-3 font-semibold text-ui-alert">Something on this computer needs attention. Open Restic Station there to see what.</p>
            )}
        </>
    );
}

/**
 * Only a computer that still reports can be doing well now, or be backing up now. And a good backup of long
 * ago isn't good enough while its reports can't show at all that a newer one is missing.
 */
export function SetStatus({ computer, set }: { computer: Computer; set: Set }) {
    const current = computer.state === 'connected' && !computer.moreRuns && !computer.partialConfiguration && !set.overdue.length && !set.failing.length;
    const last = set.lastBackup;
    const good = isGood(set);
    const well = current && computer.overdueKnown !== false;
    const why = problemText(last?.problem ?? null);
    let text = 'No backup yet';
    if (last !== null) {
        const when = ago(last.startedAt);
        text = last.status === 'success' ? `Backed up ${when}`
            : last.status === 'warning' ? `Backed up with a warning ${when}`
                : last.status === 'failed' ? `Failed ${when}`
                    : `Didn’t finish ${when}`;
        text += why && last.status !== 'success' ? `: ${why}` : '';
    }

    return (
        <span className={`flex items-center gap-2 ${good ? '' : 'font-semibold text-ui-alert'} ${good && !well ? 'text-ui-fg-muted' : ''}`}>
            {(well || !good) && <Icon name={good ? 'circle-check' : 'flag'} className="size-4 shrink-0" />}
            {set.running && current ? 'Backing up now. ' : ''}{text}{last?.status === 'success' && set.needsAttention ? '. Needs attention on the computer.' : ''}
        </span>
    );
}

/** What the last backup doesn't tell. */
export function Problems({ set }: { set: Set }) {
    const problems = [
        ...set.failing.map(({ kind, destination, startedAt, problem }) => {
            const why = problemText(problem);

            return `${kind === 'check' ? `The check of ${destination} ${ago(startedAt)} found errors` : `The copy to ${destination} ${ago(startedAt)} didn’t go well`}${why ? `: ${why}` : ''}.`;
        }),
        ...set.overdue.map(({ kind, destination, lastSuccessAt }) =>
            `${kind === 'backup' ? 'Backup' : 'Copy'} to ${destination} is overdue. ${lastSuccessAt ? `Last success ${ago(lastSuccessAt)}` : 'No success reported'}.`),
    ];

    return problems.map((problem, index) => (
        <p key={index} className="col-span-full mt-1 w-full font-semibold wrap-anywhere text-ui-alert">{problem}</p>
    ));
}
