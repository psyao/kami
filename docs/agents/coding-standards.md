# Coding standards for review

What a reviewer of a Kami diff weighs beyond `CLAUDE.md`, the ADRs and `docs/agents/ticket-session.md`: the judgement calls no linter makes. Mechanical rules live in Pint, Rector, Larastan, `tests/Kami/ArchTest.php` and `lefthook.yml`, not here.

## Before reporting a finding

- **Verified.** Check each claim against the code, the tests and `vendor/` before reporting it: a test said missing may exist, a query said N+1 may be eager loaded (`Media::$with`), a framework said to misbehave may handle the case. A claim left unchecked is reported as "unverified", with what would settle it.
- **Decided.** The ticket's `## Prepare decisions` comment holds what Steve decided before implementation. A diff that follows a decision is not a finding; a finding against the decision itself is raised as such, naming it.
- **In scope.** The ticket's acceptance criteria and the spec's Out of Scope bound the review. Work another ticket of the milestone owns is named with that ticket, not reported as missing.

## Standing context

- **One Site until V1.** Site scoping of queries, routes and counts waits for #205; its absence is not a finding unless the ticket asks for it.
- **The sibling's shape.** A new action, command or test mirrors the existing one beside it (`SaveEntry` and `SaveMedia`, `DeleteEntry` and `DeleteMedia`, `ContentTypes` validation). Matching it is not duplication to remove; departing from it needs a reason in the diff.
- **`ponytail:` marks a shortcut.** It names a ceiling and the ticket, milestone or V1 that lifts it. A marker whose ceiling is an error 500 or lost data is always a finding, so Steve decides it: #726 left one to V1 in its hand-over alone, and it held M12's release (#754). A design Steve decided is not a shortcut and carries no marker; a marker naming a closed ticket is a finding.
- **Two runtimes.** A subsystem states its behaviour on shared hosting and on a server; a guide or ADR describing only one is a finding.

## State, failure and concurrency

Each defect the rituals of M7, M8, M11 and M12 found had passed its ticket's review on one of these (#441, #408, #523, #718, #754).

- **History is stored.** A fact about the past ("was ever public", "once sent") lives in a column or a file, never derived from current state a later write can change. List the writes that change its inputs (reschedule, unpublish, rename) and look for a test of that sequence.
- **A write can fail.** On shared hosting a storage, cache or file write meets a read-only directory or a full quota. The diff says what the next request sees: no cache, never a new key or a new version per request.
- **A mark moves last.** A cursor, a "last run" file or a "sent" flag moves only once the work it records has succeeded: a read that throws after it moved loses its window.
- **Input has any shape.** A route open to visitors gets each field as an array, missing, or oversized. `string()`, casts and `{{ old() }}` on request input are read against `field[]=x`, which answers 4xx, never 500.
- **Two requests at once.** Costly work or a shared-file write started from a request is serialised (`Cache::lock()` as in `Conversion`, or `flock()` on a file under `storage/` as in `Sitemap`), and the diff says what the waiting request serves.
- **A row checked, then relied on.** Another request can delete or fill it between the check and the write. The write answers with the refusal the check would have given, never the foreign key's `QueryException`, and a test stages the race with `onceAfterQuery()` (`tests/Pest.php`) (#754).
- **A locking miss, then an insert.** Inside a transaction on InnoDB, a `lockForUpdate()` read or a delete that matches no row takes a gap lock, so two requests inserting at the same key deadlock (1213). Read plainly before the write, or retry the outermost transaction (`DB::transaction($callback, 2)`), never a nested one, where Laravel throws `DeadlockException` (#675, #677).
- **A path around the kernel.** Code that runs before Laravel boots, or outside a middleware group, lists the middleware it skips (maintenance mode, authentication, security headers) and handles each.
- **An extra response spends the session.** A redirect or other answer Kami puts before the page a visitor asked for uses up the flash data meant for that page. It is tested with a session that holds some, and with a page that pulls it while rendering, as Inertia does (#718).

## Tests

- **Reach beyond the diff.** Grep the tests that read what the diff changes, outside the diff too: a Workbench view feeds the `Browser` suite, which pre-push does not run (#412).
- **A control a feature needs is clicked.** A feature an editor reaches only through an admin control (a toolbar button, a modal action) has a `Browser` test that clicks it: M10's Blocks shipped with every suite green and no button to insert one (#682).
- **A new kind of page meets the front components.** A new page kind (an Archive, a Feed) is checked against each component that reads the current page (`<x-kami::locales>`, `<x-kami::breadcrumb>`, the head's alternates) (#683).
- **axe on the front.** A `Browser` test of a front page or component calls `assertAxeClean()` (`tests/Pest.php`): WCAG 2.0 to 2.2 A and AA plus best-practice, failing on incomplete results too, a textarea's contrast excepted. An admin page calls `assertAxeClean($page, admin: true)`: the plugin's default rules at serious and critical impact, then WCAG 2.0 to 2.2 A and AA without best-practice, violations only, since Filament's markup sets that bar (#507).
- **Query counts go up for a reason.** A raised `expectsDatabaseQueryCount()` names the query added; the reviewer checks it is needed, not that the number matches (#405).
- **Debug tests stay out.** A throwaway test lives in the scratchpad and runs by path, never in `tests/Kami`, where a commit can take it along.
- **A test's default connection stays put.** Under `RefreshDatabase`, switching `database.default` mid-test leaves the transaction open on MySQL, MariaDB and PostgreSQL, and the next test waits on its lock until CI's timeout (#307). SQLite hides it. Test an empty or other database in a test of its own, before anything writes.
- **CI-only engines.** Pre-push runs SQLite; a change to SQL, locking, transactions or schema is reviewed for the three other engines, where CI alone runs it. On PostgreSQL a failed query aborts the test's transaction, so a test that makes one fail sends one request after it (#476). Rows a test reads in sequence come from an ordered query or relation (#484).
- **Tests own the clock.** A test that publishes, schedules or checks a time-based code runs at a moment it set with `travelTo()` or `freezeTime()`, never at the wall clock's (#483, `MfaTest`). An authenticator code comes from `totp()`, which freezes time: `TestCase` puts Google2FA, which reads `time()`, on Carbon's clock (#544). A dataset that calls `now()` runs when Pest loads the file, before `freezeTime()`: it returns a closure instead (#674).
