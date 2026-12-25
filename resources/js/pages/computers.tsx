import { PageHeader } from 'bwh-ui';

/** Empty until computers can connect: https://github.com/bherila/restic-station/issues/246 */
export function Computers() {
    return (
        <>
            <title>Computers · Restic Station</title>
            <PageHeader title="Computers" />
            <div className="mt-6 rounded-xl border border-stone-200 bg-white p-6">
                <h2 className="font-semibold">No computers yet</h2>
                <p className="mt-2 text-stone-700">Connecting a computer isn’t possible in this version.</p>
            </div>
        </>
    );
}
