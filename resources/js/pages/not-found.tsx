import { PageHeader } from 'bwh-ui';

export function NotFound() {
    return (
        <>
            <title>Page not found · Restic Station</title>
            <PageHeader title="Page not found" />
            <p className="mt-4">There is nothing at this address. <a className="underline underline-offset-4" href="/">See your computers</a></p>
        </>
    );
}
