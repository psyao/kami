<?php

declare(strict_types=1);

namespace Psyao\Kami\Media;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A folder grouping Media in the Site's library, at the top level or inside another (ADR 0017). It appears in no URL. Written by `SaveMediaFolder` and `DeleteMediaFolder` only; a Media item is filed in it through `SaveMedia`.
 *
 * @property-read string $id
 * @property-read string $site
 * @property-read string|null $parent_id Null at the top level.
 * @property-read string $name Unique under its parent, compared exactly.
 * @property-read CarbonImmutable|null $created_at
 * @property-read CarbonImmutable|null $updated_at
 */
#[Unguarded]
#[Table(name: 'kami_media_folders')]
final class MediaFolder extends Model
{
    use HasUlids;

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<self, $this> The folders directly inside it. */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<Media, $this> The Media items directly inside it, not those of its subfolders. */
    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'folder_id');
    }

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
