<?php

declare(strict_types=1);

namespace Psyao\Kami\Admin\Internal;

use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select as SelectInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource as FilamentResource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Psyao\Kami\Admin\Internal\MediaResource\EditMedia;
use Psyao\Kami\Admin\Internal\MediaResource\ListMedia;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Fields\Media as MediaField;
use Psyao\Kami\Content\Internal\EntryTitles;
use Psyao\Kami\Content\Internal\References;
use Psyao\Kami\Content\SiteSettings;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\ImagePreset;
use Psyao\Kami\Media\Internal\Conversion;
use Psyao\Kami\Media\Internal\FirstFrame;
use Psyao\Kami\Media\Internal\FolderTree;
use Psyao\Kami\Media\Internal\ImagePresets;
use Psyao\Kami\Media\Internal\SaveUploadedImage;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Sites\Internal\Site;
use Throwable;

use function Filament\Support\generate_icon_html;
use function Illuminate\Support\defer;

/**
 * The Site's Media library: images and documents, uploaded several at a time through `SaveMedia` (ADR 0017).
 *
 * @internal
 *
 * @extends FilamentResource<Media>
 */
final class MediaResource extends FilamentResource
{
    /** Enough to find each one, within shared hosting's memory. */
    private const int USED_BY_SHOWN = 50;

    /** Files saved in one request: each is read and decoded in full, within shared hosting's time limit. */
    private const int MAX_FILES = 20;

    #[\Override]
    protected static ?string $model = Media::class;

    /** Its label as translated: Filament would title-case it. */
    #[\Override]
    protected static bool $hasTitleCaseModelLabel = false;

    #[\Override]
    protected static ?string $slug = 'media';

    #[\Override]
    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('kami::admin.media.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('kami::admin.media.plural_label');
    }

    /**
     * Its alt text in any Locale too: the words an editor remembers an image by. A `LIKE` with a leading wildcard, unindexed, as the Entries'
     * search: a scan of `kami_media` and `kami_media_translations`, the same on shared hosting and on a server.
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'translations.alt'];
    }

    /** Ordered, so a search past Filament's limit returns the same items on every engine. */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->orderBy('name')->orderBy('id');
    }

    /** The edit page under `kami.media.update`; otherwise the library searched for its name, as no page shows one item read-only. */
    public static function getGlobalSearchResultUrl(Model $record): string
    {
        return self::canEdit($record) ? self::getUrl('edit', ['record' => $record]) : self::getUrl(parameters: ['search' => $record->getAttribute('name')]);
    }

    /** As translated: Filament would title-case it. */
    public static function getNavigationLabel(): string
    {
        return self::getPluralModelLabel();
    }

    /**
     * Alt text and caption in the Locale edited, with its `lang` (WCAG 3.1.2); credit, `decorative`, the Focal point and the Media Folder shared. Alt text is required
     * only here, on an image's default Locale, unless it is decorative: an upload or an import may leave it missing (ADR 0017).
     */
    public static function form(Schema $schema): Schema
    {
        $site = Site::current();
        $livewire = $schema->getLivewire();
        $locale = $livewire instanceof EditMedia ? $livewire->locale : $site->defaultLocale();
        $lang = count($site->locales) > 1 ? ['lang' => $locale] : [];
        $isImage = fn (?Media $record): bool => $record?->isImage() ?? false;

        return $schema->columns(1)->components([
            // Decorative: the page's heading names the file (WCAG 1.1.1).
            ImageEntry::make('preview')
                ->label(__('kami::admin.media.fields.preview'))
                ->state(fn (Media $record): ?string => self::preview($record))
                ->visible(fn (Media $record): bool => self::preview($record) !== null)
                ->imageSize(160),
            // The whole image, never cropped, at the smallest width of a preset without a ratio.
            ViewField::make('focal')
                ->label(__('kami::admin.media.fields.focal'))
                ->helperText(__('kami::admin.media.fields.focal_help'))
                ->view('kami::admin.focal-point', fn (Media $record): array => [
                    'url' => $record->url(ImagePresets::BLOCK, 640),
                    'ratio' => round(max(1, (int) $record->width) / max(1, (int) $record->height), 4),
                ])
                ->visible(fn (Media $record): bool => Conversion::isConvertible($record)),
            TextInput::make('alt')
                ->label(__('kami::admin.media.fields.alt'))
                ->helperText(__('kami::admin.media.fields.alt_help'))
                ->extraInputAttributes($lang)
                ->maxLength(1000)
                ->visible($isImage)
                ->required(fn (Get $get): bool => $locale === $site->defaultLocale() && ! $get('decorative')),
            Toggle::make('decorative')
                ->label(__('kami::admin.media.fields.decorative'))
                ->helperText(__('kami::admin.media.fields.decorative_help'))
                ->visible($isImage)
                ->live(),
            Textarea::make('caption')->label(__('kami::admin.media.fields.caption'))->extraInputAttributes($lang)->rows(2),
            TextInput::make('credit')->label(__('kami::admin.media.fields.credit'))->maxLength(255),
            self::folderInput('folder', fn (): array => FolderTree::paths($site->handle))
                ->label(__('kami::admin.media.fields.folder'))
                ->placeholder(__('kami::admin.media.folders.none')),
            TextEntry::make('used_by')
                ->label(__('kami::admin.media.used_by.label'))
                ->state(fn (Media $record): HtmlString => self::usedBy($record))
                ->prose(),
        ]);
    }

    /**
     * A list of folders by path, searched as one types.
     *
     * @param  Closure(): array<string, string>  $paths
     */
    public static function folderInput(string $name, Closure $paths): SelectInput
    {
        // Filament draws the first 50 options without a word on the others: a Site holds hundreds of folders at most.
        return SelectInput::make($name)->options($paths)->searchable()->optionsLimit(1000);
    }

    /**
     * The first Entries using it, then how many more, each linked to its edit page; one in the Trash has no page to link to, and one the User may not edit a page that would answer 403: each is named only.
     * Those of types the User may not view, a type no longer declared included, are counted last, with no title (ADR 0014).
     */
    private static function usedBy(Media $media): HtmlString
    {
        $sources = References::mediaSources($media->id);
        $restricted = EntryTitles::withoutRestricted($sources, Filament::auth()->user());
        $count = $sources->count();
        $linkable = EntryResource::accessibleTypes();

        $items = $sources->limit(self::USED_BY_SHOWN)->get()->map(function (Entry $entry) use ($linkable): string {
            $title = e(EntryTitles::marked($entry));
            $url = $entry->trashed() || ! in_array($entry->type, $linkable, true) ? null : EntryResource::withConfiguration($entry->type, fn (): ?string => EntryResource::editUrlIfAllowed($entry, null));

            return $url === null ? "<li>{$title}</li>" : '<li><a href="' . e($url) . "\">{$title}</a></li>";
        });

        $more = $count > self::USED_BY_SHOWN ? '<li>' . e(trans_choice('kami::admin.media.used_by.more', $count - self::USED_BY_SHOWN)) . '</li>' : '';
        $more .= $restricted === '' ? '' : '<li>' . e($restricted) . '</li>';

        return new HtmlString($items->isEmpty() && $more === '' ? e(__('kami::admin.media.used_by.none')) : "<ul>{$items->implode('')}{$more}</ul>");
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Decorative: the name beside it says what the row is, and links to it; a link around the thumbnail alone would have no name (WCAG 1.1.1, 2.4.4).
                ImageColumn::make('thumbnail')
                    ->disabledClick()
                    ->label(__('kami::admin.media.columns.thumbnail'))
                    ->state(fn (Media $record): ?string => self::preview($record))
                    ->square()
                    ->imageSize(48),
                TextColumn::make('name')->label(__('kami::admin.media.columns.name'))->searchable(),
                // From `md` up: on a phone the rows would scroll sideways, a region a keyboard cannot reach with no link in it (WCAG 2.1.1).
                TextColumn::make('family')->label(__('kami::admin.media.columns.family'))->visibleFrom('md')
                    ->formatStateUsing(fn (string $state): string => __("kami::admin.media.families.{$state}")),
                TextColumn::make('size')->label(__('kami::admin.media.columns.size'))->visibleFrom('md')
                    ->formatStateUsing(fn (int $state): string => Number::fileSize($state, 1)),
                TextColumn::make('alt')->label(__('kami::admin.media.columns.alt'))
                    ->state(fn (Media $record): string => __('kami::admin.media.alt.' . self::altState($record)))
                    ->badge()
                    ->color(fn (Media $record): string => self::altState($record) === 'missing' ? 'warning' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('family')->label(__('kami::admin.media.columns.family'))
                    ->options(['image' => __('kami::admin.media.families.image'), 'document' => __('kami::admin.media.families.document')]),
                Filter::make('alt_missing')->label(__('kami::admin.media.filters.alt_missing'))
                    ->query(function (Builder $query): void {
                        $query->scopes('missingAlt');
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginationPageOptions([10, 25, 50]);
    }

    /** `missing`: an image, not decorative, with a blank alt text in the default Locale, as `Media::missingAlt()` finds it. */
    private static function altState(Media $media): string
    {
        $alt = $media->translations->firstWhere('locale', Site::current()->defaultLocale())?->alt;

        return match (true) {
            ! $media->isImage() => 'not_needed',
            $media->isDecorative() => 'decorative',
            is_string($alt) && trim($alt) !== '' => 'described',
            default => 'missing',
        };
    }

    /** A Media Field's input: an ordered grid for a multiple one, a list to pick from for a single one. */
    public static function input(MediaField $field): MediaGrid | SelectInput
    {
        return $field->isMultiple() ? MediaGrid::of($field) : self::picker($field);
    }

    /**
     * A single Media Field's input: searched on the server by name and alt text in any Locale, each option its thumbnail, its name and its `details()`.
     * Under `kami.media.create`, a file uploaded from it goes through `SaveMedia` and is picked.
     */
    public static function picker(MediaField $field): SelectInput
    {
        // The type is read last: a picker outside an Entry's form, the link modal's, has none (#627).
        $social = $field->handle === 'seo_image' || ($field->handle === 'default_social_image' && EntryResource::type() instanceof SiteSettings);

        return SelectInput::make($field->handle)
            ->searchable()
            // Every name, a folder's included, is escaped in `options()`.
            ->allowHtml()
            // A Social image is read as JPEG or PNG by link previews: an SVG, which has no Conversion, would be skipped on the page (#404).
            ->getSearchResultsUsing(fn (string $search): array => self::options(self::matching($field->linkable(), $search)->when($social, fn (Builder $query) => $query->where('mime', '!=', 'image/svg+xml'))
                ->orderBy('name')->orderBy('id')->limit(50)->get()))
            ->getOptionLabelUsing(fn (string $value): ?string => self::options(Media::query()->whereKey($value)->get(), timed: true)[$value] ?? null)
            ->createOptionForm([
                self::fileInput('file', $field->acceptsImagesOnly() ? (string) __('kami::admin.media.refused.not_image') : null)
                    ->label(__('kami::admin.media.picker.file'))
                    // Laravel's `image` rule refuses an SVG, as it is not given `allow_svg`.
                    ->when($social, fn (FileUpload $upload): FileUpload => $upload->rule('image')),
            ])
            // Named after the picker's own label, a type's or a Block's, as a form may hold several pickers (WCAG 2.4.6).
            ->createOptionAction(fn (Action $action, SelectInput $component): Action => $action->authorize(fn (): bool => self::canCreate())
                ->label($label = __('kami::admin.media.picker.upload', ['field' => ($name = $component->getLabel()) instanceof Htmlable ? $name->toHtml() : $name]))
                ->modalHeading($label))
            ->createOptionUsing(function (array $data): string {
                $file = $data['file'] ?? null;

                try {
                    $media = resolve(SaveMedia::class)->handle($file instanceof UploadedFile ? $file : null, actor: Filament::auth()->user());
                } catch (ValidationException $exception) {
                    self::refuse($exception);
                }

                self::thumbnailsAfterResponse([$media]);

                if ($file instanceof UploadedFile) {
                    self::warnStill([[$file, $media]]);
                }

                return $media->id;
            });
    }

    /**
     * Those whose name or alt text, in any Locale, holds this text.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function matching(Builder $query, string $search): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereLike('name', "%{$search}%")->orWhereHas('translations', fn (Builder $translation) => $translation->whereLike('alt', "%{$search}%")));
    }

    /**
     * An upload's input, handed to `SaveMedia` as it is: it stores the original on its own disk.
     *
     * @param  string|null  $refusal  For an input that takes images only: why anything else is refused, in a sentence.
     */
    public static function fileInput(string $name, ?string $refusal = null): FileUpload
    {
        $limit = self::uploadLimit();

        $input = FileUpload::make($name)
            ->helperText(__('kami::admin.media.picker.limit', ['size' => Number::fileSize($limit, 1)]))
            // Checked in the browser before the upload starts, naming the limit; over it, PHP would drop the file without a word.
            ->maxSize(intdiv($limit, 1024))
            // One height for all: FilePond draws an SVG as tall as it can, whatever its size, over the other files.
            ->imagePreviewHeight('96')
            ->storeFiles(false)
            ->required();

        // `kami.js` gives FilePond the sentence: its own reads "Expects or image/*" for a single type.
        return $refusal === null ? $input : $input->image()->validationMessages(['mimetypes' => $refusal])->extraAttributes(['data-kami-refused' => $refusal]);
    }

    /** The files of one upload, for `upload()`. */
    public static function filesInput(bool $imagesOnly = false): FileUpload
    {
        return self::fileInput('files')
            ->label(__('kami::admin.media.upload.files'))
            ->helperText(($imagesOnly ? __('kami::admin.media.grid.images_only') . ' ' : '') . __('kami::admin.media.upload.limits', ['count' => self::MAX_FILES, 'size' => Number::fileSize(self::uploadLimit(), 1)]))
            ->multiple()
            ->maxFiles(self::MAX_FILES);
    }

    /**
     * Saves each file, and lists those refused with their reason: one refused does not cost the editor the others.
     *
     * @param  mixed  $files  What `filesInput()` holds.
     * @return list<Media> Those saved, in the order given.
     */
    public static function upload(mixed $files, ?string $folder = null, bool $imagesOnly = false): array
    {
        $saved = [];
        $uploads = [];
        $refused = [];

        foreach (array_filter(Arr::wrap($files), fn (mixed $file): bool => $file instanceof UploadedFile) as $file) {
            try {
                $media = $imagesOnly
                    ? resolve(SaveUploadedImage::class)->handle($file, Filament::auth()->user())
                    : resolve(SaveMedia::class)->handle($file, ['folder' => $folder], actor: Filament::auth()->user());
                $saved[] = $media;
                $uploads[] = [$file, $media];
            } catch (ValidationException $exception) {
                $refused[] = self::refusal($file, $exception->validator->errors()->first());
            } catch (Throwable $exception) {
                // Logged, never shown: one file that fails for another reason does not cost the editor the others.
                report($exception);
                $refused[] = self::refusal($file, __('kami::admin.media.upload.failed'));
            }
        }

        self::thumbnailsAfterResponse($saved);

        if ($saved !== []) {
            Notification::make()->success()->title(trans_choice('kami::admin.media.upload.saved', count($saved)))->send();
        }

        self::warnStill($uploads);

        // Kept until dismissed, so the editor reads every reason at their own pace (WCAG 2.2.1).
        if ($refused !== []) {
            Notification::make()->danger()->persistent()
                ->title(trans_choice('kami::admin.media.upload.refused', count($refused)))
                ->body('<ul><li>' . implode('</li><li>', $refused) . '</li></ul>')
                ->send();
        }

        return $saved;
    }

    /**
     * Tells the editor which files just saved are animated: visitors see their first frame alone (ADR 0017). Kept until dismissed, as refusals are.
     *
     * @param  list<array{UploadedFile, Media}>  $uploads
     */
    public static function warnStill(array $uploads): void
    {
        $animated = array_filter($uploads, fn (array $upload): bool => Conversion::isConvertible($upload[1]) && in_array($upload[1]->mime, FirstFrame::MIMES, true) && FirstFrame::of((string) $upload[0]->get())->frames > 1);

        if ($animated !== []) {
            Notification::make()->warning()->persistent()
                ->title(trans_choice('kami::admin.media.upload.still', count($animated)))
                ->body(e(__('kami::admin.media.upload.still_details')) . '<ul><li>' . implode('</li><li>', array_map(fn (array $upload): string => '<strong>' . e($upload[0]->getClientOriginalName()) . '</strong>', $animated)) . '</li></ul>')
                ->send();
        }
    }

    private static function refusal(UploadedFile $file, string $reason): string
    {
        return '<strong>' . e($file->getClientOriginalName()) . '</strong>: ' . e($reason);
    }

    /**
     * Shows a core action's refusal, whatever its key, on the one input of the action open: a file, a folder's name, or where to move.
     *
     * ponytail: Filament's internal state path of an action opened first, as `EntryResource::withQuickCreate()`; V1 lifts all three.
     */
    public static function refuse(ValidationException $exception, string $input = 'file'): never
    {
        throw ValidationException::withMessages(["mountedActions.0.data.{$input}" => Arr::flatten($exception->errors())]);
    }

    /** In bytes, per file: the lowest of PHP's `upload_max_filesize` and `post_max_size` and Livewire's rule for temporary uploads, which every upload passes first. */
    public static function uploadLimit(): int
    {
        $limit = UploadedFile::getMaxFilesize();

        foreach (Arr::wrap(FileUploadConfiguration::rules()) as $rule) {
            if (is_string($rule) && preg_match('/^max:(\d+)$/', $rule, $match) === 1) {
                $limit = min($limit, (int) $match[1] * 1024);
            }
        }

        return (int) $limit;
    }

    /**
     * Writes each `admin-thumb` after the response, so the editor does not wait for them; one that fails is generated on its first request instead.
     *
     * @param  array<Media>  $saved
     */
    public static function thumbnailsAfterResponse(array $saved): void
    {
        defer(function () use ($saved): void {
            foreach ($saved as $media) {
                try {
                    self::thumbnail($media)?->write();
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    /**
     * What tells items of one name apart, by id: "Events / Spring · 1.2 MB · Dec 3, 2026", the date in the admin's language and the Site's time zone.
     *
     * Those that would still read the same, name included, add their time, then the end of their id for files saved in the same second. One query
     * for the folders, whatever the number of items. Plain text: the caller escapes it.
     *
     * @param  iterable<Media>  $media  Those shown together.
     * @param  bool  $timed  Always with the time, for an item shown alone, with no other to be compared with.
     * @return array<string, string>
     */
    public static function details(iterable $media, bool $timed = false): array
    {
        $media = [...$media];

        if ($media === []) {
            return [];
        }

        $site = Site::current();
        $folders = FolderTree::paths($site->handle);
        $line = fn (Media $item, string $format): string => implode(' · ', array_filter([
            $folders === [] ? null : $folders[$item->folder_id ?? ''] ?? (string) __('kami::admin.media.folders.none'),
            (string) Number::fileSize($item->size, 1),
            $item->created_at?->setTimezone($site->timezone)->isoFormat($format),
        ], filled(...)));
        $lines = [];

        foreach ($media as $item) {
            $lines[$item->id] = $line($item, $timed ? 'll LTS' : 'll');
        }

        foreach (['time', 'id'] as $added) {
            $shown = array_map(fn (Media $item): string => "{$item->name}|{$lines[$item->id]}", $media);
            $counts = array_count_values($shown);

            foreach ($media as $index => $item) {
                if ($counts[$shown[$index]] > 1) {
                    $lines[$item->id] = $added === 'time' ? $line($item, 'll LTS') : $lines[$item->id] . ' · …' . Str::upper(substr($item->id, -4));
                }
            }
        }

        return $lines;
    }

    /**
     * Each Media item's preview, decorative beside its name (WCAG 1.1.1), or a document icon for a document, which has none; then its name over its `details()`.
     *
     * @param  iterable<Media>  $media
     * @return array<string, string>
     */
    private static function options(iterable $media, bool $timed = false): array
    {
        $options = [];
        $details = self::details($media, $timed);

        foreach ($media as $item) {
            $thumbnail = self::preview($item);
            $preview = $thumbnail === null
                ? (string) generate_icon_html(Heroicon::OutlinedDocument)?->toHtml()
                : '<img src="' . e($thumbnail) . '" alt="">';
            // The comma is for assistive technology: Filament names the option after its text, in which the two lines would run together.
            $options[$item->id] = '<span class="kami-admin-media-option">' . $preview . '<span>' . e($item->name) . '<span class="fi-sr-only">, </span>'
                . '<span class="kami-admin-media-details">' . e($details[$item->id]) . '</span></span></span>';
        }

        return $options;
    }

    /** The URL of what the admin shows of a Media item: a raster image's `admin-thumb`, an SVG's own file, none for a document. */
    public static function preview(Media $media): ?string
    {
        return $media->isImage() && ! Conversion::isConvertible($media) ? $media->url() : self::thumbnail($media)?->url();
    }

    /** The `admin-thumb` Conversion of a raster image. */
    public static function thumbnail(Media $media): ?Conversion
    {
        $preset = resolve(ImagePresets::class)->find(ImagePresets::ADMIN_THUMB);

        return $preset instanceof ImagePreset ? Conversion::find($media, $preset->handle, $preset->widths[0], Conversion::fallbackFormat($media)) : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMedia::route('/'),
            // The default Locale's at `/edit`, another's at `/edit/fr`, as for Entries.
            'edit' => EditMedia::route('/{record}/edit/{locale?}'),
        ];
    }
}
