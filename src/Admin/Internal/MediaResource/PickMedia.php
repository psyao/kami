<?php

declare(strict_types=1);

namespace Psyao\Kami\Admin\Internal\MediaResource;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Psyao\Kami\Admin\Internal\MediaResource;
use Psyao\Kami\Content\Fields\Media as MediaField;
use Psyao\Kami\Media\Media;

/**
 * The library as `MediaGrid`'s modal lists it: the library's own rows, those the Field holds marked and not selectable.
 *
 * Its arguments: `held`, the ids the Field holds, and `images`, whether it takes images only.
 *
 * @internal
 */
final class PickMedia
{
    public static function configure(Table $table): void
    {
        $columns = MediaResource::table($table)->getColumns();
        $field = MediaField::make('items');
        $held = fn (): array => Arr::wrap($table->getArguments()['held'] ?? null);

        $table
            ->query(fn (): Builder => ($table->getArguments()['images'] ?? false) ? $field->images()->linkable() : $field->linkable())
            ->columns([
                $columns['thumbnail'],
                $columns['name']->searchable(query: fn (Builder $query, string $search): Builder => MediaResource::matching($query, $search)),
                TextColumn::make('held')
                    ->label(__('kami::admin.media.grid.state'))
                    ->state(fn (Media $record): ?string => in_array($record->id, $held(), true) ? (string) __('kami::admin.media.grid.held') : null)
                    ->badge()
                    ->color('gray'),
                $columns['family'],
                $columns['size'],
            ])
            ->filters([])
            // A query, not a check per record, for which Filament loads the whole library to count those selectable.
            ->selectableRecordsQuery(fn (Builder $query): Builder => $query->whereKeyNot($held()))
            ->defaultSort(fn (Builder $query): Builder => self::newestFirst($query));
    }

    /**
     * The order the modal lists and `MediaGrid` adds in; by id too, as files uploaded together share their second.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function newestFirst(Builder $query): Builder
    {
        return $query->latest()->orderByDesc('id');
    }
}
