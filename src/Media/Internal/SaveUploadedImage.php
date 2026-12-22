<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Media;

/**
 * A file uploaded for a Field that takes images only, through `SaveMedia`, refused when it is none.
 *
 * @internal
 */
final readonly class SaveUploadedImage
{
    public function __construct(private SaveMedia $save) {}

    /** @throws ValidationException */
    public function handle(UploadedFile $file, ?Authenticatable $actor = null): Media
    {
        // Only `SaveMedia` reads what a file is: rolled back, a document leaves neither row nor file, and no event.
        // Never with a folder: `SaveMedia` would read it, then decode the image, and SQLite refuses a transaction that writes after another did meanwhile.
        return DB::transaction(function () use ($file, $actor): Media {
            $media = $this->save->handle($file, actor: $actor);

            return $media->isImage() ? $media : throw ValidationException::withMessages(['file' => __('kami::admin.media.refused.not_image')]);
        });
    }
}
