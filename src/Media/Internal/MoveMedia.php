<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Routing\Internal\PageCache;
use Psyao\Kami\Sites\Internal\Site;

/**
 * Files Media items of the current Site in one Media Folder, or in none, together. It does not authorise, and dispatches no event: `MediaSaved` would make one Content version per item (ADR 0029). So it makes the one new version itself, as a folder's Media may show on any page.
 *
 * @internal
 */
final class MoveMedia
{
    /**
     * One statement whatever their number, so all move or none. An id that is no Media item of the Site is ignored.
     *
     * @param  array<string>  $ids
     * @param  string|null  $folder  A folder's id; null for none.
     * @return int How many changed folder.
     *
     * @throws ValidationException On `folder`: not in the Site.
     */
    public function handle(array $ids, ?string $folder): int
    {
        $site = Site::current()->handle;

        if ($folder !== null) {
            $folder = FolderTree::id($folder, $site) ?? throw ValidationException::withMessages(['folder' => __('kami::admin.media.folders.elsewhere')]);
        }

        $update = fn (): int => Media::query()->where('site', $site)->whereKey($ids)
            ->where(fn (Builder $query) => $folder === null ? $query->whereNotNull('folder_id') : $query->whereNull('folder_id')->orWhere('folder_id', '!=', $folder))
            ->update(['folder_id' => $folder]);

        try {
            // For its savepoint: inside a caller's transaction, PostgreSQL answers nothing after a failed query until it is rolled back.
            $moved = DB::transaction($update);
        } catch (QueryException $exception) {
            FolderTree::refuse($exception, $folder, 'folder');
        }

        if ($moved > 0) {
            DB::afterCommit(PageCache::invalidate(...));
        }

        return $moved;
    }
}
