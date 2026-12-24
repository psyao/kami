<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Image;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;

/**
 * The formats offered before the fallback one, each with the Image driver that really encodes it on this host (ADR 0017):
 * a library can list a format it fails to write, so `queryFormats()` and `gd_info()` are not asked.
 *
 * @internal
 *
 * @phpstan-type Encoder array{driver: string, transparency: bool}
 */
final class ImageFormats
{
    /** By extension, with their name, in the order a `<picture>` offers them, smallest first. */
    public const array FORMATS = ['avif' => 'AVIF', 'webp' => 'WebP'];

    /** A 1 × 1 PNG, as small as an encode can be: opaque, as only such a picture loses the alpha channel a crop adds (`StripMetadata`). */
    private const string OPAQUE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVQI12P4z8AAAAMBAQAY3Y2wAAAAAElFTkSuQmCC';

    /** The same, half transparent. */
    private const string TRANSPARENT = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /**
     * Cached for a day per SAPI, as the command line and the web may load different extensions, and memoised for the request,
     * as every Conversion URL asks: one cache read per request, a query on a `database` store. `kami.media.avif` is read each
     * time, so switching it needs no cache clear.
     *
     * @param  bool  $transparency  Only the formats that keep it, for a picture that may hold some.
     * @return array<string, string> The driver per format, in offering order.
     */
    public function available(bool $transparency = false): array
    {
        $kept = $transparency ? array_filter($this->tested(), fn (array $encoder): bool => $encoder['transparency']) : $this->tested();

        return array_map(fn (array $encoder): string => $encoder['driver'], $kept);
    }

    /**
     * What `kami:doctor` prints per format: its driver, and whom it is offered to when that is not every original.
     *
     * @param  array<string, Encoder>|null  $tested  The cached test unless one is given.
     * @return array<string, string>
     */
    public function describe(?array $tested = null): array
    {
        return array_map(fn (array $encoder): string => $encoder['driver'] . ($encoder['transparency'] ? '' : ', JPEG originals only: it loses transparency'), $tested ?? $this->tested());
    }

    /** @return array<string, Encoder> Per format, in offering order. */
    private function tested(): array
    {
        return array_intersect_key(Cache::memo()->remember('kami-media:encoders:' . PHP_SAPI, now()->addDay(), $this->probe(...)), array_flip(self::allowed()));
    }

    /**
     * The formats offered wherever a host encodes them, as `kami.media.avif` allows: a Conversion in any other is stale.
     *
     * @return list<string>
     */
    public static function allowed(): array
    {
        return array_keys(Config::boolean('kami.media.avif') ? self::FORMATS : array_diff_key(self::FORMATS, ['avif' => true]));
    }

    /**
     * Runs the encode test now, `images.default` first, then the other driver: the first that keeps transparency, else the first that encodes.
     *
     * @return array<string, Encoder> Per format, in offering order.
     */
    public function probe(): array
    {
        $drivers = Config::string('images.default', 'gd') === 'imagick' ? ['imagick', 'gd'] : ['gd', 'imagick'];
        $found = [];

        foreach (array_keys(self::FORMATS) as $format) {
            foreach ($drivers as $driver) {
                if (! $this->encodes($driver, $format)) {
                    continue;
                }

                if ($this->keepsTransparency($driver, $format)) {
                    $found[$format] = ['driver' => $driver, 'transparency' => true];

                    break;
                }

                $found[$format] ??= ['driver' => $driver, 'transparency' => false];
            }
        }

        return $found;
    }

    /** Made as a cropped Conversion is, then read back by the same driver. A missing extension or encoder throws, read as a no. */
    private function encodes(string $driver, string $format): bool
    {
        return rescue(function () use ($driver, $format): bool {
            $encoded = $this->encode(self::OPAQUE, $driver, $format);

            // PHP's own reader, not libmagic, which may not know AVIF yet.
            return ((getimagesizefromstring($encoded) ?: [])['mime'] ?? null) === "image/{$format}"
                && Image::fromBytes($encoded)->using($driver)->toPng()->dimensions() === [1, 1];
        }, false, report: false);
    }

    /** ImageMagick 6.9.11 writes every AVIF opaque, a transparent background in black (#821). */
    private function keepsTransparency(string $driver, string $format): bool
    {
        return rescue(fn (): bool => ImageManager::usingDriver($driver === 'gd' ? GdDriver::class : ImagickDriver::class)
            ->decode($this->encode(self::TRANSPARENT, $driver, $format))->colorAt(0, 0)->isTransparent(), false, report: false);
    }

    /** The crop and `StripMetadata` of `Conversion::generate()`: a driver failing on them is ruled out here, not at each visitor's request (#821). */
    private function encode(string $pixel, string $driver, string $format): string
    {
        return Image::fromBytes(base64_decode($pixel))->using($driver)->crop(1, 1)->transform(new StripMetadata)->toFormat($format)->toBytes();
    }
}
