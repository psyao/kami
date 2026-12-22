# Multilingual

A Site publishes in one or more Locales. Each Entry has a Translation per Locale, with its own title, slug and publication, and each Field is either Translatable (one value per Locale) or Shared (one value for the whole Entry). Declaring types is in [Content types](content-types.md), addresses in [Routing and rendering](routing-and-rendering.md).

## Locales

A Site's Locales are listed in `config/kami.php`, the default one first:

```php
'sites' => [
    'default' => [
        'url' => env('APP_URL'),
        'locales' => ['fr', 'en'],
    ],
],
```

The default Locale has no segment of its own; every other Locale answers under its code:

| Locale | Translation with slug `bonjour` / `hello` |
| --- | --- |
| `fr` (default) | `/articles/bonjour` |
| `en` | `/en/articles/hello` |

Each Locale answers only its own slugs: `/en/articles/bonjour` is a 404. Kami makes the page's Locale the application locale, so `__()`, dates and `app()->getLocale()` in a view follow it.

A Locale may carry a `region`, which only gives `og:locale` ([SEO](seo.md#languages)); a region in the code reads the same, and keeps it in the URL:

```php
'locales' => ['fr' => ['region' => 'CH'], 'en-gb'], // og:locale fr_CH under /, en_GB under /en-gb
```

Adding a Locale is one more code in the list. It creates no Translation: nothing answers in that Locale until a Translation is published there, except the Entries of an untranslatable type, which answer there once `kami:install` has run ([Routing and rendering](routing-and-rendering.md#after-a-deploy)).

Removing a Locale deletes nothing: its Translations and Field values are kept, answer nowhere, and come back when the Locale is listed again. `kami:doctor` warns about them. To delete them, see [Schema changes](content-types.md#schema-changes).

## Translations

`SaveEntry` writes one Translation at a time. Its fourth argument is the Locale, the default Locale when left out:

<!-- kami:example -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Actions\SaveEntry;

$entry = app(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace', 'status' => 'published']);

app(SaveEntry::class)->handle(Article::class, ['title' => 'Hello', 'status' => 'published'], $entry, 'en');
```

Each Translation is published on its own. An Entry with no English Translation, or a Draft or Scheduled one, is absent in English: its English address is a 404 and English queries leave it out.

## Shared and Translatable Fields

`Text`, `Textarea` and `RichText` Fields are Translatable, every other type Shared. `->shared()` makes a Field hold one value for the whole Entry, whatever the Locale; `->translatable()` gives it one value per Locale:

```php
public function fields(): array
{
    return [
        Text::make('summary'),
        Text::make('author')->shared(),
    ];
}
```

`SaveEntry` puts each value in its scope: a Shared value saved with the English Translation is the value every Locale reads.

### Untranslatable types

A type whose content has no language, such as a list of labels, sets `$translatable` to `false`:

<!-- kami:example -->
```php
use Psyao\Kami\Content\ContentType;

final class Label extends ContentType
{
    protected bool $translatable = false;
}
```

All its Fields are Shared, and each Entry has a single Translation, saved with no Locale, that answers in every Locale: `/label/urgent` and `/en/label/urgent`.

## Fallback

A Translatable Field left blank in a Translation reads the default Locale's value, one hop, never through another Locale. It falls back only while the default Locale's Translation is visible: a Draft or Scheduled default Translation gives `null`, so unreviewed text never reaches a published page. Title and slug never fall back.

When a value came from another Locale, the element printing it must say so, for screen readers (WCAG 3.1.2). `langAttribute()` gives that attribute, with its leading space, and nothing when the value is in the page's language:

```blade
<p{{ $entry->langAttribute('summary') }}>{{ $entry->summary }}</p>
```

On `/en/articles/hello` with a blank English summary, this prints `<p lang="fr">Un article.</p>`. A RichText or Markdown value and `<x-kami::image>`'s alt text mark it themselves; `fallbackLocale()` names the Locale when you need it for something else. Fallback costs no query: every Locale's values load with the Entry.

## Language switcher

`<x-kami::locales />` links the page's Entry in every Locale where it is visible, so a visitor never lands on a missing Translation. Put it in your layout:

```blade
<header>
    <x-kami::locales />
</header>
```

It renders a `<nav class="kami-locales">` labelled "Languages" in the page's Locale, around a list of links. Each link names its language in that language ("Français", "English"), with `hreflang` and `lang`; the current page's carries `aria-current="page"`. On an Archive's first page it links that Archive in every Locale, as the head's language links do; its pages reached through a cursor get none, their address changing as Entries are added. It renders nothing elsewhere (a 404, a route of your own), nor when the Entry is visible in a single Locale. It carries no CSS: style `.kami-locales` and `[aria-current]` as you wish, giving each link a target of at least 24 by 24 px (WCAG 2.2 SC 2.5.8). Unstyled, the links are about 18 px tall and stacked: `.kami-locales a { display: inline-block; padding-block: 0.25rem }` is enough.

Search engines get the same links in the head from `<x-kami::seo />`, without the Translations Hidden from search engines ([SEO](seo.md#languages)).

## Reading in a Locale

An Entry reads in the page's Locale. `inLocale()` keeps the Entries visible in another Locale and reads them in it:

<!-- kami:example -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Entry;

Entry::query()->ofType(Article::class)->inLocale('en')->get(); // English Articles, English titles
Entry::query()->inLocale('en')->withUnpublished()->get();      // every Entry with an English Translation
```

`url()` gives an Entry's absolute address, in the Locale it is read in or in the one passed, and `null` when the Entry is not visible there, so a link never leads to a 404:

<!-- kami:example article -->
```php
$entry->url();     // 'https://example.com/articles/bonjour'
$entry->url('en'); // 'https://example.com/en/articles/hello', or null
```

## In the admin

The edit page works on one Translation, named by its URL: `/admin/articles/{id}/edit` for the default Locale, `/admin/articles/{id}/edit/en` for English, as on the front. A menu in its header shows the Locale edited with its state, and lists every Locale with Draft, Scheduled or Published, or **No translation yet**. Choosing one opens its screen; saving a screen with no Translation yet creates it, and that screen opens with the Translatable Fields' defaults, as saving writes them. Each Translation is then published, scheduled or unpublished on its own screen. A Site with one Locale has no menu.

Shared Fields are marked as such on every screen and saved once, whichever screen changes them: the English screen's change shows on the French one. A User without the type's `publish` Permission cannot change them while any Translation of the Entry is visible, since visitors would see the change. A Translatable Field left blank shows blank on its screen, not the default Locale's value it falls back to on the front.

An untranslatable type has a single screen, at the default Locale's URL, with no other Locale to reach.

The list shows one state column per Locale: Draft, Scheduled with its date in the Site's time zone, Published, or Missing when the Entry has no Translation there. A row's title is the default Locale's, or the first Translation having one in the order of the Site's Locales, and the search reads every Locale's title.

The admin's global search finds Entries by title or slug in every Locale, whatever the case, with one result per Translation showing its title, type and Locale, none for an untranslatable type, and opening that Locale's screen. It lists only the types the User may `view`, and of those only the Translations the User may edit: none without the type's `update`, and a published one only with `publish` too. It leaves the Trash out. Beyond unaccented letters, engines differ: SQLite tells `é` from `É`, and MySQL's and MariaDB's default collations find `ete` in the title `Été`, not in the slug `été`.
