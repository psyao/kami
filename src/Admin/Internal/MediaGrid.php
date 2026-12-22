<?php

declare(strict_types=1);

namespace Psyao\Kami\Admin\Internal;

use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TableSelect;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Psyao\Kami\Admin\Internal\MediaResource\PickMedia;
use Psyao\Kami\Content\Fields\Media as MediaField;
use Psyao\Kami\Media\Media;

/**
 * A multiple Media Field's input: its items as an ordered grid, added from the library in a modal or uploaded (ADR 0023).
 *
 * The state is the list of ids alone. `kami.js` moves and removes them in the browser, with no request before the form is saved.
 *
 * @internal
 */
final class MediaGrid extends Field
{
    /** Items added at once from the modal, as many as the library moves at once. */
    private const int MAX_ADDED = 1000;

    #[\Override]
    protected string $view = 'kami::admin.media-grid';

    private MediaField $field;

    public static function of(MediaField $field): self
    {
        $grid = self::make($field->handle);
        $grid->field = $field;

        // Said, never checked by the form: a Draft may leave it empty, and `SaveEntry` refuses it on publishing.
        return $grid->markAsRequired($field->isRequired());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->registerActions([
            fn (MediaGrid $component): ?Action => $component->isDisabled() ? null : $component->addAction(),
            fn (MediaGrid $component): ?Action => $component->isDisabled() ? null : $component->uploadAction(),
        ]);
    }

    /**
     * What the grid shows of each item it holds, by id, in one query.
     *
     * @return array<string, array{name: string, url: string|null}>
     */
    public function items(): array
    {
        $ids = $this->ids();

        return $ids === [] ? [] : Media::query()->withoutEagerLoads()->whereKey($ids)->orderBy('id')->get()
            ->mapWithKeys(fn (Media $media): array => [$media->id => ['name' => $media->name, 'url' => MediaResource::preview($media)]])
            ->all();
    }

    private function addAction(): Action
    {
        return $this->named(Action::make('add'), 'add')
            ->icon(Heroicon::OutlinedPhoto)
            ->slideOver()
            ->schema(fn (MediaGrid $component): array => [
                TableSelect::make('selection')
                    ->label(MediaResource::getPluralModelLabel())
                    ->hiddenLabel()
                    ->multiple()
                    ->maxItems(self::MAX_ADDED)
                    ->tableConfiguration(PickMedia::class)
                    ->tableArguments(['held' => $component->ids(), 'images' => $component->field->acceptsImagesOnly()]),
            ])
            ->modalSubmitActionLabel(__('kami::admin.media.grid.add_submit'))
            ->action(function (MediaGrid $component, array $data): void {
                // In the order the modal lists them, not the clicks', and only what it lists: the ids come from the browser.
                $picked = PickMedia::newestFirst($component->field->linkable())
                    ->whereKey(array_diff($this->strings($data['selection'] ?? null), $component->ids()))->pluck('id')->all();
                $component->append($this->strings($picked));

                if ($picked !== []) {
                    Notification::make()->success()->title(trans_choice('kami::admin.media.grid.added', count($picked)))->send();
                }
            });
    }

    private function uploadAction(): Action
    {
        return $this->named(Action::make('upload'), 'upload')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->authorize(fn (): bool => MediaResource::canCreate())
            ->schema(fn (MediaGrid $component): array => [MediaResource::filesInput($component->field->acceptsImagesOnly())])
            ->modalSubmitActionLabel(__('kami::admin.media.upload.submit'))
            ->action(fn (MediaGrid $component, array $data) => $component->append(array_map(
                fn (Media $media): string => $media->id,
                MediaResource::upload(array_filter(Arr::wrap($data['files'] ?? null), fn (mixed $file): bool => $file instanceof UploadedFile), imagesOnly: $component->field->acceptsImagesOnly()),
            )));
    }

    /** Short to the eye, and named after the Field to assistive technology and in the modal, as a form may hold several grids (WCAG 2.4.6). */
    private function named(Action $action, string $key): Action
    {
        $label = $this->getLabel();
        $short = __("kami::admin.media.grid.{$key}");
        $name = $short . ': ' . ($label instanceof Htmlable ? strip_tags($label->toHtml()) : $label);

        return $action->label($short)->modalHeading($name)->color('gray')->extraAttributes(['aria-label' => $name]);
    }

    /** @param  list<string>  $ids */
    private function append(array $ids): void
    {
        $this->state([...$this->ids(), ...$ids]);
        $this->callAfterStateUpdated();
    }

    /** @return list<string> */
    private function ids(): array
    {
        return $this->strings($this->getState());
    }

    /** @return list<string> */
    private function strings(mixed $ids): array
    {
        return array_values(array_filter(Arr::wrap($ids), is_string(...)));
    }
}
