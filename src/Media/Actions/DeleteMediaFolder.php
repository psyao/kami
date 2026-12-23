<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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
        $refusal = fn (): ValidationException => ValidationException::withMessages(['folder' => __('kami::admin.media.folders.not_empty')]);

        if ($folder->media()->exists() || $folder->children()->exists()) {
            throw $refusal();
        }

        try {
            // For its savepoint: inside a caller's transaction, PostgreSQL answers nothing after a failed query until it is rolled back.
            $deleted = DB::transaction(fn (): mixed => MediaFolder::query()->whereKey($folder->id)->delete());
        } catch (QueryException $exception) {
            // Filled since. Locking reads: inside a longer transaction, a plain one on InnoDB would still find it empty.
            $filled = $folder->media()->toBase()->sharedLock()->value('id') ?? $folder->children()->toBase()->sharedLock()->value('id');

            throw $filled === null ? $exception : $refusal();
        }

        // Already gone: nothing happened to react to.
        if ($deleted > 0) {
            event(new MediaFolderDeleted($folder->id, $folder->site, $actor));
        }
    }
}
