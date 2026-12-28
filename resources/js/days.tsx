import type { ComputerDetails } from './api/client';

type DayState = ComputerDetails['sets'][number]['days'][number];

/** They differ by shape, not only by colour. The border shows where a system replaces all colours. */
const dayStates: Record<DayState, { text: string; shape: string }> = {
    good: { text: 'backed up', shape: 'h-6 border border-transparent bg-ui-ok' },
    not_good: { text: 'didn’t go well', shape: 'h-3 border border-transparent bg-ui-alert' },
    none: { text: 'no backup', shape: 'h-1 border border-transparent bg-ui-fg-muted' },
    unknown: { text: 'not heard from', shape: 'h-5 border border-dashed border-ui-fg-muted' },
};
const states = Object.keys(dayStates) as DayState[];

function Bar({ state, title }: { state: DayState; title?: string }) {
    return <span title={title} className={`inline-block w-2.5 rounded-xs ${dayStates[state].shape}`} />;
}

/** How the last 14 days of one backup set went. */
export function Days({ days, starts }: { days: DayState[]; starts: number[] }) {
    const names = starts.map((start) => new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long' }).format(start * 1000));
    const counts = states.map((state) => ({ state, on: names.filter((_, index) => days[index] === state) })).filter(({ on }) => on.length > 0)
        .map(({ state, on }) => `${on.length} ${dayStates[state].text}${state === 'not_good' ? ` (${on.join(', ')})` : ''}`);

    return (
        <span role="img" aria-label={`Last 14 days: ${counts.join(', ')}`} className="flex h-6 min-w-0 items-end gap-1">
            {days.map((state, index) => <Bar key={index} state={state} title={`${names[index]}: ${dayStates[state].text}`} />)}
        </span>
    );
}

export function DaysLegend() {
    return (
        <p className="flex flex-wrap items-center gap-x-4 gap-y-1">
            <span>Last 14 days, today on the right:</span>
            {states.map((state) => <span key={state} className="flex items-center gap-2"><Bar state={state} /> {dayStates[state].text}</span>)}
        </p>
    );
}
