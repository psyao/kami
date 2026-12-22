<?php

declare(strict_types=1);

namespace Psyao\Kami\Media\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * An empty Media Folder was deleted through `DeleteMediaFolder`, once the write committed (ADR 0029). It carries values: the row is gone.
 */
final readonly class MediaFolderDeleted implements ShouldDispatchAfterCommit
{
    /** @param  Authenticatable|null  $actor  Null for imports and the CLI. */
    public function __construct(
        public string $folderId,
        public string $site,
        public ?Authenticatable $actor,
    ) {}
}
