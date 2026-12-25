# Publishing

Each Translation of an Entry has its own publication: a Draft, Scheduled or Published state, evaluated when the page is read, so nothing waits on a scheduled task (ADR 0019). Every write goes through `SaveEntry`, which applies the rules below whoever calls it: the admin, a seeder, a command or an import. Declaring types is in [Content types](content-types.md), Locales in [Multilingual](multilingual.md).

## SaveEntry does not authorise

`Psyao\Kami\Content\Actions\SaveEntry` trusts its caller, as Eloquent does (ADR 0011). It never checks who is saving or whether they may publish. Code that calls it from a request, such as a site's own controller, checks the User's Permissions first. The admin does so through its Policies.

The fifth argument is that User, or `null` for imports and the CLI. Kami records it, never checks it:

<!-- kami:example article -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Actions\SaveEntry;

app(SaveEntry::class)->handle(Article::class, $values, $entry, 'en', $request->user());

$entry->created_by; // the Creator's User key, set when the Entry is created
$entry->updated_by; // the Last modifier's, set on every save
```

Deleting a User leaves both `null` on the Entries they touched.

The admin names both as the panel names Users: under the edit page's heading, and in the **Created by** and **Last modified by** columns, hidden until shown from the table's column menu. A save from code, or a User deleted since, shows as nobody. The columns load every row's Users in one query each, and only while shown; on a panel whose Users are not Eloquent models they are left out. The admin reads them through `creator` and `lastModifier` relations it adds to `Entry`: they are not public, so read the keys above in your own code.

## Inside your own transaction

Each core action runs in a transaction of its own. When another request got ahead of it, a Parent deleted meanwhile or a Media item just used for instance, most answer the refusal they give when it was so from the start. When the row they change is itself gone, they throw Laravel's `ModelNotFoundException`, and those that delete it have nothing left to do. To make several writes succeed or fail together, in an import or a command, call the actions inside your own `DB::transaction()`, with several attempts:

<!-- kami:example article -->
```php
use App\Content\Article;
use Illuminate\Support\Facades\DB;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Entry;

// Both Translations, or neither.
DB::transaction(function () use ($id): void {
    $entry = Entry::query()->withUnpublished()->findOrFail($id);

    app(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour'], $entry, 'fr');
    app(SaveEntry::class)->handle(Article::class, ['title' => 'Hello'], $entry, 'en');
}, attempts: 3);
```

- **Why several attempts.** The database may stop a transaction that another one got ahead of, and only running the whole of it again answers. MariaDB does so by default from 11.6.2 on, where `innodb_snapshot_isolation` is on: writing or locking a row that changed since the transaction first read ends it with error 1020, `Record has changed since last read`. A deadlock on MySQL, MariaDB or PostgreSQL does the same. With one attempt, your code gets that database error in place of the refusal. With several, Laravel runs the closure again, which reads what the other request wrote: the write succeeds, or ends in the usual `ValidationException`.
- **Read your models inside the closure**, as above. A model read before it keeps what a run that was rolled back left on it: a second run could then skip a move under another Parent, with no error.
- **Catch such an error outside the transaction**, never inside: the transaction is over by then, and what your closure writes next would no longer be part of it. A `ValidationException` can be caught inside.
- **Put the attempts on the outermost transaction.** Laravel runs no nested one again.
- **Keep other effects out of the closure**, such as a mail or a call to another service: it can run more than once. Content events wait for the commit, so your listeners hear only of the run that succeeded.

This depends on the database and its version, not on the hosting: shared hosting and a server behave the same. A call with no transaction around it, as in the admin, needs none of this.

## Concurrent edits

Pass the Entry's `updated_at` as you loaded it, and `SaveEntry` refuses to save over a change made since, by anyone and in any Locale: the Entry is compared, and every save touches it. The `ValidationException` is on `updated_at`; its message names the Last modifier, as the panel names Users, and the time in the Site's time zone. A save from code, or by a User deleted since, names nobody.

<!-- kami:example article -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Actions\SaveEntry;

app(SaveEntry::class)->handle(Article::class, $values, $entry, 'en', $request->user(), updatedAt: $loadedAt);
```

Left out, as by imports, seeders and commands, nothing is checked. The comparison stops at the second the column holds, with no lock: two saves within the same second can both pass. The admin's edit page passes the date it loaded and shows the refusal on a notification; reloading the page shows the other change, and loses what was typed.

## States

| State | Stored as | Visible |
| --- | --- | --- |
| Draft | `status` `draft` | never |
| Scheduled | `status` `published`, `published_at` to come | from `published_at` on |
| Published | `status` `published`, `published_at` reached | yes |

A Translation that is not visible answers 404 and is left out of queries unless they call `withUnpublished()`.

<!-- kami:example -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Actions\SaveEntry;

$save = app(SaveEntry::class);

$entry = $save->handle(Article::class, ['title' => 'Hello', 'author' => 'Ada']);                     // Draft
$save->handle(Article::class, ['status' => 'published'], $entry);                                    // Published now
$save->handle(Article::class, ['status' => 'published', 'published_at' => '2027-01-01 09:00'], $entry); // Scheduled
$save->handle(Article::class, ['status' => 'published', 'published_at' => '2020-05-01'], $entry);    // backdated
$save->handle(Article::class, ['status' => 'draft'], $entry);                                        // unpublished
```

- Publishing with no `published_at` publishes now.
- A past date backdates: the page is visible at once and shows that date.
- A date to come schedules: the page appears at that moment, with no task to run.
- A `published_at` value is stored as UTC (`app.timezone`) without conversion: a string keeps its clock time, any offset in it ignored, and so does a date in another time zone. For a time in the Site's time zone, convert it: `CarbonImmutable::parse('2027-01-01 09:00', 'Europe/Zurich')->utc()`.
- Unpublishing keeps `published_at`, so republishing without a date keeps the original one.

After each write and each `kami:install`, Kami records the next visibility change, the earliest date a Scheduled Translation of any Site appears, in the [page cache](page-cache.md#when-pages-go-stale)'s manifest. The page cache reads it with no query to know when cached pages go stale, so nothing needs to run at that moment.

### In the admin

The dashboard starts from the work. **Recently edited** lists the 10 Entries changed last, by anyone, Drafts included, and **Scheduled** the next 10 Translations to appear, with their Locale and date in the Site's time zone. Both show only the types the User may `view` and leave the Trash out. A row opens the Entry's screen when the User may edit it there; a published Translation the User may not edit, without `publish`, shows with no link.

The create form saves a Draft with **Save draft**, or publishes with **Publish**. The edit form's **Save changes** keeps the Translation's state, and **Publish** or **Unpublish** changes it. The edit page's subheading shows the state, Draft, Scheduled with its date, or Published. **Publish** with the publication date blank publishes now; a past date backdates; a date to come schedules, and the button then reads **Schedule**. Unpublishing a Parent hides its children with it, as their addresses sit under its own: **Unpublish** then asks first, naming the children visible in that Locale, on the edit page and in the list's bulk **Unpublish** alike; a Parent with none unpublishes at once. The date is entered and listed in the Site's time zone, `timezone` in `config/kami.php`, and stored in UTC. Publish and Unpublish appear only to a User with the type's `publish` Permission, and only that User may change the publication date: without it, a Scheduled Translation cannot be brought forward. Each Locale's Translation is published from its own screen, described in [Multilingual](multilingual.md#in-the-admin); **View on the site** opens its public URL while it is visible. Publishing, by **Publish**, **Schedule** or the list's bulk **Publish**, and saving a published or Scheduled Translation, warn without stopping it of the images its Media Fields show without alt text, naming the first 10 ([Media](media.md#alt-text-caption-and-credit)); a Draft is never warned about.

## Preview

The create and edit pages of a type with a URL have a **Preview** button. It opens a tab named `kami-preview` showing the form as it stands, unsaved, rendered by the type's own `render()` in the Locale edited, as visitors would see the page once saved. Clicking it again refreshes that tab instead of opening another. Global Sets and types declared with no URL have no Preview.

Nothing is saved: no event, no reminder, no change to `updated_at` or to the next visibility change. The form is checked as for a Draft, so a value a save would refuse, such as text over a Field's `max`, shows its error on the form instead of a Preview, while a required value left blank does not stop it. What the User's Permissions keep from a save, such as the publication date without `publish`, stays as stored in the Preview too. An Entry the form links to appears only if visitors could read it: a Draft target is left out, as on the public page.

The Preview is held in Laravel's cache for one hour under a random token, never in the session, so the `file` and `database` stores of shared hosting serve it. It answers at `/{panel}/kami/preview/{token}` to the User who made it, signed in and holding the type's `view` Permission; anyone else, and anyone after the hour, gets a 404. Its response carries the front's headers rather than the panel's, with `X-Robots-Tag: noindex, nofollow` and `Cache-Control: no-store`; only its `Cross-Origin-Opener-Policy` is `unsafe-none`, so the admin can find the tab again on the next click. To tell the editor where they are, the site's layout renders `<x-kami::preview-banner />`, which [Routing and rendering](routing-and-rendering.md#the-preview-banner) describes.

## Preview links

A Preview shows only its author. To show a Translation to someone without an account, a User holding the type's `share-preview` Permission opens **Preview links** on the edit page. The dialog lists the links of the Translation edited that have not expired, each with its expiry and the User who created it, and revokes any of them. Its form creates a link expiring in 7 days, or any number from 1 to 30: a link never lasts longer. Types with no URL, Global Sets included, and a Locale with no Translation yet have none.

The full link shows once, in a dialog with a button copying it; it never passes through the session or the cache. Kami stores only the SHA-256 hash of its 32-byte random token, so neither the database nor the admin can show it again: a lost link is revoked and replaced.

The link answers at `/kami/share/{token}` on the Site's URL, to anyone holding it, with no session: it shows the Translation as last saved, Draft or Scheduled included, rendered by the type's `render()` in the link's Locale. Each request reads the stored state, so the reader always sees the latest save. An Entry it links to appears only if visitors could read it, as in a Preview. The site's [`<x-kami::preview-banner />`](routing-and-rendering.md#the-preview-banner) says when the link expires.

An unknown, expired or revoked link is a plain 404, and so is the link of an Entry in the Trash; restoring the Entry brings an unexpired link back. Hard deletion removes its links. The response carries the front's headers with `X-Robots-Tag: noindex, nofollow`, `Cache-Control: no-store` and `Referrer-Policy: no-referrer`, so the token leaves through no outbound link.

Expired links stay in `kami_preview_links` until `Kami::schedule()`'s daily `model:prune` deletes them ([Scheduler](scheduler.md)). The expiry is checked on every read, so a link left there opens nothing.

## Validation

Invalid values throw Laravel's `Illuminate\Validation\ValidationException`, with each error on the value it concerns, as a form request would. The admin shows them on their Field; your code catches them like any other validation error. Nothing is written when a save fails, and the Entry you passed holds what it held before the call, so you can correct the values and pass it again. An Entry deleted for good since you read it has no value to correct: `SaveEntry` throws Laravel's `ModelNotFoundException`, which a request answers with a 404, and records and dispatches nothing.

On every save, Drafts included:

- A Field's `->rules([...])` apply. They take any Laravel rule; a blank value passes them unless the rule is implicit, such as `required`.
- A handle the type does not declare is refused.
- `status` is `draft` or `published`; `published_at` is a date.
- `''` and `[]` are stored as `null`, so a blank Translatable Field falls back to the default Locale.
- A value fits its column: 255 characters in a `string` column, 65,535 bytes in a `text` one, on every engine. Text is valid UTF-8, which only SQLite would otherwise store: the title, a `string` or `text` value, and a `RichText` document.
- A slug can answer at its URL: no space, control character, `?`, `#`, `%` or `\`, no empty segment and no `.` or `..` segment. Accents and `/` between segments are fine. In the default Locale, a Path may not start with another Locale's code, which would answer in that Locale: a type at the root cannot take the slug `en`. No Path starts with `media`, where [Media Conversions](media.md#conversions) answer: a type at the root cannot take the slug `media`.

When the Translation is saved as `published`, Scheduled included, `title`, `slug` and every `->required()` Field must have a value, Shared Fields too. A Draft may be incomplete, even without a title, but it cannot blank a `->required()` Shared Field holding a value while another Translation of the Entry is Published or Scheduled, as that Translation reads it. Neither can a `'*'` call:

```php
public function fields(): array
{
    return [
        Text::make('summary')->rules(['max:200']),
        Text::make('author')->shared()->required(),
    ];
}
```

Values left out of a call keep their stored ones, and the rules apply to the Translation as it will be once saved: publishing a complete Draft takes only `['status' => 'published']`.

### Scope

Each value is written to its scope. With a Locale, a Shared Field goes to the Entry's one shared value and a Translatable Field to that Locale. With the Locale `'*'`, a translatable type writes only its Shared Fields of an existing Entry: no Translation is created, a call with no Entry throws an `InvalidArgumentException` as it would leave an Entry with no Translation, and `title`, `slug`, `status`, `published_at` or a Translatable Field in that call is refused. An untranslatable type always writes its single `'*'` Translation, whatever Locale is passed.

## Slugs and Paths

A blank slug is made from the title: `Hello world` gives `hello-world`. A given slug is stored lowercase, NFC, percent-decoded and without leading or trailing slash: `/Caf%C3%A9/` gives `café`. The Translation's Path is its type's Prefix and its slug, as [Routing and rendering](routing-and-rendering.md) describes.

A Path is unique within a Site and Locale. Saving a Translation whose Path another one holds there fails on `slug`; the same slug in another Locale or Site is fine. Drafts hold their Path too, so a page does not lose its address while it is being written.

Changing a slug moves the Path: the old address answers 404. Kami does not redirect it yet.

In the admin form, leaving the title field fills the slug with what saving would derive, in the Locale of the screen, for a Translation with no stored slug. It keeps following the title while the slug is blank or still the slug of the previous title, so a slug typed by hand is never overwritten; emptying it lets filling resume. A stored slug never changes with the title: its help text warns instead that changing it moves the address.

## Reacting to content

The core actions dispatch Content events, in `Psyao\Kami\Content\Events`, so your code reacts to a write without changing it (ADR 0029). There is no event before a write and none can cancel one: validation belongs to the type's declaration.

| Event | Dispatched when | Properties |
| --- | --- | --- |
| `EntrySaved` | every save | `entry`, `locale`, `created`, `actor` |
| `EntryPublished` | the save made the Translation visible, published now or backdated; or a Scheduled Translation's moment came | `entry`, `locale`, `scheduled`, `actor` |
| `EntryUnpublished` | the save returned a published Translation to Draft | `entry`, `locale`, `actor` |
| `EntryTrashed` | `TrashEntry` moved the Entry to the [Trash](content-types.md#the-trash) | `entry`, `actor` |
| `EntryRestored` | `RestoreEntry` brought it back | `entry`, `actor` |
| `EntryDuplicated` | `DuplicateEntry` [copied the Entry](content-types.md#duplicating-an-entry), with no `EntrySaved` | `source`, `copy`, `actor` |
| `EntryDeleted` | `DeleteEntry` [deleted it for good](content-types.md#deleting-for-good) | `entryId`, `type`, `site`, `replacementId`, `actor` |
| `TranslationDeleted` | `DeleteTranslation` [deleted a Translation](content-types.md#deleting-a-translation) | `entryId`, `type`, `site`, `locale`, `actor` |

- `entry` is the Entry as saved, with its Translations and Field values loaded; `locale` is the Locale written, or `'*'` for an untranslatable type and a Shared-only call. `created` is `true` when the save created the Entry, not when it added a Locale. `actor` is the User passed to `SaveEntry`, `null` for imports and the CLI.
- `EntryDeleted` and `TranslationDeleted` carry values rather than models, as the rows are gone: a queued listener has nothing to reload. `replacementId` is `null` when the addresses answer 410.
- Scheduling a Translation dispatches `EntrySaved` only. Its `EntryPublished` comes with the first Tick after its moment, from `kami:announce-publications`, every minute in `Kami::schedule()` ([Scheduler](scheduler.md)), with `scheduled` `true` and `actor` `null`. The page is visible at its moment whether or not a Tick runs: only the event waits. A save after its moment, before the command announced it, dispatches it instead, with `scheduled` `true` and the save's `actor`. So does `RestoreEntry`, with the restoring `actor`, for a Translation whose moment came while its Entry was in the Trash, or just before, and that the command passed meanwhile; one whose moment the command has yet to reach is left to it. Each Translation is announced once, whichever of them comes first, two requests at the same second included: what is left to announce is kept in the database, and only one of them can take it. The command's first run announces nothing and starts from then; it remembers its last run in `storage/framework/kami/announced-at`. A run whose database read fails leaves what is due to the next one. A listener that throws there is reported, the command exits with a failure that `kami:doctor` shows, and that announcement is not retried.
- Events are dispatched once the write is committed. When you call a core action inside your own `DB::transaction()`, they wait for that transaction to commit and are dropped if it rolls back ([Inside your own transaction](#inside-your-own-transaction)), so a listener never sees a write that did not happen.
- An exception thrown by a listener reaches the caller, after the write is committed: a failed side effect is visible, never silent.

Listen to them as to any Laravel event, for instance in a service provider's `boot()`:

<!-- kami:example -->
```php
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Psyao\Kami\Content\Events\EntryPublished;

Event::listen(function (EntryPublished $event) {
    Mail::to('editors@example.com')->send(new Published($event->entry->url($event->locale)));
});
```

Listeners run in the request, synchronously. A listener that implements `ShouldQueue` waits for a queue worker, which shared hosting does not have; there, `defer()` runs slow work after the response, at the risk of losing it. Kami's own work (Paths, validation) never listens to these events, so faking them in a test changes nothing else.
