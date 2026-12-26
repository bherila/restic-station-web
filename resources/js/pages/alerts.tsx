import { PageHeader } from 'bwh-ui';
import { type FormEvent, type ReactNode, useEffect, useState } from 'react';

import { type Alerts as AlertsData, api, type Computer } from '../api/client';
import { explain } from '../problems';
import { button, card, mainButton } from '../styles';

type Choices = AlertsData['choices'];
type Days = Choices['silentAfterDays'];

const days: Days[] = [1, 3, 7, 14, 30];
const daysText = (count: number) => (count === 1 ? '1 day' : `${count} days`);
const select = 'min-h-11 rounded-lg border border-stone-400 bg-white px-3';

export function Alerts() {
    const [loaded, setLoaded] = useState<{ alerts: AlertsData; computers: Computer[] } | null>(null);
    const [problem, setProblem] = useState('');
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        const request = new AbortController();
        const { signal } = request;
        Promise.all([api('get', '/alerts', { signal }), api('get', '/computers', { signal })]).then(
            ([alerts, computers]) => { setLoaded({ alerts: alerts.data, computers: computers.data }); setProblem(''); },
            (error: unknown) => { if (!signal.aborted) { setProblem(explain(error)); } },
        );

        return () => request.abort();
    }, [attempt]);

    return (
        <>
            <title>Alerts · Restic Station</title>
            <PageHeader title="Alerts" description="You hear about problems by email." />
            {problem && (
                <div role="alert" className="mt-6 flex flex-wrap items-center gap-4">
                    <p>{problem}</p>
                    <button type="button" className={button} onClick={() => setAttempt((count) => count + 1)}>Try again</button>
                </div>
            )}
            {!problem && loaded === null && <p role="status" className="mt-6">Loading…</p>}
            {!problem && loaded !== null && <Form {...loaded} />}
        </>
    );
}

const emailProblems = {
    not_set_up: 'This server can’t send email yet, so no alerts go out. Whoever runs it has to set that up.',
    failing: 'The last email to you couldn’t be sent. The server keeps trying. Send a test email to see whether it works now.',
};

function Form({ alerts, computers }: { alerts: AlertsData; computers: Computer[] }) {
    const [choices, setChoices] = useState<Choices>(alerts.choices);
    const [savedChoices, setSavedChoices] = useState(alerts.choices);
    const [saved, setSaved] = useState(() => Object.fromEntries(computers.map((c) => [c.id, c.silentAfterDays])));
    const [own, setOwn] = useState<Record<string, Days | null>>({});
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState('');
    const [problem, setProblem] = useState('');
    const [emailProblem, setEmailProblem] = useState(alerts.emailProblem);

    function choose(changes: Partial<Choices>) {
        setChoices({ ...choices, ...changes });
        setDone('');
    }

    async function run(action: () => Promise<string>, byStatus?: Record<number, string>) {
        setBusy(true);
        setDone('');
        setProblem('');
        try {
            setDone(await action());
        } catch (error) {
            setProblem(explain(error, byStatus));
        } finally {
            setBusy(false);
        }
    }

    async function save() {
        if (Object.entries(choices).some(([key, value]) => savedChoices[key as keyof Choices] !== value)) {
            await api('put', '/alerts', { body: choices });
            setSavedChoices(choices);
        }
        for (const [id, silentAfterDays] of Object.entries(own)) {
            if (saved[id] === silentAfterDays) continue;
            await api('patch', '/computers/{id}', { path: { id }, body: { silentAfterDays } });
            setSaved((previous) => ({ ...previous, [id]: silentAfterDays }));
        }

        return 'Saved.';
    }

    async function sendTest() {
        await api('post', '/alerts/test', {});
        setEmailProblem(null);

        return `Sent to ${alerts.email}. If it isn’t there in a few minutes, look in the spam folder too.`;
    }

    const connected = computers.filter((computer) => computer.state !== 'disconnected');

    const unsaved = connected.filter(({ id }) => id in own && own[id] !== saved[id]);

    return (
        <form className="mt-6 flex max-w-2xl flex-col gap-5" onSubmit={(event: FormEvent) => { event.preventDefault(); void run(save); }}>
            {emailProblem && <p role="alert" className={`${card} font-semibold text-red-800`}>{emailProblems[emailProblem]}</p>}
            <fieldset className={card} disabled={busy}>
                <legend className="float-left mb-3 w-full font-semibold">Email me when</legend>
                <div className="clear-both">
                    <Choice checked={choices.backupFailed} change={(backupFailed) => choose({ backupFailed })} title="A backup fails twice in a row or is overdue">
                        Includes a missed schedule while the computer keeps reporting, and copies skipped because a destination stays offline through repeated backups.
                    </Choice>
                    <Choice checked={choices.silent} change={(silent) => choose({ silent })} title="A computer goes silent">
                        No contact for longer than the time below. A computer that is switched off can’t tell you itself.
                    </Choice>
                    <Choice checked={choices.damaged} change={(damaged) => choose({ damaged })} title="A check finds damage">
                        The backups are there, but some of them may not be readable.
                    </Choice>
                </div>
            </fieldset>
            <fieldset className={`${card} flex flex-col gap-4`} disabled={busy}>
                <legend className="sr-only">When to email about silence</legend>
                <label className="flex flex-col gap-1 font-medium">
                    Email me about silence after
                    <select className={select} value={choices.silentAfterDays} onChange={(event) => choose({ silentAfterDays: Number(event.target.value) as Days })}>
                        {days.map((count) => <option key={count} value={count}>{daysText(count)}</option>)}
                    </select>
                </label>
                {connected.length > 0 && (
                    <details open={connected.some((computer) => computer.silentAfterDays !== null)}>
                        <summary className="min-h-11 cursor-pointer content-center font-medium">Another time for a single computer</summary>
                        <div className="mt-2 flex flex-col gap-3">
                            {connected.map((computer) => (
                                <label key={computer.id} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                    <span className="min-w-0 break-words">{computer.name}</span>
                                    <select className={select} value={(computer.id in own ? own[computer.id] : computer.silentAfterDays) ?? ''}
                                        onChange={(event) => {
                                            setOwn({ ...own, [computer.id]: event.target.value === '' ? null : Number(event.target.value) as Days });
                                            setDone('');
                                        }}>
                                        <option value="">Same as above</option>
                                        {days.map((count) => <option key={count} value={count}>{daysText(count)}</option>)}
                                    </select>
                                </label>
                            ))}
                        </div>
                    </details>
                )}
            </fieldset>
            <p className="text-stone-700">
                Emails go to <span className="break-words font-medium">{alerts.email}</span>. You get one when a problem starts and one when it’s solved, not one every day.
            </p>
            <div className="flex flex-wrap items-center gap-3">
                <button type="submit" className={mainButton} disabled={busy}>Save</button>
                <button type="button" className={button} disabled={busy || emailProblem === 'not_set_up'}
                    onClick={() => void run(sendTest, { 503: 'The email couldn’t be sent. Whoever runs this server finds the reason in its log.' })}>
                    Send a test email
                </button>
            </div>
            <p role="status" className="empty:hidden">{done}</p>
            {problem && <p role="alert" className="text-red-800">{problem}
                {unsaved.length > 0 && <span className="block break-words">Unsaved: {unsaved.map(({ name }) => name).join(', ')}</span>}
            </p>}
        </form>
    );
}

function Choice({ checked, change, title, children }: { checked: boolean; change: (checked: boolean) => void; title: string; children: ReactNode }) {
    return (
        <label className="flex cursor-pointer items-start gap-3 border-t border-stone-200 py-3">
            <input type="checkbox" className="mt-0.5 size-5 shrink-0 accent-amber-800" checked={checked} onChange={(event) => change(event.target.checked)} />
            <span>
                <span className="block font-semibold">{title}</span>
                <span className="block text-sm text-stone-600">{children}</span>
            </span>
        </label>
    );
}
