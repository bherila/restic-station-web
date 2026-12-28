import { PageHeader } from 'bwh-ui';
import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';

import { api, type Computer } from '../api/client';
import { PagedList } from '../paged-list';
import { RunRow } from '../run-row';
import { button, field, mainButton } from '../styles';
import { withOwner } from '../words';

type Result = 'good' | 'not_good';

const results: [Result | null, string][] = [[null, 'Any result'], ['not_good', 'Not good'], ['good', 'Good']];
const unseen = 'You can’t see this computer, or it doesn’t exist.';
const unknownComputer = { 404: unseen, 422: unseen };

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
            <p className="mt-2 text-ui-fg-muted">Every backup, copy, check and cleanup, from every computer you can see.</p>
            <div className="mt-6 flex flex-wrap items-end gap-x-6 gap-y-4">
                <label className="flex max-w-full flex-col gap-1 text-sm font-semibold">
                    Computer
                    <select className={`${field} max-w-full`} value={computer} onChange={(event) => choose('computer', event.target.value)}>
                        <option value="">All computers</option>
                        {computer && !computers.some(({ id }) => id === computer) && <option value={computer}>One computer</option>}
                        {computers.map(({ id, name, owner, state }) => <option key={id} value={id}>{withOwner(name, owner)}{state === 'disconnected' ? ' (disconnected)' : ''}</option>)}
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
            <p className="mt-4 text-sm text-ui-fg-muted">History stays here when a computer is disconnected. It lists results only, never file names.</p>
        </>
    );
}

function History({ computer, result }: { computer: string; result: Result | null }) {
    const load = useCallback((before: number | null, signal: AbortSignal) => api('get', '/activity', {
        signal, query: { ...(computer && { computer }), ...(result && { result }), ...(before && { before }) },
    }), [computer, result]);

    return <PagedList label="Activity" load={load} row={(run) => <RunRow key={run.id} run={run} />} byStatus={unknownComputer}
        empty={computer || result ? 'Nothing matches.' : 'Nothing yet. What your computers do shows up here once they report it.'} />;
}
