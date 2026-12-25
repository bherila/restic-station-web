# Restic Station web

A web console for [Restic Station](https://github.com/bherila/restic-station): see which computers
are backed up, which have failed and which have gone silent, for yourself and your family.

**This is an early version.** You can sign in, connect a computer, and see how its backups are doing.
A computer needs a version of Restic Station with the `connect` command.

- **Plan:** [the epic](https://github.com/bherila/restic-station/issues/245) lists every part, and each
  part has an issue there.
- **First version:** [connecting](https://github.com/bherila/restic-station/issues/246),
  [computers and activity](https://github.com/bherila/restic-station/issues/247),
  [alerts](https://github.com/bherila/restic-station/issues/248).

## What it will never do

- **Stand between a computer and its backups.** Computers keep backing up to their own storage when
  this server is down, and backup data never passes through it.
- **Run commands on a computer**, or delete backups without a yes on that computer.

## Run it

You need PHP 8.5, Composer, Node 22 and pnpm (`corepack enable`).

```sh
composer setup
php artisan serve
```

In a second terminal, for changes to the screens to show up at once:

```sh
pnpm run dev
```

## Sign-in

People sign in through [auth-manager](https://github.com/bherila/auth-manager), using
[auth-laravel](https://github.com/bherila/auth-laravel). There are two ways to have one. You can start
with the first and [move to the second](https://github.com/bherila/auth-manager/blob/main/docs/switching-modes.md)
later.

|  | Inside this app | An auth-manager of its own |
| --- | --- | --- |
| For | One household, or a first try | Several apps that share accounts |
| Address | `APP_URL` followed by `/auth` | A separate one |
| Setup | One command | By hand, there and here |

**Which is safer?** Inside this app, the console and the sign-in pages share one address. A script that
got into the console could then act as you on the sign-in pages too. Once this console can hold storage
keys and passwords, a separate address will be the safer choice.

### Inside this app

1. Set up mail in `.env`. People sign in with a code sent to their address, and that is also how
   auth-manager knows the address is theirs. With `MAIL_MAILER=log`, the codes are in
   `storage/logs/laravel.log`, which is enough for a first try.
2. Set `AUTH_MANAGER_EMBEDDED=true` in `.env`, and check `APP_URL`. It must start with `https://` and
   have no path. On your own computer, `http://localhost` works too, with `APP_ENV=local`. For
   `php artisan serve`, also set `PHP_CLI_SERVER_WORKERS=4`, because the app asks itself while it answers.
3. Run this as the user that the web server runs as. It asks for your name and email address, and makes
   you the first manager. It is safe to run again, for example after `APP_URL` changed.

   ```sh
   php artisan sign-in:install
   ```

4. Open the address in `APP_URL`, not another name for the same computer, and choose **Email me a
   sign-in code instead**. You can add a passkey or a password afterwards, at `/auth/settings`.

To add someone, open `/auth`, then **People** and **Add a person**, and tick this app under **Initial
application grants**.

On a server, also:

- Run both of these on every deploy, in this order, before the new version answers requests:

  ```sh
  php artisan migrate --force
  php artisan auth-manager:migrate --force
  ```

- If you set variables outside `.env`, as containers do, put the three lines from the setup command there.
  Those come before `.env`.
- Run `php artisan schedule:run` every minute, which removes expired sign-in data.
- Set `AUTH_MANAGER_EMBEDDED_KEYS_PATH` to a folder outside the app if a deploy replaces the app's
  folder. Without the keys nobody can sign in until you run the setup command again.
- Before anyone adds a passkey, choose `WEBAUTHN_RP_ID` if you may move to a separate address later.
  Passkeys only move along under the same parent domain, which the guide above explains.
- Make sure the server can reach itself at `APP_URL`.
- After you restore or reset the database, raise `AUTH_MANAGER_RECOVERY_EPOCH` in `.env` by one. It starts
  at 1. Until then, auth-manager won't confirm that anyone is still signed in, because someone you removed
  could be back. Everyone signs in again afterwards.

[auth-manager's guide](https://github.com/bherila/auth-manager/blob/main/docs/embedded-mode.md) has more
settings. The path `/auth` is fixed here.

### An auth-manager of its own

1. In auth-manager, register this app as a confidential client. The redirect address is your
   `APP_URL` followed by `/oauth/callback`.
2. There, give access to the people who may use it. Anyone auth-manager lets through gets an account
   here the first time they sign in.
3. Put the client's id and secret, and auth-manager's address, in `.env`.

auth-manager must have verified the person's email address. Without that, sign-in is refused.

### Both ways

When sign-in works, set `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=true`. Someone who loses access at
auth-manager then also loses their session here.

In production, also set `APP_ENV=production`, `APP_DEBUG=false` and `SESSION_SECURE_COOKIE=true`, and
serve it over HTTPS only.

## Connect a computer

Choose **Add a computer** and follow the steps there: the computer shows a code, you type it in here,
and someone at the computer says yes to you. The computer then reports its status by itself. It never
sends file names, folder names, repository addresses, passwords or log text.

Each person sees only the computers they connected. Disconnecting one ends its access at once and
keeps what it already reported.

The app reads `APP_URL` for the address it shows to computers. They connect over HTTPS only. Behind a
reverse proxy, let it pass the `Authorization` header on, and put its address in `TRUSTED_PROXIES`.
Otherwise all computers and people share one limit on how often they may try things.

## Check your changes

```sh
composer check
```

That runs the PHP and React tests, the type check, the format check, the API description check, a
scan for private data, and an audit of the PHP packages. CI runs the same, and repeats the PHP tests
on MariaDB.

[AGENTS.md](AGENTS.md) has the rules for changing the code.
