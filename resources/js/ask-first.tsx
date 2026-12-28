import { useState } from 'react';

import { explain } from './problems';
import { button, card } from './styles';

interface Props {
    action: string;
    question: string;
    yes: string;
    no: string;
    run: () => Promise<unknown>;
    done: () => void;
    byStatus?: Record<number, string>;
    /** Says what it acts on, where several look the same. */
    label?: string;
    className?: string;
}

/** A button that asks before it does something. The keyboard goes along with what opens and closes. */
export function AskFirst({ action, question, yes, no, run, done, byStatus, label, className = '' }: Props) {
    const [asking, setAsking] = useState(false);
    const [asked, setAsked] = useState(false);
    const [problem, setProblem] = useState('');

    async function go() {
        try {
            await run();
            done();
        } catch (error) {
            setProblem(explain(error, byStatus));
        }
    }

    return asking ? (
        <div role="group" aria-label={question} className={`${className} ${card}`}>
            <p className="wrap-anywhere">{question}</p>
            {problem && <p role="alert" className="mt-2 text-ui-alert">{problem}</p>}
            <div className="mt-3 flex flex-wrap gap-3">
                <button type="button" className={button} onClick={() => void go()}>{yes}</button>
                <button type="button" autoFocus className={button} onClick={() => { setAsking(false); setAsked(true); setProblem(''); }}>{no}</button>
            </div>
        </div>
    ) : <button type="button" autoFocus={asked} aria-label={label} className={`${className} ${button}`} onClick={() => setAsking(true)}>{action}</button>;
}
