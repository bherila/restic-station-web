import { useCallback, useEffect, useState } from 'react';

import { explain } from './problems';

const refreshEvery = 60_000;

/**
 * What the server says now, asked again every minute while someone looks. A failure replaces what was
 * there, so nothing old looks current; `last` is what was there. A new `load` is asked at once, so keep it the same between renders.
 */
export function useRefreshed<T>(load: (signal: AbortSignal) => Promise<T>, byStatus?: Record<number, string>) {
    const [data, setData] = useState<T | null>(null);
    const [last, setLast] = useState<T | null>(null);
    const [problem, setProblem] = useState('');
    const [attempt, setAttempt] = useState(0);
    const reload = useCallback(() => setAttempt((count) => count + 1), []);

    useEffect(() => {
        let cancel = () => {};
        const refresh = async () => {
            cancel();
            const request = new AbortController();
            const timeout = setTimeout(() => {
                request.abort();
                setData(null);
                setProblem(explain(new Error('Timed out')));
            }, 20_000);
            cancel = () => { clearTimeout(timeout); request.abort(); };
            try {
                const fresh = await load(request.signal);
                if (!request.signal.aborted) { setData(fresh); setLast(fresh); setProblem(''); }
            } catch (error) {
                if (!request.signal.aborted) { setData(null); setProblem(explain(error, byStatus)); }
            } finally {
                clearTimeout(timeout);
            }
        };
        void refresh();
        // Not in the background, where it would keep someone signed in for as long as the tab exists.
        const refreshIfSeen = () => { if (!document.hidden) void refresh(); };
        const timer = setInterval(refreshIfSeen, refreshEvery);
        document.addEventListener('visibilitychange', refreshIfSeen);

        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', refreshIfSeen);
            cancel();
        };
    }, [load, byStatus, attempt]);

    return { data, last, problem, reload };
}
