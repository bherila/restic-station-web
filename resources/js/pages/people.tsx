import { PageHeader } from 'bwh-ui';
import { type FormEvent, type RefObject, useCallback, useEffect, useRef, useState } from 'react';

import { api, ApiError, type Change, type People as PeopleData } from '../api/client';
import { AskFirst } from '../ask-first';
import { LoadProblem } from '../load-problem';
import { PagedList } from '../paged-list';
import { explain } from '../problems';
import { useRefreshed } from '../refreshed';
import { button, card, field, mainButton } from '../styles';
import { ago, changeText, dayAndTime, removeQuestion, removing } from '../words';

type Someone = NonNullable<PeopleData['everyone']>[number];
type Role = { manager: boolean; looksAfter: number[] };

const load = async (signal: AbortSignal) => (await api('get', '/people', { signal })).data;
const loadChanges = (before: number | null, signal: AbortSignal) => api('get', '/changes', { signal, query: { ...(before && { before }) } });
const row = 'border-t border-ui-line py-4 first:border-t-0';

export function People() {
    const { data, last, problem, reload } = useRefreshed(load);
    // Counts the changes made here, so that the log below shows them at once.
    const [made, setMade] = useState(0);
    const heading = useRef<HTMLHeadingElement>(null);
    const justChanged = useRef(false);
    const changed = useCallback((done = true) => { justChanged.current = done; setMade((count) => count + 1); reload(); }, [reload]);

    // A change can take away what the keyboard was on. One that was refused leaves it where it is.
    useEffect(() => {
        if (problem) {
            justChanged.current = false;
        } else if (data && justChanged.current) {
            justChanged.current = false;
            if (document.activeElement === document.body) {
                heading.current?.focus();
            }
        }
    }, [data, problem]);

    return (
        <>
            <title>People · Restic Station</title>
            <PageHeader title="People" description="Who can see whose computers." />
            {problem && <LoadProblem problem={problem} again={reload} />}
            {!problem && data === null && <p role="status" className="mt-6">Loading…</p>}
            {/* Hidden while the server doesn't answer, not gone, so that an open form keeps what was chosen. */}
            {last && (
                <div hidden={data === null}>
                    <SeenBy people={last} changed={changed} heading={heading} />
                    {last.looksAfter.length > 0 && (
                        <>
                            <h2 className="mt-8 text-lg font-semibold">You look after</h2>
                            <p className={`mt-3 ${card} wrap-anywhere`}>{last.looksAfter.map(({ name }) => name).join(', ')}</p>
                        </>
                    )}
                    {last.everyone && <Everyone people={last.everyone} changed={changed} />}
                    {last.invitations && <Invite invitations={last.invitations} changed={changed} />}
                    {last.leftBehind.length > 0 && <LeftBehind computers={last.leftBehind} changed={changed} />}
                    <h2 className="mt-8 text-lg font-semibold">Changes</h2>
                    <PagedList key={made} label="Changes" load={loadChanges} row={(change) => <ChangeRow key={change.id} change={change} />} empty="Nothing yet." />
                </div>
            )}
        </>
    );
}

async function stopSharing(id: number) {
    try {
        await api('delete', '/people/{id}/care', { path: { id } });
    } catch (error) {
        // It had ended already. The page then shows whether they still see something, as a manager.
        if (!(error instanceof ApiError && error.status === 404)) {
            throw error;
        }
    }
}

function SeenBy({ people: { seenBy, everyone }, changed, heading }: { people: PeopleData; changed: () => void; heading: RefObject<HTMLHeadingElement | null> }) {
    return (
        <>
            <h2 ref={heading} tabIndex={-1} className="mt-6 text-lg font-semibold">Who can see your computers</h2>
            <ul className={`mt-3 ${card} py-2`} role="list" aria-label="Who can see your computers">
                {seenBy.length === 0 && <li className="py-4">Only you.</li>}
                {seenBy.map(({ id, name, manager, looksAfterYou }) => (
                    <li key={id} className={row}>
                        <p className="font-semibold wrap-anywhere">{name}</p>
                        <p className="text-sm text-ui-fg-muted">
                            {manager ? 'A manager. Sees how your backups go, can ask for other settings, can disconnect your computers, and decides who else sees them.' : 'Looks after you. Sees how your backups go, and can ask for other settings.'}
                        </p>
                        {looksAfterYou && !manager && (
                            <AskFirst className="mt-3" action="Stop sharing" yes="Stop sharing" no="Keep sharing" done={changed}
                                question={`Stop ${name} from seeing your computers? Only a manager can allow it again.`}
                                run={() => stopSharing(id)} />
                        )}
                    </li>
                ))}
            </ul>
            <p className="mt-3 text-sm text-ui-fg-muted">Nobody can open your files, delete backups or run anything on your computers from here. Settings only change on a computer that allows it, and it asks there before anything is deleted. Whoever sees such a computer also sees the names of the folders it backs up.</p>
            {everyone === null && !seenBy.some(({ manager }) => manager) && (
                <p className={`mt-3 ${card}`}>
                    There is no manager yet. Whoever runs this server chooses the first one there, with <code className="wrap-anywhere">php artisan people:manager alex@example.com</code>.
                </p>
            )}
        </>
    );
}

function Everyone({ people, changed }: { people: Someone[]; changed: (done?: boolean) => void }) {
    const [editing, setEditing] = useState<number | null>(null);
    const [edited, setEdited] = useState<number | null>(null);
    const names = new Map(people.map(({ id, name }) => [id, name]));

    function close(id: number) {
        // An answer can come after someone opened another one.
        setEditing((current) => current === id ? null : current);
        setEdited(id);
    }

    return (
        <>
            <h2 className="mt-8 text-lg font-semibold">Everyone</h2>
            <p className="mt-1 text-ui-fg-muted">Everyone who has signed in here. Who may sign in is decided where they sign in, and losing that ends their access here too.</p>
            <ul className={`mt-3 ${card} py-2`} role="list" aria-label="Everyone">
                {people.map((person) => (
                    <li key={person.id} className={row}>
                        <div className="grid items-start gap-x-6 gap-y-2 md:grid-cols-[minmax(0,4fr)_minmax(0,4fr)_auto]">
                            <span className="wrap-anywhere">
                                <span className="block font-semibold">{person.name}</span>
                                <span className="block text-sm text-ui-fg-muted">{person.email} · {person.computers === 1 ? '1 computer' : `${person.computers} computers`}</span>
                            </span>
                            <span className="wrap-anywhere">
                                {person.manager ? 'Manager' : person.looksAfter.length > 0
                                    ? `Looks after ${person.looksAfter.map((id) => names.get(id)).join(', ')}` : 'Uses their own computers'}
                            </span>
                            {editing !== person.id && (
                                <button type="button" autoFocus={edited === person.id} className={button} aria-label={`Change what ${person.name} can see`}
                                    onClick={() => setEditing(person.id)}>Change</button>
                            )}
                        </div>
                        {editing === person.id && <Edit person={person} people={people} close={() => close(person.id)} changed={changed} />}
                    </li>
                ))}
            </ul>
            <h3 className="mt-6 font-semibold">What each role can do</h3>
            <dl className="mt-2 grid gap-x-6 gap-y-2 sm:grid-cols-[auto_1fr]">
                {[['Uses their own computers', 'Sees and changes only their own.'],
                    ['Looks after others', 'Also sees chosen people’s computers, and can ask for other settings there. Can’t disconnect them.'],
                    ['Manager', 'Sees everyone’s computers, can disconnect and remove them, invites people, and decides who can see what.']].map(([role, can]) => (
                    <div key={role} className="contents">
                        <dt className="font-medium">{role}</dt>
                        <dd className="text-ui-fg-muted">{can}</dd>
                    </div>
                ))}
            </dl>
        </>
    );
}

const refused = {
    403: 'You aren’t a manager any more.',
    404: 'They aren’t here any more.',
    409: 'Someone else changed this meanwhile. Close this and look at it again.',
    422: 'That isn’t possible. There has to be at least one manager, and everyone they look after still has to be here.',
};

function Edit({ person, people, close, changed }: { person: Someone; people: Someone[]; close: () => void; changed: (done?: boolean) => void }) {
    // What it was when this opened. The server refuses the change if someone else was faster.
    const [before] = useState<Role>({ manager: person.manager, looksAfter: person.looksAfter });
    const [now, setNow] = useState<Role>(before);
    // Nothing is disabled meanwhile, because the browser would take the keyboard away from it.
    const [busy, setBusy] = useState(false);
    const choose = (role: Role) => { if (!busy) { setNow(role); } };
    const [problem, setProblem] = useState('');
    const others = people.filter(({ id }) => id !== person.id);
    const onlyManager = before.manager && !others.some(({ manager }) => manager);

    // Without anyone who was deleted since they were ticked. Their box is gone, so nobody could untick it.
    const chosen = { ...now, looksAfter: now.looksAfter.filter((id) => others.some((other) => other.id === id)) };

    async function save(event: FormEvent) {
        event.preventDefault();
        if (busy) {
            return;
        }
        setBusy(true);
        setProblem('');
        try {
            await api('put', '/people/{id}/role', { path: { id: person.id }, body: { now: chosen, before } });
            close();
            changed();
        } catch (error) {
            setProblem(explain(error, refused));
            setBusy(false);
            // Not when it can't be done at all: the form would go, and the reason with it.
            if (error instanceof ApiError && [409, 422].includes(error.status)) {
                changed(false);
            }
        }
    }

    return (
        <form className="mt-4" aria-label={`What ${person.name} can see`} onSubmit={(event) => void save(event)}>
            <div aria-busy={busy}>
                <label className="flex min-h-11 items-center gap-3">
                    <input type="checkbox" autoFocus className="size-5 shrink-0 accent-ui-tint-fg" checked={now.manager} aria-disabled={onlyManager && now.manager}
                        onChange={(event) => { if (event.target.checked || !onlyManager) { choose({ ...now, manager: event.target.checked }); } }} />
                    <span>Manager: sees everyone and decides who can see what{onlyManager && '. There has to be at least one, so choose another first'}</span>
                </label>
                {!now.manager && others.length > 0 && (
                    <fieldset className="mt-3">
                        <legend className="font-medium">Looks after</legend>
                        {others.map(({ id, name, email }) => (
                            <label key={id} className="flex min-h-11 items-center gap-3">
                                <input type="checkbox" className="size-5 shrink-0 accent-ui-tint-fg" checked={now.looksAfter.includes(id)}
                                    onChange={(event) => choose({ ...now, looksAfter: event.target.checked ? [...now.looksAfter, id] : now.looksAfter.filter((other) => other !== id) })} />
                                <span className="min-w-0 wrap-anywhere">{name} <span className="text-sm text-ui-fg-muted">{email}</span></span>
                            </label>
                        ))}
                    </fieldset>
                )}
                <p className="mt-2 text-sm text-ui-fg-muted">They can see it under People, and it’s listed under Changes.</p>
                <div className="mt-3 flex flex-wrap gap-3">
                    <button type="submit" className={mainButton} aria-disabled={busy}>Save</button>
                    <button type="button" className={button} aria-disabled={busy} onClick={() => { if (!busy) { close(); } }}>Cancel</button>
                </div>
            </div>
            {problem && <p role="alert" className="mt-3 text-ui-alert">{problem}</p>}
        </form>
    );
}

const inviting = {
    403: 'You can’t invite anyone. Whoever runs the sign-in decides who may.',
    409: 'Someone with this address is here already, or is just being invited.',
    422: 'This isn’t an email address.',
    504: 'No answer came, so the email may have gone out or not. Invite them again to be sure.',
    503: 'Nobody can be invited now. Try again later. Whoever runs this server finds the reason in its log.',
};

function Invite({ invitations, changed }: { invitations: NonNullable<PeopleData['invitations']>; changed: () => void }) {
    const [email, setEmail] = useState('');
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const [sent, setSent] = useState<{ email: string; link: string; emailSent: boolean } | null>(null);

    async function invite(address: string) {
        setBusy(true);
        setProblem('');
        setSent(null);
        try {
            const { data } = await api('post', '/invitations', { body: { email: address } });
            setSent({ email: address, ...data });
            // They may have begun with the next one.
            setEmail((typed) => (typed.trim() === address ? '' : typed));
        } catch (error) {
            setProblem(`${address}: ${explain(error, inviting)}`);
        } finally {
            setBusy(false);
            // Also after a failure, which may have left one that nobody is sure about.
            changed();
        }
    }

    return (
        <>
            <h2 className="mt-8 text-lg font-semibold">Invite someone</h2>
            <form className={`mt-3 ${card}`} onSubmit={(event) => { event.preventDefault(); void invite(email.trim()); }}>
                <div className="flex flex-wrap items-end gap-3">
                    <label className="flex min-w-0 grow flex-col gap-1 font-medium">
                        Their email address
                        <input type="email" required maxLength={255} autoComplete="off" className={`${field} w-full`} value={email} onChange={(event) => setEmail(event.target.value)} />
                    </label>
                    <button type="submit" className={mainButton} aria-disabled={busy} onClick={(event) => { if (busy) { event.preventDefault(); } }}>Invite</button>
                </div>
                <p className="mt-2 text-sm text-ui-fg-muted">They can sign in here, and see only their own computers at first.</p>
                {problem && <p role="alert" className="mt-3 text-ui-alert wrap-anywhere">{problem}</p>}
                <div role="status" className="mt-3 empty:hidden">
                    {sent && (
                        <>
                            <p className="wrap-anywhere">
                                {sent.emailSent ? `${sent.email} gets an email. You can also send them this link yourself.` : `The email to ${sent.email} couldn’t be sent. Send them this link yourself.`}
                                {' '}It works once, for that address only, and isn’t shown again.
                            </p>
                            <input readOnly aria-label={`Link for ${sent.email}`} className={`mt-2 w-full ${field}`} value={sent.link} onFocus={(event) => event.target.select()} />
                        </>
                    )}
                </div>
            </form>
            {invitations.length > 0 && (
                <ul className={`mt-3 ${card} py-2`} role="list" aria-label="Invited">
                    {invitations.map((invitation) => (
                        <li key={invitation.id} className={row}>
                            <p className="font-semibold wrap-anywhere">{invitation.email}</p>
                            <p className="text-sm text-ui-fg-muted wrap-anywhere">
                                {invitationText(invitation.expiresAt)}
                                {invitation.invitedBy && ` · invited by ${invitation.invitedBy}`}
                            </p>
                            <div className="mt-3 flex flex-wrap items-start gap-3">
                                <button type="button" className={button} aria-label={`Invite ${invitation.email} again`} aria-disabled={busy}
                                    onClick={() => { if (!busy) { void invite(invitation.email); } }}>Invite again</button>
                                <AskFirst action="End invitation" label={`End invitation for ${invitation.email}`} yes="End it" no="Keep it"
                                    done={() => { setSent((last) => (last?.email.toLowerCase() === invitation.email ? null : last)); changed(); }}
                                    question={`End the invitation for ${invitation.email}? The link stops working.${invitation.expiresAt === null ? ' They may get one more email, but no link works once this is done. If they have accepted already, they can sign in.' : ''}`}
                                    run={() => api('delete', '/invitations/{id}', { path: { id: invitation.id } })}
                                    byStatus={{ 404: 'It has ended already.', 409: 'They have accepted it, and can sign in now.' }} />
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}

function invitationText(expiresAt: string | null): string {
    if (expiresAt === null) {
        return 'Nobody knows whether the email went out. If it did, its link works';
    }

    return Date.parse(expiresAt) > Date.now() ? `Hasn’t signed in yet. The link works until ${dayAndTime(expiresAt)}` : 'The link has expired';
}

function LeftBehind({ computers, changed }: { computers: PeopleData['leftBehind']; changed: () => void }) {
    return (
        <>
            <h2 className="mt-8 text-lg font-semibold">Computers of deleted accounts</h2>
            <p className="mt-1 text-ui-fg-muted">They don’t report here any more, and nobody can open their history.</p>
            <ul className={`mt-3 ${card} py-2`} role="list" aria-label="Computers of deleted accounts">
                {computers.map(({ id, name, lastSeenAt }) => (
                    <li key={id} className={row}>
                        <p className="font-semibold wrap-anywhere">{name}</p>
                        <p className="text-sm text-ui-fg-muted">{lastSeenAt === null ? 'Never reported' : `Last report ${ago(lastSeenAt)}`}</p>
                        <AskFirst className="mt-3" action="Remove" label={`Remove ${name}`} byStatus={removing} yes="Remove for good" no="Keep it" done={changed} question={removeQuestion(name)}
                            run={() => api('delete', '/computers/{id}/history', { path: { id } })} />
                    </li>
                ))}
            </ul>
        </>
    );
}

function ChangeRow({ change }: { change: Change }) {
    const { title, detail } = changeText(change);

    return (
        <li className="border-t border-ui-line py-3 wrap-anywhere first:border-t-0">
            <span className="block">{title}</span>
            <span className="block text-sm text-ui-fg-muted">{detail}</span>
        </li>
    );
}
