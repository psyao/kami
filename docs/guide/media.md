# Media

Each Site has one Media library: images and documents, stored once and referenced wherever they are used. A Media item is an entity of its own, not an attachment of an Entry. Its file, credit, `decorative` switch and [Focal point](#focal-point) are shared by every Locale; its alt text and caption are per Locale ([Multilingual](multilingual.md)).

## Storing a file

`SaveMedia` stores a file in the library, from an upload or a local path, the same way from a controller, a seeder or a command. It does not check Permissions: the caller does ([Users and roles](users-and-roles.md)). Nor does it restrict a path: it reads any local file the PHP process can, so never pass it a path a visitor chose.

<!-- kami:example media -->
```php
use Psyao\Kami\Media\Actions\SaveMedia;

$media = app(SaveMedia::class)->handle(storage_path('import/team.jpg'), ['alt' => 'The team on the terrace']);

$media = app(SaveMedia::class)->handle($request->file('photo'), actor: $request->user());
```

Kami reads everything from the file itself:

- **Type.** The MIME type comes from the file's content, never from its name or what the browser claims, and the stored extension follows it: a PNG uploaded as `photo.jpg` is stored as a PNG, and a script renamed `photo.jpg` is refused.
- **Name.** The original filename, slugged, without its extension: `Team Photo.JPG` becomes `team-photo`.
- **Size, dimensions and checksum.** The size in bytes, the width and height in pixels (`null` for a document), and the SHA-256 of the file.

A refused file throws Laravel's `ValidationException` on `file`, naming the reason, and stores nothing:

| Refused | Because |
| --- | --- |
| A type outside the [allowlist](#configuration) | `kami.media.mimes` does not list it |
| Video and audio | not supported yet, whatever family the configuration lists them under |
| An image that does not decode | the file is damaged, or is not the image it claims to be |
| An image over the pixel limit, width × height × number of frames | it would cost too much to resize on the host: 40 megapixels by default. An animated one's refusal names its frames ([Animated images](#animated-images)) |

An SVG is never decoded as a picture: its dimensions come from its `width` and `height` in pixels, or from its `viewBox`, and are `null` when it states neither.

The original is kept on `kami.media.originals_disk`, private by default, with its metadata (EXIF, GPS) intact. Visitors are never served the original.

`SaveMedia` writes the original last, once its row is saved. Called inside a transaction of your own, it deletes that original again if the transaction rolls back, for a new item and for a replacement alike, so a failed write leaves no file behind on `kami.media.originals_disk`. Nothing sweeps that disk for orphan originals, so one stays there when PHP is killed between writing it and the commit, or between the commit and deleting the former one, or when the disk refuses that deletion.

### Animated images

An animated GIF, WebP or AVIF is accepted, and always shown still: every [Conversion](#conversions) is made from its first frame, whichever of GD or Imagick makes it, so no picture moves that a visitor cannot stop. The original is stored unchanged.

- **Every frame counts** towards [`kami.media.max_pixels`](#configuration): 30 frames of 800 × 600 are 14.4 megapixels. The frames are counted from the file's structure, before anything is decoded. A refusal names their number and the megapixels they make.
- **Only the first frame is decoded**, at upload and for each Conversion. An animation costs the memory of one picture on shared hosting as on a server, one stored before its frames were counted included.
- **The editor is told** when an upload is animated, in the library, from a [Media Field](content-types.md#media) and by **Replace file**: a message kept until dismissed names each file. `SaveMedia` and an import say nothing.
- **An AVIF's still** is its primary image, normally its first frame.
- **An AVIF written in fragments**, which common tools do not do, counts as one frame, and the editor is not told.
- **An animated PNG** is shown still too, at the cost of one picture: its other frames are neither read nor counted, and the editor is not told.

**An SVG keeps its animation.** It is served [as its own file](#documents-and-svg), so what its SMIL or CSS animates plays on the page. For visitors sensitive to motion, use a still one, or have its CSS stop under `prefers-reduced-motion`.

## Alt text, caption and credit

`SaveMedia` writes the alt text and caption in one Locale, the default one unless its fourth argument names another. Pass the Media item as the third argument to change its text without touching its file:

<!-- kami:example media -->
```php
use Psyao\Kami\Media\Actions\SaveMedia;

$media = app(SaveMedia::class)->handle(null, ['alt' => 'L’équipe sur la terrasse'], $media, 'fr');
$media = app(SaveMedia::class)->handle(null, ['credit' => 'Ada Lovelace', 'decorative' => true], $media);
```

| Value | Scope |
| --- | --- |
| `alt` | per Locale |
| `caption` | per Locale |
| `credit` | shared by every Locale, up to 255 characters |
| `decorative` | shared: the image adds nothing to the page, and is rendered with an empty `alt` |
| `folder` | shared: the id of its [Media Folder](#media-folders), or `null` for none |
| `focal` | shared: its [Focal point](#focal-point), or `null` for the centre |

A value left out keeps its stored one. Text is trimmed, and `''` or whitespace alone clears it. Any other key is refused. Alt text is never required here: an upload, a seeder or an import may leave it missing, to be filled in later. Only the admin's edit form asks for it ([Editing in the admin](#editing-in-the-admin)).

An image is missing its alt text when it is not decorative and its alt text in the Site's default Locale is blank, whatever the other Locales hold. The `missingAlt` scope finds them:

<!-- kami:example -->
```php
use Psyao\Kami\Media\Media;

Media::query()->missingAlt()->count();
```

A missing alt text never blocks anything, but it stays in sight:

- **Publishing** a Translation, from its form or the list's bulk **Publish**, and saving one that is published or Scheduled, warn of the images its Media Fields show without alt text. The message names the first 10 and counts the others. It stays until dismissed, and saving the same Translation again replaces it. A Draft is never warned about.
- **`kami:doctor`** counts the images missing their alt text as a warning, which the dashboard's **Needs attention** shows after its next run.
- The library's **Alt text missing** filter lists them ([The library in the admin](#the-library-in-the-admin)).

## Replacing a file

Pass a file and the Media item to replace its file. The item keeps its id, so every Entry referencing it keeps it, along with its alt text, caption, credit and `decorative`. It keeps its [Focal point](#focal-point) only when the new image has the same dimensions:

<!-- kami:example media -->
```php
use Psyao\Kami\Media\Actions\SaveMedia;

$media = app(SaveMedia::class)->handle($request->file('photo'), media: $media, actor: $request->user());
```

The new file goes through the same checks as an upload, and must be of the same family: an image replaces an image, a document a document. Another family is refused on `file`, changing nothing. Kami reads the name, type, size, dimensions and checksum from the new file, so the Conversions get new URLs ([URLs](#urls)): browsers and caches never keep the former picture. Once the change is committed, the former original and every former Conversion are deleted at once rather than left to `kami:media:prune`, so the former picture stops being served at its former URLs straight away. A file holding the same bytes as the current one changes nothing. Two replacements of one item at once take turns, on shared hosting as on a server: each locks the item's row, then deletes the original the row names at that moment, so only the last one's is left. A deletion does the same. A transaction rolled back around a replacement deletes the new original and keeps the former one, with its Conversions.

## Focal point

The Focal point is the part of an image that must stay in view when an [Image Preset](#image-presets) crops it, such as a face near an edge. An image has one, shared by every Locale and every preset; without it, crops are taken around the centre. An editor sets it on the image's edit page ([Editing in the admin](#editing-in-the-admin)), and `SaveMedia` writes it from code through its `focal` value:

<!-- kami:example media -->
```php
use Psyao\Kami\Media\Actions\SaveMedia;

$media = app(SaveMedia::class)->handle(null, ['focal' => ['x' => 0.25, 'y' => 0.4]], $media);

$media->focal_x;  // 0.25, null at the centre
$media->focal_y;  // 0.4, null at the centre

app(SaveMedia::class)->handle(null, ['focal' => null], $media);  // back to the centre
```

`x` runs from the left edge and `y` from the top one, both from 0 to 1, on the image as shown, once turned as the camera's EXIF says. They are rounded to three decimals, and `0.5, 0.5` is stored as the centre. Each crop is placed so that the Focal point is as close to its middle as the image's edges allow.

- **New URLs.** Setting, moving or removing the point gives every Conversion of a preset with a ratio a new URL, `admin-thumb` and `kami-social` included, and new pages show it at once. The former URL answers 404 once its file is gone. The Conversions of a preset without a ratio, never cropped, keep their URLs.
- **Former crops** stay on disk until [`kami:media:prune`](#pruning-stale-files): they show the same picture, so nothing private stays served.
- **Replacing the file** by an image of the same dimensions, such as a retouched one, keeps the point. Any other puts it back at the centre, unless the same call gives a `focal`.
- **Refused** with a `ValidationException`: a point on a document or an SVG, never cropped, on `focal`; a coordinate missing or outside 0 to 1, on `focal.x` or `focal.y`. `null` is accepted for any file.

On shared hosting as on a server, the new crops are generated on their first request, one per request under a lock, or beforehand with [`kami:media:warm`](#pre-generating-conversions).

## Media Folders

Media Folders group the library: a tree per Site, each folder at the top level or inside another. A Media item sits in at most one folder, or in none. The folder appears in no URL, so filing or moving an item breaks no page and no link.

`SaveMediaFolder` creates, renames and moves folders, and `SaveMedia` files an item in one through its `folder` value:

<!-- kami:example media -->
```php
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;

$events = app(SaveMediaFolder::class)->handle(['name' => 'Events'], actor: $request->user());
$spring = app(SaveMediaFolder::class)->handle(['name' => 'Spring', 'parent' => $events->id]);

app(SaveMedia::class)->handle(null, ['folder' => $spring->id], $media);

app(SaveMediaFolder::class)->handle(['name' => 'Spring party'], $spring);  // rename
app(SaveMediaFolder::class)->handle(['parent' => null], $spring);          // move to the top level, with everything in it
```

A key left out keeps its stored value, and any other key is refused. A folder whose values stay the same is returned as it is, nothing written. A refusal throws Laravel's `ValidationException`, naming the reason and changing nothing:

| Refused | On |
| --- | --- |
| A name already taken under the same parent, or at the top level; one missing or over 255 characters | `name` |
| A parent that is the folder itself or a folder inside it, or that is not in the Site | `parent` |
| Filing an item in a folder that is not in the Site | `folder` |

Names are compared exactly, once trimmed: `Été` and `ete` are two folders. The database itself holds the rule, so two requests creating the same folder at once leave one, and the other is refused.

`DeleteMediaFolder` deletes an empty folder. One that holds Media or folders is refused on `folder`: move or delete them first. When two requests meet, one deleting a folder and one putting something in it, the later is refused: the deletion as for a folder that is not empty, the other as for a folder that is not in the Site.

<!-- kami:example media -->
```php
use Psyao\Kami\Media\Actions\DeleteMediaFolder;
use Psyao\Kami\Media\Actions\SaveMediaFolder;

$empty = app(SaveMediaFolder::class)->handle(['name' => 'Drafts']);

app(DeleteMediaFolder::class)->handle($empty, actor: $request->user());
```

Read the tree through `MediaFolder`, an Eloquent model:

<!-- kami:example media -->
```php
use Psyao\Kami\Media\MediaFolder;

$roots = MediaFolder::query()->whereNull('parent_id')->orderBy('name')->get();

foreach ($roots as $folder) {
    $folder->children()->orderBy('name')->get();  // the folders directly inside it
    $folder->media()->latest()->get();            // the Media items directly inside it
}

$media->folder?->name;  // null when it sits in none
```

None of these actions checks Permissions: the caller does, `kami.media.create` to create a folder, `kami.media.update` to rename or move one, `kami.media.delete` to delete one ([Users and roles](users-and-roles.md)). Folder writes are not in the Audit log. They are plain queries within the request, the same on shared hosting and on a server.

## Deleting a Media item

`DeleteMedia` deletes a Media item for good: its row, its alt text and caption in every Locale, its original and every file served from it. There is no Media trash.

<!-- kami:example media -->
```php
use Psyao\Kami\Media\Actions\DeleteMedia;

app(DeleteMedia::class)->handle($media, actor: $request->user());
```

It refuses while any Entry uses the item through a [Media Field](content-types.md#media), an Entry in the Trash too: the `ValidationException` is on `media`, and its message names those Entries, marking the ones in the Trash. Given an actor, it counts those of types the actor may not view rather than naming them; with none, from the CLI or an import, it names them all. Remove the item from them, or delete those in the Trash for good, then delete it. An Entry that starts using the item just before it goes, once `DeleteMedia` has found it unused, has the deletion refused in the same way. An item that another request deleted first is left at that: `DeleteMedia` returns, with no second Audit event or `MediaDeleted`. The files go once the deletion is committed, at once rather than at the next `kami:media:prune`, so nothing of the item stays served; a transaction rolled back around it keeps them.

## The library in the admin

The admin's **Media** page lists the whole library, whatever the folder, newest first, with a thumbnail of each raster image, or an SVG's own file, its name, type, size and alt text state: **Described**, **Missing** (an image, not decorative, with no alt text in the default Locale), **Decorative**, or **Not needed** for a document. A filter narrows it to images or documents. Opening it takes `kami.media.view` ([Users and roles](users-and-roles.md#permissions)).

**Upload** takes up to 20 files at once, dropped onto the form or picked from the computer, under `kami.media.create`. Each one goes through `SaveMedia`: the files it accepts are saved, and those it refuses are listed with their reason in a message kept until dismissed, without costing the others. Another message names those that are [animated](#animated-images), shown still. Every image's preview takes the same height, 96 px, whatever its size or type. Twenty files per upload keeps the request within shared hosting's time limit, as each image is decoded in full to read its dimensions.

Each file may weigh up to the lowest of PHP's `upload_max_filesize` and `post_max_size` and Livewire's rule for temporary uploads, `livewire.temporary_file_upload.rules`, whose default is 12 MB. The form states that limit, and refuses a larger file before it is sent. To let PHP's limit alone decide, publish Livewire's configuration and drop `max` from the rule:

```php
// config/livewire.php
'temporary_file_upload' => [
    'rules' => ['required', 'file'],
],
```

Each image's `admin-thumb` Conversion is generated once the upload's response is sent, so the editor does not wait for it. One that fails is reported to the log and generated on its first request instead.

A filter, **Alt text missing**, narrows the list to the images [missing their alt text](#alt-text-caption-and-credit).

The list searches by name, in the whole library or in the open folder. The admin's global search finds Media items by name, or by alt text in any Locale, under `kami.media.view`: a result opens the edit page under `kami.media.update`, and the list searched for its name otherwise.

### Items with the same name

A name is not unique: a document's is part of its URL, so Kami never changes it to make it so. The list to pick from, in a [Media Field](content-types.md#media), a rich text link or a Social image, and the library a multiple Media Field opens, show under each name the item's folder, size and upload date instead: "Events / Spring · 1.2 MB · Dec 3, 2026". The date is in the admin's language and the Site's time zone. It stays that of the first upload when the [file is replaced](#replacing-a-file), while the size is the new file's. "No folder" shows only once the Site has a folder.

- Two items the list would still show alike get their upload time, to the second.
- Two items saved in the same second also get the end of their id, "…7F3K".
- The item already picked shows its time each time the form is opened, as it stands alone. Until then, a new pick reads as it did in the list.

Screen readers read the same text. The line adds one query to the list, however many items it shows, on shared hosting as on a server.

### Folders in the admin

Links above the list open the [Media Folders](#media-folders), each at an address of its own, `/admin/media?folder={id}`. An open folder shows its path as linked breadcrumbs, its subfolders, and its own Media, not those of its subfolders; the filters, the search and the order work inside it. **No folder** lists the Media in none.

- **New folder** creates one inside the open folder, or at the top level, under `kami.media.create`. **Upload** files each item in the open folder.
- **Folder actions** rename, move or delete the open folder, the first two under `kami.media.update`, the last under `kami.media.delete`. A folder moves with everything in it, and is deleted only when empty. A refusal shows its reason.
- **Move to a folder** files the selected Media, up to 1,000 at once across pages, in another folder or in none, under `kami.media.update`. They move in one write, by id, within shared hosting's limits as on a server, and make one new [Content version](page-cache.md#when-pages-go-stale), however many they are. It dispatches no event ([Reacting to Media](#reacting-to-media)).

No address changes when a Media item or a folder moves.

### Editing in the admin

Opening a row edits the Media item, under `kami.media.update`. The page edits the alt text and caption of one Locale, with the same Locale switcher as an Entry's edit page: the default Locale at `/admin/media/{id}/edit`, another at `/admin/media/{id}/edit/fr`. Each Locale shows its own values only, never the default Locale's fallback. The credit, **Decorative**, the [Focal point](#focal-point) and the [folder](#media-folders) are shared by every Locale.

Saving an image in the default Locale requires its alt text, unless it is marked decorative: describing images is part of the job. Other Locales, documents and uploads never require it.

**Focal point**, on a raster image only, shows the whole image with a marker on the [Focal point](#focal-point). Three ways set it, each complete on its own:

- a click on the image;
- the arrow keys on the marker, 1% of the image at a time, 10% with Shift;
- its two positions typed, in percent from the left and from the top.

**Back to the centre** puts it in the middle in one action. A screen reader hears the position as it changes, "30% from the left, 40% from the top". Nothing is written before **Save changes**, and a point the editor did not change is left as it is stored. After a change, the new `admin-thumb` is generated once the response is sent, on shared hosting as on a server, and the library shows it. The picture itself is the `kami-block` Conversion 640 pixels wide, generated the first time the page opens.

**Replace file** takes a new file of the same family through `SaveMedia` ([Replacing a file](#replacing-a-file)). The form states the upload limit, and a file of another family is refused with its reason, before it is uploaded when the item is an image. An [animated](#animated-images) one is accepted with a message saying it is shown still. The new `admin-thumb` is generated once the response is sent. The page then shows the Focal point as kept, or back at the centre.

**Used by** lists the first 50 Entries using the item, then how many more, each linked to its edit page. One in the Trash is marked and named without a link, as is one the editor may not edit, whose edit page would answer 403. Those of types the editor may not view, a type no longer declared included, are counted last, with no title. **Delete**, under `kami.media.delete`, goes through `DeleteMedia` ([Deleting a Media item](#deleting-a-media-item)): an item in use is refused on a message naming its Entries, and counting those the editor may not view.

## Reading Media

`Media` is an Eloquent model of the library. An Entry links it through a [Media Field](content-types.md#media), which loads it with its Translations:

<!-- kami:example media -->
```php
use Psyao\Kami\Media\Media;

$media = Media::query()->find($id);

$media->alt();          // in the current Locale, or the default Locale's when blank there; null when both are
$media->caption();      // the same fallback
$media->isImage();      // image or document
$media->isDecorative();
$media->name;           // team-photo
$media->mime;           // image/jpeg
$media->size;           // in bytes
$media->width;          // in pixels, null for a document
$media->height;
$media->credit;
```

## Showing an image

`<x-kami::image>` renders a Media item through an [Image Preset](#image-presets):

```blade
<x-kami::image :media="$entry->cover" preset="card" />
```

```html
<picture class="kami-image">
    <source type="image/avif" srcset="…/card-320.avif 320w, …/card-640.avif 640w" sizes="(min-width: 60rem) 33vw, 100vw">
    <source type="image/webp" srcset="…/card-320.webp 320w, …/card-640.webp 640w" sizes="(min-width: 60rem) 33vw, 100vw">
    <img src="…/card-640.jpg" srcset="…/card-320.jpg 320w, …/card-640.jpg 640w" sizes="(min-width: 60rem) 33vw, 100vw"
         width="640" height="480" alt="Our team on the lake shore" loading="lazy" decoding="async">
</picture>
```

| Prop | Effect |
| --- | --- |
| `media` | A `Media` item, or null: the component then renders nothing, so an empty optional Field needs no `@if`. |
| `preset` | The Image Preset's handle; one not declared throws. |
| `sizes` | Replaces the preset's `sizes`. Without either, the attribute is left out. |
| `eager` | For the image that is the page's largest paint, such as a hero: drops `loading="lazy"` and adds `fetchpriority="high"`. |

Any other attribute, such as `class` or `id`, goes on the `<img>`; the `<picture>` carries `kami-image`, and no CSS. What it prints:

- **a `<source>` per format** this host offers for that image, AVIF then WebP, and the `<img>` in the [fallback format](#formats);
- **a `srcset`** of the preset's widths up to the original's, or up to the narrower width its ratio crops a wider original to, never upscaled; when none fits, the smallest alone, at that width;
- **`width` and `height`** from the preset's ratio, or the image's own proportions, so the page does not shift while it loads;
- **the alt text** in the current Locale. When it falls back to the default Locale's, the `<img>` carries `lang` with that Locale, so assistive technology reads it in the right language. A decorative image, and one missing its alt text, get `alt=""`: the component never makes one up from the filename. Publishing warns of the images shown without one, `kami:doctor` counts them, and the library's **Alt text missing** filter lists them ([Alt text, caption and credit](#alt-text-caption-and-credit)).

It runs no query when the Media item and its Translations are loaded, as a [Media Field](content-types.md#media) loads them: a listing of covers costs the queries of its Entries alone. A document renders nothing.

An SVG is never rasterised: its `<picture>` holds a plain `<img>` of [its own file](#documents-and-svg), with no `<source>` or `srcset`, `width` and `height` when the SVG states its size, and the same alt text rules. The preset must still be declared; it shapes nothing.

### Large galleries

A gallery of hundreds of pictures stays on one page: Kami never pages it, and each picture loads as the visitor reaches it. Such a page has a budget of its own, for 718 pictures: 15 queries, 90 KB of HTML gzip, 30 ms from the [page cache](page-cache.md) and 1 s uncached on shared hosting; a server with OPcache has margin. Every other page keeps to 30 KB and 200 ms.

The gallery's markup, and a lightbox, are your site's. For a Field declared `Media::make('photos')->multiple()->images()`, which refuses documents:

```blade
<ul>
    @foreach ($entry->photos as $photo)
        <li><a href="{{ $photo->url() }}"><x-kami::image :media="$photo" preset="thumbnail" /></a></li>
    @endforeach
</ul>
```

`url()` without a preset gives a photo's `original` Conversion, the whole picture, and an SVG's own file; with one, it throws on an SVG. A linked picture's alt text names its link: one that is decorative or missing its alt text needs an `aria-label` on the `<a>`.

A multiple [Media Field](content-types.md#media) loads its items in the same number of queries whether it holds 3 or 718. The weight is yours to choose. Measured on 718 linked pictures, in KB gzip, each with a phrase of alt text such as "The bride and groom dance in the garden":

| Preset | HTML |
| --- | --- |
| 2 widths | 44 |
| 3 widths | 54 |
| 4 widths | 64 |
| 4 widths, with a ratio | 69 |

- **Declare the widths a thumbnail needs**, two or three, in a preset of its own: each width adds about 10 KB, once per [format](#formats).
- **A ratio costs about 5 KB** when the link shows the whole picture, as the two addresses then carry different [versions](#urls).
- **Alt texts weigh what they say.** Seven random words per picture, the worst case, add about 20 KB to a phrase. Keep them: they are what a screen reader has of the gallery.

[`kami:bench`](deployment.md#measuring-page-speed) measures the page, and warns above 200 ms uncached, the ordinary budget: read a gallery's figure against 1 s.

## Conversions

Visitors never receive an original. They receive Conversions: an image re-encoded at one width, in one format, through an Image Preset. A Conversion is generated on the first request for it, written to `kami.media.public_disk` under `media/`, and served as a static file from then on ([ADR 0017](../adr/0017-conversions-generated-on-first-request.md)). `kami:install` links `public/media` to that directory, so Apache serves every later request without PHP ([Hosting](hosting.md#conversions)). Every Conversion is:

- **still**: the first frame alone of an [animated image](#animated-images);
- **oriented** as the camera's EXIF says, then stripped of all metadata: no EXIF, no GPS, no camera;
- **cropped**, when the preset has a ratio, to that ratio around the image's [Focal point](#focal-point), the centre by default;
- **never upscaled**: a width above the original's gives the original's;
- **in one [format](#formats)**: AVIF, WebP or the fallback format.

An SVG or a document has no Conversion: it is [served as its own file](#documents-and-svg).

### Formats

Conversions are offered in AVIF, then WebP, then the fallback format, which every browser reads: JPEG for a JPEG original, PNG for any other. AVIF and WebP are offered only where this host really encodes them. For each, Kami makes a 1 × 1 image as it makes a Conversion, cropped and stripped of its metadata, and reads it back, through the `images.default` driver first, then the other one (GD or Imagick). It also checks that a transparent picture stays so. It generates that format with the first driver that passes both, else with the first that encodes. The result is cached for a day on the default cache store, apart for the command line and the web, which may load different extensions, and read once per request.

Imagick on ImageMagick 6.9.11, as on Infomaniak's shared hosting, writes every AVIF opaque, a transparent background in black. Where no driver keeps the transparency of a format, Kami offers that format to JPEG originals only: any other original gets the remaining ones, opaque or not, as its transparency is not recorded.

A host where neither driver encodes AVIF or WebP offers the fallback format alone: a URL in either answers 404 and generates nothing, and every image still shows. The fallback format is never tested.

AVIF costs the most to encode. Set `kami.media.avif` to `false` to offer WebP and the fallback format only; it applies on the next request, without clearing the cache.

When an AVIF or WebP Conversion fails to generate, Kami reports the error, writes nothing, and answers 302 to the fallback-format Conversion at the same width, without the immutable cache: the next request for it tries again. A failure of the fallback format itself answers 500.

`kami:doctor` lists each format with the driver that encodes it on the command line, followed by `JPEG originals only` where it loses transparency, `not available`, or `off (kami.media.avif)`.

### Image Presets

A preset names a way of showing images. List yours in `config/kami.php`:

```php
use Psyao\Kami\Media\ImagePreset;

'media' => [
    'presets' => [
        ImagePreset::make('card')->ratio(4, 3)->widths([320, 640, 960, 1280])->sizes('(min-width: 60rem) 33vw, 100vw'),
        ImagePreset::make('content')->widths([640, 1280]),
    ],
],
```

| Method | Effect |
| --- | --- |
| `make($handle)` | Lowercase letters and digits, words joined by hyphens: `card`, `hero-wide`. It appears in the URL. |
| `ratio($width, $height)` | Crops every Conversion to this ratio around the image's [Focal point](#focal-point), the centre by default: `ratio(4, 3)`, `ratio(1.91, 1)`. Without it, each image keeps its own proportions. |
| `widths([...])` | The only widths generated, in pixels. |
| `sizes($sizes)` | The default `sizes` of the image's `srcset`. |

Kami ships four presets, whose handles yours cannot take:

| Handle | Conversions |
| --- | --- |
| `admin-thumb` | 1:1, 320 wide, for the admin |
| `original` | the image's own proportions, at its own width |
| `kami-social` | 40:21, 1200 × 630, in the fallback format only, for social cards: link previews often read nothing else ([Social image](seo.md#social-image)) |
| `kami-block` | the image's own proportions, 640, 1280 and 1920 wide, for the [`Image` Block](blocks.md#image) |

`file` is reserved too, for [documents and SVG](#documents-and-svg). A preset with no width, a width outside 1 to 999,999 pixels, a ratio side that is not positive, a malformed handle or a handle used twice fails the first time something reads the presets, with a message naming it, as an invalid [Content Type](content-types.md#handle) does.

### URLs

`url()` gives the absolute URL of a Conversion:

<!-- kami:example media -->
```php
$media->url('card', 640);   // https://example.com/media/01jd…/3f9a0c1e/card-640.jpg
$media->url('card', 640, 'avif');   // …/card-640.avif, where this host offers AVIF for this original
$media->url('card');        // the preset's largest width, whatever the original's
$media->url();              // the original preset
```

A preset, width or format not declared for the Media item, or a format this host does not offer, throws `InvalidArgumentException`. A document's or an SVG's `url()` is the URL of [its own file](#documents-and-svg).

The URL is `/media/{id}/{version}/{preset}-{width}.{format}`. The version is a short hash of the original file, the preset's ratio and, when that ratio crops around a [Focal point](#focal-point) off centre, that point: changing any of them gives new URLs, so a browser or a cache never keeps a stale image, and nothing needs purging. Adding or removing a width leaves the other widths' URLs as they are. The former files stay on disk until [`kami:media:prune`](#pruning-stale-files).

Kami answers 404, and generates nothing, for any Media item, preset, width or format not declared or not offered, and for a stale version: nobody can use the site to resize images. Two first requests for the same Conversion generate it once, under a lock of the default cache store; the second one waits and serves the file the first wrote, or answers 503 after 50 seconds. A Conversion carries `Cache-Control: public, max-age=31536000, immutable` and the [front's security headers](security.md#kamis-pages), and no session or cookie.

`media` is reserved: no Prefix or Path starts with it ([Content Types](content-types.md#prefix)).

### Documents and SVG

A document, such as a PDF, and an SVG are served unchanged, byte for byte, under the name they were uploaded with, slugged:

<!-- kami:example media -->
```php
$brochure->url();           // https://example.com/media/01jd…/5e0c41a7/annual-report.pdf
$brochure->url('file');     // the same
```

The URL is `/media/{id}/{version}/{name}.{extension}`, the version a short hash of the file. As for a Conversion, the first request copies the original to `kami.media.public_disk` under `media/`, then Apache serves it as a static file with the same headers: its MIME type, `nosniff` and the immutable cache. An SVG also carries a `Content-Security-Policy` that runs no script and loads nothing, so an SVG opened directly cannot attack its visitor, and is never decoded by GD or Imagick: it stays sharp at any size. Replacing the file gives it a new URL, under its new name, and stops the former one at once ([Replacing a file](#replacing-a-file)).

Another name, extension or version answers 404 and writes nothing. `file` is not a preset of its own, but its handle is reserved: a preset named `file` fails like one reusing Kami's. A raster image is never served as its own file, since its original keeps its metadata: `url('file')` throws `InvalidArgumentException` for it, and any other preset on a document or an SVG throws `LogicException`.

## Pre-generating Conversions

A Conversion costs its first visitor the time to generate it. After a migration or an import, generate them beforehand, over SSH:

```bash
php artisan kami:media:warm
```

It writes the Conversions `<x-kami::image>` offers for every Media item, in each preset and each format this host encodes, and copies each document's and SVG's own file, with a progress bar. A width above what the original reaches is left out, unless it is the preset's smallest and none fits ([Showing an image](#showing-an-image)); `url('card', 1280)` on such a picture, or `url('card')` when 1280 is the preset's largest width, still answers, its file made on the first request. A file already there is skipped, so a run cut short resumes where it stopped when you start it again. So does a run that ends with failures: it lists them, and the next run tries those files again. It ends with a count: `4 Media items: 12 files written, 0 already there.`

| Option | Effect |
| --- | --- |
| `--preset=card` | Only this preset; repeat it for several. `--preset=file` copies the files of documents and SVG; with any other preset, they are skipped. An undeclared preset fails before anything is written. |
| `--entry=01jd…` | Only the Media items this Entry uses, in any Locale, as a Draft or in the Trash too. |
| `--folder=01jd…` | Only the Media items in this [Media Folder](#media-folders) and its subfolders, by its id. An unknown id fails. With `--entry`, only the items both cover. |

A Conversion that fails to generate is reported, as the web reports it, and the others go on; the command lists each failure and exits with 1. The formats are those the command line encodes: the web may encode one more, which it then generates on its first request ([Formats](#formats)).

On shared hosting, run it over SSH, whose PHP has no time limit; each Conversion still takes the memory of one image. Nothing needs it: a Conversion it did not write is generated on its first request.

## Pruning stale files

Files stay on the public disk when a preset, a width or a format is removed, when a [Focal point](#focal-point) changes, or when `kami.media.avif` is turned off. Delete them with:

```bash
php artisan kami:media:prune
```

It deletes, under `media/`, every file no Media item serves any more: another version, such as a crop around a former Focal point, a preset, width or format no longer declared, a document's former name, and whatever is left of a deleted item. It keeps AVIF and WebP Conversions whether or not this host encodes them, as long as `kami.media.avif` allows the format: the web may encode one the command line does not. It also deletes what an interrupted write left in `.kami-tmp/`, after an hour. Files at the root of `media/`, such as its `.htaccess`, are never touched. It ends with a count: `Deleted 3 files.`

It walks one Media item at a time, so a run cut short is simply started again. Nothing visible depends on it: a site that never prunes only uses more disk. Replacing or deleting a Media item already deletes its former files at once ([Replacing a file](#replacing-a-file)). `Kami::schedule()` runs it weekly ([Scheduler](scheduler.md)); run it by hand after changing the presets.

## Configuration

The `media` key of `config/kami.php`. A key of `media` the site leaves out keeps Kami's default; a key it declares, such as `mimes`, replaces Kami's whole value:

```php
'media' => [
    'presets' => [],
    'originals_disk' => 'local',
    'public_disk' => 'public',
    'mimes' => [
        'image' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml'],
        'document' => ['application/pdf'],
    ],
    'max_pixels' => 40_000_000,
    'avif' => true,
],
```

- `presets` lists the site's [Image Presets](#image-presets).
- `public_disk` is the local disk Conversions are written to, under `media/`.
- `originals_disk` takes any disk of `config/filesystems.php`, local or remote, such as an S3-compatible bucket. Keep it private: originals keep their metadata. A local disk the web server can serve is refused ([Conversions](hosting.md#conversions)).
- `mimes` lists the types accepted per family, as `fileinfo` reports them. Add a type to a family to accept it, for instance `'text/plain'` under `document`. The `video` and `audio` families stay closed.
- `max_pixels` caps an image's width × height, times its number of frames when it is [animated](#animated-images). A server with more memory than shared hosting can raise it.
- `avif` set to `false` stops offering AVIF ([Formats](#formats)).

## Reacting to Media

`SaveMedia` dispatches `Psyao\Kami\Media\Events\MediaSaved` once its write is committed, with `media` (as saved), `locale` (the Locale written), `created` and `actor`, like the [Content events](publishing.md#reacting-to-content). `DeleteMedia` dispatches `Psyao\Kami\Media\Events\MediaDeleted` once its deletion is committed, with `mediaId`, `site` and `actor`: the row is gone, so it carries values only.

`SaveMediaFolder` dispatches `MediaFolderSaved`, with `folder` (as saved), `created` and `actor`, and `DeleteMediaFolder` dispatches `MediaFolderDeleted`, with `folderId`, `site` and `actor`. A save that changes nothing dispatches nothing. Filing an item through `SaveMedia`, or from its edit page, dispatches its own `MediaSaved`. Moving a selection in the admin's library dispatches nothing, though it makes a new Content version: code that needs each item's folder reads it from `folder_id`.
