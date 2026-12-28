import { type ReactNode, useCallback, useLayoutEffect, useRef, useState } from 'react';

import { LoadProblem } from './load-problem';
import { useRefreshed } from './refreshed';
import { button, card } from './styles';

interface Page<T> { data: T[]; next: number | null }

interface Props<T> {
    label: string;
    /** One page, older than `before`. Keep it the same between renders. */
    load: (before: number | null, signal: AbortSignal) => Promise<Page<T>>;
    row: (item: T) => ReactNode;
    empty: string;
    byStatus?: Record<number, string>;
}

/** A long list, newest first, that shows older ones when asked. */
export function PagedList<T>({ label, load, row, empty, byStatus }: Props<T>) {
    const [atLeast, setAtLeast] = useState(1);
    // All of it again every time, so that something which was corrected doesn't stay on the screen.
    const loadAll = useCallback(async (signal: AbortSignal) => {
        const data: T[] = [];
        let next: number | null = null;
        do {
            const page: Page<T> = await load(next, signal);
            data.push(...page.data);
            next = page.next;
        } while (data.length < atLeast && next !== null);

        return { data, next };
    }, [load, atLeast]);
    const { data: page, problem, reload } = useRefreshed<Page<T>>(loadAll, byStatus);
    const end = useRef<HTMLParagraphElement>(null);
    const ended = atLeast > 1 && page?.next === null;

    // The button is gone then, and the keyboard would start at the top of the page. What was added stays in view.
    useLayoutEffect(() => { if (ended && document.activeElement === document.body) { end.current?.focus({ preventScroll: true }); } }, [ended]);

    if (problem) {
        // From the newest again: a very long list can be what took too long.
        return <LoadProblem problem={problem} again={() => { setAtLeast(1); reload(); }} />;
    }
    if (page === null) {
        return <p role="status" className="mt-6">Loading…</p>;
    }
    if (page.data.length === 0) {
        return <p className={`mt-6 ${card}`}>{empty}</p>;
    }

    // Not really disabled while it loads: the keyboard would lose its place.
    const loadingOlder = page.next !== null && page.data.length < atLeast;

    return (
        <>
            <p role="status" className="sr-only">{`${page.data.length} shown`}</p>
            <ul className={`mt-6 ${card} py-2`} role="list" aria-label={label}>
                {page.data.map(row)}
            </ul>
            {page.next !== null && (
                <button type="button" className={`mt-4 ${button}`} aria-disabled={loadingOlder} onClick={() => { if (!loadingOlder) { setAtLeast(page.data.length + 1); } }}>
                    {loadingOlder ? 'Loading…' : 'Show older'}
                </button>
            )}
            {ended && <p ref={end} tabIndex={-1} className="mt-4">That’s everything.</p>}
        </>
    );
}
