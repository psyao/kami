# Content types

What a site holds is declared in code: each kind of content is a Content Type, a PHP class listed in `config/kami.php`. Its Entries are written through `SaveEntry` and read through the `Entry` model. Showing them at their address is in [Routing and rendering](routing-and-rendering.md).

## Declaring a type

A Content Type is a `final` class extending `Psyao\Kami\Content\ContentType`. Its `fields()` returns the Fields it stores:

<!-- kami:example -->
```php
namespace App\Content;

use Psyao\Kami\Content\ContentType;
use Psyao\Kami\Content\Fields\Text;

final class Article extends ContentType
{
    protected ?string $prefix = 'articles';

    public function fields(): array
    {
        return [
            Text::make('summary'),
            Text::make('author')->shared()->required(),
        ];
    }
}
```

List it in `config/kami.php`:

```php
'types' => [
    App\Content\Article::class,
],
```

Every Entry has a title, a slug, a status and a publication date of its own: they are not Fields. The type adds the rest.

`kami:make:type` starts one. It writes the class into `app/Content`, refuses to overwrite a file, and prints what to add elsewhere: the `config/kami.php` line, the `kami:make:migration` to run once its Fields are declared, its labels, when it has a URL its view, and the `kami:install` that applies it all. `--singleton`, `--global-set` and `--taxonomy` choose [its base](#singletons), one at most; `$routable`, `$orderable` and `$hierarchical` are yours to add:

```bash
php artisan kami:make:type Article
php artisan kami:make:type Footer --global-set
```

The class declares no Field, so it has no table and passes `kami:install` until you add one.

Removing a type from the list deletes nothing: its Entries are kept and answer 404 until it is listed again. `kami:doctor` warns about them.

### Handle

A type's handle is the snake_case of its class name: `Article` is `article`, `NewsItem` is `news_item`. Kami stores it with every Entry and names the type's table and view after it. To rename the class without changing the handle, override `handle()`:

```php
public function handle(): string
{
    return 'article';
}
```

A handle is snake_case (lowercase letters and digits, words joined by single underscores) and 40 characters at most, so the table `kami_type_<handle>` fits every engine. Two types may not share a handle. Kami checks this the first time something reads the types: a mistake fails every page, admin screen and `kami:` command, with a message naming the class and the handle. Composer's `package:discover` still runs, so the fix can be deployed.

### Prefix

`$prefix` is the fixed start of the type's Paths. It defaults to the handle; `''` puts the type's Entries at the root of the site:

| `$prefix` | Entry with slug `hello` |
| --- | --- |
| not set (handle `article`) | `/article/hello` |
| `'articles'` | `/articles/hello` |
| `''` | `/hello` |

A Prefix may not take a segment Kami answers itself ([Reserved paths](routing-and-rendering.md#reserved-paths)): one starting with `media`, `sitemaps` or `kami`, or a type with no `$prefix` whose handle is one of them, fails like an invalid handle.

Changing a Prefix moves the type's Entries on the next `kami:install` ([Routing and rendering](routing-and-rendering.md#after-a-deploy)).

### Archives

`protected bool $archive = true` lists the type's visible Entries at its Prefix, newest first, `$perPage` to a page:

<!-- kami:example -->
```php
use Psyao\Kami\Content\ContentType;

final class Post extends ContentType
{
    protected ?string $prefix = 'articles';

    protected bool $archive = true;

    protected int $perPage = 10; // the default
}
```

A Prefix publishes no list by itself: a type has an Archive only when it says so. An Archive needs a routable type with slugs and a Prefix of its own: on a [type with no URL](#types-with-no-url), a [Singleton](#singletons), a Prefix of `''` or a `$perPage` below 1, the first read of the declarations fails, naming the class. No Path may then take the Prefix ([Reserved paths](routing-and-rendering.md#reserved-paths)). Its view and the cursor that pages it are in [Routing and rendering](routing-and-rendering.md#archives).

`Kami::archiveUrl()` gives its address, in the current Locale or the one you name, so a link follows a changed Prefix. It is `null` for a type with no Archive, and throws for a type not declared:

<!-- kami:example -->
```php
use App\Content\Article;
use Psyao\Kami\Facades\Kami;

Kami::archiveUrl(Article::class); // 'https://example.com/articles'
Kami::archiveUrl('article', 'en'); // 'https://example.com/en/articles'
```

### Feeds

`protected bool $feed = true` offers the type's 20 latest visible Entries as an RSS 2.0 Feed at its Prefix followed by `/feed`, and adds them to the Site's Feed at `/feed`:

<!-- kami:example -->
```php
use Psyao\Kami\Content\ContentType;

final class Post extends ContentType
{
    protected ?string $prefix = 'articles';

    protected bool $feed = true;
}
```

Each item is described by the type's `summary()` ([SEO](seo.md#description)). Like an Archive, a Feed needs a routable type with slugs and a Prefix of its own, or the first read of the declarations fails, naming the class; no Path may then take its address ([Reserved paths](routing-and-rendering.md#reserved-paths)). What a Feed holds and where it answers are in [Routing and rendering](routing-and-rendering.md#feeds).

### Types with no URL

A collection listed on other pages, with no page of its own, declares `$routable = false`:

<!-- kami:example -->
```php
use Psyao\Kami\Content\ContentType;

final class Project extends ContentType
{
    protected bool $routable = false;
}
```

Its Entries have no Path and no slug, `$entry->url()` is `null`, its form has no slug field, `SaveEntry` refuses a `slug`, and `kami:doctor` asks for no view. A type that had URLs answers 404 from the deploy on, and the next `kami:install` removes its Paths; its slugs stay stored, so setting it back to `true` restores those addresses. An Entry saved with no slug meanwhile has no address until its next save.

### Types ordered by hand

`protected bool $orderable = true` lets editors drag the type's rows, and the front read the same order:

```php
final class Project extends ContentType
{
    protected bool $orderable = true;
}

Entry::query()->ofType(Project::class)->ordered()->get();
```

A new Entry goes last. `SaveEntry` also takes a `position`, for seeders and imports; Entries sharing one read in creation order, so a type made orderable later starts in creation order. A type that is not orderable refuses a `position`. An Entry in the [Trash](#the-trash) keeps its Position, as it keeps its Paths: a new Entry goes after it, a reorder leaves it its place, and restoring it brings it back there.

In the admin, its table lists Entries by Position, and **Reorder records** appears to a User holding the type's `reorder` Permission. Rows move within the page shown, by dragging or with each row's up and down buttons, which Tab reaches and Enter presses; focus stays on the moved row. To move a row further, show more rows per page, or set its `position` in code.

### Hierarchical types

`protected bool $hierarchical = true` lets an Entry sit under another of the same type and Site, its Parent:

```php
final class Page extends ContentType
{
    protected bool $hierarchical = true;

    protected bool $orderable = true; // To order each Parent's children by hand.
}

$child = app(SaveEntry::class)->handle(Page::class, ['title' => 'Team', 'parent' => $about->id]);

Entry::query()->ofType(Page::class)->where('parent_id', $about->id)->ordered()->get();
```

`SaveEntry` takes the Parent's id as `parent`, or `null` for the root; left out, the Parent stays. It refuses as a validation error a cycle, a Parent of another type or Site, and a `parent` on a type that is not hierarchical. A Singleton cannot be hierarchical. The database refuses the hard deletion of a Parent with children, as moving them up would change the tree silently, and `TrashEntry` refuses to trash one whose children are outside the [Trash](#the-trash).

The two flags are separate. Alone, `$hierarchical` gives a tree with no hand order: a `position` is refused. With `$orderable`, Positions count within one Parent: a new Entry goes last among its siblings, and so does an Entry moved under another Parent, unless the same save gives a `position`.

A Path follows the tree: it holds its ancestors' slugs, changing a Parent moves the Entry and its descendants, and an Entry under a non-visible ancestor answers 404 ([Paths](routing-and-rendering.md#paths)).

In the admin, the type's table shows one level, searched within that level. **Children** goes down, the breadcrumb comes back, on the Edit and Create pages too, whose Cancel returns to the level, and **Reorder records**, on an orderable type, moves siblings only. The form changes the Parent with a searchable select, and creating from a Parent's children starts under it. Both take the type's `reorder` Permission: a User without it edits Entries where they are, and creates at the root.

On the front, an Entry reads its tree in the Locale it is read in, a Term too:

<!-- kami:example page -->
```php
$entry->parent;      // Its Parent while visible, or null.
$entry->ancestors(); // Its ancestors, root first: À propos, then Équipe.
$entry->children;    // Its visible children, in Position order.
```

`ancestors()` is empty at the root, and under an ancestor that is not visible: the Entry then has no `url()` either, and answers 404. `parent` reads the Parent alone: a visible Parent under a hidden one is returned, with no `url()`. On a type with URLs, it reads them at its Path's prefixes, whatever the depth, so `<x-kami::breadcrumb>` adds three queries to a page, its ancestors with their Translations and Field values; on a type without, it reads one level at a time. `parent` and `children` are relations: `with(['parent', 'children'])` loads a list's at once, in the list's Locale, so strict mode's lazy-loading guard holds. An Entry read through `withUnpublished()`, as a Preview's is, reads its Drafts among its Parent and children; its ancestors stay the visible ones. The Entries these three return carry their URLs: calling `url()` on them adds no query.

`<x-kami::breadcrumb :entry="$entry" />` renders those ancestors, each linked, then the Entry as the current page (`aria-current="page"`), in a `<nav class="kami-breadcrumb">` labelled "Breadcrumb". It renders nothing for a root Entry. Draw the separators in CSS, and give each link a 24 px target (WCAG 2.5.8): Kami's components leave styles to you ([Overriding a component](routing-and-rendering.md#overriding-a-component)).

### Singletons

A type with exactly one Entry per Site, such as a home page, extends `Singleton`:

<!-- kami:example -->
```php
use Psyao\Kami\Content\Singleton;

final class Home extends Singleton
{
    protected ?string $prefix = '';
}
```

- **Its Path is its Prefix.** `Home` answers `/` and, published in `en`, `/en`. A Singleton with no `$prefix` answers at its handle. It has no slug: `SaveEntry` refuses one, and publishing needs none.
- **One Entry.** `SaveEntry` refuses a second Entry of the type with a validation error on `type`. `kami:install` creates the first as a Draft titled with the type's label; to update it, pass it as usual.
- **Reading it.** `Home::entry()` returns the Entry when visible in the current Locale, `null` otherwise, from any view.
- **In the admin.** Its navigation item, in the singular, opens its form directly, at `/admin/home`, with no list, create or delete. Where `kami:install` has not run since the type was declared, the page answers 404. The page is an edit form, so it takes the type's `update` Permission, and `publish` once the Entry is published: a User without them gets a 403 from the navigation item.

A route of your own at `/` wins over Kami's: remove Laravel's default `welcome` route for `Home` to answer. A test of that page needs Kami's tables: see [Testing your site](existing-application.md#testing-your-site).

### Global Sets

Values shown across the Site, such as footer details, go in a Singleton with no URL, which extends `GlobalSet`:

<!-- kami:example -->
```php
use Psyao\Kami\Content\Fields\Email;
use Psyao\Kami\Content\Fields\Text;
use Psyao\Kami\Content\GlobalSet;

final class Footer extends GlobalSet
{
    public function fields(): array
    {
        return [
            Text::make('tagline'),
            Email::make('contact'),
        ];
    }
}
```

- **Reading it.** `Footer::entry()` works in any view and ignores visibility; a blank Translatable value falls back to the default Locale as usual. Each call costs three queries: in a view read several times, keep it in a variable.
- **Always published.** `kami:install` creates it in the default Locale, and every save publishes the Locale it writes. `SaveEntry` refuses `status` and `published_at`, and fills a blank `title` with the type's label.
- **No URL.** A `$prefix` other than its handle is an error, and `$routable` is ignored.
- **A required Field needs a default.** `kami:install` publishes the Entry before anyone can fill it, so `->required()` with no `->default()`, on a Field or a `Group`'s sub-Field, is an error when the type is first read.
- **In the admin.** Its form shows its Fields only. Saving changes what visitors see, so its page and navigation item take `publish` as well as `update`.

### Site settings

The package declares one Global Set itself, always registered: `SiteSettings`, with its table and labels. There is no second settings API.

<!-- kami:example -->
```php
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\SiteSettings;

SiteSettings::entry()?->site_name;

resolve(SaveEntry::class)->handle(SiteSettings::class, ['site_name' => 'Acme'], SiteSettings::entry());
```

`site_name` is Translatable and blank until written. To change its labels, set `site_settings` in your `kami-types.php`.

## Fields

A Field is built with `::make()` and its handle, which names its column:

| Field | Holds | Column |
| --- | --- | --- |
| `Text` | a single line of plain text | `string` |
| `Textarea` | several lines of plain text | `text` |
| `Boolean` | yes or no, read as a `bool`, `null` until given | `boolean` |
| `Url` | an `http` or `https` address, 255 characters at most | `string` |
| `Email` | an email address, 255 characters at most | `string` |
| `Number` | a whole number, read as an `int` | `integer` |
| `Number` with `->decimal()` | a number with up to two decimals, up to 999999.99, read as a `string` such as `'12.50'`, which stays exact | `decimal` |
| `Date` | a calendar day, read as a `CarbonImmutable` at midnight UTC | `date` |
| `DateTime` | a moment, read as a `CarbonImmutable` in UTC | `dateTime` |
| `Select` | one key out of `->options(['news', 'review'])` | `string` |
| `RichText` | formatted text and links, read as a `Document` even when blank | `json` |
| `Repeater` | a list of rows of sub-Fields, read as a list of arrays, `null` with no row | `json` |
| `Group` | one set of named sub-Fields, read as an array, `null` when all are blank or off | `json` |
| `Entries` | links to other Entries, read as a Collection in pick order | none: [`kami_references`](#relations) |
| `Media` | an image or a document of the [Media library](media.md), read as a `Media` or `null`; with `->multiple()`, a Collection in pick order | none: [`kami_references`](#media) |

`Text`, `Textarea` and `RichText` are Translatable: one value per Locale. Every other type is Shared: one value for the whole Entry. `->shared()` and `->translatable()` override that; see [Multilingual](multilingual.md).

`->required()` makes a Field required to publish, while a Draft may leave it blank, short of [blanking a Shared value another Translation publishes](publishing.md#validation), so the form shows no mark on its input; `->rules([...])` takes any Laravel validation rule, checked on every save. See [Publishing](publishing.md#validation).

Each type refuses what it cannot hold, with no rule of yours: `Url::make('website')` refuses a non-URL on every save.

A `DateTime` is stored in UTC, whatever zone it is given in, and shown in the Site's time zone in the admin, as `published_at` is. A `Date` has no time, so no zone converts it: the day given is the day stored, in the admin and in code.

`->filterable()` and `->sortable()` ask `kami:make:migration` for an index on the Field's column, for a listing that filters on it with `whereField()` or sorts on it with `orderByField()`: see [Listing on a Field](#listing-on-a-field). A column has no index otherwise. On a `text` or `json` column, which no engine indexes whole, either call is an error at the first read of the declarations.

`->default($value)` is the value a new Translation stores when the save gives none, and the admin's create form shows it pre-filled. A Shared Field takes it only when the Entry is created, so adding a Locale never writes one, even to an Entry that has no Shared value: that value is read by Translations already published. To fill existing Entries after declaring a default, save the value in them through `SaveEntry`: a `->required()` Shared Field left blank stops a Locale from publishing until someone fills it. An update never applies a default, and a value given as `null` stays `null`:

```php
Text::make('author')->shared()->default('The newsroom'),
```

### Rich text

A `RichText` Field gives editors a WYSIWYG editor whose toolbar shows only what the Field allows:

<!-- kami:example -->
```php
use Psyao\Kami\Content\Fields\RichText;

RichText::make('body');                     // Paragraphs, H2 to H4, bold, italic, links, lists, quotes, rules, hard breaks.
RichText::make('body')->code();             // Adds inline code and a code block with an optional language, not highlighted.
RichText::make('body')->headings([3, 4]);   // Narrows the levels.
RichText::make('body')->blocks([Callout::class]); // Offers Blocks, each listed in kami.blocks; see Blocks.
```

`$entry->body` is always a `Document`, even blank, so a view never tests for null:

```blade
{{ $entry->body }}

@unless ($entry->body->isEmpty())
    <meta name="description" content="{{ $entry->body->excerpt(160) }}">
@endunless
```

`text()` returns its words and `excerpt($chars = 160)` their start, cut at a word boundary. `blocks($handle = null)` returns its Blocks as `{handle, data}` arrays. A value fallen back from the default Locale renders inside an element carrying `lang`.

`SaveEntry` rebuilds every document against the Field, whoever calls it, so forged form state, an import and your own code end in the same clean document. An unknown node is unwrapped and its text kept. An unknown mark or attribute goes. A heading at another level takes the nearest allowed one. A link keeps its `href` only when it is `http`, `https`, `mailto`, `tel`, relative, an anchor or `kami://`, otherwise it becomes its text. A value that is neither an array nor a `Document` is refused. A document with no text and no Block is stored as `null`, so `required()` and Fallback read it as blank. A narrowed Field reaches stored documents at their next save.

The first read of the declarations refuses a heading level other than 2, 3 or 4 and a `RichText` inside a Repeater or a Group, as nothing normalises a document there yet.

A Block renders through its own view, and one the Field no longer offers is kept and renders nothing: see [Blocks](blocks.md).

`Document::fromHtml($html, $field)` imports HTML through the same normalisation, so an importer hands `SaveEntry` the result:

<!-- kami:example post -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Fields\RichText;
use Psyao\Kami\Content\RichText\Document;

resolve(SaveEntry::class)->handle(Article::class, [
    'title' => $post->title,
    'author' => $post->author,
    'body' => Document::fromHtml($post->html, RichText::make('body')->code()),
]);
```

Bare text in a list item or a quote is wrapped in a paragraph, and each unknown block element such as a `div` or a table cell becomes a paragraph of its own. Scripts, styles and images leave nothing: an image is a Block. It reads three things beyond plain HTML:

- `<pre><code class="language-php">` as a code block with its language, when the Field has `->code()`;
- `kami://` links, kept as they are, and indexed on save like the editor's;
- `<kami-block handle="gallery" data='{"items": ["01J..."]}'></kami-block>` as a Block, with `data` a JSON object, `{}` when left out. A marker with no handle or unreadable data throws an `InvalidArgumentException` naming it, as it is a bug in the importer that wrote it. A marker inside a paragraph moves after it, as a Block never sits inside text. HTML that is not valid UTF-8 throws an `InvalidArgumentException` too.

Unwrapping paragraphs (`wpautop`), shortcodes, Media and rewriting URLs stay with the importer, which emits that HTML.

Saving a document in the admin reminds the editor, without stopping the save, of a skipped heading level, counted from the Field's highest level as the title is the H1, of an empty heading and of a link with no text. The reminders stay on screen until dismissed; saving the Entry again replaces them rather than adding more.

#### Internal links

The editor's link button picks an Entry, searched by title among the types with pages the User may view, Drafts included, or a Media item. It stores `kami://entry/<id>` or `kami://media/<id>`; an address typed in the same form stays as typed, and filling one of the three empties the others. The link follows its target: it renders at the Entry's current `url()` in the Locale the Entry holding the document is read in, its ancestors' slugs included, and at the Media item's own URL (`url()`, the file for a document or an SVG). A target with no visible Translation in that Locale, under a hidden ancestor, in the Trash or on another Site renders as plain text, never as a broken link. Rendering a document reads all its targets in one batch, whatever the number of links.

`SaveEntry` indexes the targets as the document's References, a Block's own `RichText` included, so the Media library's "used by" and the Trash's warning list them, and a linked Media item cannot be deleted, as for a Media Field. A link whose target is gone, an Entry deleted for good, a Media item that does not exist or a target on another Site, loses its link on the next save and keeps its text; one to an Entry in the Trash stays, and renders again once it is restored.

### Inline Markdown

`->inlineMarkdown()` on a `Text` or a `Textarea` lets editors write a few marks in plain text, such as a hero title inside an `<h1>`:

<!-- kami:example -->
```php
use Psyao\Kami\Content\Fields\Text;
use Psyao\Kami\Content\Fields\Textarea;

Text::make('hero_subtitle')->inlineMarkdown();
Textarea::make('hero_title')->inlineMarkdown();   // A newline becomes <br>.
```

The column and the form hold the raw text. `$entry->hero_title` is always an `InlineMarkdown`, even blank:

```blade
<h1>{{ $entry->hero_title }}</h1>

<meta name="description" content="{{ $entry->hero_title->text() }}">
```

`text()` returns its words without the syntax, and `isEmpty()` says whether there are any. A value fallen back from the default Locale renders inside a `span` carrying `lang`.

Only `*emphasis*`, `**strong**`, `` `inline code` `` and links to `http`, `https` or `mailto` are kept. Raw HTML goes. An image and any other link, relative ones and `tel` included, are reduced to their text: a link to a page of the site belongs in a `RichText`. Any other syntax stays as typed, and a bare address is no link: write `<https://example.com>`.

The method exists on these two types only. The first read of the declarations refuses such a Field inside a Repeater or a Group, whose values are read as stored, and as a condition's target.

### Repeaters and groups

A `Repeater` holds a variable list, and a `Group` one set of values that belong together. Each takes its sub-Fields as the second argument of `make()`:

```php
use Psyao\Kami\Content\Fields\Group;
use Psyao\Kami\Content\Fields\Repeater;
use Psyao\Kami\Content\Fields\Text;
use Psyao\Kami\Content\Fields\Url;

Repeater::make('links', [
    Text::make('label'),
    Url::make('url')->required(),
]),
Group::make('address', [
    Text::make('street'),
    Text::make('city'),
]),
```

<!-- kami:example project -->
```php
$entry->links;   // [['label' => 'Site', 'url' => 'https://example.test'], ...]
$entry->address; // ['street' => 'Rue du Lac 1', 'city' => 'Vevey']
```

Each sub-Field reads through its own type, so a `Date` in a row is a `CarbonImmutable`, and every declared one is present, `null` when blank. Keys that no sub-Field declares are not stored. Editors add, remove and reorder a Repeater's rows. A row added and left blank stays until an editor removes it, so on a translatable Repeater it holds that Locale's value and stops Fallback. A `Group` whose values are all blank or `false` stores `null`, as a toggle left untouched says nothing.

A sub-Field's rules and `->required()` apply to each row, as at the top level: a Draft may leave a required one blank. An error's key names its row (`links.1.url`), for code; its message names the sub-Field by its label (`The address field is required.`), and in the admin it shows on that row's input. The label follows [Labels](#labels) in the language in use, and the sentence around it is your application's: add `lang/fr/validation.php` for a French one, as neither Kami nor Filament ships it. A `->required()` inside a `Group` holds to publish even when the Group itself is not required.

The Field's scope covers the whole value: both are Shared unless you call `->translatable()` on them, and a sub-Field's own scope is ignored. Repeaters and groups may nest. Their sub-Field labels live under the parent's key; see [Labels](#labels).

The value is one document, which SQL never looks into: to filter on a value, make it a top-level Field. So the first read of the declarations refuses, inside either one, a layout object, a sub-Field with `->visibleWhen()`, `->filterable()`, `->sortable()` or `->default()`, and a Repeater or Group with no sub-Field. Neither can be the target of a condition. A relation cannot sit in one either: its rows live in `kami_references`, which cannot see inside a document. A custom Field type inside one needs its component, as anywhere.

### Relations

`Entries` links an Entry to Entries of the types you name, each listed in `types`:

```php
use Psyao\Kami\Content\Fields\Entries;

Entries::make('related')->of(Article::class, Page::class),
```

`SaveEntry` takes a list of Entry ids, in the order to keep. Giving the Field replaces its links, a blank list removes them, and leaving it out keeps them. An unknown id, an Entry of another type or another Site, or the same id twice is a validation error on the Field. A Draft may be linked: reads leave it out until it is visible.

<!-- kami:example project -->
```php
use App\Content\Project;
use Psyao\Kami\Content\Actions\SaveEntry;

app(SaveEntry::class)->handle(Project::class, ['related' => [$second->id, $first->id]], $project);
```

<!-- kami:example project -->
```php
use App\Content\Project;
use Psyao\Kami\Content\Entry;

$projects = Entry::query()->ofType(Project::class)->with('related')->get();

foreach ($projects as $project) {
    $project->related; // Collection<int, Entry>, in pick order
}
```

`with()` names the Field and loads every listed Entry's links with one query for the rows, then the targets' usual queries: the Entries, their Translations and one per target type. Several relation Fields share those queries, and `with('related.related')` follows a link further. Unlike an Eloquent relation, it takes no constraint: filter the Collection, or query the type. Read without `with()`, among several Entries, it throws under Laravel's strict mode, as a lazy relation does; a single Entry, as a type's view has, loads it on first read.

Reads leave out a target not visible in the Locale read, and `withUnpublished()` on the query brings them back. A target in the [Trash](#the-trash) is left out either way, and its links survive: a save that gives the Field keeps them after the ids given, since no form shows them and `SaveEntry` refuses a trashed id, so restoring the target brings them back. Hard-deleting a target removes its links, and hard-deleting an Entry removes the links it holds.

A relation is Shared by default. With `->translatable()`, each Locale has its own list, and a blank one falls back to the default Locale's, while that Translation is visible, as for any Field ([Multilingual](multilingual.md)). A Locale with links whose targets are all hidden is not blank: it reads empty. Fallen-back targets are checked in the Locale read too.

A relation can be conditional, and a save that gives its target and hides it removes its links in every Locale. The first read of the declarations refuses one with no `->of()` or a type not in `types`, with `->filterable()`, `->sortable()` or `->default()`, as the target of a condition, `->required()` on a Global Set, and inside a Repeater or Group.

Editors search targets by title and see them in pick order, Drafts included, among the types whose `view` Permission they hold. A target someone else picked, of a type they may not view, shows as a restricted Entry with no title: they may remove it, and saving keeps it otherwise. They reorder by dragging; on a keyboard, removing a target and picking it again puts it last.

With `->creatable()`, editors holding the target type's `create` and `view` Permissions also create a target from the picker, with a title alone, in the Locale they edit. It goes through `SaveEntry`, as a Draft. The first read of the declarations refuses it when the picker could not do so: several target types, a Singleton, or a target with a `->required()` Field its default does not fill.

### Media

`Media` links an Entry to items of the Site's [Media library](media.md). It holds one item, read as a `Media` or `null`, and `->multiple()` makes it an ordered list, read as a Collection. `->images()` accepts images only, so a cover is never a PDF:

```php
use Psyao\Kami\Content\Fields\Media;

Media::make('cover')->images(),
Media::make('attachments')->multiple(),
```

The Field's class shares its short name with the `Psyao\Kami\Media\Media` model it reads: alias one of them in a file that names both.

`SaveEntry` takes a Media id, or `null`, for a single Field, and a list of ids in the order to keep for a multiple one. As for `Entries`, giving the Field replaces its links, a blank value removes them, and leaving it out keeps them. An unknown id, an item of another Site, a document under `->images()`, the same id twice or a second id on a single Field is a validation error on the Field, checked in one query per Field.

```php
use App\Content\Project;
use Psyao\Kami\Content\Actions\SaveEntry;

app(SaveEntry::class)->handle(Project::class, ['cover' => $photo->id, 'attachments' => [$brochure->id, $plan->id]], $project);
```

<!-- kami:example project -->
```php
use App\Content\Project;
use Psyao\Kami\Content\Entry;

$projects = Entry::query()->ofType(Project::class)->with('cover')->get();

foreach ($projects as $project) {
    $project->cover?->alt(); // ?Media, its Translations loaded
}
```

`with()` loads it as it loads a relation: the rows' query, which relation Fields share, then the Media items and their Translations in two queries, whatever their number. Read without `with()` among several Entries, it throws under strict mode; a single Entry loads it on first read.

A Media item an Entry links cannot be deleted, even while the Entry is in the Trash: `DeleteMedia` refuses it, naming the Entries ([Deleting a Media item](media.md#deleting-a-media-item)), and the database refuses it too. Deleting the Entry for good removes its links.

It is Shared by default and takes `->translatable()`, `->required()` and conditions as a relation does, under the same rules at the first read of the declarations.

In the admin, a single Field is a list to pick from: editors search the library by name and by alt text in any Locale, each item shown with its thumbnail, its own file for an SVG, or an icon for a document. Under its name come its [folder](media.md#media-folders), its size and its upload date, in the Site's time zone, so two items of one name can be told apart; [the library's guide](media.md#items-with-the-same-name) says how. Editors holding `kami.media.create` also upload a file from it: it goes through `SaveMedia`, up to the [upload limit](media.md#the-library-in-the-admin), and is picked.

A multiple Field, in an Entry's form or a [Block's](blocks.md), is a grid of its items in order, each with its thumbnail or icon, its name and its controls:

- **Add from the library** opens the library in a modal, newest first, searched as above, with its [folders](media.md#folders-in-the-admin) and its filters. An open folder lists its own items, not those of its subfolders. Each item shows its folder, size and upload date. The items ticked, in several folders if need be, go after those the Field holds, in the order the modal lists them. An item already in the Field is marked and cannot be ticked. `->images()` leaves documents out.
- **Add all**, in that modal, adds what the open folder, the search and the filters show, every page of it, with the items already ticked. It skips those the Field holds. An addition takes 1,000 items at most, those skipped not counted: beyond that nothing is added, and the modal says why.
- **Upload**, under `kami.media.create`, takes up to 20 files at once. Those accepted go into the library, in no folder, and after the items the Field holds; those refused, a document under `->images()` included, are listed with their reason.
- **Order.** Drag a thumbnail, press an arrow to move an item one place, or type its position. Each change is announced to screen readers, and the keyboard focus follows the item.
- **Sort by name** puts the whole grid in the order of the names, `photo-2` before `photo-10`, whatever the database.
- **Remove** takes an item out of the Field and leaves it in the library. To remove several at once, tick them, with <kbd>Shift</kbd> for a whole range, then press **Remove from this field**.
- **Undo** takes back the last sort or removal of a selection, one step only, until the list changes again.

Moving, sorting and removing happen in the browser and send nothing: the Entry changes when its form is saved. That works the same on shared hosting and on a server, and the ids travel as JSON, so PHP's `max_input_vars` does not limit them. A gallery of hundreds of pictures opens in as many queries as one of two, and each thumbnail loads as it scrolls into view. After an import, no thumbnail exists yet and the first opening of such a gallery asks for hundreds of them: run `php artisan kami:media:warm --preset=admin-thumb` first ([Pre-generating Conversions](media.md#pre-generating-conversions)). A site declares nothing for the grid: the Field's code, storage and value are the same as before it.

### Taxonomies

A Taxonomy classifies other Entries. Its Entries are Terms, and everything an Entry has, a Term has: Fields, Translations, a Path.

<!-- kami:example -->
```php
use Psyao\Kami\Content\Taxonomy;

final class Tag extends Taxonomy
{
    protected bool $translatable = false; // one name for every Locale
    protected bool $routable = false;     // no address of its own
}
```

`Terms` links them, like `Entries`, and refuses a target that is no Taxonomy:

```php
use Psyao\Kami\Content\Fields\Terms;

Terms::make('tags')->of(Tag::class),
```

<!-- kami:example project -->
```php
use App\Content\Tag;
use Psyao\Kami\Content\Term;

$project->tags;       // Collection<int, Term>, in pick order
$term->entries;       // Collection<int, Entry>, the visible Entries linking it, once each
$term->entries()->withUnpublished()->count();

Term::query()->ofType(Tag::class)->with('entries')->get(); // no N+1
```

`entries()` is an Eloquent relation, across every relation Field naming the Term on its Entry's own type, reading visible Entries in the current Locale, whatever the Term's own query says: ask for more on the relation, with `$term->entries()->inLocale('en')` or `with(['entries' => fn ($query) => $query->withUnpublished()])`.

`SaveEntry` publishes a new Term when `status` is left out; a Draft is asked for by name. The picker's creation does the same, so a Tag needs no second step, for an editor holding the Taxonomy's `publish`; without it, the Term is a Draft, left out of reads until someone publishes it. A Taxonomy's own form keeps its two buttons, Save draft and Publish.

A Term created from a picker on one Locale's screen has a Translation in that Locale only. The form shows it on every Locale, while the front leaves it out where it has none: translate it, or set `$translatable = false` on the Taxonomy, as above.

`Terms` is creatable by default. Name several Taxonomies or a Taxonomy with a required Field, and add `->creatable(false)`, as the first read of the declarations will ask.

A routable Taxonomy's Term pages list the Entries linking each Term, page by page, by its `$perPage`: its [Term Archive](routing-and-rendering.md#term-archives).

### Your own model

`$model` names the `Entry` subclass a type's Entries hydrate to, so domain methods sit on the model, in any listing:

```php
final class Project extends ContentType
{
    protected ?string $model = \App\Models\Project::class;
}

class Project extends Entry // App\Models
{
    public function host(): string
    {
        return parse_url($this->site_url, PHP_URL_HOST);
    }
}
```

Each row hydrates to its own type's model, whichever model queried it: `Entry::query()->get()` may mix them, and `Project::query()` is no filter, so keep `->ofType()`. A Taxonomy's model extends `Term`, any other's `Entry`; the first read of the declarations refuses anything else, and a Field handle naming one of the model's methods.

### Tabs and sections

`fields()` may arrange its Fields in a `Tab` or a `Section`, from `Psyao\Kami\Content`. They shape the form and nothing else: columns, validation and reads see the same flat list of Fields, and moving a Field between them needs no migration.

```php
use Psyao\Kami\Content\Section;
use Psyao\Kami\Content\Tab;

public function fields(): array
{
    return [
        Tab::make('details', [
            Text::make('client'),
            Section::make('highlight', [
                Boolean::make('featured'),
            ]),
        ]),
        Tab::make('story', [
            Textarea::make('story'),
        ]),
        Date::make('launched_on'),
    ];
}
```

Adjacent Tabs form one set of tabs. A `Section` sits at the top level or in a `Tab`; a `Tab` sits at the top level only. A layout handle follows the rules of a Field handle and appears once in its type; it may equal a Field's, as `story` does here. In the form, the title and the slug stay above the declared Fields, and the publication date below. Their titles are in [Labels](#labels).

### Conditional Fields

A Field can show only when it applies, according to another Field of the same type, wherever each is arranged:

```php
use Psyao\Kami\Content\Fields\Boolean;
use Psyao\Kami\Content\Fields\Select;
use Psyao\Kami\Content\Fields\Text;
use Psyao\Kami\Content\Fields\Textarea;

Boolean::make('featured'),
Text::make('featured_note')->visibleWhen('featured', true),
Select::make('kind')->options(['news', 'review', 'essay']),
Text::make('source')->shared()->visibleWhen('kind', ['review', 'essay']), // one of these
Text::make('client')->shared(),
Textarea::make('story')->visibleWhenFilled('client'),                     // any value
```

A hidden Field is neither validated nor stored, not even required to publish, and takes no `default()`. `SaveEntry` applies this whoever calls it, so an import and the form give the same result:

- A value given for a hidden Field is ignored, without an error.
- A stored value is cleared by a save that gives the target and leaves the Field hidden, and does not come back when the Field shows again. A save that does not give the target clears nothing, so a condition declared later empties nothing until the target is next saved.
- A Translatable Field is cleared in every Locale, since the target holds for all of them.

A Boolean with no value reads as `false`, as an untouched toggle does.

At the first read of the declarations, it is an error for a condition to name a Field the type does not declare, one that is itself conditional, or a Translatable one: a target holds for every Locale, so it must be Shared, the default of every type but `Text`, `Textarea` and `RichText`. A `RichText` cannot be a target at all, as a condition cannot read its value. So is `visibleWhenFilled()` on a Boolean, which always holds a value, and a `visibleWhen()` value that is not an option of its `Select`. Anything richer belongs in code of your own, in front of `SaveEntry`.

### Your own Field type

A type Kami lacks is a class extending `Field`. Every hook is optional: the default is a Translatable `string` column, with no rule of its own, read as stored.

<!-- kami:example -->
```php
use Psyao\Kami\Content\Fields\Field;

final class Colour extends Field
{
    // Shared by default; `->translatable()` still overrides it.
    protected bool $translatable = false;

    // `string`, `text`, `boolean`, `integer`, `decimal`, `date` or `dateTime`, the column types kami:make:migration can compare.
    public function column(): string
    {
        return 'string';
    }

    // Checked on every save, before those of `->rules()`.
    protected function baseRules(): array
    {
        return ['hex_color'];
    }

    // What the column stores for a valid value given to SaveEntry; never called with `null`.
    protected function store(mixed $value): mixed
    {
        return is_string($value) ? trim($value) : $value;
    }

    // What `$entry->accent` returns for the stored value; never called with `null`.
    protected function cast(mixed $value): mixed
    {
        return is_string($value) ? strtolower($value) : $value;
    }
}
```

Its admin component is registered on the plugin, by the Field type's exact class, as a closure given the Field and returning a Filament form field:

```php
->plugin(KamiPlugin::make()->fieldComponents([
    Colour::class => fn (Colour $field) => ColorPicker::make($field->handle),
]))
```

The same call replaces the component of one of Kami's own Field types. A declared Field type with no component stops the panel with an error naming it; Artisan commands keep working, so you can fix it.

### Field handles

A Field handle follows the type handle's rules (snake_case, 40 characters at most) and appears once in its type. It may not take a name Kami keeps for its own attributes, listed in `Field::RESERVED_HANDLES`:

`id`, `site`, `type`, `created_by`, `updated_by`, `created_at`, `updated_at`, `title`, `slug`, `status`, `published_at`, `meta_title`, `meta_description`, `noindex`, `seo_image`, `entry_id`, `locale`, `parent`, `parent_id`, `position`, `deleted_at`, `unpublished_at`, `revisions`, `version`, `references`.

Nor may it name a method of `Entry`, Eloquent's included, such as `url`, `translations`, `save` or `touch`: the method would hide the value. The list only grows in a major version, and a new method of `Entry` or `Term` takes a name already on it or waits for one. Each rule is checked with the type's handle.

## The type's table

A type's Field values live in its own table, `kami_type_<handle>`, one row per Locale and one `'*'` row for the Shared Fields (ADR 0006). Kami writes its migration for you:

```bash
php artisan kami:make:migration
```

The command compares every declared type with the database and writes one ordinary migration into `database/migrations`, then prints its path. It never runs it: read it, commit it, and `kami:install` (or `php artisan migrate`) runs it with Kami's own. Pass a handle or a class (`kami:make:migration article`) to look at one type only. When nothing differs, it says "Nothing to do" and writes no file.

What it writes:

- **A new type**: its table, with `entry_id` (deleted with the Entry), `locale`, one unique row per Entry and Locale, and one column per Field.
- **An added Field**: a new column. **A removed Field**: a dropped column, with its values. **A Field going between a `string` and a `text` column** (`Text` to `Textarea`): the column's new type.
- **A Field declared `->filterable()` or `->sortable()`**: an index on its column. **A Field no longer declared so**: that index dropped. An index you wrote by hand on the column counts as its index, and is dropped only with its column.
- **A down() method** that undoes all of it.

Every Field column is nullable, with no database default: a Draft may be incomplete, and a Field's `default()` lives in the code. Each Field type's column is listed under [Fields](#fields). A [relation](#relations) has no column, so the command ignores it. A type with no column gets no table, and a type you remove from `types` keeps its table: the command never drops one, and `kami:install` fails until a migration does ([Content model drift](#content-model-drift)).

Renaming a Field looks like removing one and adding another, and the drop would lose its values. So when a type both loses and gains columns, the command asks in a terminal, for each lost column, whether it is renamed to one of the new ones (`renameColumn`, values kept, with the index Kami named after it) or dropped. Without a terminal (a deploy script, `--no-interaction`), it refuses and prints both options rather than guess.

Any other change of column type, such as `Text` to `Boolean`, `Number` to `Date` or `Textarea` to `Repeater`, is refused, on every engine: a value that does not convert has no answer that holds on all of them, so the conversion is yours to write. The command writes no file and prints the migration to start from. It adds a column of the new type, copies each row's value to it, drops the old column and renames the new one, keeping any index the new type can hold. Convert the value where the comment says. It holds only these changes and the renames they rely on, so run the command again once it has run, for the type's other changes and for other types.

That migration runs from the command line, like any other (`kami:install`), so a web request's time limit does not apply; it updates one row at a time, which takes longer the more Entries the type has. On MySQL and MariaDB, a value that fails partway leaves the new column behind, since their schema changes do not roll back: drop it before running the migration again.

SQLite stores a `json` column as `text`, so it cannot tell them apart by type: a `text` column declared `json` passes there while every value in it decodes to an array or an object, and is refused otherwise. MariaDB stores it as `longtext`, under the same check. The other way, `Repeater` to `Textarea` writes nothing on SQLite, and the stored JSON reads as text.

Going from `Textarea` to `Text`, a value over 255 characters stops the migration with an error and loses nothing on PostgreSQL, MySQL and MariaDB, while SQLite keeps it whole. MySQL and MariaDB truncate it without the connection's `strict` mode, which Laravel turns on by default.

Run `php artisan migrate` between two runs: while a migration that touches a `kami_type_*` table is pending, the command refuses, since it would write the same change twice.

## Schema changes

Some changes move data, which a column change cannot express. Call `ContentMigrator` from a migration you write, next to the code that changes the declaration:

```php
use Psyao\Kami\Schema\ContentMigrator;

public function up(): void
{
    ContentMigrator::renameField('article', 'summary', 'intro');
}
```

| Call | What it does |
| --- | --- |
| `renameType('news', 'article')` | Moves the Entries, the table and the index and foreign key names that follow the old handle. An index whose name does not start with the old table's name keeps it. Works under a connection's table `prefix`. The Entries move in one update. |
| `renameField('article', 'summary', 'intro')` | Renames the column and its index, or a [relation](#relations)'s links when there is no such column. |
| `makeTranslatable('article', 'summary')` | Moves a Shared value, or a relation's links, to the declared Locales where the Entry has a Translation, or to the default Locale when it has none. Refuses to overwrite a different value a Locale already holds. |
| `makeShared('article', 'summary', keep: 'fr')` | Keeps that Locale's value or links as the Shared ones and clears the others. |
| `makeTypeTranslatable('article', locale: 'fr')` | Moves each `'*'` Translation to that Locale. |
| `makeTypeShared('article', keep: 'fr')` | Keeps that Locale's Translation as the `'*'` one and deletes the others. |
| `dropType('news')` | Deletes the table, the Entries, their Translations, Paths and links, including other types' links to them. |
| `dropLocale('de')` | Deletes the Locale's Translations, Field values, links and Paths. |

A Block inside a `RichText` is renamed or dropped with `renameBlock`, `renameBlockField` and `dropBlock` ([Blocks](blocks.md#renaming-or-dropping-a-block)).

`renameField`, `makeTranslatable` and `makeShared` refuse a name that is neither a column of the type's table, a declared relation Field (for a rename, the new name, as the code is already renamed), nor a handle the type's Entries hold links under: a mistyped name fails the migration before it is recorded, rather than passing with nothing done. On a type with no Entry they pass, as there is nothing to move, so a fresh database still runs a migration whose relation Field was renamed since.

`makeShared` and `makeTypeShared` check every Entry first, and throw, naming the Entry, while another Locale holds something else, or the kept Locale nothing; nothing is written then. Pass `discardOthers: true` to lose it. A `keep` of `'*'`, or of a Locale nothing holds, is refused either way. Links compare in pick order, json values whatever the order of their keys.

`dropType` and `dropLocale` are final, and refuse a type or Locale still declared: remove it from `config/kami.php` in the same change. An Entry that `dropLocale` or `discardOthers: true` leaves with no Translation stays, answering nowhere, until one is written.

Flipping a type's `$translatable` takes the type-level call and one call per Field whose scope changes. Turning it on, with the Entries' content in French:

```php
ContentMigrator::makeTypeTranslatable('article', locale: 'fr');
ContentMigrator::makeTranslatable('article', 'summary'); // Every Text and Textarea, and any Field declared ->translatable().
```

Back to untranslatable, it is `makeTypeShared('article', keep: 'fr')` and `makeShared('article', 'summary', keep: 'fr')`.

The next `kami:install` runs the migration, then moves Paths to follow. A renamed type's default Prefix follows its handle, so its addresses change and the former ones redirect to the new ones once public ([Changing an address](routing-and-rendering.md#changing-an-address)): keep them with `$prefix`. Rename the type in your `kami-types` labels and `config/kami.php` Roles too, and in views, as nothing in the database holds them.

Each operation works in batches, but for `renameType`'s one update, and runs from the command line, so it can take as long as the Entries need. An operation that stops can run again: a batch that moves values is one transaction, and a second `renameType` finishes what the first left, while two unrelated types still clash. It knows its own table by the constraint names still following the old handle, so a hand-written table with none stays refused, and so does a `renameType` that finished but whose migration was not recorded: take the call out of `up()`. They have no `down()`: going back is a new migration with the inverse call, `makeShared` for `makeTranslatable` while the Locales agree, the same rename with its arguments swapped. A drop cannot be undone.

The operations do not reach inside a Repeater or Group: a sub-Field's change is a migration of your own over its json.

## Content model drift

`kami:install` compares the declarations with the database right after running your migrations. Where they disagree it fails, before any seed or Path is written, printing the type, the Field and what to write. `php artisan kami:doctor` reports the same, so you can see it before a deploy.

| What it finds | What to write |
| --- | --- |
| A declared Field with no column, a column with no Field, a column of the wrong type | `php artisan kami:make:migration <type>` |
| A `kami_type_*` table with no declared type | Declare it again, or `renameType` or `dropType` in a migration |
| A type's Translations that do not match its `$translatable` | The [calls for a flipped `$translatable`](#schema-changes), or revert it |
| A Singleton or Global Set with several Entries in a Site | Extend `ContentType` again, or delete the Entries to lose in a migration |

Removing a Field from code therefore destroys nothing: the deploy stops, and the column and its values stay until a migration drops them or the Field comes back. A flipped `$translatable` stops there too, rather than deleting the type's Paths and answering 404. The check's number of queries depends on your types, not on your Entries. It leaves indexes aside, and a `Textarea` turned `Repeater` on SQLite, as its `json` column reads as `text`, which only `kami:make:migration` sees.

`kami:doctor` also warns, without failing a deploy, about what no read finds any more: a value on the row its Field's scope no longer reads, and links under a handle no relation Field declares or in the wrong scope, such as a mistyped `renameField` leaves. They are kept. The warning names the call to write. This check reads whole tables, so `kami:install` does not run it, and `kami:doctor` runs it once there is no drift left.

## In the admin

Each declared type gets its own item in the panel's navigation, at the plural of its handle: `article` at `/admin/articles`, `news_item` at `/admin/news-items`; a [Singleton](#singletons) is at its handle. Its form is generated from the declaration: title, slug unless the type has none, then each Field in its [tab or section](#tabs-and-sections), appearing and disappearing as its [condition](#conditional-fields) changes, `Text` as a single-line input, `Textarea` as a multi-line one, `Url`, `Email` and `Number` as inputs of their kind, `Date` and `DateTime` as pickers, the latter showing the Site's time zone, `Select` as a dropdown, and `Boolean` as a toggle, which saves `false` when left off, so a `->translatable()` Boolean saved from the form never falls back. Leaving the title fills the slug, as [Publishing](publishing.md#slugs-and-paths) describes. Publishing from the form is in [Publishing](publishing.md#in-the-admin).

A User sees a type only with its `view` Permission ([Users and roles](users-and-roles.md#permissions)).

### Labels

Labels come from the site's `lang/<locale>/kami-types.php`, by handle, never from the declaration; the package ships those of [`SiteSettings`](#site-settings), which a site's file overrides. A missing key falls back to the humanised handle, in sentence case: `news_item` reads `News item`, its plural `News items`, and a Field with no `help` has no help text:

```php
return [
    'article' => [
        'label' => 'article',
        'plural' => 'Blog posts',
        'tabs' => ['details' => ['label' => 'Details']],
        'sections' => ['highlight' => ['label' => 'Highlight']],
        'fields' => [
            'summary' => ['label' => 'Summary', 'help' => 'Two sentences at most.'],
            'kind' => ['label' => 'Kind', 'options' => ['news' => 'News', 'review' => 'Review']],
            'links' => ['label' => 'Links', 'fields' => ['url' => ['label' => 'Address']]],
            'title' => ['label' => 'Headline'],
        ],
    ],
];
```

The built-in Fields of the form, `title`, `slug` and `published_at`, take a label under `fields` too. A missing one keeps Kami's own string ("Title", "Slug", "Publication date"), so these keys are optional. The relabelled title also heads the type's list, and a validation message names the Field by it. The dashboard, which lists several types together, keeps Kami's strings.

The admin shows each label as written: "Blog posts" stays "Blog posts" in the page title and breadcrumbs, where Filament would title-case it. Filament puts the singular `label` mid-sentence, as in "Create article", a modal's heading or an empty list's prompt, so write it in lower case where the language does; the dashboard capitalises it in its Type column. `plural` titles the list and the navigation, and starts with a capital. A [Singleton](#singletons)'s or Global Set's `label` keeps its capital: it titles the navigation and the Entry `kami:install` creates.

The same strings are read in code through the type: `label()`, `pluralLabel()`, `fieldLabel('summary')` (`fieldLabel('title')` for a built-in Field), `fieldHelp('summary')`, `optionLabel('kind', 'news')`, with `links.fields.url` for a sub-Field, `tabLabel('details')` and `sectionLabel('highlight')`. `kami:doctor` warns about each missing `label`, `plural`, Field or sub-Field `label`, `Select` option key and tab or section `label`, in the application's language and each of the Site's Locales; `help` stays optional. It also warns about a type with no `kami.<handle>` view that keeps the default `render()` ([Routing and rendering](routing-and-rendering.md#rendering)).

### Your own form

The generated form is enough for most types. When it is not, extend `Psyao\Kami\Admin\EntryForm` in `app/Filament/` and register it on the plugin, by the type's class:

<!-- kami:example -->
```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Psyao\Kami\Admin\EntryForm;

final class ProjectForm extends EntryForm
{
    public function components(): array
    {
        return [
            Section::make('Essentials')->schema([$this->field('title'), $this->field('slug')]),
            Text::make('Ask the client first.'),
            $this->field('client')->columnSpanFull(),
            // Every other input the generated form has.
        ];
    }

    public function actions(): array
    {
        return [Action::make('notify')->action(fn () => /* a core action, see below */ null)];
    }
}
```

```php
->plugin(KamiPlugin::make()->forms([Project::class => ProjectForm::class]))
```

`field()` hands you a generated component by its handle: a Field, `address.city` inside a Group, or `title`, `slug`, `parent`, `published_at`, `meta_title`, `meta_description`, `noindex` and `seo_image` where the type's form has them. It is the very component `parent::components()` holds, so to change one input and leave the rest in place, chain on it and return `parent::components()`. `seo()` hands you the SEO section that ends the form of a type with a URL ([The SEO section](seo.md#the-seo-section)); a form building its own list places it, and on a type with no URL it throws. Layout, `Actions` and text are free. `actions()` adds header actions to the Edit page; one that writes calls a core action such as `SaveEntry`.

Storage still follows the declaration. A form holding a field component the generated form does not have, or lacking one it has, stops the page with an error naming it, when the form is built. To keep an input out of sight, say so with `->hidden()`: the check sees that a component is there, not whether it shows. A hidden input is not sent. The rows inside a Repeater are not checked. Keep the component `field()` gives you rather than writing one under the same name: the generated one carries the type's rules and shows them. Permissions hold whatever the form: without `publish`, `published_at` and a locked Shared Field are left out of the save, and so is `parent` without `reorder`, with no error, as a disabled input would be. A site's `actions()` calling `SaveEntry` checks its own Permissions: `SaveEntry` does not authorise.

Filament's components are not covered by semantic versioning: the names and signatures of `EntryForm`'s methods are, what `parent::components()` returns is not.

### Your own table

`Psyao\Kami\Admin\EntryTable` works the same way, with `columns()`, `filters()`, `recordActions()` and `toolbarActions()`, the latter holding bulk actions too:

<!-- kami:example -->
```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;
use Psyao\Kami\Admin\EntryTable;

final class ProjectTable extends EntryTable
{
    public function columns(): array
    {
        return [...parent::columns(), TextColumn::make('client')->default('No client')];
    }

    public function filters(): array
    {
        return [...parent::filters(), Filter::make('recent')->query(fn (Builder $query): Builder => $query->where('created_at', '>=', now()->subMonth()))];
    }
}
```

```php
->plugin(KamiPlugin::make()->tables([Project::class => ProjectTable::class]))
```

Four things to know:

- A cell links to the Entry, and an empty one is a link with no name for assistive technology. Give a column that may be empty a `default()`, or `disabledClick()` to make no link. Filament's `placeholder()` is too pale to meet the contrast minimum.
- Replacing a list drops what `parent::` gave it unless you put it back: the title and state columns, and the hidden **Created by** and **Last modified by**, from `parent::columns()`. Each row's selection checkbox takes its name from the column named `title`: without one, a screen reader announces the Entry's ULID.
- Likewise **Edit**, **Duplicate**, **Move to Trash**, **Restore** and, on a hierarchical type, **Children** from `parent::recordActions()`, the bulk actions from `parent::toolbarActions()`, and the Trash filter from `parent::filters()`.
- The level shown, the manual order and their Permissions stay Kami's, whatever the class returns. Reordering writes through Kami's own action, so Filament's `beforeReordering()` and `afterReordering()` are neither reachable here nor called.

### Bulk actions

Selecting rows offers **Move to Trash**, **Publish** and **Unpublish**, and in the Trash **Restore** and **Delete selected for good**, but not **Publish** or **Unpublish**, which would refuse every row. Each row is authorised as its own action would be, so a bulk action grants nothing a single one would not, then written by the core action: `TrashEntry`, `RestoreEntry`, `DeleteEntry`, or `SaveEntry` with a `status`. A refused row stops nothing: the report gives how many succeeded, then each reason with its count, such as a required Field missing, a row the User may not change, one deleted for good meanwhile, or one already in the wanted state, left untouched. **Publish** and **Unpublish** ask for the Locale on a translatable type, and refuse a row with no Translation in it. **Delete selected for good** takes no replacement: every address answers 410, and the row's own action offers one.

A selection stays within the page shown, at most 50 rows, so a request fits shared hosting's time limit.

### Your own actions

A row, header or bulk action of your own is plain Filament, written through a core action and authorised on its own, since core actions check no Permission ([Publishing](publishing.md#saveentry-does-not-authorise)). Header actions sit in `toolbarActions()` with the bulk ones:

<!-- kami:example -->
```php
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Admin\EntryTable;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Entry;

final class ProjectTable extends EntryTable
{
    public function recordActions(): array
    {
        return [...parent::recordActions(), Action::make('clear_client')
            ->authorize(fn (Entry $record): bool => Filament::auth()->user()?->can('update', $record) ?? false)
            ->action(fn (Entry $record) => app(SaveEntry::class)->handle(Project::class, ['client' => null], $record, actor: Filament::auth()->user()))];
    }

    public function toolbarActions(): array
    {
        return [
            Action::make('commission')
                ->schema([TextInput::make('title')->required()])
                ->authorize(fn (): bool => Filament::auth()->user()?->can('create', [Entry::class, 'project']) ?? false)
                ->action(fn (array $data) => app(SaveEntry::class)->handle(Project::class, ['title' => $data['title']], actor: Filament::auth()->user())),
            BulkAction::make('assign_client')
                ->schema([TextInput::make('client')->required()])
                ->authorizeIndividualRecords(fn (Entry $record): bool => Filament::auth()->user()?->can('update', $record) ?? false)
                ->failureNotificationTitle(fn (int $successCount, int $totalCount): string => "{$successCount} of {$totalCount} assigned")
                ->action(function (BulkAction $action, Collection $records, array $data): void {
                    foreach ($records as $record) {
                        try {
                            app(SaveEntry::class)->handle(Project::class, ['client' => $data['client']], $record, actor: Filament::auth()->user());
                        } catch (ValidationException $exception) {
                            $action->reportBulkProcessingFailure($reason = $exception->validator->errors()->first(), e($reason));
                        }
                    }
                }),
            ...parent::toolbarActions(),
        ];
    }
}
```

A type's Permissions answer through the policy: `can('update', $record)` for a row, `can('create', [Entry::class, 'project'])` for the type, by its handle. Catching each row's `ValidationException` keeps one refusal from stopping the others, and `reportBulkProcessingFailure()` puts its reason in the report, which shows only with a `failureNotificationTitle()`. Escape the reason with `e()`: Filament renders the report as HTML, and a reason may hold a title.

### Your own admin page

A page of your own is plain Filament, with no Kami concept. Create it with `php artisan make:filament-page`, and let the panel find it or name it in your panel provider:

```php
$panel->pages([Reports::class]);
```

It runs in the same panel, under the same login. Guard it with `canAccess()`. To change content from it, call a core action, not the database.

## Writing Entries

Every write goes through `Psyao\Kami\Content\Actions\SaveEntry`, from seeders, commands and imports alike. It takes the type, by class or handle, and the values:

<!-- kami:example -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Actions\SaveEntry;

$entry = app(SaveEntry::class)->handle(Article::class, [
    'title' => 'Hello world',
    'status' => 'published',
    'summary' => 'A first article.',
    'author' => 'Ada Lovelace',
]);
```

- `slug` defaults to the slug of the title: `hello-world`. A [Singleton](#singletons) or a [type with no URL](#types-with-no-url) takes none.
- `status` is `draft` (the default) or `published`.
- `published_at` defaults to now when publishing. A date to come makes the Entry Scheduled: it stays hidden until then, with no task to run.

Invalid values throw Laravel's `ValidationException`; states, validation and slugs are in [Publishing](publishing.md). A link to an Entry or a Media item that someone deletes for good while `SaveEntry` runs is an invalid value too: the error is on the Field, or on `parent`, and nothing is saved.

To update an Entry, pass it as the third argument; values left out are kept:

<!-- kami:example article -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Actions\SaveEntry;

app(SaveEntry::class)->handle(Article::class, ['title' => 'Hello again'], $entry);
```

The write is saved in the site's default Locale; other Locales are in [Multilingual](multilingual.md). `SaveEntry` does not check who is calling: authorise before calling it from a request ([Publishing](publishing.md#saveentry-does-not-authorise)).

## Duplicating an Entry

`Psyao\Kami\Content\Actions\DuplicateEntry` copies an Entry with its Field values and References, and returns the copy. It takes the User as second argument, recorded as the Creator and Last modifier, and checks no Permission ([Publishing](publishing.md#saveentry-does-not-authorise)):

<!-- kami:example article -->
```php
use Psyao\Kami\Content\Actions\DuplicateEntry;

$copy = app(DuplicateEntry::class)->handle($entry, $request->user());
```

The copy cannot go live by accident:

- every Translation is a Draft with no date;
- each title gains " (copy)" in its own Locale, from Kami's translation files, and each slug the first of `-copy`, `-copy-2`… free in its Locales. An address held by a Redirect or a 410 counts as taken, so a copy never replaces one. A title or slug too long to take its mark is shortened to fit in 255 characters, and a blank one stays blank;
- it sits last under the same Parent, without the children or the [Preview links](publishing.md#preview-links);
- links to an Entry in the [Trash](#the-trash) are copied too, as a save keeps them, so restoring that Entry brings them back on both;
- what the source links is copied only if it still exists. A document's link to an Entry [deleted for good](#deleting-for-good), long before or while `DuplicateEntry` runs, is left out of the copy, which keeps its text; so is a Media item deleted meanwhile. The source does not change.

It writes directly, without `SaveEntry`, so it dispatches `EntryDuplicated` only ([Reacting to content](publishing.md#reacting-to-content)). A [Singleton](#singletons) or a [Global Set](#global-sets) is refused with a `ValidationException` on `entry`, as a Site holds only one; an Entry in the Trash is an `InvalidArgumentException`.

In the admin, **Duplicate** on a row takes the type's `create` Permission and opens the copy's edit page; a User without `update` stays on the list, the notification naming the copy.

## The Trash

`Psyao\Kami\Content\Actions\TrashEntry` moves an Entry to the Trash in all its Locales, and `RestoreEntry` brings it back with its states and Paths as they were: a Published Translation is visible again at once, a Scheduled one at its date. Both take the User as second argument, recorded as the Last modifier, and check no Permission ([Publishing](publishing.md#saveentry-does-not-authorise)):

<!-- kami:example article -->
```php
use Psyao\Kami\Content\Actions\RestoreEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;

app(TrashEntry::class)->handle($entry, $request->user());

$trashed = Entry::query()->withUnpublished()->withTrashed()->findOrFail($id);
app(RestoreEntry::class)->handle($trashed, $request->user());
```

A trashed Entry reads as absent: its URLs answer 404, queries leave it out, `withUnpublished()` included, and relations read it as missing. Its Paths stay reserved, so no other Entry takes its address meanwhile. `withTrashed()` and `onlyTrashed()` bring it back in a query, and `SaveEntry` refuses it: restore it first. Nothing empties the Trash.

Each refusal is a `ValidationException` on `entry` naming its reason:

- a [Singleton](#singletons) or a [Global Set](#global-sets), which a Site never loses;
- a Parent whose children are outside the Trash, the first ten named: trash or move them first;
- a restore under a Parent still in the Trash, named: restore it first.

An Entry deleted for good since you read it is neither trashed nor restored: both throw Laravel's `ModelNotFoundException`.

Eloquent's own `$entry->delete()` and `restore()` move the row too, with none of these checks, events or the next visibility change: call the actions.

In the admin, **Move to Trash** on a row takes the type's `delete` Permission and lists first what links to the Entry, as those relations will read it as absent. The table's Trash filter shows **In the Trash**, where **Restore** takes `restore`, and `publish` too when a Translation is published, since restoring makes it visible. A trashed Entry has no edit page: its address answers 404, and so does an edit page left open when it went.

### Deleting for good

`DeleteEntry` deletes an Entry from the Trash for good, with its Translations, Field values, References both ways and [Preview links](publishing.md#preview-links). Its addresses, in every Locale, become 301 Redirects to a replacement Entry, or answer 410 Gone by default, so no former URL falls silently to a 404:

<!-- kami:example trashed -->
```php
use Psyao\Kami\Content\Actions\DeleteEntry;
use Psyao\Kami\Content\Entry;

$trashed = Entry::query()->withUnpublished()->withTrashed()->findOrFail($id);
app(DeleteEntry::class)->handle($trashed, replacement: $home, actor: $request->user());
```

A Redirect sends visitors to the replacement's current URL in the same Locale, read at each request, so it follows a later change of slug. Where the replacement is not visible, a Draft or a Locale it has no Translation in, the former address answers 404 until it is, so a Draft's address never leaks. Deleting the replacement in turn rewrites those Redirects the same way. A new Entry may take an address left as a Redirect or a 410.

`DeleteEntry` refuses, with a `ValidationException` on `entry`, a Parent that still has children, the first ten named: delete them first. A child saved just before its Parent goes, once `DeleteEntry` has found none, has the deletion refused in the same way. So has a Menu item or an address added to the Entry while `DeleteEntry` runs, with another message: nothing is deleted, and calling it again deletes the Entry. A replacement deleted for good since you read it is refused on `replacement`. An Entry that another request deleted first is left at that: `DeleteEntry` returns, with no second Audit event or `EntryDeleted`. An Entry outside the Trash is an `InvalidArgumentException`. Nothing is kept to undo it.

In the admin, **Delete for good** on a row in the Trash takes the type's `force-delete` Permission and asks for a replacement among the type's Entries outside the Trash, or none for a 410.

### Deleting a Translation

`DeleteTranslation` deletes one Locale's Translation that was never published, with its Field values, References and Preview links in that Locale, and frees its Path. Shared values stay with the Entry:

<!-- kami:example article -->
```php
use Psyao\Kami\Content\Actions\DeleteTranslation;

app(DeleteTranslation::class)->handle($entry, 'en', $request->user());
```

A Translation published at least once, Scheduled or unpublished since included, or an Entry's only Translation, is refused with a `ValidationException` on `locale`: unpublish it, or move the Entry to the Trash. One that another request deletes while `DeleteTranslation` runs, alone or with its Entry, is left at that, with no `TranslationDeleted`. In the admin, **Delete translation** on the edit page of that Locale takes the type's `delete` Permission.

## Reading Entries

`Psyao\Kami\Content\Entry` is an Eloquent model. Its title, slug, status, publication date and Field values read as attributes:

<!-- kami:example article -->
```php
$entry->title;        // 'Hello world'
$entry->summary;      // 'A first article.'
$entry->published_at; // CarbonImmutable, in UTC
```

Its queries return only visible Entries: published, with a publication date that has come, out of the [Trash](#the-trash). Drafts and Scheduled Entries need `withUnpublished()`, so a forgotten scope never shows them:

<!-- kami:example -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Entry;

Entry::query()->ofType(Article::class)->get();                     // visible Articles
Entry::query()->ofType('article')->withUnpublished()->get();       // every Article
```

Field values load with the Entries, in one query per type, so a list costs the same few queries whatever its length. Lazy loading throws. For large sets use `lazy()` or `chunk()`: `cursor()` throws, as it would load no Field value.

### Latest, previous and next

An Entry's publication date and slug belong to the Locale it is read in, so `orderBy('published_at')` and `where('slug', …)` on an Entry query do not reach them. `newestFirst()` sorts as an [Archive](#archives) does, by the publication date in the Locale read, Entries of the same moment by id:

<!-- kami:example article -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Entry;

Entry::query()->ofType(Article::class)->newestFirst()->limit(10)->get(); // the 10 latest

$entry->previousEntry(); // the Article published just before it, or null
$entry->nextEntry();     // the one published just after it, or null
```

`previousEntry()` and `nextEntry()` follow the same order among the visible Entries of the same type, in the Locale the Entry is read in. Each reads one Entry, in the same few queries whatever their number. An Entry with no publication date, as a Draft never published, has neither; a dated Draft or a Scheduled Entry has those around its date, in its Preview too.

On a [hierarchical type](#hierarchical-types) with URLs, they skip an Entry under an ancestor that is not visible, as an Archive leaves it out. They read ten at a time to do so: two queries more, and another batch each time ten in a row are hidden. `newestFirst()` keeps such an Entry, whose `url()` is `null`: check it before linking.

`newestFirst()` pages with `cursorPaginate()` or `paginate()`. It joins the Translations:

- Name a column in full anywhere in the same query, as `kami_entries.id`: the bare `id` is ambiguous.
- Call `select()` before it, never after: the sort reads a column it selects, and without it SQLite leaves the Entries unsorted with no error.
- Call `inLocale()` before it, or a `LogicException` says so.
- With `withUnpublished()`, it leaves out an Entry with no Translation in the Locale read, and sorts a Draft with no date last on SQLite, MySQL and MariaDB, first on PostgreSQL. Page with `paginate()` there: `cursorPaginate()` throws, as a cursor cannot pass a missing date.

SQLite, MySQL and MariaDB mostly read all the type's Entries through its index, then sort them; PostgreSQL walks the date's index. An Archive costs the same. On an Apple M2, the 10 latest of 500 Entries took 2 ms on SQLite and about 10 ms on MySQL and MariaDB; of 29,000, 60 ms and 0.4 s. PostgreSQL took 4 ms for 29,000, but 0.4 s for 500 older than 29,000 Entries of another type. Shared hosting and a server behave the same, a shared host more slowly; the [page cache](page-cache.md) answers the visits that follow.

### Filtering by date and type

A query sorted with `newestFirst()` can be filtered by publication date: it joins the Translations, whose `kami_translations.published_at` holds that date in the Locale read.

<!-- kami:example -->
```php
use App\Content\Article;
use Carbon\CarbonImmutable;
use Psyao\Kami\Content\Entry;

$limit = CarbonImmutable::parse('2026-01-01', 'Europe/Zurich')->utc();

Entry::query()->ofType(Article::class)->newestFirst()
    ->where('kami_translations.published_at', '<', $limit)
    ->get(); // the Articles published before 2026, Swiss time
```

`ofType()` takes one type. To list several together, name their [handles](#handle) in `kami_entries.type`:

<!-- kami:example -->
```php
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Psyao\Kami\Content\Entry;

$limit = CarbonImmutable::parse('2026-01-01', 'Europe/Zurich')->utc();

Entry::query()->whereIn('kami_entries.type', ['article', 'note'])->newestFirst()
    ->where(fn (Builder $query) => $query
        ->where('kami_entries.type', 'note')
        ->orWhere('kami_translations.published_at', '>=', $limit))
    ->cursorPaginate(10); // every Note, and the Articles published since
```

- Convert the limit to UTC, as the dates are stored: a date in another time zone is compared by its clock time, so without `->utc()` the limits above come an hour late, with no error. Give a date object, not a string, which SQLite compares as text.
- Name both columns in full. Without `newestFirst()`, the query has no `kami_translations.published_at` and fails; so does a bare `published_at` there, except on SQLite, which takes the name for a string and finds everything or nothing.
- Keep an `or` inside a `where(fn ($query) => …)` group. Outside one, Drafts and Scheduled Entries stay hidden, but Entries of other types come in, and `cursorPaginate()` can show the same Entries page after page, never reaching the last one.
- List the types you want. Two `ofType()` find nothing, and a `!=` alone lets in every other type, Terms and Global Sets included.
- The date is the one of the Locale read: call `inLocale()` before `newestFirst()`. An untranslatable type has one date for every Locale.
- With `withUnpublished()`, a Scheduled Entry is filtered on its date to come, and a Draft with no date matches no date filter.

For the 10 latest of 29,000 Entries, a date filter added nothing to the time of the sort alone on SQLite, MySQL and MariaDB, and PostgreSQL stayed under 20 ms. For a period keeping 1 % of them, MySQL and MariaDB used the date's index: about 10 ms. Shared hosting and a server behave the same.

### Finding an Entry by its slug

`whereSlug()` matches the slug in the Locale read, as an address is matched: whatever the case, accents told apart. A Draft or an unknown slug finds nothing:

<!-- kami:example -->
```php
use App\Content\Article;
use Psyao\Kami\Content\Entry;

Entry::query()->ofType(Article::class)->whereSlug('hello-world')->first();
```

The slug has its index on every engine, on shared hosting as on a server. On a hierarchical type, two Entries under different Parents may share a slug, and both match. Call `inLocale()` before it; inside a `where(fn ($query) => …)` group, it reads the current Locale.

### Listing on a Field

A Field's value lives in `kami_type_<handle>`, not on the Entry, so `where('rank', 7)` or `orderBy('rank')` on an Entry query does not reach it: SQLite takes the name for a string with no error, so a filter finds nothing and a sort does nothing, and the other engines refuse the column. `whereField()` and `orderByField()` reach it, after `ofType()`:

<!-- kami:example product -->
```php
use App\Content\Product;
use Psyao\Kami\Content\Entry;

Entry::query()->ofType(Product::class)
    ->whereField('rank', '>=', 3)       // Translatable, ->filterable(); an operator, as where() takes one
    ->orderByField('stock', 'desc')     // Shared, ->sortable()
    ->get();
```

A Translatable Field reads its row in the Locale the query reads, the current one or `inLocale()`'s, which comes before them; a Shared Field reads the `'*'` row. Each row joins once, however many Fields read it, and the Entries read as usual, visibility included. A `select()` of yours is kept; without one, the query selects `kami_entries.*`. Fallback does not apply: an Entry with no row in the Locale is left out, and a blank value does not read the default Locale's.

Each throws an `InvalidArgumentException` naming the Field for one the type does not declare, a relation or Media Field, a sub-Field of a Repeater or a Group, and a Field not declared `->filterable()` (for `whereField()`) or `->sortable()` (for `orderByField()`), so a listing always has its index. Without `ofType()` first, or after it with an undeclared type, they throw a `LogicException`, and so does `inLocale()` naming another Locale after a Translatable Field's join. They join the query they are called on, so neither works inside a `where(fn ($query) => …)` group, whose joins Eloquent drops: an `OR` between Fields takes the join by hand.

A listing sorted with `orderByField()` pages with `paginate()`, after an `orderBy('kami_entries.id')` that gives Entries sharing a value a fixed order. `cursorPaginate()` throws a `LogicException` there: a blank value is stored as `NULL`, which a cursor skips on every engine. Blank values sort first on SQLite, MySQL and MariaDB, last on PostgreSQL, in ascending order.

<!-- kami:example product -->
```php
use App\Content\Product;
use Psyao\Kami\Content\Entry;

Entry::query()->ofType(Product::class)->orderByField('stock')->orderBy('kami_entries.id')->paginate(20);
```

The same join by hand, for a query they do not cover: its row for the Locale holds Translatable Fields, its `'*'` row Shared ones.

<!-- kami:example product -->
```php
use App\Content\Product;
use Illuminate\Database\Query\JoinClause;
use Psyao\Kami\Content\Entry;

Entry::query()->ofType(Product::class)
    ->select('kami_entries.*')
    ->join('kami_type_product as translated', fn (JoinClause $join) => $join->on('translated.entry_id', '=', 'kami_entries.id')->where('translated.locale', app()->getLocale()))
    ->join('kami_type_product as shared', fn (JoinClause $join) => $join->on('shared.entry_id', '=', 'kami_entries.id')->where('shared.locale', '*'))
    ->where('translated.rank', 7)   // Translatable
    ->orderBy('shared.stock')       // Shared
    ->get();
```

Keep only the join you need.

With 6,000 Entries, the filter used the Field's index on all four engines. The sort used its index on SQLite and PostgreSQL; MySQL and MariaDB sorted without it.
