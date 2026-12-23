<?php

declare(strict_types=1);

namespace Psyao\Kami\Admin\Internal\MediaResource;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use LogicException;
use Psyao\Kami\Admin\Internal\EntryResource;
use Psyao\Kami\Admin\Internal\MediaResource;
use Psyao\Kami\Media\Actions\DeleteMedia;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Internal\Conversion;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Sites\Internal\Site;

/**
 * Edits a Media item's alt text and caption in one Locale, the URL's, as an Entry's Translation is edited; its credit, `decorative`, Focal point and Media Folder are shared. Replace changes its file.
 *
 * @internal
 */
final class EditMedia extends EditRecord
{
    #[\Override]
    protected static string $resource = MediaResource::class;

    /** The Locale whose alt text and caption are edited. */
    #[Locked]
    public string $locale;

    /** The folder the form was filled with, so a save changes it only when the editor did. */
    #[Locked]
    public ?string $filledFolder = null;

    /**
     * The Focal point the form was filled with, likewise.
     *
     * @var array<string, float|int>
     */
    #[Locked]
    public array $filledFocal = [];

    public function mount(int | string $record, ?string $locale = null): void
    {
        $site = Site::current();

        // The default Locale has no segment of its own, as for Entries.
        abort_unless($locale === null || ($locale !== $site->defaultLocale() && in_array($locale, $site->locales, true)), 404);
        $this->locale = $locale ?? $site->defaultLocale();

        parent::mount($record);
    }

    public function getRecord(): Media
    {
        $media = parent::getRecord();

        return $media instanceof Media ? $media : throw new LogicException('EditMedia edits a Media item.');
    }

    public function getSubheading(): ?string
    {
        return count(Site::current()->locales) > 1 ? (string) __('kami::admin.locale', ['locale' => $this->locale]) : null;
    }

    /** The Locale's own values only: one fallen back from the default Locale, saved, would become this Locale's. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $media = $this->getRecord();
        $translation = $media->translations->firstWhere('locale', $this->locale);
        $this->filledFolder = $media->folder_id;
        // Null is the centre, which the form shows as any other point.
        $this->filledFocal = ['x' => $media->focal_x ?? 0.5, 'y' => $media->focal_y ?? 0.5];

        return ['alt' => $translation?->alt, 'caption' => $translation?->caption, 'credit' => $media->credit, 'decorative' => $media->isDecorative(), 'folder' => $media->folder_id, 'focal' => $this->filledFocal];
    }

    protected function handleRecordUpdate(Model $record, array $data): Media
    {
        // Left as it was filled, it is not written: the item may have been moved from the library since.
        if (($data['folder'] ?? null) === $this->filledFolder) {
            unset($data['folder']);
        }

        // Loosely: 0.0 and 1.0 come back from the browser as integers.
        if (($data['focal'] ?? null) == $this->filledFocal) {
            unset($data['focal']);
        }

        try {
            $saved = resolve(SaveMedia::class)->handle(null, $data, media: $this->getRecord(), locale: $this->locale, actor: Filament::auth()->user());
        } catch (ValidationException $exception) {
            // Each on its own input, which reads its errors under the form's state path.
            throw ValidationException::withMessages(Arr::prependKeysWith($exception->errors(), 'data.'));
        }

        $this->refreshFormData(['folder', 'focal']);

        if (array_key_exists('focal', $data)) {
            MediaResource::thumbnailsAfterResponse([$saved]);
        }

        return $saved;
    }

    protected function getHeaderActions(): array
    {
        return [
            ...(count(Site::current()->locales) > 1 ? [$this->localeSwitcher()] : []),
            $this->replaceAction(),
            // Refused while an Entry uses it, on a notification naming them, as "Used by" lists them.
            DeleteAction::make()
                ->modalDescription(__('kami::admin.media.delete.description'))
                ->using(fn (Media $record): bool => EntryResource::onNotification(fn () => resolve(DeleteMedia::class)->handle($record, Filament::auth()->user()))),
        ];
    }

    /** A file of the same family, through `SaveMedia`: everything referencing the Media item keeps it, and its Conversions get new URLs. */
    private function replaceAction(): Action
    {
        return Action::make('replace')
            ->label(__('kami::admin.media.replace.label'))
            ->color('gray')
            ->modalDescription(__('kami::admin.media.replace.description'))
            ->schema([
                MediaResource::fileInput('file', $this->getRecord()->isImage() ? (string) __('kami::admin.media.refused.family.image') : null)
                    ->label(__('kami::admin.media.replace.file')),
            ])
            ->modalSubmitActionLabel(__('kami::admin.media.replace.submit'))
            ->action(function (array $data): void {
                $file = $data['file'] ?? null;
                $former = $this->getRecord();
                $shape = [$former->width, $former->height, Conversion::isConvertible($former)];

                try {
                    $this->record = resolve(SaveMedia::class)->handle($file instanceof UploadedFile ? $file : null, media: $this->getRecord(), actor: Filament::auth()->user());
                } catch (ValidationException $exception) {
                    MediaResource::refuse($exception);
                }

                $media = $this->getRecord();

                // As `SaveMedia` resets the point: at the same dimensions, one chosen but not saved yet stays too.
                if ($shape !== [$media->width, $media->height, Conversion::isConvertible($media)]) {
                    // The folder is not filled again: one moved meanwhile must still read as unchanged by the editor.
                    $filledFolder = $this->filledFolder;
                    $this->refreshFormData(['focal']);
                    $this->filledFolder = $filledFolder;
                }

                MediaResource::thumbnailsAfterResponse([$media]);
                Notification::make()->success()->title(__('kami::admin.media.replace.done'))->send();

                if ($file instanceof UploadedFile) {
                    MediaResource::warnStill([[$file, $media]]);
                }
            });
    }

    /** Every Locale; each other one is a link, as on an Entry's edit page. */
    private function localeSwitcher(): ActionGroup
    {
        $default = Site::current()->defaultLocale();

        return ActionGroup::make(array_map(function (string $locale) use ($default): Action {
            $action = Action::make("locale_{$locale}")->label(strtoupper($locale))->color('gray');

            return $locale === $this->locale
                ? $action->icon(Heroicon::Check)->disabled()->extraAttributes(['aria-current' => 'true'])
                : $action->url(MediaResource::getUrl('edit', ['record' => $this->getRecord(), 'locale' => $locale === $default ? null : $locale]));
        }, Site::current()->locales))
            ->label(strtoupper($this->locale))
            ->icon(Heroicon::Language)
            ->color('gray')
            ->button();
    }
}
