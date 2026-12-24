<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Illuminate\Contracts\Image\Transformation;
use Imagick;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Drops EXIF, GPS and every other profile from a Conversion (principle 2). GD never writes them back; Imagick keeps them unless stripped.
 * Through Imagick, an opaque picture also loses the alpha channel it has no use for.
 *
 * @internal
 */
final class StripMetadata implements Transformation
{
    /** The handler per `Image` driver; a driver Kami does not know fails on the transformation rather than leak metadata. */
    public static function handle(ImageInterface $image): ImageInterface
    {
        $native = $image->core()->native();

        if ($native instanceof Imagick) {
            $native->stripImage();

            // Intervention's crop adds one to every picture, and from the 292nd AVIF with alpha in one process, Imagick encodes no AVIF at all (#757).
            // ponytail: pictures with real transparency still meet that limit. `kami:media:warm` run again resumes, and a long-lived PHP-FPM worker redirects
            // to the fallback format until it is recycled; V1 encodes them in a process of their own if a friction shows it.
            if ($native->getImageAlphaChannel() && $native->getImageChannelRange(Imagick::CHANNEL_ALPHA)['minima'] >= Imagick::getQuantum()) {
                // Not `ALPHACHANNEL_OFF`, which imagick defines on ImageMagick 7 alone (#821).
                $native->setImageAlphaChannel(Imagick::ALPHACHANNEL_DEACTIVATE);
            }
        }

        return $image;
    }
}
