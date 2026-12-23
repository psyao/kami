<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Media\MediaFolder;

/**
 * The reads of a Site's tree of Media Folders the actions, the admin and `kami:media:warm` share, and the refusal of a folder gone since it was read.
 *
 * @internal
 */
final class FolderTree
{
    /** The id as stored, null when the Site has no such folder: MySQL and MariaDB match ids whatever their letter case, PHP does not. */
    public static function id(string $id, string $site): ?string
    {
        return MediaFolder::query()->where('site', $site)->find($id, ['id'])?->id;
    }

    /**
     * For a write the database refused: a folder deleted since `id()` found it is refused as an unknown one, and any other error goes on. To call once the write's transaction has rolled back, as PostgreSQL answers nothing before.
     *
     * @param  mixed  $folder  The folder's id, as `id()` took it; blank for none.
     * @param  string  $key  The value that named the folder.
     *
     * @throws QueryException
     * @throws ValidationException
     */
    public static function refuse(QueryException $exception, mixed $folder, string $key): never
    {
        // Locking: inside a longer transaction, a plain read on InnoDB would still find it.
        if (! is_string($folder) || $folder === '' || MediaFolder::query()->whereKey($folder)->sharedLock()->value('id') !== null) {
            throw $exception;
        }

        throw ValidationException::withMessages([$key => __('kami::admin.media.folders.elsewhere')]);
    }

    /**
     * The folder's id and those of every folder inside it, one query per level: trees stay shallow, and it asks nothing of the engine. Stops at a cycle concurrent moves could close.
     *
     * @return list<string>
     */
    public static function under(string $id): array
    {
        $ids = $level = [$id];

        while ($level !== []) {
            /** @var list<string> $level */
            $level = MediaFolder::query()->whereIn('parent_id', $level)->whereNotIn('id', $ids)->pluck('id')->all();
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }

    /**
     * The way down to each folder of the Site, itself last, in the order of their paths, `É` beside `E` on every engine. One query whatever their number: a Site holds hundreds of folders, never its thousands of Media. Ends at a cycle concurrent moves could close.
     *
     * @return array<string, array<string, string>> Names by id, by folder id.
     */
    public static function trails(string $site): array
    {
        $folders = MediaFolder::query()->where('site', $site)->get(['id', 'parent_id', 'name'])->keyBy('id');
        $trails = [];

        foreach ($folders as $folder) {
            $trail = [];

            for ($step = $folder; $step instanceof MediaFolder && ! isset($trail[$step->id]); $step = $folders->get($step->parent_id ?? '')) {
                $trail = [$step->id => $step->name] + $trail;
            }

            $trails[$folder->id] = $trail;
        }

        uasort($trails, fn (array $a, array $b): int => strnatcasecmp(Str::ascii(self::path($a)), Str::ascii(self::path($b))));

        return $trails;
    }

    /**
     * The folders directly inside this one, or those at the top level.
     *
     * @param  array<string, array<string, string>>  $trails  What `trails()` gives.
     * @return array<string, string> Names by id.
     */
    public static function inside(array $trails, ?string $folder): array
    {
        $inside = [];

        foreach ($trails as $id => $trail) {
            if (array_key_last(array_slice($trail, 0, -1, true)) === $folder) {
                $inside[$id] = $trail[$id];
            }
        }

        return $inside;
    }

    /** @return array<string, string> Each folder's path, "Events / Spring", by id: how a list names a folder. */
    public static function paths(string $site): array
    {
        return array_map(self::path(...), self::trails($site));
    }

    /** @param  array<string, string>  $trail */
    private static function path(array $trail): string
    {
        return implode(' / ', $trail);
    }
}
