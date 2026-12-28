# Kami architecture

What Kami is made of and why, readable in one hour. Every decision here was taken in the wayfinder map ([Wayfinder: architecture and milestone roadmap](https://github.com/psyao/kami/issues/1)); this document restates them for use and adds none. The details live in `docs/adr/` (linked, never copied), the vocabulary in `GLOSSARY.md`, the plan in `docs/roadmap.md`. Steve's sources are `docs/brief.md` and `docs/comparatif-cms.md`.

## Key decisions

Each line can be accepted or contested on its own. The link gives the reasons.

1. **Package plus starter kit.** One Composer package, `psyao/kami`, always a Filament plugin added to the host's panel, never a panel of its own; a starter kit, `psyao/kami-starter`, holds only the wiring of a new site and belongs to the site once created. Nothing global without the host's opt-in, every table prefixed `kami_`. ([ADR 0001](adr/0001-package-plus-starter-kit.md))
2. **One install command.** `kami:install` is idempotent and serves both the first install and every deploy; there is no `kami:upgrade`. ([ADR 0001](adr/0001-package-plus-starter-kit.md))
3. **Everything is an Entry.** Every content item, in all its Locales, has one row in `kami_entries`; Terms, Singletons, Global Sets and the site settings are Entries too. Media are a separate entity. ([ADR 0002](adr/0002-every-content-item-is-an-entry.md))
4. **ULID keys** on every `kami_` table; Users keep the host's key type. ([ADR 0003](adr/0003-ulid-primary-keys.md))
5. **Multisite-ready schema, Sites in code.** Sites are declared in `config/kami.php`; site-scoped rows carry a `site` handle. One Site per install in the MVP. ([ADR 0004](adr/0004-sites-declared-in-code.md))
6. **One References table** with two real foreign keys (Entry, and Media under `RESTRICT`), no morph pair. ([ADR 0005](adr/0005-one-references-table-with-real-foreign-keys.md))
7. **Typed table per Content Type.** Field values live in `kami_type_<handle>`, one row per scope (`'*'` for Shared fields, one per Locale for Translatable ones), changed through ordinary migrations; drift fails the deploy, and `kami:make:migration` alone scans a `json` column that SQLite or MariaDB reports under another type. ([ADR 0006](adr/0006-field-values-in-a-table-per-content-type.md))
8. **Content Types are classes.** One `final` class per type with `fields()`, layout and declarative conditions in the core; Filament is reached only through site-owned `EntryForm` / `EntryTable` subclasses. ([ADR 0007](adr/0007-content-types-declared-as-classes-filament-through-site-forms.md))
9. **One paths table.** Current Paths and Redirects share `kami_paths`, unique per `(site, locale, path)`; resolution is one indexed read and Redirects never chain. ([ADR 0008](adr/0008-one-paths-table-for-urls-and-redirects.md))
10. **Rendering through a hook.** `ContentType::render()` turns an Entry into any response; views are the site's, Kami ships accessible `x-kami::` components and no CSS. Kami ships no Livewire or Inertia on the public front. ([ADR 0009](adr/0009-entries-render-through-a-content-type-hook.md))
11. **Narrow public API.** Internals in `Internal` namespaces, `final` by default, public surface snapshotted, schema internal but for the table names and the few columns `UPGRADING.md` lists. ([ADR 0010](adr/0010-internal-namespaces-and-public-surface-snapshot.md))
12. **Filament stays in `Admin`; writes go through core actions.** An architecture test enforces the boundary; actions trust their caller and authorization sits at each boundary. ([ADR 0011](adr/0011-filament-confined-to-admin-and-writes-through-core-actions.md))
13. **Unpublished content is hidden by default** from every read of the public models. ([ADR 0012](adr/0012-unpublished-content-hidden-by-default.md))
14. **Translations own per-Locale state**, and a blank Translatable field falls back one hop to the default Locale, from published content only, with its `lang`. ([ADR 0013](adr/0013-translations-own-per-locale-state-with-field-fallback.md))
15. **Roles in code, checks on Permissions**, through native Gates and Policies; no spatie/permission, no Shield. ([ADR 0014](adr/0014-roles-in-code-checks-on-permissions.md))
16. **Publication is read-time state** (`status` + `published_at <= now()`) on Translations, with no working copy in the MVP. ([ADR 0019](adr/0019-publication-is-read-time-state-on-translations.md))
17. **Rich text is Kami's TipTap document**, normalised against an allow-list on write; everything non-text is a Block. ([ADR 0016](adr/0016-rich-text-is-a-kami-document-normalised-on-write.md))
18. **Image Conversions on first request**, from named presets, written as static files that Apache serves afterwards. ([ADR 0017](adr/0017-conversions-generated-on-first-request.md))
19. **Page cache before boot**, invalidated by one Content version. ([ADR 0021](adr/0021-page-cache-served-before-boot-invalidated-by-one-content-version.md))
20. **One Tick runs overdue tasks in-process**, started by cron, a secret URL or visits; the `database` queue is drained within the Tick's budget. Kami's tasks are declared by `Kami::schedule()` in the site's `routes/console.php`. ([ADR 0020](adr/0020-overdue-tasks-run-in-process-from-one-tick.md))
21. **Front forms carry no session**: origin check, honeypot and throttle instead of a CSRF token. ([ADR 0015](adr/0015-front-forms-carry-no-session.md))
22. **Strict, nonce-free front CSP** owned by Kami; the admin gets Filament's minimum. ([ADR 0018](adr/0018-strict-nonce-free-front-csp-filament-minimum-in-the-admin.md))
23. **Audit log in a Kami table**, written by the core actions, IPs truncated. ([ADR 0022](adr/0022-audit-log-is-a-kami-table-written-by-core-actions.md))
24. **One Filament major per Kami major, no third-party Filament plugin.** ([ADR 0023](adr/0023-one-filament-major-per-kami-major-no-third-party-plugins.md)) Blocks reach the editor through a pool of 64 slot classes. ([ADR 0024](adr/0024-blocks-reach-filament-through-a-pool-of-slot-classes.md))
25. **Menus declared in code**, one tree per Site across Locales. ([ADR 0025](adr/0025-menus-declared-in-code-one-tree-per-site.md))
26. **Replayable imports** through legacy ids; the source wins until Switch-over. ([ADR 0026](adr/0026-imports-replay-through-legacy-ids-source-wins.md))
27. **Robots and sitemap are static files**, behind one indexable switch. ([ADR 0027](adr/0027-robots-and-sitemap-are-static-files-with-one-indexable-switch.md))
28. **Sites extend through events after commit**, never filters. ([ADR 0029](adr/0029-sites-extend-through-events-after-commit-never-filters.md))
29. **Public repositories, full CI matrix on every pull request.** ([ADR 0031](adr/0031-public-repository-full-ci-matrix-on-every-pull-request.md))
30. **MIT for good**, no CLA. ([ADR 0034](adr/0034-mit-licence-held-for-good.md))
31. **Package migrations append-only** from 0.9.0, the first production install, checked against `database/migrations.sha256`; one changes only when a removed or deprecated API requires it and its schema stays identical; squashed only in a major after 1.0, under an Upgrade floor. ([ADR 0035](adr/0035-package-migrations-append-only-squashed-only-in-a-major.md))
32. **Host applications may mount Kami pages in their session**, and Kami never shadows a host route. ([ADR 0038](adr/0038-host-applications-may-mount-kami-pages-in-their-session.md))
33. **Site code may render the front with Blade, Livewire or Inertia**, guaranteed on both mounts, on cached pages and under the strict CSP. ([ADR 0040](adr/0040-site-code-may-render-the-front-with-blade-livewire-or-inertia.md))
34. **Supported platforms.** PHP `^8.5`, Laravel `^13.46`, Filament `^5.12.7` (Dependency floors, which the Lowest job checks it resolves, ADR 0041; Laravel 13.46 is the first clear of the December 2026 advisories; Filament 5.10 is the first to put the CSP nonce on its inline scripts, ADR 0018, 5.10.2 the first with the keyboard buttons of a reorderable table, 5.12.2 the first clear of the November 2026 advisories with a rich editor Kami works with, ADR 0023, and 5.12.7 the first with every French table line, #633); MariaDB 10.11, MySQL 8.4, PostgreSQL 15, SQLite 3.35. Releases by release-please, one per milestone in 0.x; 1.0.0, with no release candidate, once aguet.dev has run the last breaking release in production for 30 days, and runs the last 0.x, on which psyao.ch's and steve-et-aline.ch's imports pass. The 30 days start the day aguet.dev runs that breaking release in production, and only another breaking release restarts them: a patch does not, a security fix that tightens a default included. The two Switch-overs do not wait for 1.0, so a breaking release before it may have up to three sites in production to adapt: psyao.ch's comes first, with a new front, then steve-et-aline.ch's, at least 7 days later, with its Velox front, ported in M13 (amended in #689, #770 and #792, and by Steve on 2026-12-27). ([Release policy and licence](https://github.com/psyao/kami/issues/30#issuecomment-6426631878))
35. **Dependency floors move only for a reason**: an advisory below the new floor (a patch released at once), an API or fix Kami needs, or a floor no longer resolvable. Dependabot updates npm and Actions monthly after a 7-day cooldown, never Composer. ([ADR 0041](adr/0041-dependencies-move-for-a-reason-bots-only-outside-composer.md))
36. **On SQLite, a transaction takes the write lock as it begins**, by two settings of the site's own connection that `kami:doctor` asks for and Kami never sets. ([ADR 0042](adr/0042-sqlite-connections-take-the-write-lock-first-set-by-the-site.md))

## Vision and principles

Kami is a Laravel + Filament CMS for developers first. The developer models the site in code (Content Types, Fields, Blocks) and hands editors an admin cut to the site, with nothing superfluous: the approach of Statamic or Craft, not WordPress. Kami is a product, not a site. It ships as a package that a starter kit wires into a new site, and that an existing Laravel application can take in for its editorial pages without giving up its routes, users, panel or models.

Kami succeeds Velox, which runs aguet.dev in production. It is a deliberate rewrite: Velox is evidence, never a default, and the departures are listed below.

The MVP is done when **aguet.dev, psyao.ch and steve-et-aline.ch run in production on Kami**. Infomaniak shared hosting is a first-class target, not a degraded mode. There is no persistent process, no real cron, no Redis, no OPcache and no `exec` on the web, and nothing visitors see may wait on a scheduler.

Principles, ranked; the higher wins a conflict, and each ADR that trades one for another names both (definitions in `docs/brief.md`):

1. **Security by default.** A fresh install is safe with no configuration, and every weakening option is off and documented.
2. **Privacy by design.** No non-essential cookie, no tracking, bounded retention.
3. **Data sovereignty.** No third-party service by default: no CDN, remote font or telemetry.
4. **Accessibility.** WCAG 2.2 AA for the admin and for Kami's components.
5. **Stability.** Strict SemVer from 1.0, narrow public API, non-destructive migrations.
6. **Simplicity.** Conventions plus code over option screens; a few readable lines to declare a type.
7. **Performance.** A constant number of queries per page and a page cache that skips the boot. Measured, not assumed.
8. **Laravel-native.** What Laravel and Filament provide comes first, and every third-party package is justified.

Anti-goals: WordPress-style plugin hell, a mid-life licence change, endless configuration, dependence on a remote service, a project abandoned half-built.

### Departures from Velox

| Velox | Kami | Why |
| --- | --- | --- |
| Field values in a JSON `data` column | A typed table per Content Type | Filter and sort at 1 M Entries on three engines; loss always goes through a reviewed migration (ADR 0006) |
| A Translation is an Entry with `origin_id` | One Entry spans its Locales; per-Locale state in `kami_translations` | Menus, References and Redirects target one row; no copied Shared values (ADRs 0002, 0013) |
| Terms and Global Sets in tables of their own | Entries | A Term needs everything an Entry has (ADR 0002) |
| Path on the Entry, Redirects in a second table | One `kami_paths` table | Uniqueness and "never both live and redirected" held by the database (ADR 0008) |
| Private VCS repository | Public Packagist, public repositories | No Composer token on a shared host; unmetered CI (ADRs 0001, 0031) |
| Public API = what `docs/` names | `Internal` namespaces and a surface snapshot | 98 classes were public by accident (ADR 0010) |
| Image variants generated at upload | Conversions on first request | Upload stays cheap; no regeneration of the library (ADR 0017) |
| Images as rich-text nodes, unknown Blocks dropped | Images are Blocks, unknown Blocks kept | No JS build for the editor; no silent loss (ADR 0016) |
| CSP as a documented recipe | Headers owned by Kami | Only the code that renders the HTML can write a strict policy (ADR 0018) |
| Dynamic `/robots.txt` | Static file managed by `kami:install` | Infomaniak answers a missing file itself (ADR 0027) |
| Migrations squashed three times in 0.x | Append-only from 0.9.0, the first production install | A production site on 0.x, which each squash would break (ADR 0035) |
| Tree plugin for hierarchy | Filament's native `reorderable()` | Stability over editing comfort (ADR 0023) |

## Shape of the system

### Repositories

| Repository | Holds | Licence |
| --- | --- | --- |
| `psyao/kami` | The package: core, admin layer, migrations, translations, precompiled admin assets, `docs/guide/`, `docs/reference/`, `docs/adr/` | MIT |
| `psyao/kami-starter` | Wiring only: `AdminPanelProvider`, `User`, the `Kami::routes()` call, starter theme (Vite + Tailwind 4, no Alpine, no web font), `.htaccess`, error pages, example type, CI asset build | MIT |
| `psyao/kami-playground` | A long-lived private site created from the starter kit, updated locally at the end of every milestone and deployed to a non-indexable Infomaniak staging subdomain for M1, rendering milestones and switch-overs | Private |

Each reference site keeps its own private repository; its content and URL inventories never enter Kami's.

### Code layout

The package follows the Filament plugin skeleton (`src/`, `config/kami.php`, `database/`, `resources/dist/`, `stubs/`, `tests/`). `src/` is organised by domain module under `Psyao\Kami\`: `Content`, `Sites`, `Media`, `Routing`, `Menus`, `Seo`, `Forms`, `Users`, `Import`, with `Support` for cross-cutting code and `Admin` for everything Filament. Three boundaries are enforced by architecture tests:

- **Core and admin.** Only `Psyao\Kami\Admin` may use `Filament\`. `KamiServiceProvider` registers the core; `KamiPlugin` registers the admin. A Filament major touches `Admin` only (ADR 0011).
- **Public and internal.** Each module keeps its internals in an `Internal` sub-namespace marked `@internal`. Every other class is public, `final` unless it is on the closed allow-list of open classes, and recorded in `tests/Kami/PublicSurfaceTest.php` (ADRs 0010, 0029).
- **Imports.** No module depends on `Psyao\Kami\Import` (ADR 0026).

A site uses four kinds of public API: declarations (Content Types, Fields, Blocks, Forms, Image Presets, all listed in `config/kami.php`), the public models and their scopes (`Entry`, `Term`, `Media`, `MediaFolder`, `Redirect`) for reads, the core actions (`SaveEntry`, `SaveMedia`, `SaveRedirect`, `SaveMenuItem`…) for writes, and Content events for reactions. Commands follow `kami:<verb>`, `kami:<area>:<verb>` and `kami:make:<thing>`, 20 in the MVP.

### Request and write paths

```mermaid
flowchart TB
    subgraph Read["Front request"]
        R1["public/index.php"] --> R2{"Page cache reader<br/>(before autoload)"}
        R2 -- "fresh hit" --> R3["Stored headers + body, ETag/304"]
        R2 -- "miss, stale, or last Tick older than 5 min" --> R4["Laravel: kami group<br/>(no session, ResolveLocale, SecurityHeaders)"]
        R4 --> R5["kami_paths: one indexed read"]
        R5 -- "200" --> R6["ContentType::render()"]
        R5 -- "301/302/410" --> R7["Redirect or Gone"]
        R5 -- "no row" --> R8["404"]
        R6 --> R9["Response, written to the page cache"]
        R9 -.-> R10["defer(): visit Tick if due"]
    end
    subgraph Write["Write"]
        W1["Filament admin / Import / CLI / site code"] --> W2["Core action, e.g. SaveEntry"]
        W2 --> W3["Transaction: validate, normalise,<br/>Paths, References, Audit event"]
        W3 --> W4["After commit: Content version bump,<br/>next visibility change, sitemap marker"]
        W4 --> W5["One Content event, e.g. EntrySaved"]
    end
```

## Domain model

Sites, Locales, Content Types, Menus, Roles, Forms and Image Presets are declared in code. Rows carry their handles as strings (`site`, `type`, `menu`, `role`), with no table behind them. Everything below is a table. Users belong to the host application.

```mermaid
erDiagram
    kami_entries {
        ulid id PK
        string site
        string type "Content Type handle"
        ulid parent_id FK
        int position
        id created_by FK
        id updated_by FK
        datetime deleted_at "Trash"
    }
    kami_translations {
        ulid entry_id FK
        string locale "or '*'"
        string title
        string slug
        string status "draft | published"
        datetime published_at
        string meta_title
        string meta_description
        bool noindex
        bool was_public "public once, kept across a reschedule"
        datetime announces_at "null once announced"
    }
    kami_type_handle {
        ulid entry_id FK
        string locale "'*' = Shared fields"
        mixed field_columns "one typed column per stored Field"
    }
    kami_references {
        ulid id PK
        ulid source_entry_id FK
        string field
        string locale "null = shared"
        ulid target_entry_id FK
        ulid target_media_id FK
        int position
    }
    kami_media {
        ulid id PK
        string site
        ulid folder_id FK "null = in no folder"
        string file "on the originals disk"
        string name
        string mime
        string family "image | document"
        int width
        int height
        string checksum
        bool decorative
        string credit
        decimal focal_x "0 to 1, null = the centre"
        decimal focal_y "0 to 1, null = the centre"
    }
    kami_media_translations {
        ulid id PK
        ulid media_id FK
        string locale "unique per Media"
        text alt
        text caption
    }
    kami_media_folders {
        ulid id PK
        string site
        ulid parent_id FK "null = top level"
        string name "unique per site, parent"
    }
    kami_paths {
        ulid id PK
        string site
        string locale
        string path "unique per site, locale"
        ulid entry_id FK
        string target
        int status "200 | 301 | 302 | 410"
    }
    kami_menu_items {
        ulid id PK
        string site
        string menu "declared handle"
        ulid parent_id FK
        ulid entry_id FK
        string archive
        json url "per Locale"
        json label "per Locale"
    }
    kami_preview_links {
        ulid id PK
        ulid entry_id FK
        string locale
        string token_hash
        datetime expires_at
        id created_by FK
    }
    kami_import_keys {
        string site
        string source
        string legacy_id
        ulid entry_id FK
        ulid media_id FK
        string checksum
    }
    kami_form_submissions {
        ulid id PK
        string site
        string form "declared handle"
        json data
    }
    kami_form_deliveries {
        ulid submission_id FK
        string channel
        datetime delivered_at
    }
    kami_role_user {
        id user_id FK
        string role "declared handle"
    }
    kami_user_mfa {
        id user_id PK, FK
        text secret "encrypted"
        text recovery_codes "encrypted, hashed"
    }
    kami_audit_events {
        ulid id PK
        datetime occurred_at
        id user_id "no FK: outlives its User"
        string actor "user | cli | system"
        string event
        string subject_type "short name, no FK"
        string subject_id
        string site
        string ip "truncated /24 or /48"
        json context "short, flat"
    }
    kami_task_runs {
        string mutex_name PK
        string last_status
    }

    kami_entries ||--o{ kami_translations : "one per Locale"
    kami_entries ||--o{ kami_type_handle : "one row per scope"
    kami_entries |o--o{ kami_entries : "parent"
    kami_entries ||--o{ kami_references : "source"
    kami_references }o--o| kami_entries : "target"
    kami_references }o--o| kami_media : "target"
    kami_media ||--o{ kami_media_translations : "per Locale"
    kami_media }o--o| kami_media_folders : "folder"
    kami_media_folders |o--o{ kami_media_folders : "parent"
    kami_entries |o--o{ kami_paths : "Path or Redirect"
    kami_entries |o--o{ kami_menu_items : "target"
    kami_menu_items |o--o{ kami_menu_items : "parent"
    kami_entries ||--o{ kami_preview_links : "shared"
    kami_entries |o--o| kami_import_keys : "legacy id"
    kami_media |o--o| kami_import_keys : "legacy id"
    kami_form_submissions ||--o{ kami_form_deliveries : "per channel"
```

Columns are indicative; the migrations are the truth and the schema is internal (ADR 0010). Rules the diagram cannot show:

- **An Entry is one content item in every Locale.** It is visible in a Locale only through a published Translation there; a Content Type declared untranslatable has one `'*'` Translation (ADR 0013).
- **Taxonomy, Singleton, Global Set** are Content Type presets, not tables. A Term is an Entry whose type is a Taxonomy, attached through References; a Taxonomy's `$model` extends `Term`, any other's `Entry`, hydrated per row. A picker offers and titles only the types the User may `view`, a pick of another labelled as restricted (ADR 0014), and creates a target from its title alone under `create` and `view`, as a Term published only with `publish`, and refuses several targets, a Singleton or a Field its default does not fill (ADR 0007). A Singleton has one Entry per Site, its Path being its Prefix, and a Global Set is a Singleton with no URL, always published, so a required Field needs a default. Any type may declare `$routable = false`: no Path, no slug, `url()` null (ADR 0007). The site settings are the package's `SiteSettings` Global Set (ADRs 0002, 0029).
- **`kami_paths` rows with status 200 are derived** from Translations and declarations and rebuilt by `kami:install`. Redirects are primary data (ADR 0008).
- **Deletion.** A Parent with children, an Entry with Paths or Menu items, and a Media item in use are `RESTRICT`. The core actions turn Paths into Redirects or 410s and remove Menu items first (ADRs 0005, 0008, 0025).
- **Media.** One library per Site. Alt text and caption are per Locale in `kami_media_translations` and follow the same fallback; the file, credit, `decorative` and the Focal point are shared (ADR 0013). "Alt text missing" is computed (an image, not decorative, with a blank default-Locale alt), never stored: `Media::missingAlt()`, required only by the admin's edit form, warned about on publish and counted by `kami:doctor`, never blocking. Replacing a file keeps the Media id, and the Focal point when the dimensions stay the same, changes `{v}` and deletes the former original and Conversions after commit; deleting an item no Entry uses, trashed ones included, deletes its original and Conversions after commit too, with no Media trash. Both lock the item's row and read there which original to delete, so concurrent writes leave none behind (ADR 0017). Media Folders are one tree per Site, an item in at most one and the folder in no URL; `SaveMediaFolder` and `DeleteMediaFolder` write them, only an empty one can go, and none of it is in the Audit log.
- **Roles.** Every change to `kami_role_user` goes through `AssignRoles`, which records each Role granted or revoked and holds the lockout guard: the last User holding `kami.users.manage` keeps it and cannot be deleted, the deletion refused by `HasKamiRoles`' `deleting` hook. The panel's guard signs in with `auth.providers.users.model`, or `kami:install` and `kami:doctor` fail (ADR 0014).
- **MFA.** One `kami_user_mfa` row per User with an authenticator, written by `HasKamiMfa` behind Filament's app authentication; set-up, disabling and recovery-code use are recorded in the Audit log inside Filament's transaction, and Kami's sign-in page records a failed challenge after the right password. Required for `kami.users.manage` by a Kami middleware in place of Filament's. `kami:user:reset-mfa` deletes a User's row for a lost authenticator, recording `kami.mfa.reset`; `kami:doctor` fails when a panel no longer requires Kami's provider or its User model lacks Filament's contracts, and counts managers without MFA (ADR 0014).
- **Audit log.** One row per event, written by the core action inside its own transaction through `RecordAuditEvent`, so a rolled back action leaves none. The host's Users have no core action: model hooks on its User record their creation and deletion, and listeners of Laravel's auth events record sign-ins, failed sign-ins of existing accounts, lockouts and password resets on a Kami panel (ADR 0022). Neither `user_id` nor the subject has a foreign key: an event outlives its User and a force-deleted Entry. Inside `AuditContext::batch()` the events are only counted, into one summary row (ADR 0022).
- **Volumes.** 30,000 Entries and 50,000 Media guaranteed on shared hosting; 1,000,000 Entries on a server with no schema change (ADR 0002). The `Volume` suite measures the first two on the four engines. For Media, each admin request (the library newest first, in a folder, filtered by missing alt text and searched, the pickers, global search, **Add all**), saving and reading an Entry of 718 pictures, and that Entry's page stay within half of Infomaniak's web limits, 30 s and 320 MB; `kami:media:warm` and `kami:media:prune` walk the library within the same memory. The library newest first walks `(created_at, id)`, a folder's own `(folder_id, created_at, id)`, which also serves the foreign key; the text searches, the missing alt text filter and its count read the whole table, in about a second at most. A server runs the same schema and queries.

## Declaring a Content Type

A Content Type is one `final` class listed in `config/kami.php`. Labels come from `lang/<locale>/kami-types.php` by handle, never from the declaration. The schema follows through `kami:make:migration`. This example draws on aguet.dev's types ([ADR 0007](adr/0007-content-types-declared-as-classes-filament-through-site-forms.md), [prototype](https://github.com/psyao/kami/tree/prototype/content-type-declaration-api/prototype/content-type-declaration-api)):

```php
namespace App\Content;

use Psyao\Kami\Content\ContentType;
use Psyao\Kami\Content\Fields\{Boolean, Media, RichText, Terms, Text, Textarea, Url};
use App\Content\Blocks\Gallery; // a site Block: handle(), fields(), view()
use Psyao\Kami\Content\{Section, Tab, Taxonomy};

final class Project extends ContentType
{
    protected bool $orderable = true;
    protected ?string $model = \App\Models\Project::class; // optional domain methods

    public function fields(): array
    {
        return [
            Tab::make('details', [
                Text::make('client'),
                Textarea::make('summary')->inlineMarkdown(),
                Url::make('url'),
                Boolean::make('featured')->filterable(),
                Text::make('featured_note')->visibleWhen('featured', true),
            ]),
            Tab::make('story', [
                RichText::make('body')->blocks([Gallery::class]),
                Media::make('cover'),
            ]),
            Terms::make('tags')->of(Tag::class),
        ];
    }
}

final class Tag extends Taxonomy
{
    protected bool $translatable = false; // one '*' Translation, read in every Locale
}
```

```php
// config/kami.php
'types' => [App\Content\Home::class, App\Content\Project::class, App\Content\Tag::class],
```

What follows from the declaration:

- `client`, `summary`, `url`, `featured` and `featured_note` become typed columns of `kami_type_project`. `featured` is indexed because it is filterable. Text, Textarea and RichText are Translatable by default, every other Field is Shared, and `->shared()` / `->translatable()` override that.
- `cover` and `tags` have no column: they live in `kami_references`, in pick order.
- `->required()` is checked at publication, never on a Draft. `featured_note` is neither validated nor stored while hidden.
- Reads: `$project->client`, `$project->body` (a `Document`, `Htmlable`), `$project->tags` (`Collection<int, Term>`). Larastan stubs for them come in V1 (`kami:types`, ADR 0007).
- Rendering: `Project::render()` returns `view('kami.project', ['entry' => $entry])` unless the class overrides it. An opt-in Archive (`$archive = true`) goes through `renderArchive()`, a cursor page of `$perPage` visible Entries at the type's Prefix; a Term's page is its Term Archive.
- Admin: Kami generates the form and the table. A site that needs more writes `ProjectForm extends EntryForm` in `app/Filament/` and registers it with `KamiPlugin::make()->forms([...])`. That form may rearrange and chain Filament calls, but may not add or drop a stored Field: an error when the form is built.
- Blocks are `final` classes with `handle()`, `fields()` and `view()`, stored as `{handle, data}` nodes inside the document. A Block no longer declared is kept and shown read-only.

## Subsystems

Each paragraph summarises; the ADR or resolution has the full decision.

**Content storage and schema changes.** Field changes go through generated migrations; data moves (`renameField`, `makeTranslatable`, `makeTypeShared`, `dropLocale`…) through `ContentMigrator`, in batches (`renameType` in one update), without model events. `kami:install` fails on drift in either direction, so removing a Field from code destroys nothing ([ADR 0006](adr/0006-field-values-in-a-table-per-content-type.md)).

**Multilingual.** The default Locale is unprefixed, the others sit under `/{code}`. Adding a Locale is a config line and creates no rows. Fallback is one hop, values only, never title or slug, and Kami's components add `lang` on fallback values ([ADR 0013](adr/0013-translations-own-per-locale-state-with-field-fallback.md)).

**URLs and Redirects.** Paths are reserved at save, Drafts included. A once-public Path that changes leaves a 301 to the Entry (public once: a stored `published_at` already past, which unpublishing keeps, or `was_public`, kept when a save moves the date to the future), Kami's own segments (`media`, `sitemaps`, `kami`, `sitemap.xml`, `robots.txt`) are refused as Paths, `kami:doctor` reports a stored Path a later Locale hides, and deletion from the Trash, under `force-delete`, offers a replacement or a 410, which `RenderEntry` answers from M4; a Translation never published can be deleted on its own. Canonical form has no trailing slash: a live address sent with one answers a 301 to it, an unknown or hidden one a 404 at once. A request gets at most one 301, straight to the destination, and Paths compare byte for byte on every engine. Query-string sources (`?p=123`) and key-only sources (`?p`) cover WordPress URLs; `SaveRedirect` and `DeleteRedirect` write Redirects to an Entry or a free address, refusing a target that is itself a source; the admin's Redirects page, under `kami.redirects.manage`, writes through them, and `kami:doctor` reports hidden Redirect sources as it reports hidden Paths. Pattern redirects stay site routes ([ADR 0008](adr/0008-one-paths-table-for-urls-and-redirects.md)).

**Publication and preview.** "Scheduled" is a published Translation with a future date, so nothing waits on a Tick. Its side effects, `EntryPublished` with `scheduled: true` and a stale sitemap, come with the first Tick after its moment, from `kami:announce-publications`, or with a save or a restore that comes first: once, as each claims it on a column of the Translation. Editing a Published or Scheduled Translation takes `publish`; the date, a locked Shared Field and the Parent are kept from a User without the Permission on the server, whatever the form. A save over a change made to the Entry since the page loaded it is refused, naming the Last modifier, to the second and with no lock. Preview renders the unsaved form, checked with the Draft rules and never saved, from a one-hour cache token bound to its User; the front's headers apply, but for an opener policy that keeps the tab's name, and `<x-kami::preview-banner />` marks it. Preview links (hashed token, at most 30 days) show the saved state. Trash covers the whole Entry and is never emptied automatically ([ADR 0019](adr/0019-publication-is-read-time-state-on-translations.md)).

**Rendering and front.** The `x-kami::` components are `image`, `pagination`, `locales`, `date`, `breadcrumb`, `menu`, `seo`, `form`, `form.errors` and `preview-banner`, the last rendering nothing outside an admin Preview. They emit semantic markup with `kami-*` classes and no CSS. The only front JS is the Video facade, a static file under `public/vendor/kami/`. Feeds are RSS 2.0 with 20 items and ULID guids. 4xx pages render in the layout; 5xx pages are self-contained. A site's own Livewire components and Inertia pages are guaranteed on both mounts: a cached page keeps Livewire's assets and its snapshot works for the next visitor, Livewire fits the strict CSP under four conditions, its first click starts a session in the starter kit's `file` driver, and Inertia renders in the browser, its SSR the site's on a server ([ADR 0009](adr/0009-entries-render-through-a-content-type-hook.md), [Front rendering](https://github.com/psyao/kami/issues/21#issuecomment-6403656138), [ADR 0040](adr/0040-site-code-may-render-the-front-with-blade-livewire-or-inertia.md)).

**Rich text.** The default allow-list is paragraphs, H2-H4, bold, italic, links, lists, quote, rule and hard break, plus code on request. Internal links are `kami://entry/<ulid>` and are indexed into References. `Document::fromHtml()` serves imports. A `RichText` is refused in a Repeater or a Group. M4 keeps Block nodes and `kami://` hrefs, and hands a Block to the editor as a Filament `customBlock` so that TipTap does not blank the document; M10 renders and offers them. Kami ships two Blocks: `Image`, and `Video` with click-to-load YouTube nocookie and Vimeo `dnt` ([ADR 0016](adr/0016-rich-text-is-a-kami-document-normalised-on-write.md)).

**Media.** `SaveMedia` stores an upload or a local path after reading its MIME type from the content against a per-family allowlist (`kami.media.mimes`; video and audio closed), decoding an image and refusing it above the pixel limit, every frame of an animated one counted; only its first frame is ever decoded, so it is always shown still; the original goes to `kami.media.originals_disk`, any Laravel disk, private `local` by default. Conversions are served at `/media/{ulid}/{v}/{preset}-{width}.{format}` from the public disk, linked as `public/media` by `kami:install`, and crop around the Focal point, `focal_x` and `focal_y`, null for the centre. Off centre, it joins `{v}` for the presets with a ratio alone, so moving it gives each crop a new URL; the former crops wait for `kami:media:prune`. `<x-kami::image>` emits a `<picture>` with AVIF, then WebP, then the original's format family, each format kept only when a real encode test passes, and for JPEG originals only where the host loses its transparency. EXIF is stripped from Conversions, and originals stay private: `kami:install` refuses a local originals disk the web server can serve. Documents and SVG are served unchanged at `/media/{ulid}/{v}/{name}.{ext}`, an SVG under its own CSP. Alt text is required on edit unless the image is marked decorative; uploads and imports leave it missing, and a missing one renders `alt=""`. `kami:media:warm` pre-generates from the CLI the widths a page offers for each item, resuming past the files written, for one folder and its subfolders with `--folder`; `kami:media:prune` deletes the files no Media item serves, by the declared presets and the formats `kami.media.avif` allows, never by this host's encode test. Uploads above 40 MP are refused ([ADR 0017](adr/0017-conversions-generated-on-first-request.md)). A `Media` Field links items through References, read as `?Media` or, with `->multiple()`, a Collection in pick order; `->images()` refuses documents; in the admin a multiple one is `MediaGrid`, whose state is the list of ids, ordered, sorted and pruned in the browser, 1,000 items added at most at once, and a single one a Select ([ADR 0005](adr/0005-one-references-table-with-real-foreign-keys.md)).

**Cache and performance budget.** Only no-query GET/HEAD 200 responses of the Entry route on the Site's host are cached. Any core write (one listener on the Content and Media events; reordering and moving a selection of Media bump it themselves), `kami:install`, `Kami::flushCache()`, `kami:cache:clear`, `optimize:clear` or the next scheduled visibility change makes every page stale. One manifest under `storage/framework/kami/pages/` holds the Content version and the earliest visibility change across Sites; a missing or malformed one is unknown and recomputed, never read as nothing Scheduled. `Kami::withoutPageCache()` keeps a response out. The response is stored as sent, after Livewire's injected assets; an Inertia request gets a JSON copy of its own, served only to the asset version it was answered to, and never the HTML. Site fragments use `Kami::remember()`, versioned the same way, uncached while no manifest can be written, and the starter kit sets `CACHE_STORE=file`. Budgets: at most 15 cold queries per page, constant with volume, with lazy loading forbidden; no JS required; HTML ≤ 30 KB and CSS ≤ 15 KB gzipped; TTFB ≤ 30 ms cached and ≤ 200 ms uncached. A gallery of hundreds of pictures on one page has a budget of its own, proven on 718 in the Workbench: the same 15 queries and 30 ms cached, 90 KB of HTML and 1 s uncached on Infomaniak; a site stays within it by its preset's widths ([Large galleries](guide/media.md#large-galleries)). Query counts are asserted exactly in tests, and TTFB is measured with `kami:bench` on staging at the end of each rendering milestone ([ADR 0021](adr/0021-page-cache-served-before-boot-invalidated-by-one-content-version.md), [Cache and performance](https://github.com/psyao/kami/issues/20#issuecomment-6404371358)).

**Scheduler and queue.** Laravel's `Schedule` is the only declaration; `kami:tick` replaces only the due check (overdue rule) and the command launch (`Artisan::call()`, never `exec()` on the web). Kami's own side effects are written to the database first, run through `defer()`, and swept by a Scheduled task; they never need the queue. The `database` queue serves chunked work (Filament import/export, imports) and the host's jobs ([ADR 0020](adr/0020-overdue-tasks-run-in-process-from-one-tick.md)).

**Forms.** A Form is a class with `rules()`, listed in `config/kami.php`; the site writes the markup inside `x-kami::form`. Errors re-render the origin Entry with a 422, and success answers 303 to `?sent=`; a request that expects JSON gets a 200 with the Form's Confirmation or Laravel's 422 `{message, errors}`, for a site's own script or Inertia page, which Kami documents as a recipe and never ships. The public `SubmitForm` action holds the visitor checks after the origin (honeypot, origin Entry, throttle, validation), for the route and a site's Livewire action alike; a Form's own, such as a captcha, are rules in its `checks()`, validated with `rules()` and never stored or sent back as old input. Submissions (`kami_form_submissions`, no IP) are delivered per channel through `defer()`, with `kami:forms:deliver` as backstop, and deleted by the daily `kami:forms:prune` after their Form's `retention()`, 12 months by default; those of a Form no longer declared are kept. The admin shows a `SubmissionResource`, which never edits a Submission, when a Form is declared: a tab per Form, Submissions of a Form no longer declared included, an unread badge, reading under `kami.form-submissions.view`, deletion for good under `kami.form-submissions.delete` through `DeleteSubmissions`, recorded per Form in the Audit log. The mail links to it through a URL `KamiPlugin` hands the core (ADRs 0011, 0014, 0022; [ADR 0015](adr/0015-front-forms-carry-no-session.md), [Simple forms](https://github.com/psyao/kami/issues/24#issuecomment-6404536142)).

**SEO.** Meta title, description and `noindex` live on `kami_translations`, and the Social image is a reference. `<x-kami::seo />` renders `PageMeta`. hreflang uses the Locale code, and canonical URLs come from the Site URL. `KAMI_INDEXABLE` (on by default in production) drives `X-Robots-Tag`, the robots meta tag and `robots.txt`. The sitemap is an index over per-Locale files of 10,000 URLs, rebuilt by an hourly task when stale, after a core write or a passed visibility change ([ADR 0027](adr/0027-robots-and-sitemap-are-static-files-with-one-indexable-switch.md), [SEO](https://github.com/psyao/kami/issues/23#issuecomment-6404541693)).

**Menus.** Each Menu is declared with a depth of 1 to 3. An item leads to an Entry, an Archive or an allow-listed address. The Trail is computed by path prefix. `Kami::menu()` returns `MenuLink` values, and `<x-kami::menu>` renders them with no JS ([ADR 0025](adr/0025-menus-declared-in-code-one-tree-per-site.md)).

**Users, Roles and security.** The starter kit ships `administrator` and `editor`. Role changes go through `AssignRoles` and its lockout guard, from the admin, a seeder or `kami:user:grant`. Kami ships no Users screen, which would collide with a host's: the host's own (the starter kit's `UserResource`) adds the public `KamiRoles` field and offers `SetPasswordLink`'s one-time link instead of a password. MFA is required for `kami.users.manage`, with `kami:user:reset-mfa` as the rescue for a lost authenticator, `kami.health.view` shows the dashboard's "Needs attention" widget, sign-in is throttled per IP address and per email, and the reset page never reveals whether an account exists. Submissions are read behind `kami.form-submissions.view` and deleted behind `kami.form-submissions.delete`. The Audit log is read in a read-only admin screen behind `kami.audit.view` and pruned by `kami:audit:prune` after `kami.audit.retention` months. Policies cover Filament's strict authorization mode. Kami's headers apply to every response of its group; the `kami` group and the `kami.security-headers` alias are declared at boot, since `route:cache` keeps neither; `kami.security.*` shapes the front profile only; transport (HSTS) is the host's. `SECURITY.md` uses GitHub private reporting ([ADRs 0014](adr/0014-roles-in-code-checks-on-permissions.md), [0018](adr/0018-strict-nonce-free-front-csp-filament-minimum-in-the-admin.md), [0022](adr/0022-audit-log-is-a-kami-table-written-by-core-actions.md)).

**Admin layer.** `KamiPlugin` sets nothing panel-wide and works on Filament's default stylesheet, with precompiled assets and no Node; one small script and stylesheet override Filament's table markup where it falls short of WCAG 2.2 AA: the move buttons are shown in reorder mode and reached by Tab, focus stays on the moved row (#281), a selection checkbox is named with its row's title or name (#288), the Media library's breadcrumbs, a folder's path, stay shown on a phone (#727), and two rules give a badge's remove button (#510) and a filled Select's clear button (#727) WCAG 2.2 AA's 24 px target until Filament does; they also hold the behaviour and the look of `MediaGrid` (#731) and of an image's Focal point control (#729) ([ADR 0023](adr/0023-one-filament-major-per-kami-major-no-third-party-plugins.md)). Hierarchical types show one level at a time, and hand-ordered ones use Filament's native reordering, paginated, so a row moves within its page ([ADR 0023](adr/0023-one-filament-major-per-kami-major-no-third-party-plugins.md)). One Translation is edited per screen, with a Locale switcher. Three dashboard widgets, global search on Kami's panel only in plain SQL, its field rendered by Kami since Filament counts no Resource registered per configuration, admin strings in `en` and `fr`, and no remote calls: the panel draws avatars with Kami's own `Psyao\Kami\Admin\InitialsAvatarProvider`, an SVG `data:` URI, which the host's panel provider sets ([ADRs 0023](adr/0023-one-filament-major-per-kami-major-no-third-party-plugins.md), [0024](adr/0024-blocks-reach-filament-through-a-pool-of-slot-classes.md), [Admin layer](https://github.com/psyao/kami/issues/26#issuecomment-6403787037)).

**Extension.** Every public action dispatches one past-tense event after commit; one that finds its call changes nothing dispatches none; `SubmitForm` stores through `StoreSubmission`, so its event is `SubmissionStored`. Registries are `config/kami.php` and `KamiPlugin::make()`. Open classes are `Field`, `Entry`, `Term`, `EntryForm` and `EntryTable`, plus the declaration bases. There are no filters, no cancellable events and no module switches ([ADR 0029](adr/0029-sites-extend-through-events-after-commit-never-filters.md)).

**Imports.** The public `Import` class offers `start`, `entry`, `media`, `find`, `submission` and `finish`. Each source item runs in one transaction, and a checksum skips unchanged items, so resuming means running again. A Submission gets no Legacy id: `submission()` skips one stored with the same Form, Locale, `created_at` and data, and copies it with no delivery and no `SubmissionStored`. Redirects and Menu items get none either: `SaveRedirect` and `SaveMenuItem` write, record and dispatch nothing when nothing changes. Importers are site commands (`app:import:<source>`), and Kami never deletes on its own ([ADR 0026](adr/0026-imports-replay-through-legacy-ids-source-wins.md)).

**Kami inside an application.** Content is Kami's when editors write it and it only publishes, translates and links. Anything with business rules stays host code. `Kami::routes(session: true)` puts pages in the host's `web` group, at the cost of the page cache, and `Kami::routes(middleware: [...])` adds a rendering middleware such as Inertia's to the Entry and Archive routes of either mount ([ADR 0038](adr/0038-host-applications-may-mount-kami-pages-in-their-session.md), [Kami inside a custom application](https://github.com/psyao/kami/issues/33#issuecomment-6426002472)).

**Diagnostics.** `kami:doctor` reads a snapshot of the web environment that web and visit Ticks write, and a visit refreshes hourly on a server (ADR 0020). It reports `error`s and `warning`s (`--strict`), and a blocking subset runs inside `kami:install`. The last result feeds the "Needs attention" widget ([Developer tooling](https://github.com/psyao/kami/issues/31#issuecomment-6426552165)).

## Execution modes

Kami's behaviour on Infomaniak shared hosting and on a server. Host facts were measured on aguet.dev (`docs/velox-retrospective.md` §5.1); framework facts come from the [execution modes research](https://github.com/psyao/kami/blob/research/execution-modes-matrix/docs/research/execution-modes-matrix.md). The rule throughout is that one code path serves both environments, and a server only adds speed.

| Subsystem | Shared hosting (Infomaniak Web Hosting) | Server (Cloud Server or VPS) |
| --- | --- | --- |
| **Scheduler** | No crontab. The host's planner calls `GET /kami/tick/{token}` every 15 minutes at best, with a 40 s budget. Visits start a Tick through `defer()` when the last one is over 5 minutes old (10 s budget). Overdue tasks run in-process through `Artisan::call()`; `exec()` events never run on the web | `* * * * * php artisan kami:tick` in the crontab (50 s budget); the URL and visit triggers stay armed and go quiet on their own |
| **Queue** | `database` driver, drained by each Tick within its remaining budget (`queue:work --stop-when-empty --max-time`). No worker. Kami's own side effects never depend on it | The same, plus an optional `queue:work` under systemd; Redis possible for the host's own jobs |
| **Concurrent writes on SQLite** | With `transaction_mode` at `IMMEDIATE` and `busy_timeout` at 5000, a second write waits for the first, 5 s at most, then fails. Without them it may fail at once, and `kami:doctor` warns (ADR 0042) | The same |
| **Application cache** | `file` store (the starter kit's default), no tags. Locks for the Tick, Conversions and throttling go through `file` or `database`. Invalidation by version prefix | The same; Redis or Memcached possible, never required |
| **Page cache** | The reader required from `public/index.php` serves cached pages from `storage/framework/kami/pages/` with no boot, which matters because OPcache is off. Invalidated by the Content version and the next visibility change | The same mechanism, cheaper with OPcache. With several web servers, share `storage/` or turn it off |
| **Search** | Admin: Filament global search, plain SQL `LIKE` over Translation titles and slugs and Media names and alt text. No front search in the MVP (V1) | The same |
| **Images** | Intervention Image 4 through Laravel's `Image` facade, on GD or Imagick: AVIF only through Imagick on Infomaniak and for JPEG originals alone, chosen by a real encode test. One Conversion per request, under a lock, within the 60 s and 640 MB web limits. Pixel cap of 40 MP, all frames of an animation counted, of which only the first is decoded. `kami:media:warm` pre-generates over SSH | The same libraries with higher limits. nginx must reproduce the `!-f` fallback and the `public/media` headers |
| **Mail and Form delivery** | SMTP (Infomaniak, daily quotas per address); `mail()` and `sendmail` are unavailable. Delivery runs through `defer()` after the response, with `kami:forms:deliver` from a Tick as backstop | The same; sendmail possible but not needed |
| **After-response work** | `defer()` after `fastcgi_finish_request()`. Only CPU time counts against the 60 s limit, and FPM does not kill a finished request; Kami enforces its own budgets and network timeouts. An unanswered request is cut at 120 s | The same, with higher limits |
| **Sitemap and robots** | Static files in `public/` served by Apache. Rebuilt by the hourly task when stale; built on first request when missing | The same; nginx reproduces the `!-f` fallback |
| **Schema and installs** | `kami:install` over SSH (CLI, no time limit): doctor, migrate, drift check, seeds, Filament assets, Paths sync, first administrator | The same |
| **Front assets** | Built in CI by the site (Vite + Tailwind 4), with no Node on the server. Kami's admin assets ship precompiled | The same |
| **Site front stacks** | Livewire runs in the request, its update requests within the uncached budget, its sessions in `file`. Inertia renders in the browser only: SSR needs a persistent Node process. Cached HTML and Inertia JSON are served before boot | The same; Inertia SSR possible as the site's own process. Several web servers share `storage/` for sessions too |

## Dependencies

What Kami and its starter kit require, and what was rejected. Facts about the candidates come from the [candidate dependencies research](https://github.com/psyao/kami/blob/research/candidate-dependencies/docs/research/candidate-dependencies.md) (2026-10-25). CI enforces a licence allow-list (MIT, BSD-2/3-Clause, Apache-2.0, ISC) with `composer licenses` (ADR 0034).

### Required

| Package | Role | Licence | Maintenance | Rejected alternative | Shared hosting |
| --- | --- | --- | --- | --- | --- |
| `laravel/framework` `^13.46` | Framework | MIT | Laravel, active (13.38.0 at research) | none | Yes |
| `filament/filament` `^5.12.7` (official `filament/*` only) | Admin panel, through `KamiPlugin` | MIT | Filament, active (5.12.7, 2026-12) | Two majors at once; third-party Filament plugins (ADR 0023) | Yes: precompiled assets, no Node |
| `spatie/laravel-package-tools` | Registers config, migrations, views, translations and commands | MIT | Spatie, active; already pulled by Filament | A plain `ServiceProvider`, about 20 more lines ([#10](https://github.com/psyao/kami/issues/10)) | Yes |
| `ueberdosis/tiptap-php` `^2.2.1` | Parses, normalises and renders rich text in the core | MIT | Active (2.2.1, 2026-10); already required by `filament/forms` | HTML plus a sanitiser; Filament's `RichContentRenderer` (ADR 0016) | Yes, except `CodeBlockShiki` (`proc_open` + Node), never registered |
| `intervention/image` `^4.2` | Engine behind Laravel 13's `Image` facade, for Conversions; `^4.2` is the facade's floor | MIT | Active (4.4.1, 2026-10) | `spatie/laravel-medialibrary`, Glide 4, `awcodes/filament-curator` (ADR 0017) | Yes, GD or Imagick |

Kami also calls one of Laravel's own dependencies directly: `dragonmantank/cron-expression` (the Tick's overdue rule). It requires another, at `^2.12`, the first clear of the December 2026 advisories (GHSA-3jp3-hwvj-8g9p, GHSA-5gh6-chcf-gvwv), as it codes against its extension API: `league/commonmark` (BSD-3-Clause, active, pure PHP), for inline Markdown, since `Str::inlineMarkdown` adds GitHub's tables and strikethrough (ADR 0016).

### Development and starter kit

| Package or tool | Where | Role | Licence | Shared hosting |
| --- | --- | --- | --- | --- |
| `orchestra/testbench` + Workbench | Package dev | Test harness and demo Site | MIT | Not deployed |
| `pestphp/pest`, browser plugin (Playwright Chromium, axe) | Package dev; Pest itself also starter dev | Suites `Kami`, `Install`, `Browser`, `Volume`; arch tests; accessibility | MIT (Playwright Apache-2.0, axe-core MPL-2.0, CI only) | Not deployed |
| `larastan/larastan` (level `max`, no baseline), `phpstan/phpstan-deprecation-rules` | Package dev | Static analysis | MIT | Not deployed |
| `rector/rector` with `driftingly/rector-laravel`, `laravel/pint` | Package dev; `rector-set.php` and `pint.json` shared with the starter kit | Refactoring (Laravel rules from rector-laravel), style | MIT | Not deployed |
| `evilmartians/lefthook` | Package and starter dev | Git hooks from Composer, no Node | MIT | Not deployed |
| gitleaks, zizmor, `composer audit`, pcov | CI; gitleaks also in the pre-commit hook (Homebrew) | Secrets, workflow audit, advisories, coverage | MIT / PHP License | Not deployed |
| `googleapis/release-please-action` | CI | Releases from Conventional Commits | Apache-2.0 | Not deployed |
| `laravel/boost` | Package and starter dev; out of package discovery in the package | Agent guidelines and Laravel skills; Kami ships its guideline and skill under `resources/boost/` | MIT | Not deployed |
| `inertiajs/inertia-laravel` | Package dev | The page cache's Inertia contract tested over HTTP against Inertia's own middleware and responses (ADR 0040): faking its headers would test Kami against itself. Maintained by the Inertia and Laravel teams, pure PHP, no JS build | MIT | Not deployed |
| `laravel-lang/common` | Starter dev | Generates the French validation lines the site commits | MIT | Not deployed |
| Vite, Tailwind 4 | Starter, npm | Front build, run in CI | MIT | Built before deploy |

### Considered and not adopted

| Package | Replaced by | Reason |
| --- | --- | --- |
| `spatie/laravel-medialibrary` | Kami Media + `Image` facade | Polymorphic `media` table, queued conversions, `proc_open` optimisers (ADR 0017) |
| `awcodes/filament-curator`, `league/glide` | Conversions on first request | Curator pins Intervention 3; Glide keeps PHP on every hit (ADR 0017) |
| `spatie/laravel-permission`, `bezhansalleh/filament-shield` | Roles in code, Gates and Policies | Copies config into five unprefixed tables, morph pivots, global `Gate::before` (ADR 0014) |
| `spatie/laravel-activitylog` | `kami_audit_events` | Wrong grain, unprefixed table, morph pairs (ADR 0022) |
| `spatie/laravel-csp` | `SecurityHeaders` middleware | Nonce model fights the page cache (ADR 0018) |
| `spatie/laravel-responsecache` | Kami page cache | Full boot per hit; tag-less `clear()` empties the store (ADR 0021) |
| `spatie/laravel-translatable`, `lara-zeus/spatie-translatable` | `kami_translations` + typed columns | JSON storage rejected (ADRs 0006, 0013); official plugin abandoned |
| `kalnoy/nestedset`, `solution-forest/filament-tree` | Adjacency + `position`, native `reorderable()` | No LICENSE file, stale; issues disabled, Velox bugs (ADR 0023) |
| `spatie/laravel-sitemap`, `spatie/laravel-feed`, `ralphjsmit/laravel-seo` | Static sitemap (`XMLWriter`), Blade RSS view, SEO columns | Little code, and the sitemap needs to be static (ADR 0027, [#21](https://github.com/psyao/kami/issues/21), [#23](https://github.com/psyao/kami/issues/23)) |
| `spatie/laravel-honeypot` | Kami's honeypot and throttle | Timestamp check meaningless on a cached page (ADR 0015) |
| `spatie/laravel-settings`, `spatie/laravel-tags`, `spatie/eloquent-sortable`, `spatie/laravel-sluggable` | `SiteSettings` Global Set, Taxonomies, `position`, slug on Translations | Covered by the domain model (ADRs 0002, 0013, 0029) |
| `mpociot/versionable` | Revisions are V1, on `EntrySnapshot` | Stale; not in the MVP (ADR 0019) |
| `laravel/scout` | Plain SQL admin search | No front search in the MVP; see open decisions |

## Quality and release

- **Tests.** Testbench + Workbench and four suites. CI runs seven jobs on every pull request: MariaDB 10.11 at the PHP floor with lowest dependencies under `tests/infomaniak.ini`; SQLite with static checks; SQLite with coverage of at least 90 % of the core outside `Admin` by the `Kami` suite; PostgreSQL 15; MySQL 8.4; `Browser`; and an Apache + FPM shared-hosting smoke of the starter kit. The `Volume` suite (30,000 Entries and 50,000 Media, two to three minutes) runs on the four engines on every pull request and nightly. `HostingTest` forbids `proc_open`, `Process`, `Concurrency` and `ShouldQueue` in Kami's code ([ADR 0031](adr/0031-public-repository-full-ci-matrix-on-every-pull-request.md), [Test strategy](https://github.com/psyao/kami/issues/29#issuecomment-6425423526)).
- **Documentation.** `docs/guide/` ships with the package and changes with public behaviour. `docs/reference/` is generated by `composer reference` and checked fresh in CI. Design material is `export-ignore`d ([Developer tooling](https://github.com/psyao/kami/issues/31#issuecomment-6426552165)).
- **Releases.** release-please on push to `main`. In 0.x, `!` bumps the minor and `feat`/`fix` bump the patch, and every release gets an `UPGRADING.md` section, renamed on the release pull request from the standing `## Unreleased` that pull requests write to (#604). The head of [`UPGRADING.md`](../UPGRADING.md) states the public contract, what it covers and what it does not; the surface snapshot follows the part of it that code can list. Deprecations are announced one minor ahead. The previous major gets security fixes for 6 months ([Release policy and licence](https://github.com/psyao/kami/issues/30#issuecomment-6426631878)).

## Risks and open decisions

### Risks

| Risk | Mitigation | Source |
| --- | --- | --- |
| The admin CSP stays weak (`'unsafe-eval'`, inline styles) until Livewire's CSP-safe build works with Filament | Nonce on inline scripts; `connect-src`, `img-src` and `frame-ancestors` locked; tightened when upstream allows | ADR 0018 |
| One install-wide front CSP: a site whose Livewire or Alpine leaves the four conditions weakens every page | Pages under the front policy turn on Livewire's CSP build and turn off its progress bar, unless the site allows `'unsafe-eval'`, the admin keeping the full build; `kami:install` publishes Livewire's assets; tested in a browser; `kami:doctor` warns when those assets are missing or stale and reports each weakening | ADRs 0018, 0040 |
| A Livewire minor release changes what its bundle needs from the CSP, or how it injects its assets | The `Browser` suite clicks a real component under the strict CSP; the page cache stores what was sent | ADRs 0021, 0040 |
| Every Filament major costs a Kami major | Filament confined to `Admin`; no third-party plugin; sites keep Filament in two folders | ADRs 0011, 0023 |
| Boot cost without OPcache: Filament's providers on front requests, the autoloader mode | Measured in the first milestones; the page cache skips the boot for hits | [#20](https://github.com/psyao/kami/issues/20) |
| A stuck deferred callback holds one of the host's 20 FPM workers, and the host never stops it (measured up to 600 s) | Kami enforces its own Tick budgets and network timeouts | Retrospective §5.1 |
| The Tick token reaches the planner's failure e-mails, with the response body | The tick response names failing tasks, never a trace or a path; the token can be rotated with `kami:tick:url` | Retrospective §5.1 |
| An identical "KAMI" mark covers software (classes 9 and 42) in the EU, the USA and elsewhere, though not in Switzerland | Risk accepted by Steve after the check of 2026-10-27: the product is presented as "Psyao Kami"; a challenge would mean a rename, cheap before M9 and a production migration after | Retrospective §5.1, [#38](https://github.com/psyao/kami/issues/38) |
| PHP 8.5 floor for host applications (kawaiidream.net runs 8.2.35) | The floor can be lowered in a minor; kawaiidream moves to 8.5 before Kami joins it | [#30](https://github.com/psyao/kami/issues/30), [#33](https://github.com/psyao/kami/issues/33) |
| Ceiling of 64 Blocks per install | Upgrade path named in `BlockSlot`: classes generated into `bootstrap/cache` | ADR 0024 |
| Coarse invalidation: any write empties the page cache | Deliberate for small sites; dependency tracking is a V1 option | ADR 0021 |
| The sitemap is rebuilt in one task run, which fits 30k Entries but not 1 M | Resume across Ticks, an internal change | ADR 0027 |
| A solo maintainer working in phases: the playground, backports, CI drift | One local playground update per milestone, a staging deploy only where the real host matters; a bounded 6-month security window; the CI smoke on the starter kit's `next`, merged at each release into `main`, which `laravel new` installs | [#29](https://github.com/psyao/kami/issues/29), [#30](https://github.com/psyao/kami/issues/30), [#31](https://github.com/psyao/kami/issues/31), ADR 0039 |

### Open decisions

None blocks the MVP; each has a door that the MVP keeps open.

- **Front search.** `docs/brief.md` names Scout with the database driver as the default. The MVP ships no front search (V1). It has only the admin's plain-SQL global search, so Scout is decided with front search.
- **Personal data tools.** The brief asks for export and erasure of personal data. The MVP has retention (Submissions and the Audit log, 12 months) and deletion. Per-person access and erasure requests are a V1 door ([Simple forms](https://github.com/psyao/kami/issues/24#issuecomment-6404536142)).
- **Deferred to V1** (`docs/roadmap.md`, "Deferred to V1"): the block editor, video and audio, chunked uploads, admin-edited interface strings, Locale per domain or subdomain, a designed default theme, revisions, overridable core Resources, and the Larastan stubs of `kami:types`.
- **Doors named in ADRs.** Multisite activation, which adds a current-Site resolver and per-host robots and sitemap (ADRs 0004, 0027). Also: working copy, scheduled unpublication and autosave (ADR 0019); remote storage for Conversions (ADR 0017); ownership rules and a host Role source (ADR 0014); a tree page for hierarchy (ADR 0023); a generic oEmbed Block and tables in rich text (ADR 0016); JSON-LD ([SEO](https://github.com/psyao/kami/issues/23#issuecomment-6404541693)); the generic WordPress importer (ADR 0026).

## Decision records

All ADRs live in `docs/adr/`. Gaps in the numbering are numbers reserved for parallel tickets and never used.

| ADR | Decision |
| --- | --- |
| [0001](adr/0001-package-plus-starter-kit.md) | Package plus starter kit, always a Filament plugin |
| [0002](adr/0002-every-content-item-is-an-entry.md) | Every content item is an Entry, in all its Locales |
| [0003](adr/0003-ulid-primary-keys.md) | ULID primary keys |
| [0004](adr/0004-sites-declared-in-code.md) | Sites declared in code, `site` handle on rows |
| [0005](adr/0005-one-references-table-with-real-foreign-keys.md) | One References table, real foreign keys |
| [0006](adr/0006-field-values-in-a-table-per-content-type.md) | Field values in a table per Content Type |
| [0007](adr/0007-content-types-declared-as-classes-filament-through-site-forms.md) | Content Types as classes; Filament through site forms |
| [0008](adr/0008-one-paths-table-for-urls-and-redirects.md) | One paths table for URLs and Redirects |
| [0009](adr/0009-entries-render-through-a-content-type-hook.md) | Rendering through `render()` |
| [0010](adr/0010-internal-namespaces-and-public-surface-snapshot.md) | `Internal` namespaces and surface snapshot |
| [0011](adr/0011-filament-confined-to-admin-and-writes-through-core-actions.md) | Filament in `Admin`, writes through core actions |
| [0012](adr/0012-unpublished-content-hidden-by-default.md) | Unpublished content hidden by default |
| [0013](adr/0013-translations-own-per-locale-state-with-field-fallback.md) | Translations and Field fallback |
| [0014](adr/0014-roles-in-code-checks-on-permissions.md) | Roles in code, checks on Permissions |
| [0015](adr/0015-front-forms-carry-no-session.md) | Front forms carry no session |
| [0016](adr/0016-rich-text-is-a-kami-document-normalised-on-write.md) | Rich text normalised on write, Blocks |
| [0017](adr/0017-conversions-generated-on-first-request.md) | Conversions on first request |
| [0018](adr/0018-strict-nonce-free-front-csp-filament-minimum-in-the-admin.md) | Strict front CSP, Filament minimum in the admin |
| [0019](adr/0019-publication-is-read-time-state-on-translations.md) | Publication as read-time state |
| [0020](adr/0020-overdue-tasks-run-in-process-from-one-tick.md) | Overdue tasks from one Tick |
| [0021](adr/0021-page-cache-served-before-boot-invalidated-by-one-content-version.md) | Page cache before boot, one Content version |
| [0022](adr/0022-audit-log-is-a-kami-table-written-by-core-actions.md) | Audit log in a Kami table |
| [0023](adr/0023-one-filament-major-per-kami-major-no-third-party-plugins.md) | One Filament major per Kami major |
| [0024](adr/0024-blocks-reach-filament-through-a-pool-of-slot-classes.md) | Block slot classes |
| [0025](adr/0025-menus-declared-in-code-one-tree-per-site.md) | Menus declared in code |
| [0026](adr/0026-imports-replay-through-legacy-ids-source-wins.md) | Replayable imports |
| [0027](adr/0027-robots-and-sitemap-are-static-files-with-one-indexable-switch.md) | Static robots and sitemap |
| [0029](adr/0029-sites-extend-through-events-after-commit-never-filters.md) | Events after commit, no filters |
| [0031](adr/0031-public-repository-full-ci-matrix-on-every-pull-request.md) | Public repository, full CI matrix |
| [0034](adr/0034-mit-licence-held-for-good.md) | MIT for good |
| [0035](adr/0035-package-migrations-append-only-squashed-only-in-a-major.md) | Append-only package migrations |
| [0038](adr/0038-host-applications-may-mount-kami-pages-in-their-session.md) | Host applications may mount Kami pages in their session |
| [0039](adr/0039-starter-kit-next-branch-requires-kami-dev-main.md) | Starter kit `next` branch on Kami's `dev-main` |
| [0040](adr/0040-site-code-may-render-the-front-with-blade-livewire-or-inertia.md) | Site code may render the front with Blade, Livewire or Inertia |
| [0041](adr/0041-dependencies-move-for-a-reason-bots-only-outside-composer.md) | Dependency floors move for a reason |
| [0042](adr/0042-sqlite-connections-take-the-write-lock-first-set-by-the-site.md) | SQLite's write lock taken first, set by the site |
