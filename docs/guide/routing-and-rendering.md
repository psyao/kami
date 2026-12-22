# Routing and rendering

How a visitor reaches an Entry: Kami answers each Entry's Path with one route, and its Content Type turns the Entry into a page. The same route answers a type's [Archive](#archives), the list of its Entries; its [Feed](#feeds) has a route of its own. Declaring types and writing Entries is in [Content types](content-types.md).

## Kami's route

Call `Kami::routes()` in `routes/web.php`:

```php
use Psyao\Kami\Facades\Kami;

Route::get('/contact', ContactController::class);

Kami::routes();
```

It registers a single fallback route, so your routes always win: `/contact` stays yours even if an Entry claims it, and an address nobody claims answers your application's 404. Until you call it, Kami adds no route at all.

Kami's route runs in its own `kami` middleware group, without the `web` group's session, cookies and CSRF protection, even when it is called inside that group. A page then sets no cookie. An application whose members sign in keeps its session on Kami's pages with `Kami::routes(session: true)` ([Existing application](existing-application.md#keep-your-members-signed-in)). The group also sends Kami's Content Security Policy and security headers ([Security](security.md)). After a page it sends, once no Tick ran for five minutes, it starts one, as the admin does ([Scheduler](scheduler.md#on-shared-hosting)).

A middleware your pages render through, such as an Inertia site's `HandleInertiaRequests`, goes to `Kami::routes()` rather than to the `kami` group, which Kami declares itself:

```php
use App\Http\Middleware\HandleInertiaRequests;

Kami::routes(middleware: [HandleInertiaRequests::class]);
```

It runs on every answer of Kami's fallback route, after the `kami` group, on either mount and from a cached route table: an Entry's page, an [Archive](#archives)'s and a Term Archive's, but also the 404 of an address no Entry holds and the 301 or 410 of a former one. A page the [page cache](page-cache.md) serves answers before it runs. The Tick, media, Preview links, the sitemap, [Feeds](#feeds) and the form route never get it. Without `session: true` there is no session to read: shared props must not read one, and Inertia's `errors` prop stays empty ([Front stacks](front-stacks.md#inertia)).

Beside Entries, `Kami::routes()` answers `/kami/tick/{token}`, named `kami.tick`, for a host's planner, with no session either. It answers 404 until `KAMI_TICK_TOKEN` is set ([Scheduler](scheduler.md#on-shared-hosting)).

It also answers `POST /kami/forms/{handle}`, named `kami.form`, where each [Form](forms.md#after-a-submission) posts, in the `kami` group.

## Paths

Each Entry has a Path: its type's Prefix, then its slug, as `articles/hello-world`. On a [hierarchical type](content-types.md#hierarchical-types), its ancestors' slugs in the same Locale come between, as `bloc-note/symfony/installation`; a child has no Path in a Locale where one of its ancestors has no slug yet, and gets one once it has. It is stored lowercase, without leading or trailing slash, and holds at most 500 characters, ancestors' slugs included: a save that would make one longer fails on the slug, or on the Parent for a move. A request is matched to it with one indexed read, byte for byte on every engine: `/café` and `/cafe` are two addresses.

A live address sent with a trailing slash, as `/articles/hello-world/`, answers one 301 to the address without it, on the Site's URL, its query string kept. That goes for an Entry, an Archive, a Term Archive, a Feed and a Locale's home; `/` stays as it is. A [Redirect](redirects.md)'s source answers the same with or without the slash, in one step, and so does an address that answers 404 or 410. Your web server needs no trailing-slash rule, on shared hosting or on a server: Laravel's own, in `public/.htaccess`, adds a second 301 before a Redirect's.

The default Locale's Paths start at the root; another Locale's sit under its code, as `/en/articles/hello-world`. See [Multilingual](multilingual.md).

A [Singleton](content-types.md#singletons)'s Path is its Prefix, and a [type with no URL](content-types.md#types-with-no-url) has none.

An Entry answers only while it is visible, and its ancestors too. A Draft, an Entry whose publication date is still to come, an Entry under one of those, or an address no Entry holds answers 404, and `$entry->url()` is `null` for each, so Kami's components and the sitemap leave them out. A child of a Scheduled Parent answers once the Parent's date has come, with no task to run. A listing of yours that builds its own links from slugs can still link to such an Entry: build them with `url()`. The same read that matches the Path checks the ancestors, whatever the depth. The address of an Entry [deleted for good](content-types.md#deleting-for-good) answers 301 to its replacement's current URL, or 410 Gone.

### Changing an address

When a slug, a Parent or a Prefix changes, the former address keeps answering, as a 301 to the Entry's current URL, once the Translation has been public: its publication date has passed, even if it was unpublished or rescheduled to a later date since. A Redirect always leads to the final address in one step, so a bookmark, a search result or a browser's cached Redirect never ends on a 404. A Translation never public moves without leaving anything behind. On a hierarchical type, a Parent's new slug or new place moves its descendants with it, in the same save, each former address following the same rule; when one of their new addresses is taken, the save fails on the slug. A new Parent moves the Entry in every Locale.

A Redirect lasts until another Entry takes its address, which replaces it, and you can change or delete it, or write your own: see [Redirects](redirects.md). A Draft given a past publication date by hand counts as public too: its former address answers 404 until the Entry is visible, then redirects.

### Reserved paths

Kami answers some addresses itself, so no Path may take them, in any Locale: `media`, `sitemaps` and `kami` as first segment, `sitemap.xml` and `robots.txt` whole, the Prefix of each type with an [Archive](#archives), as `articles`, and the address of each [Feed](#feeds): `feed` whole once a type offers one, and its Prefix followed by `feed`, as `articles/feed`. In the default Locale, no Path may start with another Locale's code either, as `/en/…` belongs to English. Saving such a slug fails on the slug field, saying why: "This address is used by the site itself.", or "This address belongs to the EN version." for another Locale's code. A type whose Prefix takes one, a [Singleton](content-types.md#singletons)'s Prefix as a whole Path included, fails at boot.

Adding a Locale later can hide a Path saved before: a page at `/de/about` stops answering once `de` is a Locale, a page at `/articles` once a type with that Prefix has an Archive, and one at `/feed` or `/articles/feed` once a type offers a Feed. `kami:doctor` lists those Paths; change their slug. The check covers a Path built from a slug: a nested Entry's Path, built from its ancestors' slugs, that lands on an Archive's Prefix or a Feed's address is only reported by `kami:doctor`.

## After a deploy

Saving an Entry reserves its Path, a Draft's included. A change in code moves Paths only when `kami:install` runs, as every deploy does ([Deployment](deployment.md#later-deploys)):

- a new Prefix moves the type's Entries to their new addresses; the former ones redirect there [once public](#changing-an-address);
- a new Locale gives each Entry of an untranslatable type its Path there;
- a nested Entry saved before 0.10, whose Path held its slug alone, moves under its ancestors' Paths;
- a Path whose Translation is gone is deleted.

`kami:install` prints what it did, as `Paths: 0 created, 12 rewritten, 0 deleted.`, and changes nothing when nothing changed. It reads the Entries in batches, so its memory stays flat whatever their number. It runs from the command line only, never in a request.

When a new address is already another Entry's, `kami:install` names both and fails, leaving that Path where it was: change one of the two slugs in the admin, then run it again. Until the next `kami:install`, `kami:doctor` warns that Paths do not follow the declarations.

A nested Entry saved before 0.10 under long slugs can call for a Path longer than 500 characters. `kami:install` names the Entry and fails, leaving its Path where it was, and `kami:doctor` warns about it until it fits: shorten its slug or an ancestor's in the admin, then run `kami:install` again. Until then, the Entry answers nowhere.

Kami leaves the Paths of a Locale or a type you removed from `config/kami.php` as they are, with their Entries; `kami:doctor` lists them ([Multilingual](multilingual.md#locales)), until a [migration deletes them](content-types.md#schema-changes).

## Rendering

The Entry is rendered by its Content Type's `render()`. By default, it returns the view named after the type's handle, `kami.{handle}`, with the Entry as `$entry`. For an `Article`, that is `resources/views/kami/article.blade.php`:

```blade
<article>
    <h1>{{ $entry->title }}</h1>
    <p>{{ $entry->summary }}</p>
</article>
```

The views are the site's: Kami ships no page view, only the `x-kami::` components below. Print values with `{{ }}`, which escapes them: a title or a Field holding markup shows as text.

### Overriding `render()`

A page that needs more data, or another kind of response, overrides `render()` on its type. Kami calls it through the container, so it may ask for more dependencies; PHP requires each extra parameter of an override to have a default:

```php
use App\Services\EventCalendar;
use Illuminate\Contracts\View\View;
use Psyao\Kami\Content\Entry;
use Symfony\Component\HttpFoundation\Response;

public function render(Entry $entry, ?EventCalendar $calendar = null): View | Response
{
    return view('kami.article', [
        'entry' => $entry,
        'events' => $calendar?->upcoming(),
    ]);
}
```

It may return any view or response: a redirect, JSON, or a controller's response called from there.

### Images

`<x-kami::image :media="$entry->cover" preset="card" />` renders a Media item as a `<picture>` with its formats, a `srcset`, its dimensions, lazy loading and its alt text ([Media](media.md#showing-an-image)). It renders nothing for a null Media item, so an empty optional Field needs no `@if`.

### Dates

`<x-kami::date :value="$entry->published_at" />` renders a `<time class="kami-date">` whose `datetime` is the moment in UTC (ISO 8601), shown in the Site's `timezone` and the page's language. `format` takes a Carbon `isoFormat()` pattern, `LL` by default: "1 mars 2026", "March 1, 2026"; `format="LLL"` adds the time. A Date Field holds a day, not a moment: pass `day` so no time zone shifts it, and `datetime` holds the day alone:

```blade
<x-kami::date :value="$entry->event_day" day />
```

It renders nothing for a null value.

### Head

`<x-kami::seo />` prints the page's title, description, canonical URL and robots tag, in place of the layout's `<title>` ([SEO](seo.md#the-head)).

### Language switcher

`<x-kami::locales />` links the page's Entry, or an Archive's first page, in its other Locales ([Multilingual](multilingual.md#language-switcher)).

### Breadcrumb

`<x-kami::breadcrumb :entry="$entry" />` links a nested Entry's ancestors ([Hierarchical types](content-types.md#hierarchical-types)).

### Overriding a component

Each `x-kami::` component is an anonymous Blade view. Its name and props are public API; its markup is yours to change. A file at `resources/views/vendor/kami/components/locales.blade.php` replaces `<x-kami::locales />`: copy the package's file there and edit the copy. `php artisan vendor:publish --tag=kami-views` copies all of Kami's views at once, which then no longer follow its updates.

### The Preview banner

The admin's Preview calls the same `render()` with an Entry that was never saved ([Publishing](publishing.md#preview)), and a [Preview link](publishing.md#preview-links) with a Draft or Scheduled one: `render()` must not assume its Entry is stored or visible. Put the banner at the top of your layout's `<body>`:

```blade
<body>
    <x-kami::preview-banner />
    ...
</body>
```

It renders nothing on a public page. In a Preview it renders an `<aside class="kami-preview-banner">` landmark saying the page holds unsaved changes visitors do not see, in the Preview's Locale; through a Preview link, that visitors may not see this saved version, and when the link expires, in the Site's time zone. It carries no CSS: style `.kami-preview-banner` as you wish. Kami does not change your HTML, so a layout without the component shows no banner.

## Archives

A type with `protected bool $archive = true` lists its visible Entries at its Prefix, under every Locale segment: `/articles`, `/en/articles` ([Content types](content-types.md#archives)). Its type's `renderArchive()` renders the list. By default, it returns the view `kami.{handle}-archive`, with the page as `$entries`, a Laravel `CursorPaginator`. For an `Article`, that is `resources/views/kami/article-archive.blade.php`:

```blade
<ul>
    @foreach ($entries as $article)
        <li><a href="{{ $article->url() }}">{{ $article->title }}</a></li>
    @endforeach
</ul>

<x-kami::pagination :paginator="$entries" />
```

A page holds `$perPage` Entries, 10 by default, newest first: by publication date, then by creation, each in the page's Locale. A type [ordered by hand](content-types.md#types-ordered-by-hand) lists them in Position order instead; on a hierarchical one, Positions count among siblings, so the list runs through the first child of every Parent, then the second, and so on: list a tree yourself, with your own query in `renderArchive()`. An Entry under an ancestor that is not visible is left out of its page, which then holds fewer. An Archive with no Entry yet answers its first page, empty. `kami:doctor` reports a type with an Archive and no view, unless it overrides `renderArchive()`, which Kami calls through the container, as `render()`.

A cursor in `?cursor=` reaches the next pages: an address for a moment of the list rather than a page number, so a page never repeats or skips an Entry as Entries are added. A malformed cursor, or one past the end, answers 404. Search engines index the first page only ([SEO](seo.md#robots)), and only the first page is [cached](page-cache.md#what-is-cached). Archives behave the same on shared hosting and on a server: a page is one indexed query in the request, with no task to run, and a Scheduled Entry joins the list at its time.

### Term Archives

A Term's page is its Term Archive: its Taxonomy's `render()` receives the Term, also as `$term`, and `$entries`, the visible Entries of routable types that link it through a relation Field of their own type, in the page's Locale or a Shared one: a [Block's](blocks.md) or a link's target does not count. They come newest first, `$perPage` of the Taxonomy at a time, with the same cursor; a [Preview](publishing.md#preview) shows the first page, whatever its query string. The default view, `kami.{handle}`, receives all three:

```blade
<h1>{{ $term->title }}</h1>

<ul>
    @foreach ($entries as $post)
        <li><a href="{{ $post->url() }}">{{ $post->title }}</a></li>
    @endforeach
</ul>

<x-kami::pagination :paginator="$entries" />
```

An override takes the same parameters, each extra one with a default: `render(Entry $term, ?CursorPaginator $entries = null)`. A Term's [Preview](publishing.md#preview) gets the first page, as visitors see it.

### Pagination

`<x-kami::pagination :paginator="$entries" />` renders a `<nav class="kami-pagination">` labelled "Pagination", with a "Previous" link (`rel="prev"`) and a "Next" link (`rel="next"`), each only when there is a page that way. It renders nothing on a single page. Its links carry the Site URL.

## Feeds

A type with `protected bool $feed = true` offers an RSS 2.0 Feed of its Entries at its Prefix followed by `/feed`, and joins the Site's Feed at `/feed`, which mixes every type that offers one; both answer under every Locale segment: `/articles/feed`, `/en/feed` ([Content types](content-types.md#feeds)). A Feed holds the 20 latest visible Entries in its Locale, newest first by publication date, whatever its query string, a `?cursor=` included, each with:

- `title`: its title;
- `link`: its `url()`;
- `guid`: its ULID, with `isPermaLink="false"`, so a changed slug never shows it again in a reader;
- `pubDate`: the publication date of its Translation;
- `description`: its type's [`summary()`](seo.md#description), left out when there is none. A Feed carries no full content.

The channel is titled with the Site name, or the type's plural label and the Site name, as its autodiscovery link in the [head](seo.md#feeds); it links to the type's Archive when it has one, else to the home page, and is described by the Site's default description in its Locale, never another Locale's, else its title. It answers `application/rss+xml; charset=UTF-8`. An Entry under an ancestor that is not visible is left out, so a Feed may hold fewer than 20; a type with no Entry yet answers an empty Feed.

A Feed has its own route, which `Kami::routes()` registers for the addresses the declarations give when it runs. Declare a route of your own at `/feed` before `Kami::routes()`: declared after it, it would win only from a cached route table. It runs in the `kami` group, never with the session, even under `session: true`, nor with the middleware passed to `Kami::routes()`. A cached route table holds the addresses: `php artisan optimize`, run at each deploy, picks up a new `$feed` or Locale. Feeds behave the same on shared hosting and on a server: one indexed query in the request, [cached](page-cache.md#what-is-cached) like a page and served before Laravel boots, and a Scheduled Entry joins the Feed at its time.

## Error pages

Kami ships no error views: Laravel renders `resources/views/errors/{code}.blade.php`, yours, as for any application. The starter kit ships them. To render them in the visitor's Locale, call `Kami::exceptions()` in `bootstrap/app.php`, before your own callbacks:

```php
use Illuminate\Foundation\Configuration\Exceptions;
use Psyao\Kami\Facades\Kami;

->withExceptions(function (Exceptions $exceptions): void {
    Kami::exceptions($exceptions);
})
```

The Locale then comes from the URL's first segment, as on Kami's pages: `/en/unknown` answers its 404 in English, on Kami's route, on your own routes and when no route answers. `__()`, `app()->getLocale()` and Kami's components use it. Kami renders nothing itself; a callback of yours registered before Kami's and returning a response skips it. A request whose first segment names no Locale gets the default Locale, on your admin's error pages and your own routes too, whatever locale your code set earlier in the request. An error raised while the application boots, such as a broken config file, renders in the application's locale. It behaves the same on shared hosting and on a server.

Write the views in two kinds:

- **4xx** (403, 404, 410, 419, 429) can use your layout, with `<x-kami::seo :title="__('Not Found')" />` for a head of `{title} – {Site}` with no canonical URL ([SEO](seo.md#the-head)). `<x-kami::locales />` renders nothing there, as there is no Entry or Archive.
- **5xx** (500, 503) stand alone: no database query, no `@vite`, no script, a `<meta name="robots" content="noindex">`, and a stylesheet served as a file from `public/`. A 500 may mean the database or the build is the problem, and an inline `<style>` breaks the Content Security Policy.

An error raised on a route keeps that route's security headers: Kami's route sends its own, and your routes theirs once `SecurityHeaders` is in the `web` group ([Security](security.md#your-own-pages)). Maintenance mode's 503 answers before any route, so it carries none: keep that view static, with no visitor input in it. `php artisan down` answers it before any cached page ([Page cache](page-cache.md#serving-before-laravel-boots)). With `--render`, the command renders the view once, outside any request, so in no visitor's Locale.

## Query count

An Entry page costs four queries before your view runs: its Path with its ancestors', the Entry, its Translations and its Field values, in every Locale, so Fallback adds none. A nested Entry's `url()` adds two, once for every Locale, whatever its depth. An Archive's page costs three, the page, its Translations and its Field values, with two more for ancestors on a hierarchical type; a Term Archive adds its page's to the Term's. A Feed costs the Site settings, its Entries, their Translations, and the Field values of each type it lists that has Fields: four for a type's Feed. None grows with the number of Entries. Kami's tests assert that number, so it does not grow unnoticed.
