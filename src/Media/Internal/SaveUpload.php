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
 * A file uploaded from the admin, through `SaveMedia`, refused when a Field takes images only and it is none.
 *
 * @internal
 */
final readonly class SaveUpload
{
    public function __construct(private SaveMedia $save) {}

    /** @throws ValidationException */
    public function handle(UploadedFile $file, ?string $folder = null, bool $imagesOnly = false, ?Authenticatable $actor = null): Media
    {
        // Only `SaveMedia` reads what a file is: rolled back, a document leaves neither row nor file, and no event.
        return DB::transaction(function () use ($file, $folder, $imagesOnly, $actor): Media {
            $media = $this->save->handle($file, ['folder' => $folder], actor: $actor);

            return ! $imagesOnly || $media->isImage() ? $media : throw ValidationException::withMessages(['file' => __('kami::admin.media.refused.not_image')]);
        });
    }
}
