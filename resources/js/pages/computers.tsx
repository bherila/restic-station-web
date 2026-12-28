import { PageHeader } from 'bwh-ui';

import { api, type Computer } from '../api/client';
import { LoadProblem } from '../load-problem';
import { useRefreshed } from '../refreshed';
import { ComputerStatus, Overdue, SetStatus } from '../status';
import { card, mainButton } from '../styles';
import { platformName } from '../words';

const load = async (signal: AbortSignal) => (await api('get', '/computers', { signal })).data;

export function Computers() {
    const { data: computers, problem, reload } = useRefreshed(load);

    return (
        <>
            <title>Computers · Restic Station</title>
            <PageHeader title="Computers" actions={<a className={mainButton} href="/computers/add">Add a computer</a>} />
            {problem && <LoadProblem problem={problem} again={reload} />}
            {!problem && computers === null && <p role="status" className="mt-6">Loading…</p>}
            {computers?.length === 0 && (
                <div className={`mt-6 ${card}`}>
                    <h2 className="font-semibold">No computers yet</h2>
                    <p className="mt-2 text-ui-fg-muted">Add the first one to see here whether its backups run.</p>
                </div>
            )}
            {computers !== null && computers.length > 0 && (
                <ul className="mt-6 flex flex-col gap-4" role="list">
                    {computers.map((computer) => <ComputerCard key={computer.id} computer={computer} />)}
                </ul>
            )}
        </>
    );
}

function ComputerCard({ computer }: { computer: Computer }) {
    return (
        <li className={card}>
            <h2 className="font-semibold break-words">
                <a className="inline-flex min-h-11 max-w-full items-center underline underline-offset-4" href={`/computers/${computer.id}`}>
                    <span className="min-w-0 break-words">{computer.name}</span>
                </a>
            </h2>
            <p className="text-sm text-ui-fg-muted">{platformName(computer.platform)} · Restic Station {computer.version}</p>
            <ComputerStatus computer={computer} />
            <ul className="mt-3 flex flex-col gap-2" role="list">
                {computer.sets.map((set) => (
                    <li key={set.id} className="flex flex-wrap justify-between gap-x-6 border-t border-ui-line pt-2">
                        <span className="min-w-0 wrap-anywhere">{set.name}</span>
                        <SetStatus computer={computer} set={set} />
                        <Overdue set={set} />
                    </li>
                ))}
            </ul>
        </li>
    );
}
