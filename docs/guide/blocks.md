# Blocks

A Block is anything other than text inside a `RichText` document: a highlighted note, an image, a video. You declare it as a class with Kami Fields and a Blade view. Editors insert it from the rich editor's toolbar and edit its Fields in a modal. Kami validates its data on save, records what it links, and renders it through your view (ADR 0016, ADR 0024).

## Declaring a Block

A Block is a `final` class extending `Psyao\Kami\Content\Blocks\Block`. `kami:make:block` starts one: it writes the class into `app/Blocks`, with a required `text` Field and a `summary()` reading it, and its view into `resources/views/blocks`, refuses to overwrite either file, and prints what to add elsewhere: the `config/kami.php` line, the `->blocks()` call and its labels in `kami-blocks.php`.

```bash
php artisan kami:make:block Callout
```

A Block written by hand looks the same:

<!-- kami:example -->
```php
namespace App\Blocks;

use Psyao\Kami\Content\Blocks\Block;
use Psyao\Kami\Content\Fields\Media;
use Psyao\Kami\Content\Fields\Select;
use Psyao\Kami\Content\Fields\Text;

final class Callout extends Block
{
    public function handle(): string
    {
        return 'callout';
    }

    public function fields(): array
    {
        return [
            Text::make('text')->required(),
            Select::make('tone')->options(['info', 'warning']),
            Media::make('image')->images(),
        ];
    }

    public function view(): string
    {
        return 'blocks.callout';
    }

    public function summary(array $data): ?string
    {
        return is_string($data['text'] ?? null) ? $data['text'] : null;
    }
}
```

List it in `config/kami.php`, then offer it on a `RichText` Field:

```php
'blocks' => [
    App\Blocks\Callout::class,
],
```

```php
RichText::make('body')->blocks([Callout::class]),
```

The handle is stored in every document holding the Block: renaming it means [migrating those documents](#renaming-or-dropping-a-block). Labels come from `lang/<locale>/kami-blocks.php`, by handle, as types' come from `kami-types.php`:

```php
return [
    'callout' => [
        'label' => 'Callout',
        'fields' => [
            'text' => ['label' => 'Text', 'help' => 'One sentence.'],
            'tone' => ['label' => 'Tone', 'options' => ['info' => 'Information', 'warning' => 'Warning']],
        ],
    ],
];
```

### Fields

A Block takes any Field type a Content Type takes, Media, Entries and Terms included. It differs in a few ways:

- A Block's Fields follow its document: a Block in a Translatable `RichText` holds one set of values per Locale, whatever `->shared()` says.
- `->required()` is checked when the Entry is published, as for a type's Field. Every other rule applies on every save, Drafts included.
- A `RichText` inside a Block takes no `->blocks()`: Blocks do not nest.
- A condition, `filterable()`, `sortable()` and a default have no meaning inside a document.

The first read of the declarations refuses each of these, a Block that `kami.blocks` does not list, a handle that is not snake_case or is taken twice, and a Field handle that appears twice.

## In the editor

The rich editor's Blocks button lists the Field's Blocks by label. Inserting one opens its modal, built from its Fields as the Entry form builds a type's, with the same components. A Block with no Fields goes straight in. A Block in the document shows its label and its `summary()`, which Kami escapes. Its front view is never shown in the admin, where your site's CSS is not loaded. Clicking a Block opens its modal again.

An admin installation reaches 64 Blocks at most: Filament's editor needs one class per Block, and Kami ships 64 (ADR 0024). A 65th listed in `kami.blocks` is an error on the panel.

## Saving

`SaveEntry` normalises a Block like any document. An offered Block keeps its declared Fields only, each normalised as a type's Field is: a forged key goes, and a single Media id becomes a list. Its errors are keyed `body.blocks.{n}.{field}`, with `n` counting every Block of the document from 0, and their message names the Block: "The text in Callout 2 field is required." The admin shows them on the editor.

A Block's Media items and Entries are recorded in `kami_references` under the `RichText`'s handle, in its Locale. "What uses this?" lists the Entry, and a Media item a Block shows cannot be deleted. A Block that links a Term does not list the Entry in that Term's Archive or its `entries()`: only a relation Field of the Entry's own type classifies it, even when another type gives a relation Field the `RichText`'s handle.

## Rendering

`{{ $entry->body }}` renders each Block through its view, given its data by Field handle and typed as an Entry reads a Field:

- a Media Field: a `Media` or `null`, a Collection with `->multiple()`;
- an Entries or Terms Field: a Collection of the Entries visible in the Locale the Entry holding the document is read in, in pick order;
- a `RichText`: a `Document`, whose [internal links](content-types.md#internal-links) render in that Locale too and count among the Entry's References;
- any other Field: the value its cast gives, such as a `CarbonImmutable` for a Date.

```blade
<aside class="callout callout-{{ $tone ?? 'info' }}">
    <x-kami::image :media="$image" preset="card" />
    <p>{{ $text }}</p>
</aside>
```

A document's Blocks read their Media items and Entries in one batch, one query each with their Translations, whatever the number of Blocks. Each view renders once, so a query it makes itself runs once per Block.

## Kami's Blocks

Kami ships two Blocks, opt-in like yours: list them in `config/kami.php` and offer them on a `RichText` Field.

```php
'blocks' => [
    Psyao\Kami\Content\Blocks\Image::class,
    Psyao\Kami\Content\Blocks\Video::class,
],
```

```php
RichText::make('body')->blocks([Image::class, Video::class]),
```

Their labels, in English and French, come with Kami; a line of your `lang/<locale>/kami-blocks.php` under `image` or `video` replaces Kami's. Each renders through a view of Kami's, which you override as any package view, by copying it to `resources/views/vendor/kami/blocks/`: `kami::blocks.image` receives `$image` and `$caption`, `kami::blocks.video` `$url` and `$caption`. Kami ships no CSS: style the classes below.

### Image

An image from the Media library, required and images only, and an optional caption. Its alt text is the Media item's ([Media](media.md#alt-text-caption-and-credit)). `kami::blocks.image` renders it through [`<x-kami::image>`](media.md#showing-an-image) with the `kami-block` preset, 640, 1280 and 1920 pixels wide, in a `<figure class="kami-figure">` whose `<figcaption>` holds the caption. A Media item deleted since renders nothing. The editor shows the image's thumbnail and its caption.

### Video

A YouTube or Vimeo address, required, and an optional caption. The address is checked by its form alone, with no network call: `youtube.com/watch?v=…`, `m.youtube.com`, `youtu.be/…` and `youtube.com/shorts/…`, or a public `vimeo.com/…`. Anything else is refused: "The address in Video 1 is not a YouTube or Vimeo address." The editor shows the address.

No request reaches the provider before the visitor clicks. `kami::blocks.video` renders a link to the video on the provider's site:

```html
<figure class="kami-video">
    <div class="kami-video-facade" data-kami-video="https://www.youtube-nocookie.com/embed/…?autoplay=1" data-title="The caption">
        <a href="https://www.youtube.com/watch?v=…">Watch “The caption” on YouTube</a>
    </div>
    <figcaption>The caption</figcaption>
</figure>
<script type="module" src="https://example.com/vendor/kami/video.js"></script>
```

A click on the link replaces it with the provider's player, from `youtube-nocookie.com` or from `player.vimeo.com` with `dnt=1`, and moves the focus to it. A click with a modifier key, or a visitor without JavaScript, follows the link. Without a caption, the link reads "Watch the video on YouTube" and the player is titled "YouTube video". Give the player its size, for instance:

```css
.kami-video iframe {
    width: 100%;
    height: auto;
    aspect-ratio: 16 / 9;
    border: 0;
}
```

An overridden `kami::blocks.video` reads the address through `Psyao\Kami\Content\Blocks\VideoLink::of($url)`, which gives its `provider`, its `watch` page and its `player`, or `null`, and loads the script from `asset(Video::SCRIPT)`. Keep the `data-kami-video` attribute, holding the player's address, and `data-title`, its title, on the element around the link: the script replaces that element's content.

The script is Kami's only front JavaScript, a static file `kami:install` copies to `public/vendor/kami/` on every deploy ([Hosting](hosting.md#front-script)). The page carries its tag once, however many videos it shows. The front's policy allows it as it stands: `script-src 'self'`, and `frame-src` lists both players ([Security](security.md#kamis-pages)). It listens on the whole document, so a video that a Livewire update brings in later plays too. An Inertia page that inserts the document's HTML with `v-html` runs no script from it: add the tag to your root view.

## An unavailable Block

A Block whose class is gone from `kami.blocks`, or that its Field no longer offers, stays in its document as it is: Kami never drops it. `SaveEntry` keeps it untouched, neither validated nor recorded. It renders nothing. The editor shows it as unavailable, under its handle: an editor can only delete it. Declaring or offering it again brings it back.

`kami:doctor` reads every document, 500 Entries at a time, and warns about each unavailable Block, by type and `RichText` Field, naming the Entries holding it by id, ten at most: "2 Entries of article hold the Block callout in body, which kami.blocks no longer declares: 01JD3W…, 01JD3X…." Ids rather than titles, since the admin's "Needs attention" panel shows the warning to Users who may not view that type. The warning fails `kami:doctor --strict`. Declare or offer the Block again, delete it in the editor, or drop it everywhere with `ContentMigrator::dropBlock()`.

## Renaming or dropping a Block

A Block's handle and its Fields' handles are keys in stored documents. Change them from a migration you write, next to the code that changes the Block, with `ContentMigrator` ([Schema changes](content-types.md#schema-changes)):

```php
use Psyao\Kami\Schema\ContentMigrator;

public function up(): void
{
    ContentMigrator::renameBlock('note', 'callout');
}
```

| Call | What it does |
| --- | --- |
| `renameBlock('note', 'callout')` | Renames the Block in every document holding it. |
| `renameBlockField('callout', 'body', 'text')` | Renames one of its Fields in every document holding the Block. Refuses, before writing anything, while a document's Block already holds a value under the new handle. |
| `dropBlock('callout')` | Removes the Block from every document; a document left with nothing becomes blank. Refuses a Block still listed in `kami.blocks`: remove it in the same change. |

Each call reads the `RichText` Fields of the declared types, wherever the Block sits in the document, in batches of 500 Entries, each batch a transaction, so one that stops runs again. It writes through the query builder, with no model event and no `updated_at` change, and records one Audit event. Each document it rewrites gets its References again, under the code that ships with the migration: a target deleted since the document was saved is left out. A type no longer in `kami.types` names no `RichText`, so its documents stay as they are.

## Shared hosting and a server

No difference: validation and rendering are plain PHP in the request, with a few indexed queries and no process, network or queue. The doctor's scan and `ContentMigrator`'s Block calls run from the command line only, in batches of 500 Entries. The Video facade is a static file, served by Apache with the `.htaccess` `kami:install` writes beside it, or by nginx with the [documented block](hosting.md#nginx).
