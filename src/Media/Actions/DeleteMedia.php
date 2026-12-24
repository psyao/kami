<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Audit\Actions\RecordAuditEvent;
use Psyao\Kami\Content\Internal\EntryTitles;
use Psyao\Kami\Content\Internal\References;
use Psyao\Kami\Media\Events\MediaDeleted;
use Psyao\Kami\Media\Internal\Conversion;
use Psyao\Kami\Media\Internal\LockedMedia;
use Psyao\Kami\Media\Media;

/**
 * Deletes a Media item for good, with its Translations, its original and every file served from it; there is no Media trash. It refuses while any Entry uses it, one in the Trash too. One already gone is left at that: nothing is recorded or dispatched. It does not authorise: the caller checks the actor's `kami.media.delete` Permission first (ADR 0011).
 */
final class DeleteMedia
{
    /**
     * @param  Authenticatable|null  $actor  Null for imports and the CLI.
     *
     * @throws ValidationException On `media`: Entries use it, which it names, those in the Trash marked; those of types the actor may not view are counted instead (ADR 0014).
     */
    public function handle(Media $media, ?Authenticatable $actor = null): void
    {
        $refusal = fn (int $count, string $titles): ValidationException => ValidationException::withMessages(['media' => trans_choice('kami::admin.media.delete.used', $count, ['entries' => $titles])]);
        $sources = References::mediaSources($media->id);

        $count = $sources->count();
        if ($count > 0) {
            throw $refusal($count, EntryTitles::listFor($sources, $actor));
        }

        try {
            // The Translations go with the row, by the foreign key.
            $stored = DB::transaction(function () use ($media, $actor): ?Media {
                // As stored now: a replacement may have changed it since the caller read it, and its original would be left on the disk.
                $stored = LockedMedia::find($media->id);

                // Another request deleted it, with its files, and recorded it.
                if (! $stored instanceof Media) {
                    return null;
                }

                // Not the caller's: a run rolled back would leave it as deleted, and the next call would delete the file alone.
                $stored->delete();
                resolve(RecordAuditEvent::class)->handle('kami.media.deleted', $media, ['name' => $stored->name], $actor);

                return $stored;
            });
        } catch (QueryException $exception) {
            // An Entry saved with it since.
            $late = EntryTitles::lockedBlockers(References::mediaSources($media->id, locked: true));

            throw $late->isEmpty() ? $exception : $refusal($late->count(), EntryTitles::listRead($late, $actor));
        }

        if (! $stored instanceof Media) {
            return;
        }

        $media->exists = false;

        // Once committed, so a rollback keeps what the row still points to; at once, not at the next prune, so nothing of it stays served (Privacy, ADR 0017).
        DB::afterCommit(function () use ($stored): void {
            Storage::disk(Config::string('kami.media.originals_disk'))->delete($stored->file);
            Conversion::forget($stored);
        });

        event(new MediaDeleted($media->id, $media->site, $actor));
    }
}
