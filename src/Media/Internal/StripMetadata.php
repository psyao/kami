<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Illuminate\Contracts\Image\Transformation;
use Imagick;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Drops EXIF, GPS and every other profile from a Conversion (principle 2), and the alpha channel an opaque picture has no use for. GD never writes
 * metadata back; Imagick keeps it unless stripped.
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
            // ponytail: pictures with real transparency still meet that limit; `kami:media:warm` run again resumes, V1 splits its run if a friction shows it.
            if ($native->getImageAlphaChannel() && $native->getImageChannelRange(Imagick::CHANNEL_ALPHA)['minima'] >= Imagick::getQuantum()) {
                $native->setImageAlphaChannel(Imagick::ALPHACHANNEL_OFF);
            }
        }

        return $image;
    }
}
