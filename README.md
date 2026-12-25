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

People sign in through an [auth-manager](https://github.com/bherila/auth-manager) instance, using
[auth-laravel](https://github.com/bherila/auth-laravel). This app stores no passwords.

1. In auth-manager, register this app as a confidential client. The redirect address is your
   `APP_URL` followed by `/oauth/callback`.
2. There, give access to the people who may use it. Anyone auth-manager lets through gets an account
   here the first time they sign in.
3. Put the client's id and secret, and auth-manager's address, in `.env`.
4. When sign-in works, set `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=true`. Someone who loses access at
   auth-manager then also loses their session here.

auth-manager must have verified the person's email address. Without that, sign-in is refused.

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
