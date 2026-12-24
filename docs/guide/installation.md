# Installation

Creating a site with Kami, checking its environment and installing Kami on it. Deploying it is in [Deployment](deployment.md), adding Kami to an application you already have in [Existing application](existing-application.md).

## Requirements

Kami runs on PHP 8.5 or later, on the command line and on the web. On shared hosting the two often run different PHP builds, so check both.

PHP extensions:

- **Required:** ctype, dom, fileinfo, filter, hash, iconv, intl, json, libxml, mbstring, openssl, pcre, session, tokenizer, xmlreader, xmlwriter, zip, and the PDO driver of your database (`pdo_sqlite`, `pdo_mysql` or `pdo_pgsql`).
- **Recommended:** gd or imagick. Kami runs without either, but will need one to resize images.

### Writable directories

The user PHP runs as must be able to write to `storage/` and `bootstrap/cache/`. Kami keeps its own files under `storage/framework/kami/`, which carries its own `.gitignore` so git never sees them.

### Database

Kami supports SQLite, MySQL 8.4, MariaDB 10.11 and PostgreSQL 15 or later. The connection comes from the `DB_*` settings in `.env`. Keep `DB_PASSWORD` in single quotes (`DB_PASSWORD='...'`): unquoted, a `#` in the password starts a comment and cuts it short, and the database refuses the connection. Single quotes keep every other character as it is; a password holding `'` needs replacing. Once `php artisan optimize` (or `config:cache`) has run, the configuration is cached and an edit to `.env` changes nothing until it is cached again.

On SQLite, the database file need not exist: `kami:install` creates it, as on a first deploy from git where `database.sqlite` is ignored. Its directory must exist and be writable by the user PHP runs as.

Then set how it handles two writes at once, on the `sqlite` connection of `config/database.php`:

```php
'busy_timeout' => 5000,
'transaction_mode' => 'IMMEDIATE',
```

With Laravel's defaults, one of two editors saving at the same moment can get an error, `database is locked`: SQLite refuses a transaction that reads, then writes after another one did. With `IMMEDIATE`, a transaction takes the write lock as it begins, so the second save waits for the first. `busy_timeout` bounds that wait, in milliseconds; left at `null`, it is 60 seconds, during which the save holds a PHP process. Both apply to every transaction of your application on that connection, so keep slow work, such as a call to another service, out of them. `kami:doctor` warns about a SQLite file without them. MySQL, MariaDB and PostgreSQL need neither.

## Creating a site

A new site starts from the starter kit, a Laravel application already wired for Kami. On your machine, with PHP, Composer, Node and the [Laravel installer](https://laravel.com/docs/13.x/installation):

```bash
laravel new site --using=psyao/kami-starter
cd site
php artisan kami:install
```

`kami:install` asks for the first administrator ([The first User](#the-first-user)). The site then has:

- an admin at `/admin`, whose panel carries `KamiPlugin`, the local avatar provider and Kami's admin security headers, and lets in only Users holding a Kami Role ([Users and roles](users-and-roles.md#panel-access));
- three example types in `app/Content`, with their tables' migrations and views ([Content types](content-types.md)): a `Home` Singleton at `/`, a `Page` with a `body` Field and `tags`, and the `Tag` Taxonomy;
- a home page answering 404 until it is published: publish it in the admin, or run `php artisan db:seed --class=DemoSeeder`, which writes a demo through `SaveEntry` (`composer setup` runs it);
- two Locales, French by default and English: a Page published in both answers at `/about` and `/en/about` ([Multilingual](multilingual.md));
- a minimal accessible layout, built by Vite and Tailwind, with no JavaScript, no web font and nothing inline, as Kami's front policy requires ([Security](security.md)).

Served locally over plain `http`, that layout renders unstyled: serve the site over HTTPS ([Local development over HTTP](security.md#local-development-over-http)).

The site owns the starter kit's code from then on: Kami's updates come with `composer update psyao/kami`, never from the starter kit.

Accept Laravel Boost when the installer offers it: the starter kit's `boost.json` selects Kami's guideline and `kami-development` skill, and Filament's skill, so the site's coding agent knows Kami. Declined, `php artisan boost:install` sets it up later.

### When Composer refuses openspout

Since 23 December 2026, `composer update`, `composer require` and any new install may stop on the security advisory `PKSA-fzw3-cjhk-3239`: `openspout/openspout`, which Filament 5 requires, has no fixed version Filament accepts yet ([#747](https://github.com/psyao/kami/issues/747)). An existing `composer.lock` still installs, so a deploy is not affected.

The advisory is about reading: a crafted ODS or XLSX file exhausts the memory of the PHP process that opens it. Kami opens none, and Filament uses openspout only to write its exports. When your own code and your other packages open none with openspout either, ignore this one advisory in the site's `composer.json`, with Composer 2.10 or later:

```bash
composer config --json --merge policy.advisories.ignore-id '{"PKSA-fzw3-cjhk-3239": "No spreadsheet is read here: psyao/kami#747"}'
```

`composer audit` keeps listing it, as ignored, and every other advisory still blocks. When a newer Composer wrote the lock file, Composer 2.10 on the host may warn on `composer install` that it is not up to date with `composer.json`: the versions installed are still the lock's. A site that opens spreadsheets from people it does not trust stops doing so before it ignores this. The starter kit carries the line: remove it if your site reads such files. Remove it too once Filament accepts a fixed version, which `UPGRADING.md` will say:

```bash
composer config --unset policy.advisories.ignore-id.PKSA-fzw3-cjhk-3239
```

### The first User

On a site where no User may manage Users yet, `kami:install` ends by creating the first administrator, who can sign in to the admin at `/admin`. In a terminal it asks for the email, the name and the password; the password is checked against your application's `Password::defaults()`. The email and the name can come as options instead:

```bash
php artisan kami:install --email=ada@example.com --name=Ada
```

The password is never an option, so it stays out of the shell history and the process list. Without a terminal (`--no-interaction`, a deploy script, CI), `kami:install` fails, naming what to pass, when the email or the name is missing. It creates the User without a password anyone knows and prints a one-time link to set it:

```bash
php artisan kami:install --no-interaction --email=ada@example.com --name=Ada
```

The link opens the admin's password reset page, where the new administrator chooses their password. It works once and expires after `expire` minutes of your password broker in `config/auth.php` (60 by default); when it has expired, the "Forgot password?" link on the sign-in page sends a new one by email. It is built on `APP_URL`, so set that to the site's address first. The panel needs a password reset (`->passwordReset()` in its provider, which the starter kit has): without one, `kami:install` fails before creating the User and says so.

The link sits in the command's output, where anyone reading a CI log could use it before the administrator does. Where that matters, give the password in the `KAMI_ADMIN_PASSWORD` environment variable instead, and no link is printed. Set it in the process's environment, from a CI secret or in your shell without echoing it, never in `.env`, which is no longer read once the configuration is cached:

```bash
read -rs KAMI_ADMIN_PASSWORD && export KAMI_ADMIN_PASSWORD
php artisan kami:install --no-interaction --email=ada@example.com --name=Ada
unset KAMI_ADMIN_PASSWORD
```

The new User gets the `administrator` Role ([Users and roles](users-and-roles.md#the-first-administrator)).

An email that belongs to an existing User gives that User the `administrator` Role instead. They keep their password, name and other Roles: no password is asked for, and `--name` and `KAMI_ADMIN_PASSWORD` are ignored. In a terminal, `kami:install` shows the User's email and name and asks for confirmation, defaulting to no, because no password proves who they are; refusing returns to the email prompt, or fails when the email came from `--email`. Without a terminal, `--email` is the consent and the output says that an existing User became an administrator.

The email is compared case-insensitively on every database, for ASCII letters: `Grace@example.com` finds `grace@example.com`, and the output shows the address as stored. When several Users hold spellings of the same address, which SQLite and PostgreSQL allow, `kami:install` lists them and fails, granting and creating nothing: fix the duplicates in your users table, then run it again. A new User's email is stored as typed. Sign-in stays your application's: Kami normalises neither your data nor it, so on SQLite and PostgreSQL the email must be typed as stored to sign in.

Once a User holds a Role that grants `kami.users.manage`, the step does nothing, and later deploys need neither the options nor the variable. From then on, `kami:install` ignores `--email` and `--name`, with a warning: give another User a Role from the Users screen, or with [`kami:user:grant`](users-and-roles.md#from-the-command-line).

## Checking the environment

```bash
php artisan kami:doctor
```

`kami:doctor` lists every problem it finds with its severity, the fix and the section of this guide that explains it:

- an **error** means the site cannot run: the command exits with 1;
- a **warning** means a doubtful setting: the command exits with 0, unless you pass `--strict`, which fails on warnings too;
- an **information** is worth knowing and never fails the command.

It checks the PHP it runs under: on shared hosting, that is the command line's, which may differ from the web's. It also reads the web's PHP as the last visit or tick URL saw it ([Deployment](deployment.md#the-web-php)), and the scheduler's state ([Scheduler](scheduler.md#checking-the-scheduler)).

Run it after any change to the environment, and with `--strict` in your CI if warnings should fail it. Each run writes its result to `storage/framework/kami/doctor.json`, which the admin dashboard's **Needs attention** widget shows to Users holding `kami.health.view`. The widget runs no check itself: run the command again after a fix, or after a deploy, to update it.

## Installing and deploying

The starter kit's panel already carries the lines below. In another application, add Kami to your own Filament panel, in its panel provider:

```php
use Psyao\Kami\Admin\KamiPlugin;

->plugin(KamiPlugin::make())
```

Filament's default avatars send the initials of your Users to `ui-avatars.com`. `InitialsAvatarProvider` draws them on your server instead. Set it on the same panel:

```php
use Psyao\Kami\Admin\InitialsAvatarProvider;

->defaultAvatarProvider(InitialsAvatarProvider::class)
```

`KamiPlugin` does not set it for you: it changes nothing panel-wide, so another plugin or your own provider stays your choice. `kami:doctor` warns about a panel carrying `KamiPlugin` that keeps Filament's default.

Add Kami's admin security headers at the end of the panel's `->middleware([...])`, and Kami's front headers to your own pages, as [Security](security.md) shows:

```php
'kami.security-headers:admin',
```

Then run, on the first install and on every deploy:

```bash
php artisan kami:install --no-interaction
```

There is no separate upgrade command: `kami:install` is safe to run again and changes nothing when the site is up to date. It needs no terminal, so it runs as is in a deploy script or CI; only the first install without one needs the administrator's details ([The first User](#the-first-user)). On shared hosting, run it over SSH or from your deploy script: it needs no cron, worker or Node, only the command-line PHP that `kami:doctor` checks. In order, it:

1. stops on any error `kami:doctor` reports about the environment, before touching the database (warnings do not stop it: run `kami:doctor` to see them);
2. stops while no panel carries `KamiPlugin`, printing the `KamiPlugin` lines above;
3. runs the migrations (`migrate --force`);
4. publishes Filament's assets to `public/`, so the server needs no Node;
5. links `public/media` to the Conversions and writes its `.htaccess` ([Hosting](hosting.md#conversions));
6. syncs Paths with the declarations, and stops on a Path clash ([After a deploy](routing-and-rendering.md#after-a-deploy));
7. creates the first administrator, or gives an existing User the Role, while no User may manage Users ([The first User](#the-first-user)).

It exits with 1 when any step fails, so the deploy fails with it. `kami:install` never writes to your application's files: it only adds Filament's assets and the `public/media` link under `public/`. On a server, `php artisan optimize` follows it ([Deployment](deployment.md#later-deploys)).
