# Development

Working on Kami itself. `composer.json` scripts and `lefthook.yml` hold the everyday commands.

## Harness

Kami is tested inside [Testbench](https://packages.tools/testbench): a Laravel skeleton in `vendor/orchestra/`, booted with Kami's provider through package discovery, as on a real site. The Workbench (`workbench/`, wired by `testbench.yaml`) adds what a site would: an `AdminPanelProvider` carrying `KamiPlugin`, and a `config/kami.php` with two Sites and two Locales, so no test assumes a single one. Tests run with the host's time zone set to `Europe/Zurich`, as on Infomaniak, and Eloquent in strict mode.

`composer install` also links every Boost skill found in `vendor/` and Kami's own (`resources/boost/skills/`) into `.claude/skills/`, git-ignored, for a coding agent working on Kami. It also renders `laravel/boost`'s `laravel-best-practices` and `testing-best-practices` there. Boost is a development dependency for those skills alone, kept out of package discovery so that it adds nothing to Workbench's pages.

## Workbench Site

```bash
composer serve
```

Rebuilds the database from nothing, so switching branches is safe, seeds it through `workbench/database/seeders/DatabaseSeeder.php`, publishes Filament's assets and serves the Site at <http://localhost:8000>, the front included. `vendor/bin/testbench serve --host=localhost` serves it again and keeps the database; `composer build` only rebuilds.

| Account | Password | Role |
| --- | --- | --- |
| `admin@example.test` | `password` | `administrator` |
| `editor@example.test` | `password` | `editor`: may view, create and update Entries, not publish them |

The seeder writes through `SaveEntry` (ADR 0011) about ten Entries, one per state: Published in both Locales, Published in `fr` and Draft in `en`, Scheduled, Draft, a blank `en` Field showing Fallback, an untranslatable `Label`, a `Project` with its tabs, conditions, Repeater and Group. The database is a SQLite file in Testbench's skeleton, which no test suite uses: the suites take `testing` from `phpunit.xml.dist`, or the engine from CI's environment.

## Suites

| Suite | Directory | Boots | Runs |
| --- | --- | --- | --- |
| `Kami` | `tests/Kami/` | Testbench with the Workbench | `composer test`, pre-push, every CI job but Browser and Smoke |
| `Install` | `tests/Install/` | Testbench without the Workbench, so no panel carries Kami until a test adds it | `composer test`, pre-push, the Coverage job (serial, without coverage) |
| `Browser` | `tests/Browser/` | The Workbench in Chromium through Playwright | CI; locally as `CLAUDE.md` says, and before a push that changes a Workbench view or component |
| `Volume` | `tests/Volume/` | The Workbench on 30,000 generated Entries and 50,000 Media in nested folders, with no file on disk, one Entry holding 718 of them, on a database that outlives one test (not the default in-memory SQLite) | Every pull request and nightly (`volume.yml`); locally `composer test:volume`, on a temporary SQLite file (bare `pest --testsuite=Volume` takes the in-memory default and fails on "no such table", #674) |

The suites take another engine from the environment, as CI does. `tests/engine.sh` starts CI's image of one in Docker (`mysql:8.4` on 53306, `mariadb:10.11` on 53307, `postgres:15` on 55432), waits for its health check and runs the `Kami` suite, a named suite or any command with the engine's `DB_*` set; the container stays up for the next run, `docker stop kami-<engine>` removes it. Herd's own MySQL is 9.4, not CI's version.

```bash
tests/engine.sh pgsql
tests/engine.sh mysql Volume --filter=listing
tests/engine.sh mariadb composer test:lowest
```

`composer test:lowest` mirrors CI's Lowest job on SQLite: `tests/lowest.sh` copies the files git knows, and only them, to `$TMPDIR/kami-lowest`, resolves `--prefer-lowest` there and runs the `Kami` suite serially under `tests/infomaniak.ini`; `tests/engine.sh mariadb composer test:lowest` is the job exactly. `composer test:infomaniak` runs the same suite under the ini on the checkout's own dependencies. Both load `tests/without-home.php` first: Pest 5.4 and later start a `git` process at boot when `HOME` is set, which the ini forbids (#743).

Each test process has a directory of its own in the system's temporary folder, which holds its `storage/` and what `temporaryPath()` names, and deletes it when it ends. `Kami` runs can therefore go side by side in one checkout, each on an engine of its own (two on the same one would share its databases, SQLite in memory excepted). `Install` and `Browser` run one at a time, as they publish into the skeleton's shared `public/`. Within a process, tests share `storage/`: one that needs it empty, as with the page cache on, calls `useStoragePath(temporaryPath())`.

`tests/Pest.php` maps each directory to its test case: a new suite directory needs a line there and in `phpunit.xml.dist`. `composer test:coverage` runs the `Kami` suite in parallel with coverage; it needs pcov or Xdebug and fails under 90 % of `src/` outside `Admin`. The `Install` suite does not count towards it.

## Guide examples

A PHP example in `docs/guide/` that can run is marked, on the line right before its fence, and `GuideExamplesTest` runs it in the `Kami` suite against the Workbench Site, on a fresh database. A guide that adds or changes an example marks it in the same pull request, so a wrong example fails in the pull request that writes it (#618). The marker is an HTML comment, which GitHub and the Boost resources do not show:

````markdown
<!-- kami:example -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Entry;

Entry::query()->ofType(Article::class)->get();
```
````

- **As written.** The example runs with its own `use` lines: a marked example names every class it uses, so a reader can copy it whole. Its `App\` classes read as the Workbench's (`App\Content\Article` is `Workbench\App\Content\Article`), or as `tests/Fixtures/Guide`'s where the Workbench has none, such as `App\Content\Product`. Each example runs in a namespace of its own, which replaces its `namespace` line, so two guides may both declare a `Post`.
- **A setup.** `<!-- kami:example article -->` names a setup in `GuideExamplesTest`, which gives the example its variables (`$entry`, `$request`…) and may exercise what it declares: `velox` runs the importer `imports.md` declares, as a deploy would. Without one, a declared class is only declared, checking its syntax, its parent and its interfaces. A new setup goes next to the others, with a line saying what it gives.
- **On failure.** The test names the example by guide and fence line, `content-types.md:9 fails: …`, and a marker anywhere but right before a ```` ```php ```` fence fails the same way. A fatal error, such as a class leaving an abstract method out, stops the run and names the example in its namespace (`Example12_forms_md_261`).
- **Left unmarked.** A fragment that is not PHP on its own (a `config/kami.php` key, a `lang/` file, a Field ending in a comma to go in `fields()`, a chained `->plugin(…)` call, a method body, a class with `// …` in place of a method it needs), an example needing a server or another request (`public/index.php`, a Pest test), a piece of the admin built outside its Filament page (a schema, an action, a column), a site class with no Workbench or fixture counterpart (`HandleInertiaRequests`, `ContactController`, a model of the site's), an example the Workbench Site cannot satisfy (a Field it does not declare, a type already translatable to make translatable), and an example that declares a type and uses it at once, which needs it in `kami.types` first.

`tests/Kami/FormsTest.php` and `FrontStacksTest.php` test the Forms guide's own Livewire component through `registerGuideContact()` in `tests/Pest.php`, with the view the guide leaves to the site from `tests/Fixtures/livewire/`: no test keeps a copy of a guide's code.

## Git hooks

`composer install` installs lefthook's hooks once the checkout is a Git repository, outside GitHub Actions; gitleaks comes from Homebrew (`brew install gitleaks`).

- **pre-commit**, on staged files, in order: gitleaks, then Rector on `config/`, `src/` and `workbench/app/`, then Pint. Rector and Pint stage what they fix.
- **pre-push**, on the whole project: what `composer analyse` (Larastan at level `max`, no baseline) and `composer test` run, then the [breaking-change gate](#public-surface) against `origin/main`, and the `Volume` suite when the Workbench seeder or the suite changed. It calls the `vendor/bin` tools those scripts wrap, so a push needs no `composer` on the `PATH`, only `php` (#607).

Larastan registers Kami's provider itself (`tests/larastan-bootstrap.php`, a `bootstrapFiles` entry of `phpstan.neon.dist`), so `composer analyse` and CI's Static job both know its `kami::` views, whatever the package manifest holds. The manifest lists Kami only when Testbench's CLI wrote it with the skeleton's `vendor` symlink already there: the CLI deletes a symlink it created, and Larastan, creating it again, rebuilds the manifest without Kami (#543).

## CI

`tests.yml` runs on every pull request and nightly on `main`, each job independent of the others:

| Job | Database | Checks |
| --- | --- | --- |
| Lowest | MariaDB 10.11 | The [Dependency floors](#dependency-updates), then the `Kami` suite at the PHP floor with the lowest dependencies, under `tests/infomaniak.ini` (Infomaniak's web `disable_functions` and limits), serial |
| Static | SQLite | Pint, Larastan, Rector, gitleaks on the whole history, `composer audit`, zizmor on the workflows, the [licences](#licences) of runtime dependencies, the [archive's contents](#distribution-archive), the [reference and breaking-change gate](#public-surface); not on a pull request, [Filament's French](#filaments-french) |
| Coverage | SQLite | `Kami` suite in parallel with coverage of at least 90 % of the core, then the `Install` suite, serial |
| PostgreSQL 15 | PostgreSQL | `Kami` suite |
| MySQL 8.4 | MySQL | `Kami` suite |
| Browser | SQLite | `Browser` suite in Chromium |
| Smoke | MariaDB 10.11 | The [shared-hosting smoke](#shared-hosting-smoke) |

Static's and Coverage's steps all run once the setup succeeded, so one push reports every failure. No step retries a failing test. `volume.yml` runs the `Volume` suite on MariaDB, MySQL, PostgreSQL and SQLite on every pull request and nightly on `main`, in two to three minutes per engine, printing each measure's duration and peak memory in its log. It asserts plans, query counts and, for what the admin and a page do with 50,000 Media and for a type's first reorder, half of Infomaniak's web limits (30 s, 320 MB); `kami:media:warm`, `kami:media:prune` and the sitemap are held to the memory alone. Most other times are only reported, as a shared runner varies (#454). `release.yml` runs [release-please](#releases) on every push to `main`.

### Filament's French

A Filament release can add a line without its French, which a French admin then reads in English. `tests/filament-french.php` compares every translation group the Filament packages ship with its French one. It runs in the Static job nightly and when the workflow is started by hand, never on a push or a pull request: a gap upstream blocks no unrelated work (#706). The `Kami` suite tests the script on fixtures only. Locally, on the Filament installed in `vendor/`, so after `composer update`:

```bash
composer test:french
```

It names each French file with the keys it lacks, and says when the file itself is missing:

```
tables/resources/lang/fr/table.php: column_manager.actions.reorder.label, summary.heading
```

When it is red, open a `needs-triage` issue with those lines. The fix belongs in Filament, and the run turns green with the release that brings it. Kami ships a French line of its own only when its admin shows the English one, and drops it once Filament has it. "No English translation group" means Filament has moved its files: update the script's path. The check reads keys, not wording: a French file holding an English text passes.

### Dependency updates

Kami ships no `composer.lock`: every run resolves afresh, the newest versions on pull requests and nightly on `main`, the lowest under the Lowest job ([ADR 0041](adr/0041-dependencies-move-for-a-reason-bots-only-outside-composer.md)). A nightly run turned red by a new upstream release is fixed by hand in a `fix:` pull request, [Filament's French](#filaments-french) excepted.

`composer.json`'s runtime constraints are Dependency floors, and one moves for a reason only: an advisory on every version below the new floor, an API or fix Kami needs, or a floor that no longer resolves. Its commit and `docs/architecture.md` § Supported platforms name the reason. Composer skips a version under an advisory, so `tests/floors.php`, run by the Lowest job and `composer test:lowest`, fails when a requirement resolves above its floor:

```
laravel/framework: the Dependency floor ^13.32 resolved to 13.46.0.0, not 13.32.0.0. Composer skips a version under an advisory: raise the floor in composer.json (ADR 0041).
```

Raise the floor to the version it names, after reading why it was skipped (`composer audit`, or the requirement that holds it up with `composer why`), and add the `UPGRADING.md` line.

Dependabot (`.github/dependabot.yml`) opens a pull request each month for npm and one for Actions, minors and patches grouped, each major on its own, 7 days after a release. Merge it by hand once the matrix is green, with any fix it needs in the same pull request. It never touches Composer. Playwright stays pinned to the starter kit's exact version; Dependabot proposes only its security updates and its majors until pestphp/pest-plugin-browser#350 is released.

### Licences

Every runtime dependency, direct or not, must offer one of MIT, BSD-2-Clause, BSD-3-Clause, Apache-2.0 or ISC (ADR 0034). Another licence fails the Static job until an ADR admits it and the step's list gains it. Development dependencies do not ship and are not checked.

### Distribution archive

Composer installs Kami from `git archive`, which leaves out what `.gitattributes` marks `export-ignore`: tests, the Workbench, CI, tool configs and the design material. It ships the runtime, `docs/guide/`, `docs/reference/`, `docs/adr/`, and `pint.json` and `rector-set.php`, which the starter kit extends from `vendor/`. The Static job compares the archive's top-level entries with the list in its step, so a new top-level file fails CI until it is either export-ignored or added there. To see the archive of your last commit:

```bash
git archive HEAD | tar -t
```

## Migrations

From 0.9.0, the first release a site runs in production on, Kami's `database/migrations` are append-only ([ADR 0035](adr/0035-package-migrations-append-only-squashed-only-in-a-major.md)): a schema change is a new migration, never an edit to a shipped one. A shipped one changes only when a removed or deprecated API requires it and its schema stays identical on every engine, with the proof in the pull request. `database/migrations.sha256` lists each migration with its SHA-256, and `tests/Kami/MigrationsTest.php` fails when a listed file changes or disappears, or when a migration is missing from the list. A new migration appends its line:

```bash
shasum -a 256 database/migrations/<file>.php >> database/migrations.sha256
```

The same test fails when a migration mentions `Models\`: a migration uses the query builder only, since it runs against the schema of its day, not today's model (ADR 0026).

## Public surface

`tests/Kami/PublicSurfaceTest.php` writes one sorted line for everything a site can call or name (ADR 0010) and compares it with its snapshot, `tests/.pest/snapshots/Kami/PublicSurfaceTest/it_snapshots_the_public_surface.snap`:

- classes outside `Internal`: kind, modifiers, parent and interfaces, then the members they declare themselves, with full signatures: public methods, properties and constants (protected ones too on a class that is not `final`), enum cases. A member marked `@internal` is left out;
- `kami:*` commands, read from Kami's command classes rather than from Artisan, with their arguments and options;
- the default keys of `config/kami.php`;
- the `kami` middleware group and Kami's middleware aliases;
- the named routes `Kami::routes()` registers, with their methods and addresses;
- the names of the `kami_` tables, read from the migrations;
- `x-kami::` components, with their props, and the views of Kami's Blocks, with the data they receive;
- `kami.*` Permissions, a Content Type's as a pattern.

The head of `UPGRADING.md` states the whole public contract, which also covers names no code lists, such as the `kami-*` classes and the Audit event names. A new kind of line in the snapshot is named there too.

The same reflection generates `docs/reference/` (`api.md`, `commands.md`, `components.md`, `config.md`, `events.md`, `middleware.md`, `permissions.md`, `routes.md`, `tables.md`): signatures plus the first line of each PHPDoc or description. Event classes, in a `Psyao\Kami\<Module>\Events` namespace, go to `events.md` rather than `api.md`.

After a change to the public surface:

```bash
vendor/bin/pest tests/Kami/PublicSurfaceTest.php --update-snapshots
```

```bash
composer reference
```

then review both diffs and commit them with the change. `composer reference` runs the same test with `KAMI_REFERENCE=write`; without it, the test fails when a committed page is stale.

The Static job checks both:

- **Reference** runs `composer reference` and fails if `docs/reference/` then differs from the commit.
- **Breaking changes** runs `tests/breaking-changes.php` and fails when the pull request removes or changes a snapshot line that the last release tag holds, unless its title is marked `!` or one of its commits carries a `BREAKING CHANGE:` footer. Added lines pass, and so does a change to a line added since the last tag, which no released site can rely on. Those are the two places release-please reads after the squash merge: a `!` on a commit's subject alone is lost. Editing the title does not rerun the job: push again. Pre-push runs the same script, which knows no title there: a commit subject marked `!` stands in for it, and the pull request's title still needs its `!`.

## Shared-hosting smoke

The CI's Smoke job installs a site from [`psyao/kami-starter`](https://github.com/psyao/kami-starter) with your checkout of Kami on a simulated Infomaniak host, then checks it over HTTP ([test strategy](https://github.com/psyao/kami/issues/29#issuecomment-6425423526), decision 4). It takes the starter kit's `next` branch, which requires Kami's `dev-main` and carries the milestone's starter changes until the release merges it into `main` ([ADR 0039](adr/0039-starter-kit-next-branch-requires-kami-dev-main.md)), so a starter kit change that breaks Kami fails the next pull request here. The starter kit's own pull requests into `next` run this same Smoke on their branch, so such a change fails there first. `STARTER_VERSION=dev-main` runs it on the `main` that `laravel new` installs, and `STARTER_VERSION=dev-<branch>` on any other starter kit branch; `STARTER_REPOSITORY`, a Composer repository as JSON, reads that branch from somewhere other than Packagist. To run it locally, with Docker running:

```bash
tests/Smoke/run.sh
```

After the install it builds the front assets, as you would on your machine before copying `public/build/`, runs the starter kit's `DemoSeeder`, and publishes a Page in both Locales through `SaveEntry` from the command line. It then requests the admin's sign-in page, `/smoke` and `/en/smoke`, the demo's Singleton at `/` and `/en`, and its Page's relation at `/about`, after `php artisan optimize`: each must answer 200 with its Locale's text and `Content-Security-Policy`, and without `Set-Cookie`. It fails when a check does not answer as expected or when the PHP error log or `storage/logs/` holds anything. The site stays up at <http://localhost:8080> afterwards (`SMOKE_PORT` picks another port); stop it with:

```bash
docker compose -f tests/Smoke/compose.yaml down -v
```

The setup lives in `tests/Smoke/`:

| File | Role |
| --- | --- |
| `compose.yaml` | Apache 2.4, PHP-FPM 8.5, MariaDB 10.11, plus a `cli` service standing for SSH and a `node` one for your machine. No cron, no queue worker |
| `Dockerfile` | PHP with the host's extensions: GD with WebP and without AVIF, Imagick on ImageMagick 6.9.11 |
| `fpm.conf` | The host's web-only settings on top of `tests/infomaniak.ini`: 60 s `max_execution_time`, OPcache off, `display_errors` on, the 120 s wall-clock kill |
| `httpd.conf` | Apache in front of FPM, honouring the site's `.htaccess` |
| `install.sh` | Creates the site with the checkout as a `path` repository, then runs `kami:install` |
| `run.sh` | Starts the stack, runs `install.sh`, builds the assets, seeds the starter kit's demo, publishes the Page, then runs the HTTP checks and the log check |

Each milestone adds its subsystem's checks to `run.sh`.

Known gaps with the real host (`docs/velox-retrospective.md` § 5.1):

- ImageMagick is the host's 6.9.11-60, but built on Debian 12 where the host runs Debian 11: its delegates, AVIF and HEIC among them, may differ. The smoke checks AVIF on this build, the only job with ImageMagick 6; the host's own stays a manual probe.
- The database runs next to PHP; the host's is remote, so every query there pays network latency.

## Releases

[release-please](https://github.com/googleapis/release-please) keeps a release pull request open on `main`, with the next version and its `CHANGELOG.md` entry, from the Conventional Commit titles of squash-merged pull requests. Merging it is the release: it tags `v*` and publishes the GitHub Release, which Packagist picks up. Its settings sit in `release-please-config.json`; `.release-please-manifest.json` holds the last released version.

- In 0.x, a `!` commit bumps the minor and `feat` or `fix` bump the patch. The number follows this rule, not the milestone: a milestone with no breaking change releases a patch. A `Release-As:` footer overrides it.
- `UPGRADING.md` keeps a standing `## Unreleased` section above the released ones. A pull request whose change a site must act on, a breaking one always, writes its line there. The release pull request renames it to its version, one line saying a site has nothing to do if it is empty, and puts an empty `## Unreleased` back above it: `ReleaseDocumentationTest` fails on it until then, since the manifest takes the new version there alone.
- GitHub holds `tests.yml` on the release pull request: its run reads `action_required` until a maintainer clicks **Approve and run** on the pull request, or pushes to its branch, as the `UPGRADING.md` rename does. Merge it once every job is green. A `docs:`, `ci:` or `test:` commit leaves the changelog as it was, so release-please does not refresh the pull request for it; the merge still releases what `main` holds.
- A Dependency floor raised for an advisory is released as a patch at once: merge the release pull request after it, without waiting for the milestone ([ADR 0041](adr/0041-dependencies-move-for-a-reason-bots-only-outside-composer.md)).
- `v*` tags are immutable: a ruleset blocks their update and deletion. A wrong release is fixed by the next one.
