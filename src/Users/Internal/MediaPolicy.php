<?php

declare(strict_types=1);

namespace Psyao\Kami\Users\Internal;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * Filament's policy methods mapped to the Media library's Permissions, which cover its Media Folders too (ADR 0014).
 *
 * @internal
 */
final class MediaPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows('kami.media.view');
    }

    /** A Media item, uploaded into any folder, or a folder. */
    public function create(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows('kami.media.create');
    }

    /** Its alt text, caption, credit, `decorative`, file and folder; a folder's name and parent. */
    public function update(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows('kami.media.update');
    }

    /** For good, when no Entry uses it (`DeleteMedia`); a folder, when it is empty (`DeleteMediaFolder`). */
    public function delete(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows('kami.media.delete');
    }
}
