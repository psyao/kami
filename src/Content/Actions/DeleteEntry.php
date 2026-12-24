<?php

declare(strict_types=1);

namespace Psyao\Kami\Content\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Psyao\Kami\Audit\Actions\RecordAuditEvent;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Events\EntryDeleted;
use Psyao\Kami\Content\Internal\EntryTitles;
use Psyao\Kami\Menus\Actions\DeleteMenuItem;
use Psyao\Kami\Menus\MenuItem;
use Psyao\Kami\Routing\Internal\Path;

/**
 * Deletes an Entry from the Trash for good, with its Translations, Field values, References and Preview links, and its Menu items through `DeleteMenuItem`. Its addresses, in every Locale, become 301s to a replacement Entry, or 410s, so none falls silently to a 404 (ADR 0008). One already gone is left at that: nothing is recorded or dispatched. It does not authorise: the caller checks the actor's `force-delete` Permission first (ADR 0011).
 */
final class DeleteEntry
{
    /**
     * @param  Entry  $entry  A trashed Entry, read with `withTrashed()`.
     * @param  Entry|null  $replacement  Where its addresses send visitors, at that Entry's current URL in the same Locale; null answers 410.
     * @param  Authenticatable|null  $actor  Null for imports and the CLI.
     *
     * @throws ValidationException On `entry`: a Parent with children, which it names, or an Entry given a Menu item or an address meanwhile, which a second call deletes; on `replacement`: one deleted for good meanwhile.
     */
    public function handle(Entry $entry, ?Entry $replacement = null, ?Authenticatable $actor = null): void
    {
        if (! $entry->trashed()) {
            throw new InvalidArgumentException("The Entry [{$entry->id}] is not in the Trash.");
        }

        if ($replacement?->id === $entry->id) {
            throw new InvalidArgumentException("The Entry [{$entry->id}] cannot replace itself.");
        }

        // Every child, any outside the Trash too, as `parent_id` restricts: a child saved under a trashed Parent (see `TrashEntry`) would fail the delete.
        $children = Entry::query()->withUnpublished()->withTrashed()->where('parent_id', $entry->id)->ordered();
        $refusal = fn (string $titles): ValidationException => ValidationException::withMessages(['entry' => __('kami::admin.delete.children', ['children' => $titles])]);

        if ($children->exists()) {
            throw $refusal(EntryTitles::list($children));
        }

        // What leads to the Entry, which `entry_id` keeps from going: anything else found once the deletion is refused arrived since.
        $items = MenuItem::query()->where('entry_id', $entry->id)->get();
        $paths = Path::query()->where('entry_id', $entry->id)->pluck('id');

        try {
            // Run again once as the outermost transaction: SQLite refuses a write after one another request made since the transaction read.
            $deleted = DB::transaction(function () use ($entry, $replacement, $actor, $items): bool {
                // Locked, so it stays until the addresses lead to it: gone already, it is refused as the admin refuses it.
                if ($replacement instanceof Entry && DB::table('kami_entries')->where('id', $replacement->id)->sharedLock()->value('id') === null) {
                    throw ValidationException::withMessages(['replacement' => __('validation.exists', ['attribute' => __('kami::admin.delete.replacement')])]);
                }

                // Its Menu items first, their children moving up one level: `entry_id` restricts, so no subtree goes silently (ADR 0025).
                // Read again, all locked before any plain read: one given another target since stays. With none, no read at all: SQLite refuses at once the write of a transaction that began with one, while another request writes.
                $leading = $items->isEmpty() ? $items : MenuItem::query()->whereKey($items->modelKeys())->where('entry_id', $entry->id)->lockForUpdate()->get();

                foreach ($leading as $item) {
                    resolve(DeleteMenuItem::class)->handle($item, $actor);
                }

                // Its Paths turn into 301s to the replacement, a 302 staying temporary; with none, every row answers 410.
                if ($replacement instanceof Entry) {
                    Path::query()->where(['entry_id' => $entry->id, 'status' => 200])->update(['status' => 301]);
                }

                Path::query()->where('entry_id', $entry->id)->update($replacement instanceof Entry ? ['entry_id' => $replacement->id] : ['status' => 410, 'entry_id' => null]);

                // Another request deleted it, and recorded it. Locking: inside a longer transaction, a plain read on InnoDB would still find it.
                $stored = Entry::query()->withUnpublished()->withTrashed()->without('translations')->lockForUpdate()->find($entry->id);

                if (! $stored instanceof Entry) {
                    return false;
                }

                // Not the caller's: a run rolled back would leave it as deleted, and the next one would delete nothing.
                $stored->forceDelete();
                resolve(RecordAuditEvent::class)->handle('kami.entries.force-deleted', $entry, actor: $actor);

                return true;
            }, 2);
        } catch (QueryException $exception) {
            // A child, a Menu item or an address saved since. Read once the transaction has rolled back: PostgreSQL answers nothing before, and MariaDB, from 11.6.2 by default, locks no row changed since it began.
            $late = EntryTitles::lockedBlockers($children);

            throw match (true) {
                $late->isNotEmpty() => $refusal(EntryTitles::listRead($late)),
                MenuItem::query()->where('entry_id', $entry->id)->whereKeyNot($items->modelKeys())->sharedLock()->value('id') !== null,
                Path::query()->where('entry_id', $entry->id)->whereKeyNot($paths)->sharedLock()->value('id') !== null => ValidationException::withMessages(['entry' => __('kami::admin.delete.changed')]),
                default => $exception,
            };
        }

        if ($deleted) {
            $entry->exists = false;
            event(new EntryDeleted($entry->id, $entry->type, $entry->site, $replacement?->id, $actor));
        }
    }
}
