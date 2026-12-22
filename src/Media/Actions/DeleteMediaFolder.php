<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Media\Events\MediaFolderDeleted;
use Psyao\Kami\Media\MediaFolder;

/**
 * Deletes an empty Media Folder. It refuses one holding Media or folders, so no picture disappears with it. It does not authorise: the caller checks the actor's `kami.media.delete` Permission first (ADR 0011).
 */
final class DeleteMediaFolder
{
    /**
     * @param  Authenticatable|null  $actor  Null for imports and the CLI.
     *
     * @throws ValidationException On `folder`: it holds Media or folders.
     */
    public function handle(MediaFolder $folder, ?Authenticatable $actor = null): void
    {
        // ponytail: read with no lock, so a Media item filed in it meanwhile reaches the caller as the foreign key's `QueryException`; V1 adds a lock if a friction shows it.
        if ($folder->media()->exists() || $folder->children()->exists()) {
            throw ValidationException::withMessages(['folder' => __('kami::admin.media.folders.not_empty')]);
        }

        // Already gone: nothing happened to react to.
        if (MediaFolder::query()->whereKey($folder->id)->delete() > 0) {
            event(new MediaFolderDeleted($folder->id, $folder->site, $actor));
        }
    }
}
