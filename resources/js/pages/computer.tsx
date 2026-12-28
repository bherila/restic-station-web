import { PageHeader } from 'bwh-ui';
import { useCallback, useState } from 'react';
import { useParams } from 'react-router';

import { type Activity, api, type Computer, type ComputerDetails } from '../api/client';
import { LoadProblem } from '../load-problem';
import { explain } from '../problems';
import { useRefreshed } from '../refreshed';
import { RunRow } from '../run-row';
import { ComputerStatus, Overdue, SetStatus } from '../status';
import { button, card } from '../styles';
import { ago, dayAndTime, dayStarts, isAhead, platformName, problemText, scheduleText } from '../words';

type Details = ComputerDetails['sets'][number];
type Destination = Details['destinations'][number];
type DayState = Details['days'][number];

type Loaded = ComputerDetails & { runs: Activity[]; starts: number[] };

const mostRuns = 10;
const link = 'inline-flex min-h-11 items-center underline underline-offset-4';
const notFound = { 404: 'This computer isn’t one of yours.' };

export function ComputerPage() {
    const { id } = useParams<'id'>();

    // By id, so that nothing of one computer is ever on the page of another.
    return <Page key={id} id={id!} />;
}

function Page({ id }: { id: string }) {
    const load = useCallback(async (signal: AbortSignal): Promise<Loaded> => {
        const starts = dayStarts();
        const [details, activity] = await Promise.all([
            api('get', '/computers/{id}', { path: { id }, query: { dayStarts: starts }, signal }),
            api('get', '/activity', { query: { computer: id }, signal }),
        ]);

        return { ...details.data, runs: activity.data.slice(0, mostRuns), starts };
    }, [id]);
    const { data, problem, reload } = useRefreshed(load, notFound);

    return (
        <>
            <title>{`${data?.computer.name ?? 'Computer'} · Restic Station`}</title>
            <a className={`${link} text-sm`} href="/">All computers</a>
            <PageHeader title={<span className="wrap-anywhere">{data?.computer.name ?? 'Computer'}</span>} />
            {problem && <LoadProblem problem={problem} again={reload} />}
            {!problem && data === null && <p role="status" className="mt-6">Loading…</p>}
            {data && <Contents {...data} changed={reload} />}
        </>
    );
}

function Contents({ computer, sets, runs, starts, changed }: Loaded & { changed: () => void }) {
    return (
        <>
            <p className="mt-2 text-ui-fg-muted">{platformName(computer.platform)} · Restic Station {computer.version} · Added {ago(computer.connectedAt)}</p>
            <ComputerStatus computer={computer} />

            <h2 className="mt-8 text-lg font-semibold">Backup sets</h2>
            {sets.length === 0 && <p className={`mt-3 ${card}`}>{computer.lastSeenAt === null ? 'They show up here with its first report.' : 'It reported none.'}</p>}
            {sets.length > 0 && (
                <>
                    <ul className="mt-3 flex flex-col gap-4" role="list" aria-label="Backup sets">
                        {computer.sets.map((set, index) => <SetCard key={set.id} computer={computer} set={set} details={sets[index]!} starts={starts} />)}
                    </ul>
                    <Legend />
                </>
            )}

            <h2 className="mt-8 text-lg font-semibold">Recent activity</h2>
            {runs.length === 0 ? <p className={`mt-3 ${card}`}>Nothing yet.</p> : (
                <>
                    <ul className={`mt-3 ${card} py-2`} role="list" aria-label="Recent activity">
                        {runs.map((run) => <RunRow key={run.id} run={run} computer={false} />)}
                    </ul>
                    <a className={`mt-2 ${link}`} href={`/activity?computer=${computer.id}`}>All activity of this computer</a>
                </>
            )}

            {computer.state !== 'disconnected' && <Disconnect computer={computer} changed={changed} />}
        </>
    );
}

function SetCard({ computer, set, details, starts }: { computer: Computer; set: Computer['sets'][number]; details: Details; starts: number[] }) {
    return (
        <li className={card}>
            <div className="flex flex-wrap justify-between gap-x-6 gap-y-1">
                <h3 className="min-w-0 font-semibold wrap-anywhere">{set.name}</h3>
                <SetStatus computer={computer} set={set} />
                <Overdue set={set} />
            </div>
            <div className="mt-3 flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
                <p>
                    {scheduleText(details.schedule)}
                    {/* Without news of the set, it says nothing about what comes next. */}
                    {computer.state === 'connected' && !computer.partialConfiguration && !set.running && details.nextDue && (
                        <span className="block text-sm text-ui-fg-muted">
                            {Date.parse(details.nextDue) > Date.now() ? 'Next backup' : 'Due since'}: {dayAndTime(details.nextDue)}
                        </span>
                    )}
                </p>
                <Days days={details.days} starts={starts} />
            </div>
            <ul className="mt-4 flex flex-col" role="list" aria-label={`Destinations of ${set.name}`}>
                {details.destinations.map((destination) => <DestinationRow key={destination.id} destination={destination} />)}
            </ul>
        </li>
    );
}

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

function Days({ days, starts }: { days: DayState[]; starts: number[] }) {
    const names = starts.map((start) => new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long' }).format(start * 1000));
    const counts = states.map((state) => ({ state, on: names.filter((_, index) => days[index] === state) })).filter(({ on }) => on.length > 0)
        .map(({ state, on }) => `${on.length} ${dayStates[state].text}${state === 'not_good' ? ` (${on.join(', ')})` : ''}`);

    return (
        <span role="img" aria-label={`Last 14 days: ${counts.join(', ')}`} className="flex h-6 items-end gap-1">
            {days.map((state, index) => <Bar key={index} state={state} title={`${names[index]}: ${dayStates[state].text}`} />)}
        </span>
    );
}

function Legend() {
    return (
        <div className="mt-3 text-sm text-ui-fg-muted">
            <p className="flex flex-wrap items-center gap-x-4 gap-y-1">
                <span>Last 14 days, today on the right:</span>
                {states.map((state) => <span key={state} className="flex items-center gap-2"><Bar state={state} /> {dayStates[state].text}</span>)}
            </p>
            <p className="mt-1">Schedules are in the computer’s time zone. All other times are in yours.</p>
        </div>
    );
}

function DestinationRow({ destination: { label, primary, reachable, last, lastGoodAt, lastCheck } }: { destination: Destination }) {
    const what = primary ? 'backup' : 'copy';
    const why = problemText(last?.problem ?? null);
    const checkWhy = problemText(lastCheck?.problem ?? null);
    const wrong = 'font-semibold text-ui-alert';

    return (
        <li className="grid gap-x-6 gap-y-1 border-t border-ui-line py-3 last:pb-0 sm:grid-cols-2">
            <span className="wrap-anywhere">
                {label}
                <span className="block text-sm text-ui-fg-muted">{primary ? 'Backups go here' : 'Gets a copy'}</span>
            </span>
            <span className="text-sm">
                <span className={`block ${lastGoodAt === null || isAhead(lastGoodAt) ? wrong : ''}`}>
                    {lastGoodAt === null ? `No good ${what} yet` : `Last good ${what} ${ago(lastGoodAt)}`}
                </span>
                {last !== null && last.status !== 'success' && (
                    <span className={`block ${wrong}`}>The last one {last.status === 'skipped' ? 'was skipped' : 'didn’t go well'}{why && `: ${why}`}</span>
                )}
                {reachable === false && last?.problem !== 'destination_offline' && <span className={`block ${wrong}`}>Not reachable when the computer last reported</span>}
                <span className={`block ${lastCheck !== null && (lastCheck.status !== 'success' || isAhead(lastCheck.startedAt)) ? wrong : 'text-ui-fg-muted'}`}>
                    {lastCheck === null ? 'Not checked yet'
                        : lastCheck.status === 'success' ? `Checked ${ago(lastCheck.startedAt)}, no errors found`
                            : `The check ${ago(lastCheck.startedAt)} didn’t go well${checkWhy ? `: ${checkWhy}` : ''}`}
                </span>
            </span>
        </li>
    );
}

function Disconnect({ computer, changed }: { computer: Computer; changed: () => void }) {
    const [asking, setAsking] = useState(false);
    const [asked, setAsked] = useState(false);
    const [problem, setProblem] = useState('');

    async function disconnect() {
        try {
            await api('delete', '/computers/{id}', { path: { id: computer.id } });
            changed();
        } catch (error) {
            setProblem(explain(error));
        }
    }

    const question = `Disconnect ${computer.name}? It keeps backing up, but stops reporting here. What it already reported stays.`;

    // The keyboard goes along with what opens and closes.
    return asking ? (
        <div role="group" aria-label={question} className={`mt-8 ${card}`}>
            <p className="wrap-anywhere">{question}</p>
            {problem && <p role="alert" className="mt-2 text-ui-alert">{problem}</p>}
            <div className="mt-3 flex flex-wrap gap-3">
                <button type="button" className={button} onClick={() => void disconnect()}>Disconnect</button>
                <button type="button" autoFocus className={button} onClick={() => { setAsking(false); setAsked(true); setProblem(''); }}>Keep it</button>
            </div>
        </div>
    ) : <button type="button" autoFocus={asked} className={`mt-8 ${button}`} onClick={() => setAsking(true)}>Disconnect this computer</button>;
}
