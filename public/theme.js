// Runs before the page is drawn, so it isn't bundled: a page never flashes in the other colours.
// The choice is the one that auth-manager's pages keep, in a cookie or here. Without one, the device decides.
(function () {
    var device = window.matchMedia('(prefers-color-scheme: dark)');
    var printing = false;

    function chosen() {
        var cookie = document.cookie.match(/(?:^|;\s*)theme=(dark|light|system)(?:;|$)/);
        if (cookie) {
            return cookie[1];
        }
        try {
            return localStorage.getItem('theme');
        } catch {
            return null;
        }
    }

    function apply() {
        var theme = printing ? 'light' : chosen();
        document.documentElement.classList.toggle('dark', theme === 'dark' || (theme !== 'light' && device.matches));
    }

    apply();
    device.addEventListener('change', apply);
    // Someone chose in another tab, or came back from the sign-in pages.
    window.addEventListener('storage', apply);
    window.addEventListener('pageshow', apply);
    // Paper is white. The device can change while it prints: Chromium says that it is light then.
    window.addEventListener('beforeprint', function () { printing = true; apply(); });
    window.addEventListener('afterprint', function () { printing = false; apply(); });
})();
