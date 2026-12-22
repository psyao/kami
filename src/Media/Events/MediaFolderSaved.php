<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Psyao\Kami\Media\MediaFolder;

/**
 * A Media Folder was created, renamed or moved through `SaveMediaFolder`, once its transaction committed (ADR 0029). A save that changes nothing dispatches nothing.
 */
final readonly class MediaFolderSaved implements ShouldDispatchAfterCommit
{
    /**
     * @param  MediaFolder  $folder  The folder as saved.
     * @param  bool  $created  Whether this save created the folder.
     * @param  Authenticatable|null  $actor  Null for imports and the CLI.
     */
    public function __construct(
        public MediaFolder $folder,
        public bool $created,
        public ?Authenticatable $actor,
    ) {}
}
