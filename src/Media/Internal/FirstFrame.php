<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Generator;

/**
 * A raster image's bytes cut down to its first frame, with the number of frames they held: read from the file's own structure, never decoded, in one pass.
 *
 * What GD and Imagick decode is always this. Each would load every frame of an animation, some gigabyte for a GIF of 120 KB, and Imagick
 * asked for the first frame alone still loads a whole WebP (ADR 0017). The input is untrusted: a frame this reading misses is cut with the rest.
 *
 * @internal
 */
final readonly class FirstFrame
{
    /** The accepted types that may be animated. */
    public const array MIMES = ['image/gif', 'image/webp', 'image/avif'];

    /** Where an AVIF sequence's `moov` box holds each track's number of frames. */
    private const array SAMPLE_TABLE = ['trak', 'mdia', 'minf', 'stbl'];

    /**
     * @param  int  $frames  At least 1.
     * @param  int  $width  What a GIF's largest frame covers, which its header may understate and Imagick would still allocate; 0 for any other type.
     * @param  int  $height  Likewise.
     */
    private function __construct(public string $bytes, public int $frames = 1, public int $width = 0, public int $height = 0) {}

    /** Any other type, or a file whose structure cannot be read, comes back as it is, as one frame. */
    public static function of(string $bytes): self
    {
        return match (true) {
            str_starts_with($bytes, 'GIF8') => self::gif($bytes),
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => self::webp($bytes),
            substr($bytes, 4, 4) === 'ftyp' => self::avif($bytes),
            default => new self($bytes),
        };
    }

    /** Cut after the first image block, whatever follows. A byte that opens no block is skipped, as GD and Imagick do. */
    private static function gif(string $bytes): self
    {
        $end = strlen($bytes);
        $byte = fn (int $at): int => $at < $end ? ord($bytes[$at]) : 0;
        // The size of the colour table these flags announce, in bytes.
        $table = fn (int $flags): int => ($flags & 0x80) === 0 ? 0 : 3 * (2 << ($flags & 7));

        $at = 13 + $table($byte(10));
        [$frames, $width, $height, $cut] = [0, 0, 0, $end];

        while ($at < $end && ($block = $bytes[$at++]) !== ';') {
            if ($block === ',') {
                $frames++;
                $width = max($width, $byte($at) + $byte($at + 4) + 256 * ($byte($at + 1) + $byte($at + 5)));
                $height = max($height, $byte($at + 2) + $byte($at + 6) + 256 * ($byte($at + 3) + $byte($at + 7)));
                $at += 10 + $table($byte($at + 8));
            } elseif ($block === '!') {
                $at++;
            } else {
                continue;
            }

            // Its data, in sub-blocks that each start with their length, up to an empty one.
            while (($length = $byte($at++)) !== 0) {
                $at += $length;
            }

            if ($frames === 1 && $block === ',') {
                $cut = min($at, $end);
            }
        }

        return new self($frames === 0 ? $bytes : substr($bytes, 0, $cut) . ';', max(1, $frames), $width, $height);
    }

    /**
     * The first `ANMF` chunk's image as a still WebP, since GD reads no animated one.
     *
     * A first frame that does not cover the whole canvas, which encoders seldom write, stays an animation of one frame: Imagick places it, GD refuses it.
     */
    private static function webp(string $bytes): self
    {
        [$frames, $first, $canvas] = [0, 0, null];

        foreach (self::chunks($bytes) as [$type, $at]) {
            if ($type === 'ANMF' && $frames++ === 0) {
                $first = $at;
            } elseif ($type === 'VP8X') {
                $canvas ??= substr($bytes, $at + 12, 6);
            }
        }

        if ($frames === 0) {
            return new self($bytes);
        }

        // Its offset, then its size.
        $covers = substr($bytes, $first + 8, 12) === "\0\0\0\0\0\0" . $canvas;
        $body = '';

        foreach (self::chunks($bytes) as [$type, $at, $length]) {
            $body .= match (true) {
                $type === 'ANMF' && $at !== $first, $type === 'ANIM' && $covers => '',
                $type === 'ANMF' && $covers => substr($bytes, $at + 24, max(0, $length - 24)),
                // Its animation flag cleared.
                $type === 'VP8X' && $covers => substr($bytes, $at, 8) . (substr($bytes, $at + 8, 1) & "\xFD") . substr($bytes, $at + 9, max(0, $length - 9)),
                default => substr($bytes, $at, $length),
            };
        }

        return new self('RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body, $frames);
    }

    /**
     * @return Generator<int, array{string, int, int}> The type, start and whole length of each chunk, whatever length the file announces.
     */
    private static function chunks(string $bytes): Generator
    {
        for ($at = 12, $end = strlen($bytes); $at + 8 <= $end; $at += $length) {
            $size = self::integer('V', $bytes, $at + 4);
            // Padded to an even length.
            $length = 8 + $size + ($size & 1);

            yield [substr($bytes, $at, 4), $at, $length];
        }
    }

    /**
     * The primary image alone, which a sequence holds beside its tracks: those are hidden, in place, so no offset in the file moves.
     *
     * A fragmented sequence, whose frames are listed out of `moov`, counts as one frame, and is decoded as one.
     */
    private static function avif(string $bytes): self
    {
        $frames = 0;
        // Written byte by byte: a file made of nothing but such boxes would otherwise copy itself for each.
        $still = $bytes;

        foreach (self::boxes($bytes, 0, strlen($bytes)) as [$type, $start, $end, $at]) {
            if ($type === 'moov') {
                $frames = max(1, $frames, self::samples($bytes, $start, $end, self::SAMPLE_TABLE));
                [$still[$at + 4], $still[$at + 5], $still[$at + 6], $still[$at + 7]] = ['f', 'r', 'e', 'e'];
            }
        }

        if ($frames === 0) {
            return new self($bytes);
        }

        // The brands that promise a sequence, or libheif and libavif would look for its tracks.
        [, $start, $end] = self::boxes($bytes, 0, strlen($bytes))->current();
        $brands = strtr(substr($bytes, $start, $end - $start), ['avis' => 'avif', 'msf1' => 'mif1']);

        return new self(substr_replace($still, $brands, $start, $end - $start), $frames);
    }

    /**
     * The largest number of frames any track declares. The path bounds the depth, however boxes nest.
     *
     * @param  list<string>  $path
     */
    private static function samples(string $bytes, int $start, int $end, array $path): int
    {
        $samples = 0;

        foreach (self::boxes($bytes, $start, $end) as [$type, $inner, $innerEnd]) {
            $samples = max($samples, match (true) {
                $path === [] => in_array($type, ['stsz', 'stz2'], true) ? self::integer('N', $bytes, $inner + 8) : 0,
                $type === $path[0] => self::samples($bytes, $inner, $innerEnd, array_slice($path, 1)),
                default => 0,
            });
        }

        return $samples;
    }

    /**
     * @return Generator<int, array{string, int, int, int}> The type of each box, where its content starts and ends, and where it starts itself. One whose length is wrong runs to the end.
     */
    private static function boxes(string $bytes, int $start, int $end): Generator
    {
        for ($at = $start; $at + 8 <= $end; $at += $length) {
            $length = self::integer('N', $bytes, $at);
            $header = $length === 1 ? 16 : 8;
            $length = $length === 1 ? self::integer('J', $bytes, $at + 8) : $length;

            if ($length < $header || $length > $end - $at) {
                $length = $end - $at;
            }

            yield [substr($bytes, $at + 4, 4), min($at + $header, $end), $at + $length, $at];
        }
    }

    /** @param  'V'|'N'|'J'  $format  0 past the end of the file. */
    private static function integer(string $format, string $bytes, int $at): int
    {
        $integer = strlen($bytes) < $at + ($format === 'J' ? 8 : 4) ? 0 : (unpack($format, $bytes, $at)[1] ?? 0);

        return is_int($integer) ? $integer : 0;
    }
}
