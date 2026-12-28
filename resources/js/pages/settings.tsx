import { PageHeader } from 'bwh-ui';
import { type FormEvent, type ReactNode, useCallback, useRef, useState } from 'react';
import { useNavigate, useParams } from 'react-router';

import { api, type ComputerDetails } from '../api/client';
import { LoadProblem } from '../load-problem';
import { explain } from '../problems';
import { useRefreshed } from '../refreshed';
import { button, card, field, mainButton } from '../styles';
import { dayStarts, howRare, type Keep, keepsFewer, keepText, kindsToKeep, scheduleText } from '../words';

type Details = ComputerDetails['sets'][number];
type Wanted = { name: string; folders: string[]; schedule: Details['schedule']; keep: Keep };
type Start = { now: Wanted; first: Wanted; basedOn: string; changeable: string[]; asked: boolean };

const link = 'inline-flex min-h-11 items-center text-sm underline underline-offset-4';
const notFound = { 404: 'You can’t see this computer, or it doesn’t exist.' };
/** In another order they are the same. */
const sameFolders = (one: string[], other: string[]) => one.every((folder) => other.includes(folder)) && other.every((folder) => one.includes(folder));
const same = (one: object, other: object) => JSON.stringify(Object.entries(one).sort()) === JSON.stringify(Object.entries(other).sort());

export function SettingsPage() {
    const { id, set } = useParams<'id' | 'set'>();

    return <Page key={`${id} ${set}`} id={id!} set={set!} />;
}

function Page({ id, set }: { id: string; set: string }) {
    const load = useCallback((signal: AbortSignal) => api('get', '/computers/{id}', { path: { id }, query: { dayStarts: dayStarts() }, signal }), [id]);
    // The last one that arrived: a refresh that fails must not take away what someone typed.
    const { last, problem, reload } = useRefreshed(load, notFound);
    const index = last?.data.computer.sets.findIndex((one) => one.id.toLowerCase() === set.toLowerCase()) ?? -1;
    const { computer, sets } = last?.data ?? {};
    const start = computer && index >= 0 ? startWith(computer.sets[index]!.name, sets![index]!) : null;

    return (
        <>
            <title>{`${start?.now.name ?? 'Settings'} · Restic Station`}</title>
            <a className={link} href={`/computers/${id}`}><span className="wrap-anywhere">{computer?.name ?? 'The computer'}</span></a>
            <PageHeader title={<span className="wrap-anywhere">{start ? `Settings of ${start.now.name}` : 'Settings'}</span>} />
            {last === null && (problem ? <LoadProblem problem={problem} again={reload} /> : <p role="status" className="mt-6">Loading…</p>)}
            {last !== null && !start && <p className={`mt-6 ${card}`}>The settings of this backup set can only be changed on the computer.</p>}
            {start && <Form id={id} set={set} from={start} />}
        </>
    );
}

/** What the form begins with: the settings now, and what was asked for before and may still happen. */
function startWith(name: string, { schedule, settings, change }: Details): Start | null {
    if (settings === null || settings.changeable.length === 0) {
        return null;
    }
    const now = { name, folders: settings.folders, schedule, keep: settings.keep };
    const asked = change?.status === 'open' || change?.status === 'waiting';

    return {
        now, asked, basedOn: settings.version, changeable: settings.changeable,
        first: !asked ? now : { name: change.name ?? name, folders: change.folders ?? now.folders, schedule: change.schedule ?? schedule, keep: change.keep ?? now.keep },
    };
}

function Form({ id, set, from }: { id: string; set: string; from: Start }) {
    // Kept as it was when someone began, because the page goes on asking for news.
    const [{ now, first, basedOn, changeable, asked }] = useState(from);
    const [wanted, setWanted] = useState(first);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const navigate = useNavigate();
    const can = (what: keyof Wanted) => changeable.includes(what);
    const change = (part: Partial<Wanted>) => setWanted((before) => ({ ...before, ...part }));

    const name = wanted.name.trim();
    const changes = {
        ...(name !== now.name && { name }),
        ...(!sameFolders(wanted.folders, now.folders) && { folders: wanted.folders }),
        ...(!same(wanted.schedule, now.schedule) && { schedule: wanted.schedule }),
        ...(!same(wanted.keep, now.keep) && { keep: wanted.keep }),
    };
    const nothing = Object.keys(changes).length === 0;
    const fewer = keepsFewer(now.keep, wanted.keep);
    // Whatever this set keeps: others in the same repository may delete older backups.
    const rarer = howRare(now.schedule, wanted.schedule);

    async function send(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy) {
            return;
        }
        if (new FormData(event.currentTarget).get('another')) {
            setProblem('Add the folder that you typed too, or empty that field.');

            return;
        }
        if (nothing || changes.folders?.length === 0) {
            setProblem(nothing ? 'You haven’t changed anything.' : 'A backup set needs at least one folder.');

            return;
        }
        if (changes.name && /\p{C}/u.test(changes.name)) {
            setProblem('The name has a character that can’t be used. Some emoji are made of several, joined by invisible ones.');

            return;
        }
        setBusy(true);
        setProblem('');
        try {
            const { schedule, ...others } = changes as Partial<Wanted>;
            await api('put', '/computers/{id}/sets/{set}/change', { path: { id, set }, body: { basedOn, ...others, ...(schedule && { schedule: onlySet(schedule) }) } });
            void navigate(`/computers/${id}`);
        } catch (error) {
            setProblem(explain(error, {
                403: 'You can’t change this computer any more.',
                409: 'The settings were changed on the computer meanwhile, or it takes no changes any more. Go back to the computer to see them.',
                422: 'The server didn’t accept this. Check what you typed.',
            }));
            setBusy(false);
        }
    }

    return (
        <form className="mt-6 flex max-w-2xl flex-col gap-5" onSubmit={(event) => void send(event)}>
            {asked && <p className={card}>This begins with the change that was asked for before and hasn’t happened yet. Sending replaces it.</p>}
            <Part title="What to back up" fixed={!can('name') && !can('folders')}>
                {can('name') ? (
                    <label className="flex flex-col gap-1 font-medium">
                        Name of the backup set
                        <input className={field} required maxLength={200} value={wanted.name} onChange={(event) => change({ name: event.target.value })} />
                    </label>
                ) : <p className="wrap-anywhere">{now.name}</p>}
                <Folders folders={wanted.folders} change={can('folders') ? (folders) => change({ folders }) : null} />
            </Part>
            <Part title="When" fixed={!can('schedule')}>
                {can('schedule') ? <When schedule={wanted.schedule} change={(schedule) => change({ schedule })} /> : <p>{scheduleText(now.schedule)}</p>}
            </Part>
            <Part title="How many backups to keep" fixed={!can('keep')}>
                {can('keep') ? <HowMany keep={wanted.keep} change={(keep) => change({ keep })} /> : <p>{keepText(now.keep)}</p>}
            </Part>
            <section className={card} aria-labelledby="changes">
                <h2 id="changes" className="font-semibold">Your changes</h2>
                {nothing ? <p className="mt-2">None yet.</p> : (
                    <ul className="mt-2 flex flex-col gap-2" role="list">
                        {changes.name !== undefined && <Difference what="Name" from={now.name} to={changes.name} />}
                        {wanted.folders.filter((folder) => !now.folders.includes(folder)).map((folder) => <li key={folder} className="wrap-anywhere">Also backs up {folder}</li>)}
                        {now.folders.filter((folder) => !wanted.folders.includes(folder)).map((folder) => <li key={folder} className="wrap-anywhere">No longer backs up {folder}. Earlier backups keep it.</li>)}
                        {changes.schedule && <Difference what="When" from={scheduleText(now.schedule)} to={scheduleText(changes.schedule)} />}
                        {changes.keep && <Difference what="Keeps" from={keepText(now.keep)} to={keepText(changes.keep)} />}
                    </ul>
                )}
                {!nothing && (
                    <p className="mt-3">
                        {fewer && <strong className="block">Keeping fewer backups deletes older ones for good.</strong>}
                        {rarer < 0 && !fewer && <strong className="block">Backing up more often can delete older backups sooner.</strong>}
                        {fewer || changes.folders || (changes.schedule && rarer <= 0) ? 'Someone at the computer has to say yes first.'
                            : changes.schedule ? 'The computer does this by itself, unless the next backup would come sooner than planned. Then someone there has to say yes first.' : 'The computer does this by itself.'}
                        {' '}It picks this up at its next contact, usually within an hour while it’s awake. Until then it keeps its settings.
                    </p>
                )}
            </section>
            {problem && <p role="alert" className="text-ui-alert">{problem}</p>}
            <div className="flex flex-wrap gap-3">
                <button type="submit" className={mainButton} aria-disabled={busy}>Send changes</button>
                <a className={button} href={`/computers/${id}`}>Discard</a>
            </div>
        </form>
    );
}

function Part({ title, fixed, children }: { title: string; fixed: boolean; children: ReactNode }) {
    return (
        <fieldset className={`${card} min-w-0`}>
            <legend className="float-left mb-3 w-full font-semibold">{title}</legend>
            <div className="clear-both flex flex-col gap-4">
                {children}
                {fixed && <p className="text-sm text-ui-fg-muted">This can only be changed on the computer.</p>}
            </div>
        </fieldset>
    );
}

function Difference({ what, from, to }: { what: string; from: string; to: string }) {
    return <li className="wrap-anywhere"><span className="font-medium">{what}:</span> <s className="text-ui-fg-muted"><span className="sr-only">not any more: </span>{from}</s> {to}</li>;
}

function Folders({ folders, change }: { folders: string[]; change: ((folders: string[]) => void) | null }) {
    const [added, setAdded] = useState('');
    const list = useRef<HTMLUListElement>(null);
    const [problem, setProblem] = useState('');

    function add() {
        if (!added.startsWith('/') || added.split('/').some((part) => part === '.' || part === '..')) {
            setProblem('Type the whole path, beginning with a slash, such as /home/sam/Pictures.');
        } else if (folders.includes(added)) {
            setProblem('This folder is there already.');
        } else {
            change!([...folders, added]);
            setAdded('');
            setProblem('');
        }
    }

    return (
        <div>
            <ul role="list" aria-label="Folders" ref={list} tabIndex={-1}>
                {folders.map((folder) => (
                    <li key={folder} className="flex flex-wrap items-center justify-between gap-x-4 border-b border-ui-line py-2">
                        <span className="min-w-0 wrap-anywhere">{folder}</span>
                        {change && <button type="button" className={button} aria-label={`Remove ${folder}`} onClick={() => {
                            change(folders.filter((one) => one !== folder));
                            // This button goes away.
                            list.current?.focus();
                        }}>Remove</button>}
                    </li>
                ))}
            </ul>
            {change && (
                <div className="mt-3 flex flex-wrap items-end gap-3">
                    <label className="flex min-w-0 grow flex-col gap-1 font-medium">
                        Another folder
                        <input className={`${field} w-full`} name="another" maxLength={1000} placeholder="/home/sam/Pictures" value={added} aria-describedby={problem ? 'folder-problem' : undefined}
                            onChange={(event) => setAdded(event.target.value)}
                            onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); add(); } }} />
                    </label>
                    <button type="button" className={button} onClick={add}>Add folder</button>
                </div>
            )}
            {problem && <p id="folder-problem" role="alert" className="mt-2 text-ui-alert">{problem}</p>}
        </div>
    );
}

const kinds = { everyMinutes: 'Every few minutes', hourly: 'Every hour', daily: 'Every day', weekly: 'Every week' };
const days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const none = { minutes: null, minute: null, hour: null, weekday: null };

/** Without the parts that this kind of schedule doesn't have. */
function onlySet({ kind, ...parts }: Details['schedule']) {
    return { kind: kind as keyof typeof kinds, ...Object.fromEntries(Object.entries(parts).filter(([, value]) => value !== null)) };
}

function When({ schedule, change }: { schedule: Details['schedule']; change: (schedule: Details['schedule']) => void }) {
    const { kind, minutes, minute, hour, weekday } = schedule;
    const two = (value: number | null) => String(value ?? 0).padStart(2, '0');

    function repeat(next: string) {
        const at = { hour: hour ?? 21, minute: minute ?? 0 };
        change({ ...none, kind: next, ...({ everyMinutes: { minutes: minutes ?? 60 }, hourly: { minute: at.minute }, daily: at, weekly: { ...at, weekday: weekday ?? 1 } })[next] });
    }

    return (
        <div className="flex flex-wrap gap-4">
            <label className="flex max-w-full min-w-0 flex-col gap-1 font-medium">
                Repeat
                <select className={field} value={kind} onChange={(event) => repeat(event.target.value)}>
                    {!(kind in kinds) && <option value={kind}>Something newer</option>}
                    {Object.entries(kinds).map(([value, text]) => <option key={value} value={value}>{text}</option>)}
                </select>
            </label>
            {kind === 'everyMinutes' && <Count label="Minutes between backups" from={5} to={10080} value={minutes} change={(value) => change({ ...schedule, minutes: value })} />}
            {kind === 'hourly' && <Count label="Minutes past the hour" from={0} to={59} value={minute} change={(value) => change({ ...schedule, minute: value })} />}
            {kind === 'weekly' && (
                <label className="flex max-w-full min-w-0 flex-col gap-1 font-medium">
                    On
                    <select className={field} value={weekday ?? 1} onChange={(event) => change({ ...schedule, weekday: Number(event.target.value) })}>
                        {days.map((day, index) => <option key={day} value={index + 1}>{day}</option>)}
                    </select>
                </label>
            )}
            {(kind === 'daily' || kind === 'weekly') && (
                <label className="flex max-w-full min-w-0 flex-col gap-1 font-medium">
                    At
                    <input type="time" required className={field} value={`${two(hour)}:${two(minute)}`} onChange={(event) => {
                        const [newHour, newMinute] = event.target.value.split(':').map(Number);
                        // Empty while someone types.
                        if (newHour !== undefined && newMinute !== undefined) { change({ ...schedule, hour: newHour, minute: newMinute }); }
                    }} />
                </label>
            )}
            <p className="w-full text-sm text-ui-fg-muted">In the computer’s time zone.</p>
        </div>
    );
}

const labels = { last: 'Last ones', hourly: 'Hourly', daily: 'Daily', weekly: 'Weekly', monthly: 'Monthly', yearly: 'Yearly' };

function HowMany({ keep, change }: { keep: Keep; change: (keep: Keep) => void }) {
    return (
        <>
            <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
                {kindsToKeep.map((kind) => <Count key={kind} label={labels[kind]} from={1} to={10000} optional value={keep[kind]} change={(value) => change({ ...keep, [kind]: value })} />)}
            </div>
            <p className="text-sm text-ui-fg-muted">Daily 7 keeps the last backup of each of the last 7 days that have one. When all are empty, every backup is kept.</p>
        </>
    );
}

/**
 * What someone types stays as it is, also while it isn't a number yet. The form checks it before it is sent.
 * A number that the computer has already may be outside the limits, and must not stop other changes.
 */
function Count({ label, from, to, value, optional = false, change }: { label: string; from: number; to: number; value: number | null; optional?: boolean; change: (value: number | null) => void }) {
    const [before] = useState(value ?? from);

    return (
        <label className="flex min-w-0 flex-col gap-1 font-medium">
            {label}
            <input type="number" inputMode="numeric" min={value === before ? Math.min(from, before) : from} max={value === before ? Math.max(to, before) : to} step={1} required={!optional} className={`${field} w-full`} value={value ?? ''}
                onChange={(event) => change(event.target.value === '' ? null : Number(event.target.value))} />
        </label>
    );
}
