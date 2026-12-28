# Restic Station web

A web console for [Restic Station](https://github.com/bherila/restic-station): see which computers
are backed up, which have failed and which have gone silent, for yourself and your family.

**This is an early version.** You can sign in, connect a computer, see how its backups are doing, and
get an email when something is wrong with them.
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
5. If you should also see everyone's computers in the console, [become its first manager](#people).

To add someone, [become the console's first manager](#people) and invite them under **People**. If you installed
sign-in before the console could invite people, run the setup command once more. You can also open `/auth`, then
**People** and **Add a person**, and tick this app under **Initial application grants**.

On a server, also:

- Run both of these on every deploy, in this order, before the new version answers requests:

  ```sh
  php artisan migrate --force
  php artisan auth-manager:migrate --force
  ```

- If you set variables outside `.env`, as containers do, put the three lines from the setup command there.
  Those come before `.env`.
- Run `php artisan schedule:run` every minute. Alerts and deleted accounts need it too, and here it also
  removes expired sign-in data.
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

Managers can also [invite people](#people) from the console, once auth-manager knows a key of it:

1. On the console's server, make a pair of keys for this alone. Only the web server's user may read the private one:

   ```sh
   (umask 077; openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out invitations-private.pem)
   openssl pkey -in invitations-private.pem -pubout -out invitations-public.pem
   ```

2. Copy the public one to auth-manager's server. There, set
   `AUTH_MANAGER_APPLICATION_INVITATIONS=restic-station` and
   `AUTH_MANAGER_APPLICATION_INVITATION_KEYS=restic-station|console|/path/to/invitations-public.pem`, with the key
   that you registered this app under in place of `restic-station`. Then run
   `php artisan auth-manager:application-invitations restic-station --allow-client-credentials`.
3. Here, set `BHERILA_AUTH_INVITATION_KEY_ID=console` and `BHERILA_AUTH_INVITATION_PRIVATE_KEY_PATH`.

auth-manager has to be able to send email, and decides who may invite.
[Its guide](https://github.com/bherila/auth-manager/blob/main/docs/application-invitations.md) says how.

### Both ways

When sign-in works, set `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=true`. Someone who loses access at
auth-manager then also loses their session here, usually within a minute. They get no emails either until
they have access again. Their computers stay connected and keep reporting, so nothing is missing then. While
auth-manager can't be reached, emails still go out.

**A deleted account** ends for good, whatever that setting says, within about five minutes. The scheduler
asks auth-manager for deleted accounts (see [Alerts](#alerts) for how to run it). The person is signed out,
their computers are disconnected and no emails go out. Backups on those computers go on, but nobody watches
them here any more. This console forgets the person's name and address, and keeps the history of their
computers, which nobody can open. A manager can remove it under **People**. The names of those computers stay in
the log of changes. Someone who gets a new account later starts anew and connects their computers again.

In production, also set `APP_ENV=production`, `APP_DEBUG=false` and `SESSION_SECURE_COOKIE=true`, and
serve it over HTTPS only.

## Connect a computer

Choose **Add a computer** and follow the steps there: the computer shows a code, you type it in here,
and someone at the computer says yes to you. The computer then reports its status by itself. It never
sends file names, repository addresses, passwords or log text, and folder names only if it takes
[changes from here](#change-settings).

A computer belongs to the person who connected it. [Others see it](#people) only if they are a manager or look after
that person. Disconnecting one ends its access at once and keeps the history of its backups.

The app reads `APP_URL` for the address it shows to computers. They connect over HTTPS only. Behind a
reverse proxy, let it pass the `Authorization` header on, and put its address in `TRUSTED_PROXIES`.
Otherwise all computers and people share one limit on how often they may try things.

## Change settings

A computer can take changes of its settings from here. That is off until someone at the computer allows it there:

```sh
restic-station-helper remote-changes allow
```

Then everyone who sees the computer can ask, on its page, for another name of a backup set, other folders, another
schedule, or other numbers of backups to keep. Nothing else can be changed from here.

The computer picks a change up at its next contact and has the last word. It checks the change by its own rules, and
refuses it if the settings were changed there meanwhile. It applies a new name, a new schedule and keeping more
backups by itself. For other folders, for keeping fewer backups, or for backing up more often while older backups are
deleted, someone at the computer has to say yes first, because then backups are deleted for good, or sooner. The same
goes for another new schedule within a day. Its page here says what became of a change, and an open one can be taken
back there. A change also ends when whoever asked for it may no longer see the computer.

`restic-station-helper remote-changes stop` on the computer ends it. The computer then no longer sends the names of its
folders either, the ones that are known here are forgotten, and open changes are refused.

## People

Under **People**, everyone sees who can see their computers, and what those people can do. There are three roles:

- **Uses their own computers**, like everyone at first.
- **Looks after others** also sees the computers of the people a manager chose, and can ask for other
  [settings](#change-settings) there. They can't disconnect them.
- **Manager** sees everyone's computers, can ask for other settings there, can disconnect and remove them, invites
  people, and decides who can see what.

Nobody can open files, delete backups or run anything on a computer from here, whatever their role.
Emails about a computer go only to its owner, who alone decides when.

These roles belong to the console. auth-manager only decides who may sign in, and being a manager there is something
else. So the first manager here is chosen on the server, once that person has signed in:

```sh
php artisan people:manager alex@example.com
```

Without an address, it lists the managers. The console never lets the last one stop. If that person's account is
deleted at auth-manager, or they can't sign in any more, use the same command again for someone else.

**Inviting someone** also happens there. auth-manager sends the email, checks that the address is theirs, and lets
them in. The console shows the link once, in case the email doesn't arrive. Whoever opens it can only join with that
address. Someone new sees only their own computers, until a manager gives them a role. An address that nobody used is
forgotten a month after its link expired.

**Removing a computer** forgets it and its history here. A manager can do that once it is disconnected, on its page.
Its backups stay where they are.

Someone who is looked after can end that under **People**. Everything about roles, everyone who joined, every
computer that was connected, disconnected or removed, and every change of settings that someone asked for, is
listed there under **Changes**. A deleted account is one line, which stands for its roles and all its computers.
Managers see all of it, and others see what concerns them or the people they look after.

## Light and dark

Every page follows the device, or the choice made on auth-manager's pages when they share this site or its
theme cookie. `public/theme.js` sets it before the page is drawn. Without JavaScript, pages are light.
Screens name a colour by what it is for, such as `bg-card` or `text-ui-alert`. The values for both themes
are in `bwh-ui` and `resources/css/app.css`, so a new screen needs nothing more. Tailwind's own colours,
such as `bg-white`, are switched off.

## The list of computers

Each backup set shows how it is doing now and how its last 14 days went, by the same rules as on the page of
one computer.

A computer comes first, under **Needs attention**, exactly when its card says that something is wrong now:
no good last backup of a set, a copy that didn't go well, a check that found errors, an overdue backup or
copy, a problem that the computer itself reports, or silence. This doesn't depend on what someone gets
emails about, and unlike an email it waits neither for a second failure nor for days of silence. A bad day
among the last 14 doesn't count, and a computer that someone disconnected never comes first.

## The page of one computer

Each name under **Computers** leads to a page with that computer's backup sets: the schedule, when the next
backup is due, how the last 14 days went, and for each destination the last good backup or copy and the
last check. The computer can be disconnected there.

A day counts as backed up when at least one backup went well, and "didn't go well" when there were only
others. A day without any says "no backup", or "not heard from" when the computer hasn't reported since or
couldn't read its own history, so that silence never looks like an answer. Days begin at midnight where
the reader is.

## Activity

**Activity** lists what someone's computers did, newest first: every backup, copy, check and cleanup, how
it ended, and never file names. It can show one computer, or only what was or wasn't good. A skipped run
and a word this version doesn't know count as not good.

History stays when a computer is disconnected, or when its backup set or destination is gone. Their names
stay too, except in what arrived before this screen existed. A run dated later than it arrived, from a
clock that was ahead, is listed where it arrived.

A computer that is disconnected and connected again goes on with its own history, under **Computers** and here.
The console knows it by what it sends first: its whole history once more. If that isn't exactly what was known,
for example because the computer's history was deleted, both stay listed. If the computer couldn't reach the
console when you disconnected it, disconnect it here too before you connect it again.

## Alerts

Someone gets an email when, on one of their computers:

- a backup, or its copy to another destination, fails twice in a row,
- a computer keeps reporting a missed backup or a mirror stays offline through repeated scheduled backups,
- there was no contact for 3 days longer than the computer said there would be, or
- a check finds errors in a repository.

They get one email when a problem starts and one when it's solved. A problem that no longer applies,
for example because the backup set is gone, ends without an email. Each person chooses under **Alerts**
what to hear about and how long a computer may be silent, also for a single computer.

The Computers page marks a report stale as soon as the promised contact is missed (after a day if
no time was promised). The email delay does not extend the life of that report. A report that omits
sets or destinations cannot retire their alerts. A report at a known limit (200 sets, 50 destinations,
or the older 10-destination fallback for oversized reports) counts as partial unless it explicitly
confirms the list is complete.

The backup email choice includes overdue work. The computer must keep reporting on time for at least
two hours while the work is missing. A backup needs a missed due time or the computer's explicit
first-backup warning. A mirror needs reports of two different successful scheduled primary backups
while it is unreachable. A fresh contact or a changed due date alone cannot produce a recovery email.
A new successful backup or copy at that destination can.

Missing schedules, partial reports, pending history and clocks more than ten minutes out prevent
new overdue alerts. The server cannot infer that an older computer has missed its first backup if it
reports neither a due time nor a first-backup warning.

Once a backup or copy counts as overdue, the Computers page shows it until it succeeds or nothing is due any
more. A failed attempt moves a backup's due time, and then the page shows the failure instead. A gap in
contact or one of those reports doesn't end it. The mark is left out while the backup set is running, and
while the computer is silent, which the page shows instead. Someone who isn't told yet, for example because
they turn these emails on later, gets the email at the next full report.

On the server:

1. Set the `MAIL_` settings in `.env`, then use **Send a test email** under **Alerts**. With
   `MAIL_MAILER=log` no alerts go out.
2. Run the scheduler every minute, for example with cron:

   ```sh
   * * * * * cd /path/to/this/app && php artisan schedule:run >> /dev/null 2>&1
   ```

3. **Have a service on another server open `/health` every few minutes, and tell you when the answer isn't
   200.** Nobody gets an alert when this server or its scheduler stops, so something else has to notice.
   `/health` answers 200 only when the console looked for problems in the last 40 minutes, has mail
   settings, and no email has been waiting for more than an hour. Those of people who have no access
   now don't count. Otherwise it answers 503. It says nothing else, and needs no sign-in.

When emails to someone can't be sent, `php artisan alerts:mute` lists them, and the reason is in
`storage/logs`. If their mailbox is gone, `php artisan alerts:mute alex@example.com` turns their alerts off.
Otherwise `/health` keeps failing.

After a break of more than an hour, computers get some time to report before they count as silent, up to
a day after a long break, because they may have tried while the server was away. So a server that runs only a few hours a day may never notice
silence.

## Check your changes

```sh
composer check
```

That runs the PHP and React tests, the type check, the format check, the API description check, a
scan for private data, and an audit of the PHP packages. CI runs the same, and repeats the PHP tests
on MariaDB. It also opens the main screens in a browser, on narrow windows, in both themes and with the keyboard:

```sh
pnpm exec playwright install --only-shell chromium
pnpm run build && pnpm run test:layout
```

[AGENTS.md](AGENTS.md) has the rules for changing the code.
