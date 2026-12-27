# Kami's migrations become append-only at the first production install, and are squashed only in a major, under an Upgrade floor

This covers the `kami_*` migrations shipped by the package, not the ones sites generate with `kami:make-migration` (ADR 0006). Until a release is deployed to production, nobody has data to protect, so migrations are edited in place. From the release the first production site deploys onwards, they are append-only: that release is 0.9.0, which aguet.dev goes to production on (amended in #549). No squash happens during 0.x, nor at 1.0, which has no Upgrade floor (amended in #795): a new install replays the 28 migrations in under a second and gains nothing, while a squash would need an equal schema proven on four engines, a floor check in `kami:doctor`, and one more step for the only site in production. After 1.0, a squash happens only in a major, with the last minor of the previous major as its floor. `kami:doctor` checks the floor, so `kami:install` stops the deploy of a site that skips it.

A shipped migration may change in one case only, when both conditions hold (added in #795):

- a removed or deprecated API requires it: left alone, new installs would fail the day the method goes;
- the schema it produces stays identical on every engine. The pull request proves it, with the columns of each table the migration touches (types, defaults, nullability), its indexes and its foreign keys compared before and after on SQLite, MySQL, MariaDB and PostgreSQL.

A site that has already run the migration runs nothing, and has the schema a new site gets. A tidier call does not qualify, and a change of schema is a new migration. One migration has used it: `nullableTimestamps()`, which only calls `timestamps()`, in the one that adds the dates of `kami_paths`.

Velox squashed its migrations three times in 0.x (its ADR 0012: floors 0.11, 0.15 and 0.18). Each squash was a breaking release with an "update to 0.N first" step, kept the same file names, and failed silently at `migrate` (nothing to run), then loudly on the first page. Kami's reference sites run on 0.x before 1.0 ("Release policy and licence", #30): aguet.dev in production, psyao.ch and steve-et-aline.ch imported into it, the Switch-over of steve-et-aline.ch moved after 1.0 (amended in #689), that of psyao.ch free to come before (Steve, 2026-12-27). The same churn would break each of them every time.

## Considered options

- **Squash freely during 0.x** (Velox ADR 0012). The history stays readable, but every squash breaks every production site. Rejected for stability (principle 5).
- **Never squash.** This is the most stable option, and a fresh install replays every migration, which stays fast. But after years the history no longer reads as the schema, and a major is the moment sites already expect upgrade steps. Rejected for simplicity (principle 6): one floor per major costs less than an unbounded history.
- **A floor that is only documented in `UPGRADING.md`.** This is the Velox path, where a skipped step went unnoticed until the first page failed.

## Consequences

- A squash release names its floor in `CHANGELOG.md` and `UPGRADING.md`, and is a `feat!:` commit, so a major.
- `kami:doctor` knows the name of the newest migration of the floor version. An install that has already recorded `kami_` migrations but lacks that one is below the floor, and the blocking check fails with "update to <floor> first". A fresh install passes.
- `database/migrations.sha256` lists each shipped migration with its SHA-256, and a test fails when a listed file changes or disappears, or when a migration is not listed: a new one appends its line, and the exception above replaces one, so the rule is checked, not only stated (amended in #549).
- New columns ship in a migration of their own, additive and non-destructive (brief, principle 5). A data move goes through a migration, never through `kami:install` code.
