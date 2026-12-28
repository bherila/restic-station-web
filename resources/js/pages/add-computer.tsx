import { Icon, PageHeader } from 'bwh-ui';
import { type FormEvent, useEffect, useState } from 'react';

import { api, ApiError, type Connection } from '../api/client';
import { explain } from '../problems';
import { button, card, field, mainButton } from '../styles';
import { ago, platformName } from '../words';

const unknownCode = 'No computer is waiting with this code. Codes last 15 minutes, so check it or get a new one.';
const checkEvery = 3000;

export function AddComputer() {
    const [code, setCode] = useState('');
    const [found, setFound] = useState<Connection | null>(null);
    const [problem, setProblem] = useState('');
    const [busy, setBusy] = useState(false);

    async function send(action: '/connections/find' | '/connections/claim') {
        setBusy(true);
        setProblem('');
        try {
            setFound((await api('post', action, { body: { code } })).data);
        } catch (error) {
            setFound(null);
            setProblem(explain(error, { 404: unknownCode }));
        } finally {
            setBusy(false);
        }
    }

    function startOver() {
        setCode('');
        setFound(null);
        setProblem('');
    }

    return (
        <>
            <title>Add a computer · Restic Station</title>
            <a href="/" className="inline-flex min-h-11 items-center gap-2 text-sm underline underline-offset-4">
                <Icon name="arrow-left" className="size-4" /> Computers
            </a>
            <PageHeader title="Add a computer" />
            <div className="mt-6 flex max-w-2xl flex-col gap-5">
                {found === null || found.status === 'waiting' ? (
                    <>
                        <EnterCode code={code} setCode={(value) => { setCode(value); setFound(null); }} problem={problem} busy={busy} find={() => void send('/connections/find')} />
                        {found && <Check found={found} busy={busy} add={() => void send('/connections/claim')} reject={startOver} />}
                        <WhatIsSent />
                    </>
                ) : <Wait connection={found} startOver={startOver} />}
            </div>
        </>
    );
}

function EnterCode({ code, setCode, problem, busy, find }: {
    code: string; setCode: (code: string) => void; problem: string; busy: boolean; find: () => void;
}) {
    return (
        <section className={card}>
            <h2 className="font-semibold">1. Get the code</h2>
            <ol className="mt-3 flex list-decimal flex-col gap-2 pl-5">
                <li>On the computer, run <code className="rounded bg-ui-panel-hover px-1.5 py-0.5 break-words">restic-station-helper connect {window.location.origin}</code>.</li>
                <li>Type the code it shows here. It lasts 15 minutes. A family member can read it to you over the phone.</li>
            </ol>
            <form className="mt-4 flex flex-wrap items-end gap-3" onSubmit={(event: FormEvent) => { event.preventDefault(); find(); }}>
                <label className="flex grow basis-64 flex-col gap-1 font-medium">
                    Code from the computer
                    <input className={`${field} font-mono uppercase`} value={code} onChange={(event) => setCode(event.target.value)}
                        disabled={busy} required maxLength={40} autoComplete="off" autoCapitalize="characters" spellCheck={false} placeholder="KTRM-BQXD" />
                </label>
                <button type="submit" className={button} disabled={busy}>Find computer</button>
            </form>
            {problem && <p role="alert" className="mt-3 text-ui-alert">{problem}</p>}
        </section>
    );
}

function Check({ found, busy, add, reject }: { found: Connection; busy: boolean; add: () => void; reject: () => void }) {
    return (
        <section className={card} aria-label="Check that it’s the right one">
            <h2 className="font-semibold">2. Check that it’s the right one</h2>
            <dl className="mt-3 grid grid-cols-[auto_1fr] gap-x-6 gap-y-2">
                <dt className="text-ui-fg-muted">Name</dt><dd className="font-medium break-words">{found.name}</dd>
                <dt className="text-ui-fg-muted">System</dt><dd>{platformName(found.platform)}</dd>
                <dt className="text-ui-fg-muted">Asked to connect</dt><dd>{ago(found.askedAt)}</dd>
            </dl>
            <p className="mt-3">Only continue if you or someone you know just started this. Nobody else should ask you to type in a code.</p>
            <div className="mt-4 flex flex-wrap gap-3">
                <button type="button" className={mainButton} disabled={busy} onClick={add}>Add this computer</button>
                <button type="button" className={button} disabled={busy} onClick={reject}>That’s not it</button>
            </div>
        </section>
    );
}

function WhatIsSent() {
    return (
        <section className={card}>
            <h2 className="font-semibold">What this computer will send</h2>
            <ul className="mt-3 flex list-disc flex-col gap-1 pl-5">
                <li>Its name, and the names and schedules of its backup sets</li>
                <li>The labels of its destinations, and whether they can be reached</li>
                <li>When each backup ran, how it ended, sizes and how long it took</li>
            </ul>
            <p className="mt-3">
                Never the names of files, passwords, or the files themselves. It adds the names of the folders it backs up only once
                someone at the computer allows changing its settings from here.
            </p>
        </section>
    );
}

/** The person said yes. Now someone at the computer has to. */
function Wait({ connection, startOver }: { connection: Connection; startOver: () => void }) {
    const [status, setStatus] = useState<Connection['status'] | 'ended'>(connection.status);

    useEffect(() => {
        if (status !== 'claimed') {
            return;
        }
        const request = new AbortController();
        const timer = setInterval(() => {
            api('get', '/connections/{id}', { path: { id: connection.id }, signal: request.signal }).then(
                ({ data }) => setStatus(data.status),
                // It keeps asking after any other failure: the answer may come next time.
                (error: unknown) => { if (!request.signal.aborted) explain(error); if (error instanceof ApiError && error.status === 404) setStatus('ended'); },
            );
        }, checkEvery);

        return () => { clearInterval(timer); request.abort(); };
    }, [connection.id, status]);

    if (status === 'connected') {
        return (
            <section className={card} role="status">
                <h2 className="font-semibold">{connection.name} is connected</h2>
                <p className="mt-2">Its first report arrives within the next few minutes.</p>
                <p className="mt-4"><a className="underline underline-offset-4" href="/">See your computers</a></p>
            </section>
        );
    }
    if (status !== 'claimed') {
        return (
            <section className={card} role="alert">
                <h2 className="font-semibold">{connection.name} wasn’t connected</h2>
                <p className="mt-2">Nobody agreed on the computer in time, or someone there said no.</p>
                <button type="button" className={`mt-4 ${button}`} onClick={startOver}>Start over</button>
            </section>
        );
    }

    return (
        <section className={card} role="status">
            <h2 className="font-semibold">3. Say yes on {connection.name}</h2>
            <p className="mt-2">It now shows your name and asks whether to connect. This page changes when that’s done.</p>
        </section>
    );
}
