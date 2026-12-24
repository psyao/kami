# On SQLite, a transaction takes the write lock as it begins, by a setting of the site's connection that kami:doctor asks for

SQLite has one write lock for the whole file and ignores `FOR UPDATE`. A transaction that reads, then writes, is refused at once with `database is locked` when another one holds that lock or wrote since the read, whatever wait is configured. Several of Kami's write actions read first, so on a SQLite site two editors saving at the same moment could show one of them an error 500, where MySQL, MariaDB and PostgreSQL make the second wait. Measured on 2026-12-24 with two processes writing 40 times each to one file: `SaveMediaFolder`, `SaveRedirect`, `DeleteRedirect`, `MoveMenuItem`, `DeleteMenuItem` and `SaveEntry` for a new Entry of an orderable type fail, in the `delete` and `wal` journal modes alike; nothing is lost or half written.

A SQLite connection therefore carries two settings:

- `transaction_mode` at `IMMEDIATE`: a transaction takes the write lock as it begins, so the second one waits before it has read anything. In the same measure, no action fails.
- `busy_timeout` at 5000: it waits 5 seconds at most. Left unset, PHP waits 60, so a stuck write would hold a PHP process for a minute, on a shared host that offers few.

**Kami does not set them itself.** The connection is the application's, and Kami cannot tell Laravel's default, `DEFERRED`, from a choice. The starter kit sets both (#794), the installation guide shows them for an existing application, and `kami:doctor` warns about a SQLite file without them. An in-memory database has one connection, so it raises no warning: site suites run `kami:doctor --strict` on one.

This trades simplicity (principle 6), one manual step on an existing SQLite site, against stability (principle 5), which outranks it: a package that changed the host's connection would change every transaction of the application on an update, without its author asking. The warning carries the step.

## Considered options

- **Kami sets the connection in its service provider.** Nothing to do for the site, but it overrides a setting the host owns, `DEFERRED` chosen on purpose included. Rejected for stability (principle 5).
- **A write that changes nothing before the first read, in each action.** What `LockedMedia` does (#725). It works without any setting, but every action, present and future, has to remember it, and the application's own transactions stay exposed. Kept where it is, for sites that have not changed the setting; not extended.
- **Retry a refused transaction.** A retry straight after fails too while the other still runs, and a transaction nested in a caller's cannot be retried alone.
- **Document it only.** The failure is rare and names no setting, so nobody would look for the page.

## Consequences

- `kami:doctor --strict` fails on a SQLite site without the settings: `UPGRADING.md` says so. It is not a breaking change (Steve, #750).
- Every transaction on the connection takes the write lock, one that only reads included, and holds it to its end. Uploading an image from a Field and importing one both decode it inside a transaction, so other writes wait for the decoding. A site does better to keep its own slow work out of transactions, and to run an import while nobody edits.
- **Shared hosting and server** behave the same: a second write waits for the first, 5 seconds at most, then fails with `database is locked`. MySQL, MariaDB and PostgreSQL are not concerned.
