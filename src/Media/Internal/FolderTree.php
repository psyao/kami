<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Psyao\Kami\Media\MediaFolder;

/**
 * The reads of a Site's tree of Media Folders the actions and `kami:media:warm` share.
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
}
