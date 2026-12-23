<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Actions;

use DOMDocument;
use DOMElement;
use finfo;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Image\Driver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Psyao\Kami\Media\Events\MediaSaved;
use Psyao\Kami\Media\Internal\Conversion;
use Psyao\Kami\Media\Internal\FirstFrame;
use Psyao\Kami\Media\Internal\FolderTree;
use Psyao\Kami\Media\Internal\LockedMedia;
use Psyao\Kami\Media\Internal\MediaTranslation;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Sites\Internal\Site;
use RuntimeException;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Stores a file in the Site's Media library, replaces a Media item's file within its family, or writes its alt text, caption, credit, `decorative`, Media Folder and Focal point: the one way Media is written, from the admin, seeders or imports alike. It does not authorise: the caller checks the actor's Permissions first (ADR 0011).
 *
 * The file's MIME type is read from its content against `kami.media.mimes`, and the stored extension follows it; an image must decode and stay within `kami.media.max_pixels`. Refusals throw Laravel's `ValidationException` on `file`, naming the reason, on `folder` for one that is not in the Site, and on `focal` for a Focal point on a document or an SVG, which are never cropped.
 */
final class SaveMedia
{
    /** Closed whatever `kami.media.mimes` says, as families and as MIME types: nothing half-supported gets in (V1). */
    private const array CLOSED_FAMILIES = ['video', 'audio'];

    /** The attributes shared by every Locale. */
    private const array SHARED = ['credit', 'decorative'];

    /** What a replacement takes from its new file: all Kami reads from it, but its family, which stays. */
    private const array READ_FROM_FILE = ['name', 'mime', 'size', 'width', 'height', 'checksum', 'file'];

    /** What `fileinfo` reports for an SVG that does not open with `<svg` or an XML declaration. */
    private const array SVG_AS_TEXT = ['text/plain', 'text/xml', 'application/xml'];

    /**
     * @param  UploadedFile|string|null  $file  An upload, or a local path; null to write the metadata of an existing Media item only.
     * @param  array<string, mixed>  $values  `alt` and `caption`, in the Locale written; `credit`, `decorative`, `folder`, a Media Folder's id or null for none, and `focal`, the Focal point as `['x' => 0.25, 'y' => 0.4]`, from the top left corner of the image as shown, or null for the centre, shared by every Locale. A value left out keeps its stored one, but a file of other dimensions puts the Focal point back at the centre; `''` clears it (`false` for `decorative`).
     * @param  Media|null  $media  The Media item to update, its file replaced when one is given; a new one when null.
     * @param  string|null  $locale  The Locale `alt` and `caption` are written in, the default one when null.
     * @param  Authenticatable|null  $actor  Who saves; null for imports and the CLI.
     *
     * @throws ValidationException
     */
    public function handle(UploadedFile | string | null $file, array $values = [], ?Media $media = null, ?string $locale = null, ?Authenticatable $actor = null): Media
    {
        $site = Site::current();
        $locale ??= $site->defaultLocale();

        if (! in_array($locale, $site->locales, true)) {
            throw new InvalidArgumentException("No Locale [{$locale}] is declared in Site [{$site->handle}].");
        }

        // Trimmed, so text holding only whitespace counts as none, as `Media::missingAlt()` reads it.
        $values = array_map(fn (mixed $value): mixed => is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value, $values);
        if (array_key_exists('decorative', $values)) {
            $values['decorative'] ??= false;
        }

        Validator::make($values, [
            'alt' => ['nullable', 'string'],
            'caption' => ['nullable', 'string'],
            'credit' => ['nullable', 'string', 'max:255'],
            'decorative' => ['boolean'],
            'folder' => ['nullable', 'string'],
            'focal' => ['nullable', 'array:x,y'],
            ...isset($values['focal']) ? array_fill_keys(['focal.x', 'focal.y'], ['required', 'numeric', 'between:0,1']) : [],
            ...array_fill_keys(array_keys(Arr::except($values, [...MediaTranslation::ATTRIBUTES, ...self::SHARED, 'folder', 'focal'])), 'prohibited'),
        ])->validate();

        if (is_string($values['folder'] ?? null)) {
            $values['folder'] = FolderTree::id($values['folder'], $site->handle)
                ?? throw ValidationException::withMessages(['folder' => __('kami::admin.media.folders.elsewhere')]);
        }

        $new = $file === null ? null : $this->newMedia($site, $file);

        if (! $new instanceof Media && ! $media instanceof Media) {
            throw new InvalidArgumentException('A new Media item needs a file.');
        }

        if ($media instanceof Media && $new instanceof Media && $new->family !== $media->family) {
            throw $this->refused("family.{$media->family}");
        }

        $created = ! $media instanceof Media;

        $write = function () use ($locale, $values, $media, $new, $file, $created): Media {
            // As stored now, never as the caller read it: another save may have replaced the file since, and its original would be left on the disk.
            $stored = $media instanceof Media ? LockedMedia::find($media->id) ?? throw new ModelNotFoundException()->setModel(Media::class, $media->id) : $new;
            // The file a replacement leaves behind; none when the new one holds the same bytes.
            $former = null;

            if (isset($values['focal']) && ! Conversion::isConvertible($new ?? $stored)) {
                throw ValidationException::withMessages(['focal' => __('kami::admin.media.refused.not_cropped')]);
            }

            if (! $created && $new instanceof Media && $new->checksum !== $stored->checksum) {
                // Another picture, whose subject is elsewhere; at the same dimensions, a retouched one keeps its Focal point.
                if (Conversion::isConvertible($stored) && ([$new->width, $new->height] !== [$stored->width, $stored->height] || ! Conversion::isConvertible($new))) {
                    $values += ['focal' => null];
                }

                $former = $stored->file;
                // `file` is a path never used before, so neither the write nor a rollback's cleanup can touch the current one.
                foreach (self::READ_FROM_FILE as $attribute) {
                    $stored->setAttribute($attribute, $new->getAttribute($attribute));
                }
            }

            foreach (Arr::only($values, self::SHARED) as $attribute => $value) {
                $stored->setAttribute($attribute, $value);
            }

            if (array_key_exists('folder', $values)) {
                $stored->setAttribute('folder_id', $values['folder']);
            }

            if (array_key_exists('focal', $values)) {
                /** @var array{x: numeric, y: numeric}|null $point As validated above. */
                $point = $values['focal'];
                $stored->forceFill($this->focalColumns($point));
            }

            $stored->save();

            $translated = Arr::only($values, MediaTranslation::ATTRIBUTES);
            if ($translated !== []) {
                $translation = MediaTranslation::query()->firstOrNew(['media_id' => $stored->id, 'locale' => $locale]);
                foreach ($translated as $attribute => $value) {
                    $translation->setAttribute($attribute, $value);
                }

                $translation->save();
            }

            // Last, so a row that fails to save leaves no file; and gone again if any transaction around this one rolls back (ADR 0026), a file cut short included.
            if ($created || $former !== null) {
                $disk = Storage::disk(Config::string('kami.media.originals_disk'));
                DB::afterRollBack(fn (): bool => $disk->delete($stored->file));
                $disk->putFileAs(dirname($stored->file), is_string($file) ? new File($file) : $file, basename($stored->file))
                    ?: throw new RuntimeException("The original of Media [{$stored->id}] could not be written.");
            }

            // Once committed, so a rollback keeps what the row still points to. The former Conversions go at once, not at the next
            // prune: Apache would serve the former picture at its former URLs until then (Privacy over Simplicity, ADR 0017).
            if ($former !== null) {
                DB::afterCommit(function () use ($stored, $former): void {
                    Storage::disk(Config::string('kami.media.originals_disk'))->delete($former);
                    Conversion::forget($stored);
                });
            }

            // What the caller and every listener get, with its Translations. Locking too: inside a longer transaction, a plain read on InnoDB would give the row as that transaction first saw it.
            return Media::query()->lockForUpdate()->findOrFail($stored->id);
        };

        try {
            $saved = DB::transaction($write);
        } catch (QueryException $exception) {
            FolderTree::refuse($exception, $values['folder'] ?? null, 'folder');
        }

        // The caller's own model takes the change once saved, so a refusal leaves it as it was.
        $media?->setRawAttributes($saved->getAttributes(), true);

        // After commit, so a listener never sees a write rolled back; a caller's own transaction defers it to its commit (ADR 0029).
        event(new MediaSaved($saved, $locale, $created, $actor));

        return $saved;
    }

    /**
     * Rounded, so the version hashed from it is the same on every engine; the centre is null alone, so its URLs are those of an image never given a point.
     *
     * @param  array{x: numeric, y: numeric}|null  $focal
     * @return array{focal_x: float|null, focal_y: float|null}
     */
    private function focalColumns(?array $focal): array
    {
        [$x, $y] = $focal === null ? [0.5, 0.5] : [round((float) $focal['x'], 3), round((float) $focal['y'], 3)];

        return [$x, $y] === [0.5, 0.5] ? ['focal_x' => null, 'focal_y' => null] : ['focal_x' => $x, 'focal_y' => $y];
    }

    /**
     * Unsaved, with what Kami reads from the file itself, never from its name but for `name`.
     *
     * @throws ValidationException
     */
    private function newMedia(Site $site, UploadedFile | string $file): Media
    {
        [$path, $name] = is_string($file) ? [$file, $file] : [$file->getRealPath(), $file->getClientOriginalName()];

        if ($path === false || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("No readable file at [{$name}].");
        }

        $mime = (string) new finfo(FILEINFO_MIME_TYPE)->file($path);
        if (in_array($mime, self::SVG_AS_TEXT, true) && $this->svg($path) instanceof DOMElement) {
            $mime = 'image/svg+xml';
        }

        if (in_array(Str::before($mime, '/'), self::CLOSED_FAMILIES, true)) {
            throw $this->refused('unsupported', ['type' => $mime]);
        }

        /** @var array<string, list<string>> $allowed */
        $allowed = Arr::except(Config::array('kami.media.mimes'), self::CLOSED_FAMILIES);
        $family = array_find_key($allowed, fn (array $mimes): bool => in_array($mime, $mimes, true))
            ?? throw $this->refused('type', ['type' => $mime]);

        [$width, $height] = match (true) {
            $family !== 'image' => [null, null],
            $mime === 'image/svg+xml' => $this->svgDimensions($path),
            default => $this->rasterDimensions($path, $mime),
        };

        $media = new Media;
        $id = $media->newUniqueId();

        return $media->forceFill([
            'id' => $id,
            'site' => $site->handle,
            'file' => "media/{$id}." . (MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin'),
            'name' => Str::slug(pathinfo($name, PATHINFO_FILENAME)) ?: 'media',
            'mime' => $mime,
            'family' => $family,
            'size' => (int) filesize($path),
            'width' => $width,
            'height' => $height,
            'checksum' => (string) hash_file('sha256', $path),
        ]);
    }

    /**
     * The header's size first, times its number of frames, so an image over the limit is refused before it is decoded; then its first frame decoded in full by the image driver.
     *
     * @return array{int, int}
     *
     * @throws ValidationException
     */
    private function rasterDimensions(string $path, string $mime): array
    {
        $size = @getimagesize($path);

        if ($size === false) {
            throw $this->refused('undecodable');
        }

        // Read whole before the limit applies, to name the frames when it refuses.
        $first = in_array($mime, FirstFrame::MIMES, true) ? FirstFrame::of((string) file_get_contents($path)) : null;
        $frames = $first->frames ?? 1;
        $pixels = max($size[0], $first->width ?? 0) * max($size[1], $first->height ?? 0) * $frames;
        $limit = Config::integer('kami.media.max_pixels');

        if ($limit < $pixels && $frames > 1) {
            $megapixels = fn (int | float $pixels): string => (string) Number::format($pixels / 1_000_000, maxPrecision: 3, locale: app()->getLocale());

            throw $this->refused('frames', ['frames' => $frames, 'total' => $megapixels($pixels), 'megapixels' => $megapixels($limit)]);
        }

        if ($limit < $pixels) {
            throw $this->refused('pixels', ['megapixels' => round($limit / 1_000_000, 3)]);
        }

        $driver = Image::driver();
        if (! $driver instanceof Driver) {
            throw new LogicException('The image driver does not implement ' . Driver::class . '.');
        }

        try {
            return $first instanceof FirstFrame
                ? FirstFrame::alone(fn (): array => $driver->dimensions($first->bytes()))
                : $driver->dimensions((string) file_get_contents($path));
        } catch (Throwable) {
            throw $this->refused('undecodable');
        }
    }

    /**
     * From its `width` and `height` in pixels, or its `viewBox`; never decoded by GD or Imagick (ADR 0017).
     *
     * @return array{int|null, int|null}
     *
     * @throws ValidationException
     */
    private function svgDimensions(string $path): array
    {
        $svg = $this->svg($path) ?? throw $this->refused('undecodable');

        $pixels = fn (string $length): ?int => preg_match('/^\s*(\d+(?:\.\d+)?)\s*(px)?\s*$/', $length, $match) === 1 ? (int) round((float) $match[1]) : null;
        $width = $pixels($svg->getAttribute('width'));
        $height = $pixels($svg->getAttribute('height'));

        if (($width === null || $height === null) && preg_match('/^\s*\S+[\s,]+\S+[\s,]+(\d+(?:\.\d+)?)[\s,]+(\d+(?:\.\d+)?)\s*$/', $svg->getAttribute('viewBox'), $box) === 1) {
            return [(int) round((float) $box[1]), (int) round((float) $box[2])];
        }

        return [$width, $height];
    }

    /** The root `<svg>` element of a well-formed SVG document; null for anything else. Network access stays off while parsing. */
    private function svg(string $path): ?DOMElement
    {
        $document = new DOMDocument;
        $root = @$document->load($path, LIBXML_NONET) ? $document->documentElement : null;

        return $root?->localName === 'svg' ? $root : null;
    }

    /** @param  array<string, string|int|float>  $replace */
    private function refused(string $reason, array $replace = []): ValidationException
    {
        return ValidationException::withMessages(['file' => __("kami::admin.media.refused.{$reason}", $replace)]);
    }
}
