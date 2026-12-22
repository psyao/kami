<?php

declare(strict_types=1);

namespace Psyao\Kami\Admin\Internal\MediaResource;

use Filament\Forms\Components\Hidden;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Psyao\Kami\Admin\Internal\MediaResource;
use Psyao\Kami\Content\Fields\Media as MediaField;
use Psyao\Kami\Media\Internal\FolderTree;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Sites\Internal\Site;

/**
 * The library as `MediaGrid`'s modal lists it: the library's rows, folders and filters, the items the Field holds marked and not selectable.
 *
 * Its arguments: `held`, the ids the Field holds, and `images`, whether it takes images only.
 *
 * @internal
 */
final class PickMedia
{
    public static function configure(Table $table): void
    {
        $library = MediaResource::table($table);
        $columns = $library->getColumns();
        $filters = $library->getFilters();
        $field = MediaField::make('items');
        $held = fn (): array => Arr::wrap($table->getArguments()['held'] ?? null);
        $imagesOnly = fn (): bool => (bool) ($table->getArguments()['images'] ?? false);
        $details = $trails = null;

        // Once for the page's rows together: two that would read the same are told apart.
        // @phpstan-ignore method.notFound (`getColumns()` types them as `Column`; the library's name is a `TextColumn`)
        $columns['name']->description(function (Media $record) use ($table, &$details): string {
            // @phpstan-ignore argument.type (Filament types a page's rows as plain Models or arrays; this table's are Media)
            $details ??= MediaResource::details($table->getRecords());

            return $details[$record->id] ?? '';
        });

        $table
            ->query(fn (): Builder => $imagesOnly() ? $field->images()->linkable() : $field->linkable())
            // Filament asks for it several times per render: the tree is read once.
            ->header(function (HasTable $livewire) use ($table, &$trails): View {
                $trails ??= FolderTree::trails(Site::current()->handle);

                return self::header($livewire, $table, $trails);
            })
            ->columns([
                $columns['thumbnail'],
                $columns['name']->searchable(query: fn (Builder $query, string $search): Builder => MediaResource::matching($query, $search)),
                TextColumn::make('held')
                    ->label(__('kami::admin.media.grid.state'))
                    ->state(fn (Media $record): ?string => in_array($record->id, $held(), true) ? (string) __('kami::admin.media.grid.held') : null)
                    ->badge()
                    ->color('gray'),
                $columns['family'],
            ])
            ->filters([
                // Set by the links of the header, with no input of its own to see. Its default is the folder open, so "Reset" clears the other filters only.
                Filter::make('folder')
                    ->form([Hidden::make('value')->default(self::openFolder(...))])
                    ->resetState(fn (HasTable $livewire): array => ['value' => self::openFolder($livewire)])
                    ->query(fn (Builder $query, HasTable $livewire): Builder => match ($folder = self::openFolder($livewire)) {
                        null => $query,
                        ListMedia::NONE => $query->whereNull('folder_id'),
                        // @phpstan-ignore argument.type (Filament types the table's rows as plain Models; this one's are Media)
                        default => $query->where('folder_id', $folder),
                    }),
                $filters['family']->hidden($imagesOnly),
                $filters['alt_missing'],
            ])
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

    /** The folder's id, `none` for the Media in none, or null for all of them, as in the library's address. It comes from the browser. */
    private static function openFolder(HasTable $livewire): ?string
    {
        $folder = $livewire->getTableFilterState('folder')['value'] ?? null;

        return is_string($folder) && $folder !== '' ? $folder : null;
    }

    /**
     * The path to the open folder and the folders inside it, as in the library, but opened in place; then **Add all**.
     *
     * @param  array<string, array<string, string>>  $trails
     */
    private static function header(HasTable $livewire, Table $table, array $trails): View
    {
        $open = self::openFolder($livewire);
        $none = [ListMedia::NONE => (string) __('kami::admin.media.folders.none')];

        return view('kami::admin.media-picker-header', [
            // With no folder in the Site there is nothing to browse. The empty key is the whole library, a link back from a folder deleted since it was opened too.
            'path' => $trails === [] && $open === null ? [] : ['' => MediaResource::getPluralModelLabel()] + match ($open) {
                null => [],
                ListMedia::NONE => $none,
                default => $trails[$open] ?? [$open => (string) __('kami::admin.media.folders.elsewhere')],
            },
            'folders' => FolderTree::inside($trails, $open) + ($open === null && $trails !== [] ? $none : []),
            'max' => $table->getMaxSelectableRecords(),
            'listed' => json_encode([$open, $livewire->getTableFilterState('family'), $livewire->getTableFilterState('alt_missing'), data_get($livewire, 'tableSearch')]),
        ]);
    }
}
