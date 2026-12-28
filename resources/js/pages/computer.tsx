import { PageHeader } from 'bwh-ui';
import { useCallback } from 'react';
import { useNavigate, useParams } from 'react-router';

import { type Activity, api, type Computer, type ComputerDetails } from '../api/client';
import { AskFirst } from '../ask-first';
import { Days, DaysLegend } from '../days';
import { LoadProblem } from '../load-problem';
import { useRefreshed } from '../refreshed';
import { RunRow } from '../run-row';
import { ComputerStatus, Problems, SetStatus } from '../status';
import { card } from '../styles';
import { ago, dayAndTime, dayStarts, isAhead, keepText, platformName, problemText, refusalText, removeQuestion, removing, scheduleText, withOwner } from '../words';

type Details = ComputerDetails['sets'][number];
type Destination = Details['destinations'][number];

type Loaded = ComputerDetails & { runs: Activity[]; starts: number[] };

const mostRuns = 10;
const link = 'inline-flex min-h-11 items-center underline underline-offset-4';
const notFound = { 404: 'You can’t see this computer, or it doesn’t exist.' };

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

function Contents({ computer, sets, remoteChanges, runs, starts, changed }: Loaded & { changed: () => void }) {
    const navigate = useNavigate();

    return (
        <>
            <p className="mt-2 text-ui-fg-muted wrap-anywhere">{computer.owner && `${computer.owner.name}’s computer · `}{platformName(computer.platform)} · Restic Station {computer.version} · Added {ago(computer.connectedAt)}</p>
            <ComputerStatus computer={computer} />

            <h2 className="mt-8 text-lg font-semibold">Backup sets</h2>
            {sets.length === 0 && <p className={`mt-3 ${card}`}>{computer.lastSeenAt === null ? 'They show up here with its first report.'
                : computer.partialConfiguration ? 'Its last report lists none.' : 'It reported none.'}</p>}
            {sets.length > 0 && (
                <>
                    <ul className="mt-3 flex flex-col gap-4" role="list" aria-label="Backup sets">
                        {computer.sets.map((set, index) => <SetCard key={set.id} computer={computer} set={set} details={sets[index]!} starts={starts} changed={changed} />)}
                    </ul>
                    <div className="mt-3 text-sm text-ui-fg-muted">
                        <DaysLegend />
                        <p className="mt-1">Schedules are in the computer’s time zone. All other times are in yours.</p>
                        {remoteChanges === false && computer.state !== 'disconnected' && (
                            <p className="mt-1">
                                Settings can only be changed on the computer. To allow changes from here, run <code className="wrap-anywhere">restic-station-helper remote-changes allow</code> there.
                            </p>
                        )}
                    </div>
                </>
            )}

            <h2 className="mt-8 text-lg font-semibold">Recent activity</h2>
            {runs.length === 0 ? <p className={`mt-3 ${card}`}>Nothing yet.</p> : (
                <>
                    <ul className={`mt-3 ${card} py-2`} role="list" aria-label="Recent activity">
                        {runs.map((run) => <RunRow key={run.id} run={run} computer={false} />)}
                    </ul>
                    <p className="mt-2"><a className={link} href={`/activity?computer=${computer.id}`}>All activity of this computer</a></p>
                </>
            )}

            {computer.owner === null && <p className="mt-8"><a className={link} href="/people">Who can see your computers</a></p>}
            {computer.mayDisconnect && computer.state !== 'disconnected' && <Disconnect computer={computer} changed={changed} />}
            {computer.mayRemove && (
                <AskFirst className="mt-8" action="Remove this computer" yes="Remove for good" no="Keep it" done={() => void navigate('/', { state: { removed: computer.name } })}
                    byStatus={removing} question={removeQuestion(withOwner(computer.name, computer.owner))} run={() => api('delete', '/computers/{id}/history', { path: { id: computer.id } })} />
            )}
        </>
    );
}

function SetCard({ computer, set, details, starts, changed }: { computer: Computer; set: Computer['sets'][number]; details: Details; starts: number[]; changed: () => void }) {
    const { settings, change } = details;

    return (
        <li className={card}>
            <div className="flex flex-wrap justify-between gap-x-6 gap-y-1">
                <h3 className="min-w-0 font-semibold wrap-anywhere">{set.name}</h3>
                <SetStatus computer={computer} set={set} />
                <Problems set={set} />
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
            {settings && (
                <dl className="mt-4 grid gap-x-6 gap-y-1 border-t border-ui-line pt-3 text-sm sm:grid-cols-[auto_1fr]">
                    <dt className="text-ui-fg-muted">Backs up</dt>
                    <dd className="wrap-anywhere">{settings.folders.join(', ') || 'No folders'}</dd>
                    <dt className="text-ui-fg-muted">Keeps</dt>
                    <dd>{keepText(settings.keep)}</dd>
                </dl>
            )}
            {change && <WantedChange computer={computer} set={set} change={change} changed={changed} />}
            {settings && settings.changeable.length > 0 && computer.state !== 'disconnected' && (
                <p className="mt-3"><a className={link} href={`/computers/${computer.id}/sets/${set.id}`} aria-label={`Change settings of ${set.name}`}>Change settings</a></p>
            )}
        </li>
    );
}

function WantedChange({ computer, set, change, changed }: { computer: Computer; set: Computer['sets'][number]; change: NonNullable<Details['change']>; changed: () => void }) {
    const { status, askedBy, askedAt, answeredAt } = change;
    const who = askedBy.you ? 'You' : askedBy.name || 'Someone whose account was deleted';
    const open = status === 'open' || status === 'waiting';

    return (
        <div className="mt-4 border-t border-ui-line pt-3 text-sm">
            <p className="font-semibold wrap-anywhere">
                {status === 'applied' ? `${who} changed the settings, ${ago(answeredAt!)}` : `${who} asked for other settings, ${ago(askedAt)}`}
            </p>
            {status !== 'applied' && (
                <ul className="mt-1 list-inside list-disc" role="list">
                    {change.name !== null && <li className="wrap-anywhere">Name: {change.name}</li>}
                    {change.folders && <li className="wrap-anywhere">Backs up: {change.folders.join(', ')}</li>}
                    {change.schedule && <li>{scheduleText(change.schedule)}</li>}
                    {change.keep && <li>Keeps: {keepText(change.keep)}</li>}
                </ul>
            )}
            {status === 'open' && <p className="mt-1">The computer picks it up at its next contact, usually within an hour while it’s awake. Until then it keeps its settings.</p>}
            {status === 'waiting' && <p className="mt-1">Someone at the computer has to say yes. Until then it keeps its settings.</p>}
            {status === 'refused' && <p className="mt-1">Nothing changed: {refusalText(change.reason)}.</p>}
            {open && computer.state !== 'disconnected' && (
                <AskFirst className="mt-3" action="Take it back" yes="Take it back" no="Leave it" question={`Take back the change of ${set.name}?`} done={changed}
                    byStatus={{ 409: 'The computer has answered already, or someone asked for something else.' }}
                    run={() => api('delete', '/computers/{id}/sets/{set}/change/{change}', { path: { id: computer.id, set: set.id, change: change.id } })} />
            )}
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
    return (
        <AskFirst className="mt-8" action="Disconnect this computer" yes="Disconnect" no="Keep it" done={changed}
            question={`Disconnect ${withOwner(computer.name, computer.owner)}? It keeps backing up, but stops reporting here. The history of its backups stays.`}
            run={() => api('delete', '/computers/{id}', { path: { id: computer.id } })} byStatus={{ 403: 'You can’t disconnect this computer any more.' }} />
    );
}
