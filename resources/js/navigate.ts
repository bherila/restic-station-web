/** Leaves this app for another address. In a file of its own so tests can replace it. */
export function leaveFor(address: string): void {
    window.location.assign(address);
}
