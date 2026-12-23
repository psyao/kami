<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use InvalidArgumentException;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Sites\Internal\Site;

/**
 * What `<x-kami::image>` prints for a Media item in an Image Preset, read from what is loaded: no query.
 *
 * @internal
 */
final readonly class Picture
{
    /**
     * @param  array<string, string>  $sources  A `srcset` per MIME type, in the `<picture>`'s order, the fallback format left to the `<img>`.
     * @param  string  $alt  Empty for a decorative image and for one missing its alt text: never a filename.
     * @param  string|null  $lang  The Locale the alt text falls back to, when it is not the current one.
     */
    private function __construct(
        public array $sources,
        public string $src,
        public ?string $srcset,
        public ?string $sizes,
        public ?int $width,
        public ?int $height,
        public string $alt,
        public ?string $lang,
    ) {}

    /**
     * Null for no Media item and for a document. An SVG is its own file alone, never rasterised: no source, no `srcset`,
     * and its size when it states one.
     *
     * @throws InvalidArgumentException For a preset not declared.
     */
    public static function of(?Media $media, string $preset, ?string $sizes = null): ?self
    {
        if (! $media instanceof Media || ! $media->isImage()) {
            return null;
        }

        $presets = resolve(ImagePresets::class);
        $declared = $presets->find($preset) ?? throw new InvalidArgumentException("No Image Preset [{$preset}] is declared.");
        $alt = $media->isDecorative() ? '' : (string) $media->alt();
        $lang = $alt !== '' && $media->altLocale() !== Site::current()->currentLocale() ? $media->altLocale() : null;

        if (! Conversion::isConvertible($media)) {
            return new self([], $media->url(), null, null, $media->width, $media->height, $alt, $lang);
        }
        [$widest, $tallest] = Conversion::cropped($declared, $media);
        /** @var non-empty-list<int> $widths A preset declares one at least. */
        $widths = $presets->widths($declared, $media);
        // Each declared width a file is generated at, never upscaled: one above the widest gives the widest. None fits: the smallest alone.
        $shown = array_filter(array_combine($widths, $widths), fn (int $width): bool => $width <= $widest) ?: [min($widths) => $widest];
        $formats = $presets->formats($declared, $media);
        $urls = Conversion::urls($media, $declared, array_keys($shown), $formats);
        $srcsets = array_map(fn (array $byWidth): string => implode(', ', array_map(
            fn (string $url, int $shownAt): string => "{$url} {$shownAt}w",
            $byWidth,
            $shown,
        )), $urls);
        // The fallback format comes last, and goes on the `<img>`.
        $fallback = Conversion::fallbackFormat($media);
        $sources = [];

        foreach (array_slice($formats, 0, -1) as $format) {
            $sources["image/{$format}"] = $srcsets[$format];
        }

        $width = max($shown);

        return new self(
            $sources,
            $urls[$fallback][array_key_last($shown)],
            $srcsets[$fallback],
            $sizes ?? $declared->sizes,
            $width,
            max(1, (int) round($width * $tallest / $widest)),
            $alt,
            $lang,
        );
    }
}
