<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Internal;

use Psyao\Kami\Media\Media;

/**
 * A Media item as its row holds it now, locked until the transaction around it ends: what a write reads before it decides which file to delete.
 *
 * @internal
 */
final class LockedMedia
{
    /** Null for one deleted since the caller read it. No Translation is read. */
    public static function find(string $id): ?Media
    {
        // A write that changes nothing, first: SQLite ignores `FOR UPDATE`, and refuses a transaction that reads, then writes after another did. This one waits its turn, then reads.
        Media::query()->whereKey($id)->toBase()->update(['id' => $id]);

        // Locking too: inside a longer transaction, a plain read on InnoDB would give the row as that transaction first saw it.
        return Media::query()->without('translations')->lockForUpdate()->find($id);
    }
}
