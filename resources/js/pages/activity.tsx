import { Icon, PageHeader } from 'bwh-ui';
import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';

import { type Activity as Run, api, type Computer } from '../api/client';
import { useRefreshed } from '../refreshed';
import { button, card, mainButton } from '../styles';
import { isAhead, runResult, runTitle, size, when } from '../words';

type Result = 'good' | 'not_good';
type Page = { data: Run[]; next: number | null };

const results: [Result | null, string][] = [[null, 'Any result'], ['not_good', 'Not good'], ['good', 'Good']];
const unknownComputer = { 404: 'This computer isn’t one of yours.', 422: 'This computer isn’t one of yours.' };

export function Activity() {
    const [params, setParams] = useSearchParams();
    const [computers, setComputers] = useState<Computer[]>([]);
    const computer = params.get('computer') ?? '';
    const result = results.find(([value]) => value !== null && value === params.get('result'))?.[0] ?? null;

    useEffect(() => {
        const request = new AbortController();
        // Only for the names to choose from. If it fails, so does the list below, and that says so.
        api('get', '/computers', { signal: request.signal }).then(({ data }) => setComputers(data), () => {});

        return () => request.abort();
    }, []);

    function choose(name: 'computer' | 'result', value: string | null) {
        setParams((now) => {
            const next = new URLSearchParams(now);
            if (value) { next.set(name, value); } else { next.delete(name); }

            return next;
        });
    }

    return (
        <>
            <title>Activity · Restic Station</title>
            <PageHeader title="Activity" />
            <p className="mt-2 text-stone-700">Every backup, copy, check and cleanup, from all your computers.</p>
            <div className="mt-6 flex flex-wrap items-end gap-x-6 gap-y-4">
                <label className="flex max-w-full flex-col gap-1 text-sm font-semibold">
                    Computer
                    <select className={`${button} max-w-full text-base`} value={computer} onChange={(event) => choose('computer', event.target.value)}>
                        <option value="">All computers</option>
                        {computer && !computers.some(({ id }) => id === computer) && <option value={computer}>One computer</option>}
                        {computers.map(({ id, name, state }) => <option key={id} value={id}>{name}{state === 'disconnected' ? ' (disconnected)' : ''}</option>)}
                    </select>
                </label>
                <div role="group" aria-label="Result" className="flex flex-wrap gap-2">
                    {results.map(([value, label]) => (
                        <button key={label} type="button" aria-pressed={value === result} onClick={() => choose('result', value)}
                            className={value === result ? mainButton : button}>
                            {label}
                        </button>
                    ))}
                </div>
            </div>
            <History key={`${computer} ${result}`} computer={computer} result={result} />
            <p className="mt-4 text-sm text-stone-600">History stays here when a computer is disconnected. It lists results only, never file names.</p>
        </>
    );
}

function History({ computer, result }: { computer: string; result: Result | null }) {
    const [atLeast, setAtLeast] = useState(1);
    // All of it again every time, so that a result which a computer corrects doesn't stay on the screen.
    const load = useCallback(async (signal: AbortSignal) => {
        const runs: Run[] = [];
        let next: number | null = null;
        do {
            const page: Page = await api('get', '/activity', {
                signal, query: { ...(computer && { computer }), ...(result && { result }), ...(next && { before: next }) },
            });
            runs.push(...page.data);
            next = page.next;
        } while (runs.length < atLeast && next !== null);

        return { data: runs, next };
    }, [computer, result, atLeast]);
    const { data: page, problem, reload } = useRefreshed<Page>(load, unknownComputer);

    if (problem) {
        return (
            <div role="alert" className="mt-6 flex flex-wrap items-center gap-4">
                <p>{problem}</p>
                <button type="button" className={button} onClick={reload}>Try again</button>
            </div>
        );
    }
    if (page === null) {
        return <p role="status" className="mt-6">Loading…</p>;
    }
    if (page.data.length === 0) {
        return <p className={`mt-6 ${card}`}>{computer || result ? 'Nothing matches.' : 'Nothing yet. What your computers do shows up here once they report it.'}</p>;
    }

    // Not really disabled while it loads: the keyboard would lose its place.
    const loadingOlder = page.next !== null && page.data.length < atLeast;

    return (
        <>
            <p role="status" className="sr-only">{`${page.data.length} shown`}</p>
            <ul className={`mt-6 ${card} py-2`} role="list" aria-label="Activity">
                {page.data.map((run) => <Row key={run.id} run={run} />)}
            </ul>
            {page.next !== null && (
                <button type="button" className={`mt-4 ${button}`} aria-disabled={loadingOlder} onClick={() => { if (!loadingOlder) { setAtLeast(page.data.length + 1); } }}>
                    {loadingOlder ? 'Loading…' : 'Show older'}
                </button>
            )}
        </>
    );
}

function Row({ run }: { run: Run }) {
    const { title, detail } = runTitle(run);
    const good = run.status === 'success';

    return (
        <li className="grid gap-x-6 gap-y-1 border-t border-stone-200 py-3 first:border-t-0 md:grid-cols-[minmax(0,5fr)_minmax(0,3fr)_minmax(0,4fr)_7rem]">
            <span className="wrap-anywhere">
                <span className="block font-semibold">{title}</span>
                <span className="block text-sm text-stone-600">{[run.computer.name, detail].filter(Boolean).join(' · ')}</span>
            </span>
            <time dateTime={run.startedAt} className={isAhead(run.startedAt) ? 'font-semibold text-red-800' : ''}>{when(run.startedAt)}</time>
            <span className={`flex items-start gap-2 ${good ? '' : 'font-semibold text-red-800'}`}>
                <Icon name={good ? 'circle-check' : 'flag'} className="mt-1 size-4 shrink-0" />
                {runResult(run)}
            </span>
            {run.bytesAdded !== null && <span className="text-sm text-stone-600 md:text-right md:text-base">{size(run.bytesAdded)} added</span>}
        </li>
    );
}
