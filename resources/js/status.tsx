import { Icon } from 'bwh-ui';

import type { Computer } from './api/client';
import { ago, isAhead, problemText } from './words';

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
            <p className={`mt-3 ${computer.state === 'silent' ? 'font-semibold text-ui-alert' : ''}`}>{contact(computer)}</p>
            {computer.partialConfiguration && <p className="mt-3 font-semibold">Some backup sets or destinations may be missing from this report.</p>}
            {computer.moreRuns && <p className="mt-3">History is still arriving. These results may be out of date.</p>}
            {computer.needsAttention && computer.state !== 'disconnected' && !computer.sets.some((set) => set.needsAttention) && (
                <p className="mt-3 font-semibold text-ui-alert">Something on this computer needs attention. Open Restic Station there to see what.</p>
            )}
        </>
    );
}

/** Only a computer that still reports can be doing well now, or be backing up now. */
export function SetStatus({ computer, set }: { computer: Computer; set: Set }) {
    const current = computer.state === 'connected' && !computer.moreRuns && !computer.partialConfiguration && !set.overdue.length;
    const last = set.lastBackup;
    const good = last?.status === 'success' && !set.needsAttention && !isAhead(last.startedAt);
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
        <span className={`flex items-center gap-2 ${good ? '' : 'font-semibold text-ui-alert'} ${good && !current ? 'text-ui-fg-muted' : ''}`}>
            {(current || !good) && <Icon name={good ? 'circle-check' : 'flag'} className="size-4 shrink-0" />}
            {set.running && current ? 'Backing up now. ' : ''}{text}{last?.status === 'success' && set.needsAttention ? '. Needs attention on the computer.' : ''}
        </span>
    );
}

export function Overdue({ set }: { set: Set }) {
    return set.overdue.map(({ kind, destination, lastSuccessAt }, index) => (
        <p key={index} className="col-span-full mt-1 w-full font-semibold wrap-anywhere text-ui-alert">
            {kind === 'backup' ? 'Backup' : 'Copy'} to {destination} is overdue. {lastSuccessAt ? `Last success ${ago(lastSuccessAt)}` : 'No success reported'}.
        </p>
    ));
}
