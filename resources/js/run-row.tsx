import { Icon } from 'bwh-ui';

import type { Activity as Run } from './api/client';
import { isAhead, runResult, runTitle, size, when, withOwner } from './words';

/** One line of a list of runs. The computer's name only where there can be several. */
export function RunRow({ run, computer = true }: { run: Run; computer?: boolean }) {
    const { title, detail } = runTitle(run);
    const good = run.status === 'success';

    return (
        <li className="grid gap-x-6 gap-y-1 border-t border-ui-line py-3 first:border-t-0 md:grid-cols-[minmax(0,5fr)_minmax(0,3fr)_minmax(0,4fr)_7rem]">
            <span className="wrap-anywhere">
                <span className="block font-semibold">{title}</span>
                <span className="block text-sm text-ui-fg-muted">{[computer && withOwner(run.computer.name, run.computer.owner), detail].filter(Boolean).join(' · ')}</span>
            </span>
            <time dateTime={run.startedAt} className={isAhead(run.startedAt) ? 'font-semibold text-ui-alert' : ''}>{when(run.startedAt)}</time>
            <span className={`flex items-start gap-2 ${good ? '' : 'font-semibold text-ui-alert'}`}>
                <Icon name={good ? 'circle-check' : 'flag'} className="mt-1 size-4 shrink-0" />
                {runResult(run)}
            </span>
            {run.bytesAdded !== null && <span className="text-sm text-ui-fg-muted md:text-right md:text-base">{size(run.bytesAdded)} added</span>}
        </li>
    );
}
