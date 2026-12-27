import { button } from './styles';

export function LoadProblem({ problem, again }: { problem: string; again: () => void }) {
    return (
        <div role="alert" className="mt-6 flex flex-wrap items-center gap-4">
            <p>{problem}</p>
            <button type="button" className={button} onClick={again}>Try again</button>
        </div>
    );
}
