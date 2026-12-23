# Dependency floors move only for a reason, and Dependabot updates npm and Actions, never Composer

This covers `psyao/kami` and `psyao/kami-starter`. A site keeps its own `composer.lock` and its own update policy; the guide recommends one.

Kami is a package: it ships no `composer.lock`, and every CI run resolves its dependencies afresh, at the newest versions on every pull request and nightly on `main`, and at the lowest under the Lowest job. The newest resolution is the drift detector: a nightly run that turns red is fixed by hand in a `fix:` pull request, as in #696. One exception: a French line missing in a Filament release waits for Filament (#706). A version bot on Composer would have nothing to bump but the constraints in `composer.json`, which are the **Dependency floors**: the oldest versions Kami admits, and the ones the Lowest job tests. Raising a floor without a reason narrows what sites may install for no gain, so a floor moves for one of three reasons only:

1. every version below the new floor carries a published security advisory;
2. Kami needs an API or a fix the new floor is the first to hold;
3. the floor can no longer be resolved, by Composer or the test tooling, for instance when another requirement's own floor is higher.

Each move names its reason in its commit and in `docs/architecture.md` § Supported platforms. A move for reason 1 is a `fix:` released as a patch at once, rather than at the milestone's release; the others wait for the milestone.

Composer (2.11 at the time of writing) skips a version under an advisory while resolving, so `--prefer-lowest` resolves silently above a floor that carries one, and a `composer audit` of the lowest set finds nothing. In December 2026, three of Kami's floors were tested by nobody: Laravel 13.32 (13.46.0 resolved), league/commonmark 2.8.1 (2.10.9) and ueberdosis/tiptap-php 2.2.0 (2.2.1). So the Lowest job runs `tests/floors.php`, which fails when a runtime requirement of `composer.json` resolves to anything but its floor, and names the floor to raise.

npm packages and GitHub Actions have no floor: they are pinned, by `package-lock.json` and by commit SHA, and ship nothing to sites. Dependabot updates them monthly in both repositories, after a 7-day cooldown, minors and patches grouped into one pull request per ecosystem and each major on its own. Its pull requests are merged by hand once the whole matrix is green, a fix included in the same pull request; never auto-merged. In the starter kit they target `next`, like every starter pull request during a milestone (ADR 0039).

This trades a little simplicity (principle 6), one configuration file per repository and a monthly pull request to read, for security (principle 1), which outranks it: pinned Actions and npm packages would otherwise age with their advisories, and the cooldown keeps a compromised release from landing within hours of its publication.

## Considered options

- **Dependabot or Renovate on Composer too.** With no lock, both bump `composer.json`'s constraints, so every floor would climb to the newest release each month. Rejected for stability (principle 5): sites would be pushed past versions Kami tests and supports for no reason.
- **Renovate for npm and Actions.** Finer settings (minimum release age, a dashboard issue), but one more third-party app holding write access to the repositories, where Dependabot is part of GitHub. Rejected for security (principle 1) and simplicity (principle 6).
- **No bot: bump by hand at each milestone's ritual.** Pinned versions only move when someone remembers, and a pinned Action with an advisory waits for the next ritual. Rejected for security (principle 1).
- **`composer audit` on the lowest resolution.** It cannot see a floor Composer has already skipped. Replaced by the floor check above.

## Consequences

- `.github/dependabot.yml` covers `github-actions` (`ci:` commits) and `npm` (`chore(deps):` commits), neither of which releases.
- Dependabot alerts are on in both repositories: they open no pull request, and point at an advisory before the nightly run does.
- Playwright stays pinned to an exact version, the same in Kami and the starter kit, as the browser binary follows it; the two may differ for as long as one Dependabot pull request waits on the other.
- `tests/lowest.sh` runs the floor check too, so `composer test:lowest` stays CI's Lowest job.
