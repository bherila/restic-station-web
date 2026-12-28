# Working on Restic Station web

The plan, the threat scenarios and the reasons are in
[the epic](https://github.com/bherila/restic-station/issues/245) and its issues. Read the issue for the
part you are changing.

## Rules

**It may move to another platform one day.** Keep that affordable:

- React draws anything that shows or changes computers, history, settings, storage or people. Blade is
  fine for emails, sign-in and error pages, and simple pages with little logic.
- The React screens get their data only from the JSON API. Blade never puts data in the page for them.
- `docs/openapi.yaml` describes that API. Change it first, then run `pnpm run api:types`. Tests check
  real answers against it, and that it lists exactly the routes that exist.
- `docs/computer-api.yaml` describes the API that computers use. They update late or never, so
  version 1 only gets optional fields and new words.
- Permissions and checks live behind the API. A Blade page calls the same code, never its own copy.
- Use ordinary SQL that works on SQLite and MariaDB. CI runs the tests on both.
- Test the API through HTTP.

**Safety:**

- Never store or log a repository password, storage key or computer key in readable form.
- Text from a computer is untrusted. Show it as text, never as HTML. Don't weaken the
  Content-Security-Policy to make something work.
- One person must not reach another person's computers by changing an address. Test that for every new
  route.
- Match people by identity provider and subject, never by email address.
- "Not heard from" is a state of its own. Never show silence as success.

**auth-manager inside this app** is a release pinned in `composer.json`. It loads only when
`config/auth-manager-embedded.php` turns it on, and nothing here may depend on it: the app must work
the same with an auth-manager somewhere else. To move to a new release:

1. Check the zip against the release's `SHA256SUMS-source`, then change its version, address, commit and
   SHA-1 in `composer.json`.
2. Copy `require` and `autoload` from the `composer.json` in the zip. Composer doesn't read that one.
3. Look for new routes, inline scripts and shortcuts for development (`EmbeddedSignInPolicy`).

**This repository is public.** Use made-up names and `example.com` addresses. Keep real hosts, accounts
and settings out of code, tests, docs and commit messages.

## Before you push

Run `composer check`, and `pnpm run test:layout` after a build when a screen changed. TypeScript stays on version 5 because `openapi-typescript` needs it.
