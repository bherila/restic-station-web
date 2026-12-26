import { Icon, PageHeader } from 'bwh-ui';
import { useEffect, useState } from 'react';

import { api, type Computer } from '../api/client';
import { explain } from '../problems';
import { button, card, mainButton } from '../styles';
import { ago, isAhead, platformName, problemText } from '../words';

const refreshEvery = 60_000;

export function Computers() {
    const [computers, setComputers] = useState<Computer[] | null>(null);
    const [problem, setProblem] = useState('');
    const [attempt, setAttempt] = useState(0);
    const reload = () => setAttempt((count) => count + 1);

    useEffect(() => {
        let cancel = () => {};
        const load = async () => {
            cancel();
            const request = new AbortController();
            const timeout = setTimeout(() => {
                request.abort();
                setComputers(null);
                setProblem(explain(new Error('Timed out')));
            }, 20_000);
            cancel = () => { clearTimeout(timeout); request.abort(); };
            try {
                const { data } = await api('get', '/computers', { signal: request.signal });
                if (!request.signal.aborted) { setComputers(data); setProblem(''); }
            } catch (error) {
                if (!request.signal.aborted) { setComputers(null); setProblem(explain(error)); }
            } finally {
                clearTimeout(timeout);
            }
        };
        void load();
        // Not in the background, where it would keep someone signed in for as long as the tab exists.
        const refresh = () => { if (!document.hidden) void load(); };
        const timer = setInterval(refresh, refreshEvery);
        document.addEventListener('visibilitychange', refresh);

        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', refresh);
            cancel();
        };
    }, [attempt]);

    return (
        <>
            <title>Computers · Restic Station</title>
            <PageHeader title="Computers" actions={<a className={mainButton} href="/computers/add">Add a computer</a>} />
            {problem && (
                <div role="alert" className="mt-6 flex flex-wrap items-center gap-4">
                    <p>{problem}</p>
                    <button type="button" className={button} onClick={reload}>Try again</button>
                </div>
            )}
            {!problem && computers === null && <p role="status" className="mt-6">Loading…</p>}
            {computers?.length === 0 && (
                <div className={`mt-6 ${card}`}>
                    <h2 className="font-semibold">No computers yet</h2>
                    <p className="mt-2 text-stone-700">Add the first one to see here whether its backups run.</p>
                </div>
            )}
            {computers !== null && computers.length > 0 && (
                <ul className="mt-6 flex flex-col gap-4" role="list">
                    {computers.map((computer) => <ComputerCard key={computer.id} computer={computer} changed={reload} />)}
                </ul>
            )}
        </>
    );
}

function contact({ state, lastSeenAt, connectedAt }: Computer): string {
    const seen = lastSeenAt === null ? '' : ago(lastSeenAt);

    return {
        new: `Connected ${ago(connectedAt)}, no report yet`,
        connected: `Last contact ${seen}`,
        silent: `Silent. Last contact ${seen}, so what it says below may be out of date.`,
        disconnected: 'Disconnected. It no longer reports here.',
    }[state];
}

function ComputerCard({ computer, changed }: { computer: Computer; changed: () => void }) {
    const [asking, setAsking] = useState(false);
    const [problem, setProblem] = useState('');

    async function disconnect() {
        try {
            await api('delete', '/computers/{id}', { path: { id: computer.id } });
            setAsking(false);
            changed();
        } catch (error) {
            setProblem(explain(error));
        }
    }

    return (
        <li className={card}>
            <h2 className="font-semibold break-words">{computer.name}</h2>
            <p className="text-sm text-stone-600">{platformName(computer.platform)} · Restic Station {computer.version}</p>
            <p className={`mt-3 ${computer.state === 'silent' ? 'font-semibold text-red-800' : ''}`}>{contact(computer)}</p>
            {computer.partialConfiguration && <p className="mt-3 font-semibold">Some backup sets or destinations may be missing from this report.</p>}
            {computer.moreRuns && <p className="mt-3">History is still arriving. These results may be out of date.</p>}
            {computer.needsAttention && computer.state !== 'disconnected' && !computer.sets.some((set) => set.needsAttention) && (
                <p className="mt-3 font-semibold text-red-800">Something on this computer needs attention. Open Restic Station there to see what.</p>
            )}
            <ul className="mt-3 flex flex-col gap-2" role="list">
                {computer.sets.map((set) => (
                    <li key={set.id} className="flex flex-wrap justify-between gap-x-6 border-t border-stone-200 pt-2">
                        <span className="min-w-0 wrap-anywhere">{set.name}</span>
                        <SetStatus set={set} current={computer.state === 'connected' && !computer.moreRuns && !computer.partialConfiguration && !set.overdue.length} />
                        {set.overdue.map(({ kind, destination, lastSuccessAt }, index) => (
                            <p key={index} className="mt-1 w-full font-semibold wrap-anywhere text-red-800">
                                {kind === 'backup' ? 'Backup' : 'Copy'} to {destination} is overdue. {lastSuccessAt ? `Last success ${ago(lastSuccessAt)}` : 'No success reported'}.
                            </p>
                        ))}
                    </li>
                ))}
            </ul>
            {computer.state !== 'disconnected' && (asking ? (
                <div className="mt-4 border-t border-stone-200 pt-4">
                    <p>Disconnect {computer.name}? It keeps backing up, but stops reporting here. What it already reported stays.</p>
                    {problem && <p role="alert" className="mt-2 text-red-800">{problem}</p>}
                    <div className="mt-3 flex flex-wrap gap-3">
                        <button type="button" className={button} onClick={() => void disconnect()}>Disconnect</button>
                        <button type="button" className={button} onClick={() => setAsking(false)}>Keep it</button>
                    </div>
                </div>
            ) : (
                <button type="button" className="mt-3 min-h-11 cursor-pointer text-sm underline underline-offset-4" onClick={() => setAsking(true)}
                    aria-label={`Disconnect ${computer.name}`}>
                    Disconnect
                </button>
            ))}
        </li>
    );
}

/** Only a computer that still reports can be doing well now, or be backing up now. */
function SetStatus({ set, current }: { set: Computer['sets'][number]; current: boolean }) {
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
        <span className={`flex items-center gap-2 ${good ? '' : 'font-semibold text-red-800'} ${good && !current ? 'text-stone-600' : ''}`}>
            {(current || !good) && <Icon name={good ? 'circle-check' : 'flag'} className="size-4 shrink-0" />}
            {set.running && current ? 'Backing up now. ' : ''}{text}{last?.status === 'success' && set.needsAttention ? '. Needs attention on the computer.' : ''}
        </span>
    );
}
