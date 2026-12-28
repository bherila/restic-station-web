import { Shell, SkipLink } from 'bwh-ui';
import { type MouseEvent, useEffect, useState } from 'react';
import { Route, Routes, useLocation, useNavigate } from 'react-router';

import { api, ApiError, type Person } from './api/client';
import { leaveFor } from './navigate';
import { Activity } from './pages/activity';
import { AddComputer } from './pages/add-computer';
import { Alerts } from './pages/alerts';
import { ComputerPage } from './pages/computer';
import { Computers } from './pages/computers';
import { NotFound } from './pages/not-found';
import { People } from './pages/people';
import { SettingsPage } from './pages/settings';
import { button } from './styles';

/** The frame around every screen: the menu, who is signed in, and the screen itself. */
export function Console() {
    const [person, setPerson] = useState<Person | null>(null);
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const { pathname } = useLocation();
    const navigate = useNavigate();

    useEffect(() => {
        const request = new AbortController();
        api('get', '/me', { signal: request.signal }).then(
            ({ data }) => setPerson(data),
            (error: unknown) => {
                if (request.signal.aborted) {
                    return;
                }
                if (error instanceof ApiError && error.signedOut) {
                    leaveFor('/sign-in');
                } else {
                    setFailed(true);
                }
            },
        );

        return () => request.abort();
    }, [attempt]);

    async function signOut() {
        try {
            leaveFor((await api('post', '/sign-out', {})).data.redirect);
        } catch (error) {
            // The page is older than the session. Loading it again shows whether it has ended.
            if (error instanceof ApiError && error.signedOut) {
                leaveFor('/');
            } else {
                setFailed(true);
            }
        }
    }

    /** bwh-ui draws ordinary links. Follow those to our own screens without loading the page again. */
    function followLink(event: MouseEvent) {
        const link = event.target instanceof Element ? event.target.closest('a') : null;
        const modified = event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey;
        if (!link || modified || event.defaultPrevented || link.target || link.origin !== window.location.origin || link.hash) {
            return;
        }
        event.preventDefault();
        void navigate(link.pathname + link.search);
    }

    if (failed) {
        return (
            <main className="p-6" role="alert">
                <h1 className="text-xl font-semibold">The server didn’t answer</h1>
                <p className="mt-2">Your computers keep backing up in the meantime.</p>
                <button type="button" className={`mt-4 ${button}`}
                    onClick={() => { setFailed(false); setAttempt((count) => count + 1); }}>
                    Try again
                </button>
            </main>
        );
    }

    if (!person) {
        return <p className="p-6" role="status">Loading…</p>;
    }

    return (
        <div className="flex min-h-dvh flex-col [&_.ui-shell]:flex-1" onClick={followLink}>
            <SkipLink />
            <header className="ui-bar flex min-h-14 flex-wrap items-center justify-between gap-x-4 px-4">
                <span className="font-semibold">Restic Station</span>
                <span className="flex items-center gap-4 text-sm">
                    <span>{person.name}</span>
                    <button type="button" className="min-h-11 cursor-pointer font-medium underline underline-offset-4" onClick={() => void signOut()}>
                        Sign out
                    </button>
                </span>
            </header>
            <Shell label="Restic Station" sections={[{ items: [
                { label: 'Computers', href: '/', icon: 'layout-grid', active: pathname === '/' || pathname.startsWith('/computers/') },
                { label: 'Activity', href: '/activity', icon: 'rotate-ccw-clock', active: pathname === '/activity' },
                { label: 'Alerts', href: '/alerts', icon: 'bell', active: pathname === '/alerts' },
                { label: 'People', href: '/people', icon: 'users', active: pathname === '/people' },
            ] }]}>
                <main className="p-4 sm:p-6 lg:p-8">
                    <Routes>
                        <Route path="/" element={<Computers />} />
                        <Route path="/computers/add" element={<AddComputer />} />
                        <Route path="/computers/:id" element={<ComputerPage />} />
                        <Route path="/computers/:id/sets/:set" element={<SettingsPage />} />
                        <Route path="/activity" element={<Activity />} />
                        <Route path="/alerts" element={<Alerts />} />
                        <Route path="/people" element={<People />} />
                        <Route path="*" element={<NotFound />} />
                    </Routes>
                </main>
            </Shell>
        </div>
    );
}
