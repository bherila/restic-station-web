import { PageHeader } from 'bwh-ui';
import { useEffect, useState } from 'react';
import { useLocation, useNavigate } from 'react-router';

import { api, type Computer } from '../api/client';
import { needsAttention } from '../attention';
import { Days, DaysLegend } from '../days';
import { LoadProblem } from '../load-problem';
import { useRefreshed } from '../refreshed';
import { ComputerStatus, Problems, SetStatus } from '../status';
import { card, mainButton } from '../styles';
import { dayStarts, platformName } from '../words';

async function load(signal: AbortSignal) {
    const starts = dayStarts();

    return { computers: (await api('get', '/computers', { query: { dayStarts: starts }, signal })).data, starts };
}

/** The button that was pressed is gone, so the keyboard begins at what came of it. */
const focus = (message: HTMLElement | null) => message?.focus();

export function Computers() {
    const { state } = useLocation() as { state: { removed?: string } | null };
    const [removed] = useState(state?.removed);
    const navigate = useNavigate();
    useEffect(() => {
        // Said once, and not again after a reload.
        if (state?.removed) { void navigate('/', { replace: true }); }
    }, [state, navigate]);
    const { data, problem, reload } = useRefreshed(load);
    const computers = data?.computers;

    return (
        <>
            <title>Computers · Restic Station</title>
            <PageHeader title="Computers" actions={<a className={mainButton} href="/computers/add">Add a computer</a>} />
            {removed && <p role="status" ref={focus} tabIndex={-1} className={`mt-6 ${card} wrap-anywhere`}>{removed} and its history were removed.</p>}
            {problem && <LoadProblem problem={problem} again={reload} />}
            {!problem && data === null && <p role="status" className="mt-6">Loading…</p>}
            {computers?.length === 0 && (
                <div className={`mt-6 ${card}`}>
                    <h2 className="font-semibold">No computers yet</h2>
                    <p className="mt-2 text-ui-fg-muted">Add the first one to see here whether its backups run.</p>
                </div>
            )}
            {computers?.some(({ sets }) => sets.some((set) => set.days)) && <div className="mt-6 text-sm text-ui-fg-muted"><DaysLegend /></div>}
            {data && <Groups {...data} />}
        </>
    );
}

function Groups({ computers, starts }: { computers: Computer[]; starts: number[] }) {
    const urgent = computers.filter((computer) => needsAttention(computer));
    const others = computers.filter((computer) => !urgent.includes(computer));

    // The second title promises nothing: a computer there may just not have reported yet.
    // The keys stay when a title changes. Otherwise every card would be built anew, and lose the keyboard's focus.
    return [{ key: 'urgent', title: 'Needs attention', group: urgent }, { key: 'others', title: urgent.length > 0 ? 'Other computers' : 'All computers', group: others }]
        .filter(({ group }) => group.length > 0).map(({ key, title, group }) => (
            <section key={key} className="mt-6" aria-labelledby={key}>
                <h2 id={key} className={urgent.length > 0 ? 'text-lg font-semibold' : 'sr-only'}>{title}</h2>
                <ul className="mt-3 flex flex-col gap-4" role="list">
                    {group.map((computer) => <ComputerCard key={computer.id} computer={computer} starts={starts} />)}
                </ul>
            </section>
        ));
}

function ComputerCard({ computer, starts }: { computer: Computer; starts: number[] }) {
    return (
        <li className={card}>
            <h3 className="font-semibold break-words">
                <a className="inline-flex min-h-11 max-w-full items-center underline underline-offset-4" href={`/computers/${computer.id}`}>
                    <span className="min-w-0 break-words">{computer.name}</span>
                </a>
            </h3>
            <p className="text-sm text-ui-fg-muted wrap-anywhere">{computer.owner && `${computer.owner.name} · `}{platformName(computer.platform)} · Restic Station {computer.version}</p>
            <ComputerStatus computer={computer} />
            {computer.sets.length === 0 && computer.lastSeenAt !== null && !computer.partialConfiguration && <p className="mt-3">It reported no backup sets.</p>}
            <ul className="mt-3 flex flex-col gap-2" role="list">
                {computer.sets.map((set) => (
                    <li key={set.id} className="grid items-center gap-x-6 gap-y-1 border-t border-ui-line pt-2 md:grid-cols-[1fr_1fr_auto]">
                        <span className="min-w-0 wrap-anywhere">{set.name}</span>
                        <SetStatus computer={computer} set={set} />
                        {set.days && <Days days={set.days} starts={starts} />}
                        <Problems set={set} />
                    </li>
                ))}
            </ul>
        </li>
    );
}
