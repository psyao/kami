<?php

declare(strict_types=1);

namespace Psyao\Kami\Content\Internal;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psyao\Kami\Content\Entry;

/**
 * Whether an Entry's row is still there, in the Trash included, locked until the transaction around it ends. A write asks once it has updated the row, as an update of a row that is gone says nothing.
 *
 * @internal
 */
final class LockedEntry
{
    /**
     * With its `id` and `parent_id` only.
     *
     * @throws ModelNotFoundException For one deleted for good since the caller read it.
     */
    public static function findOrFail(string $id): Entry
    {
        // Locking: inside a longer transaction, a plain read on InnoDB would still find it.
        return Entry::query()->withUnpublished()->withTrashed()->without('translations')->sharedLock()->findOrFail($id, ['id', 'parent_id']);
    }
}
