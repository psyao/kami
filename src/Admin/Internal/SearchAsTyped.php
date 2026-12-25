<?php

declare(strict_types=1);

namespace Psyao\Kami\Admin\Internal;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An editor's search in a column: `whereLike()`, with `%`, `_` and `\` matching themselves, as in Filament's own searches.
 *
 * @internal
 */
final class SearchAsTyped
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $column
     * @return Builder<TModel>
     */
    public static function where(Builder $query, string $column, string $search, string $boolean = 'and'): Builder
    {
        // Quoted, as `whereLike()` does: SQLite refuses a bare name the table lacks. On PostgreSQL, `like` tells upper from lower case in every column.
        $like = match ($query->getModel()->getConnection()->getDriverName()) {
            'pgsql' => "\"{$column}\"::text ilike",
            'sqlite' => "\"{$column}\" like",
            default => "`{$column}` like",
        };

        // `!`, as the engines read `\` each in their own way.
        return $query->whereRaw("{$like} ? escape '!'", ['%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%'], $boolean);
    }
}
