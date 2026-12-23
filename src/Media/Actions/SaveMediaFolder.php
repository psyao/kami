<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Psyao\Kami\Media\Events\MediaFolderSaved;
use Psyao\Kami\Media\Internal\FolderTree;
use Psyao\Kami\Media\MediaFolder;
use Psyao\Kami\Sites\Internal\Site;

/**
 * Creates, renames or moves a Media Folder of the current Site, with everything in it: the one way folders are written, from the admin, seeders or imports alike. A folder whose values stay the same is returned as it is, nothing written or dispatched. It does not authorise: the caller checks the actor's `kami.media.create` or `kami.media.update` Permission first (ADR 0011).
 *
 * Refusals throw Laravel's `ValidationException`, changing nothing: on `name` for one missing, too long or already taken under the same parent; on `parent` for one that is not in the Site, the folder itself or a folder inside it.
 */
final class SaveMediaFolder
{
    private const array KEYS = ['name', 'parent'];

    /**
     * @param  array<string, mixed>  $values  `name`, trimmed, up to 255 characters; `parent`, a folder's id, or null for the top level. A key left out keeps its stored value.
     * @param  MediaFolder|null  $folder  The folder to change; a new one when null.
     * @param  Authenticatable|null  $actor  Null for imports and the CLI.
     *
     * @throws InvalidArgumentException For a folder that belongs elsewhere.
     * @throws ModelNotFoundException For a folder deleted since the caller read it.
     * @throws ValidationException
     */
    public function handle(array $values, ?MediaFolder $folder = null, ?Authenticatable $actor = null): MediaFolder
    {
        $site = Site::current();

        if ($folder instanceof MediaFolder && $folder->site !== $site->handle) {
            throw new InvalidArgumentException("The Media Folder [{$folder->id}] is not in Site [{$site->handle}].");
        }

        $values = array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $values);

        Validator::make($values, [
            'name' => [...($folder instanceof MediaFolder ? ['sometimes'] : []), 'required', 'string', 'max:255'],
            'parent' => ['nullable', 'string'],
            ...array_fill_keys(array_keys(Arr::except($values, self::KEYS)), 'prohibited'),
        ])->validate();

        // Two folders moved into each other at once deadlock on their foreign keys: run as the outermost transaction, the loser retries once and meets the winner's move.
        try {
            [$saved, $changed] = DB::transaction(function () use ($site, $values, $folder): array {
                // As stored now: the caller's may be older than another move.
                $saved = $folder instanceof MediaFolder ? MediaFolder::query()->lockForUpdate()->findOrFail($folder->id) : new MediaFolder(['site' => $site->handle, 'parent_id' => null]);

                if (array_key_exists('name', $values)) {
                    $saved->setAttribute('name', $values['name']);
                }

                if (array_key_exists('parent', $values)) {
                    $parent = is_string($values['parent']) ? $values['parent'] : '';
                    $saved->setAttribute('parent_id', $parent === '' ? null : FolderTree::id($parent, $site->handle)
                        ?? throw ValidationException::withMessages(['parent' => __('kami::admin.media.folders.elsewhere')]));
                }

                // ponytail: no lock on the tree, so concurrent moves can still close a longer cycle, which `FolderTree` survives; V1 adds one if a friction shows it.
                if ($saved->exists && $saved->isDirty('parent_id') && in_array($saved->parent_id, FolderTree::under($saved->id), true)) {
                    throw ValidationException::withMessages(['parent' => __('kami::admin.media.folders.inside')]);
                }

                $changed = $saved->isDirty();
                $saved->save();

                return [$saved, $changed];
            }, 2);
        } catch (UniqueConstraintViolationException) {
            // The database's own check, with no read before it: of two concurrent saves of a name, the later meets it too.
            throw ValidationException::withMessages(['name' => __('kami::admin.media.folders.taken')]);
        } catch (QueryException $exception) {
            FolderTree::refuse($exception, $values['parent'] ?? null, 'parent');
        }

        $created = $saved->wasRecentlyCreated;

        // The caller's own model takes the change once saved, so a refusal leaves it as it was.
        $folder = $folder instanceof MediaFolder ? $folder->setRawAttributes($saved->getAttributes(), true)->unsetRelations() : $saved;

        if ($changed) {
            event(new MediaFolderSaved($folder, $created, $actor));
        }

        return $folder;
    }
}
