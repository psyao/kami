<?php

declare(strict_types=1);

namespace Psyao\Kami\Admin\Internal\MediaResource;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select as SelectInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Psyao\Kami\Admin\Internal\EntryResource;
use Psyao\Kami\Admin\Internal\MediaResource;
use Psyao\Kami\Media\Actions\DeleteMediaFolder;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\Internal\FolderTree;
use Psyao\Kami\Media\Internal\MoveMedia;
use Psyao\Kami\Media\MediaFolder;
use Psyao\Kami\Sites\Internal\Site;
use Throwable;

/**
 * The library: all Media, or one folder's own at `?folder={id}`, or those in no folder at `?folder=none`. The open folder is where an upload or a new folder goes.
 *
 * @internal
 */
final class ListMedia extends ListRecords
{
    /** No folder, in the address and in the lists of folders: an id is a ULID, never this. */
    private const string NONE = 'none';

    /** A selection moves in one statement, by ids alone: within shared hosting's limits, and an event of hundreds of pictures is filed at once. */
    private const int MAX_SELECTED = 1000;

    /** Files saved in one request: each is read and decoded in full, within shared hosting's time limit. */
    private const int MAX_FILES = 20;

    #[\Override]
    protected static string $resource = MediaResource::class;

    /** The open folder's id, `none`, or null for all Media. Links lead here, so nothing updates it in place. */
    #[Locked]
    public ?string $folder = null;

    /** @var array<string, array<string, string>>|null Read once per request, and again after a write: never kept between requests. */
    private ?array $trails = null;

    public function mount(): void
    {
        parent::mount();

        $folder = request()->query('folder');
        abort_unless($folder === null || $folder === self::NONE || (is_string($folder) && isset($this->trails()[$folder])), 404);
        $this->folder = $folder;
    }

    public function getTitle(): string
    {
        return match ($this->folder) {
            null => MediaResource::getPluralModelLabel(),
            self::NONE => __('kami::admin.media.folders.none'),
            // Deleted since the page opened: the library's own.
            default => $this->openTrail()[$this->folder] ?? MediaResource::getPluralModelLabel(),
        };
    }

    /**
     * The way back up: the library, then each folder, the open one last and unlinked.
     *
     * @return array<int|string, string>
     */
    public function getBreadcrumbs(): array
    {
        if ($this->folder === null) {
            return parent::getBreadcrumbs();
        }

        $breadcrumbs = [MediaResource::getUrl() => MediaResource::getPluralModelLabel()];

        foreach (array_slice($this->openTrail(), 0, -1, true) as $id => $name) {
            $breadcrumbs[$this->folderUrl($id)] = $name;
        }

        return [...$breadcrumbs, $this->getTitle()];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('kami::admin.media-folders')->viewData(fn (): array => ['folders' => $this->subfolders()]),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            // @phpstan-ignore argument.type (Filament types the table's rows as plain Models; this Resource's are Media)
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->folder === null ? $query : $query->where('folder_id', $this->openFolder()))
            ->maxSelectableRecords(self::MAX_SELECTED)
            ->toolbarActions([$this->moveMediaAction()]);
    }

    protected function getHeaderActions(): array
    {
        $limit = MediaResource::uploadLimit();

        return [
            ActionGroup::make([$this->renameFolderAction(), $this->moveFolderAction(), $this->deleteFolderAction()])
                ->label(__('kami::admin.media.folders.actions'))
                ->color('gray')
                ->button(),
            $this->createFolderAction(),
            Action::make('upload')
                ->label(__('kami::admin.media.upload.label'))
                ->authorize(fn (): bool => MediaResource::canCreate())
                ->schema([
                    FileUpload::make('files')
                        ->label(__('kami::admin.media.upload.files'))
                        ->helperText(__('kami::admin.media.upload.limits', ['count' => self::MAX_FILES, 'size' => Number::fileSize($limit, 1)]))
                        ->multiple()
                        ->maxFiles(self::MAX_FILES)
                        // Checked in the browser before the upload starts, naming the limit; over it, PHP would drop the file without a word.
                        ->maxSize(intdiv($limit, 1024))
                        // Handed to `SaveMedia` as they are: it stores the original on its own disk.
                        ->storeFiles(false)
                        ->required(),
                ])
                ->modalSubmitActionLabel(__('kami::admin.media.upload.submit'))
                ->action(fn (array $data) => $this->upload(array_filter(Arr::wrap($data['files'] ?? null), fn (mixed $file): bool => $file instanceof UploadedFile))),
        ];
    }

    private function createFolderAction(): Action
    {
        return Action::make('createFolder')
            ->label(__('kami::admin.media.folders.create'))
            ->color('gray')
            ->authorize(fn (): bool => MediaResource::canCreate())
            ->schema([$this->nameInput()])
            ->action(fn (array $data) => $this->saveFolder(['name' => $data['name'], 'parent' => $this->openFolder()], input: 'name', done: 'created', new: true));
    }

    private function renameFolderAction(): Action
    {
        return $this->folderAction('renameFolder', 'rename', 'update')
            ->schema([$this->nameInput()])
            ->fillForm(fn (): array => ['name' => $this->getTitle()])
            ->action(fn (array $data) => $this->saveFolder(['name' => $data['name']], input: 'name', done: 'renamed'));
    }

    private function moveFolderAction(): Action
    {
        return $this->folderAction('moveFolder', 'move', 'update')
            ->modalDescription(__('kami::admin.media.folders.move_help'))
            ->modalSubmitActionLabel(__('kami::admin.media.folders.move_submit'))
            ->schema([
                // Neither itself nor a folder inside it, which `SaveMediaFolder` refuses.
                $this->destinationInput('parent', 'top', fn (): array => array_filter(FolderTree::paths(Site::current()->handle), fn (string $id): bool => ! isset($this->trails()[$id][$this->folder ?? '']), ARRAY_FILTER_USE_KEY))
                    ->label(__('kami::admin.media.folders.parent')),
            ])
            ->fillForm(fn (): array => ['parent' => $this->parentOf($this->openTrail()) ?? self::NONE])
            ->action(fn (array $data) => $this->saveFolder(['parent' => $this->picked($data['parent'])], input: 'parent', done: 'folder_moved'));
    }

    private function deleteFolderAction(): Action
    {
        return $this->folderAction('deleteFolder', 'delete', 'delete')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('kami::admin.media.folders.delete_help'))
            ->action(function (): void {
                $parent = $this->parentOf($this->openTrail());

                if (EntryResource::onNotification(fn () => resolve(DeleteMediaFolder::class)->handle($this->folderRecord(), Filament::auth()->user()))) {
                    Notification::make()->success()->title(__('kami::admin.media.folders.deleted'))->send();
                    $this->redirect($parent === null ? MediaResource::getUrl() : $this->folderUrl($parent));
                }
            });
    }

    /** The selected Media items, in one write and one new Content version (`MoveMedia`). */
    private function moveMediaAction(): BulkAction
    {
        return BulkAction::make('move')
            ->label(__('kami::admin.media.folders.move_media'))
            ->icon(Heroicon::OutlinedFolder)
            ->authorize(fn (): bool => MediaResource::can('update'))
            ->modalDescription(__('kami::admin.media.folders.move_media_help'))
            ->modalSubmitActionLabel(__('kami::admin.media.folders.move_submit'))
            ->schema([$this->destinationInput('folder', 'none', fn (): array => FolderTree::paths(Site::current()->handle))->label(__('kami::admin.media.fields.folder'))])
            ->fetchSelectedRecords(false)
            ->action(function (BulkAction $action, array $data): void {
                /** @var array<string> $ids */
                $ids = $action->getSelectedRecordsQuery()->toBase()->pluck('id')->all();

                try {
                    $moved = resolve(MoveMedia::class)->handle($ids, $this->picked($data['folder']));
                } catch (ValidationException $exception) {
                    MediaResource::refuse($exception, 'folder');
                }

                Notification::make()->success()->title(trans_choice('kami::admin.media.folders.moved', $moved))->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /** An action on the open folder, hidden while none is. */
    private function folderAction(string $name, string $label, string $permission): Action
    {
        return Action::make($name)
            ->label(__("kami::admin.media.folders.{$label}"))
            ->authorize(fn (): bool => MediaResource::can($permission))
            ->visible(fn (): bool => $this->openFolder() !== null);
    }

    private function nameInput(): TextInput
    {
        return TextInput::make('name')->label(__('kami::admin.media.folders.name'))->required()->maxLength(255);
    }

    /**
     * The folders, with the way out of any first: chosen, never the result of leaving it blank.
     *
     * @param  Closure(): array<string, string>  $paths
     */
    private function destinationInput(string $name, string $none, Closure $paths): SelectInput
    {
        return MediaResource::folderInput($name, fn (): array => [self::NONE => __("kami::admin.media.folders.{$none}"), ...$paths()])
            ->required();
    }

    /**
     * The open folder, or a new one.
     *
     * @param  array<string, mixed>  $values
     * @param  string  $input  The modal's one input, which shows a refusal.
     * @param  string  $done  The key of the message confirming it.
     */
    private function saveFolder(array $values, string $input, string $done, bool $new = false): void
    {
        try {
            resolve(SaveMediaFolder::class)->handle($values, $new ? null : $this->folderRecord(), Filament::auth()->user());
        } catch (ValidationException $exception) {
            MediaResource::refuse($exception, $input);
        }

        $this->trails = null;
        Notification::make()->success()->title(__("kami::admin.media.folders.{$done}"))->send();
    }

    private function picked(mixed $folder): ?string
    {
        return is_string($folder) && $folder !== self::NONE ? $folder : null;
    }

    /** The open folder's id; null for all Media and for those in no folder. */
    private function openFolder(): ?string
    {
        return $this->picked($this->folder);
    }

    /** @throws ValidationException When it was deleted since the page opened. */
    private function folderRecord(): MediaFolder
    {
        return MediaFolder::query()->find($this->openFolder())
            ?? throw ValidationException::withMessages(['folder' => __('kami::admin.media.folders.elsewhere')]);
    }

    /** @return array<string, string> The way down to the open folder, itself last; empty with none open. */
    private function openTrail(): array
    {
        return $this->trails()[$this->folder ?? ''] ?? [];
    }

    /** @param  array<string, string>  $trail */
    private function parentOf(array $trail): ?string
    {
        return array_key_last(array_slice($trail, 0, -1, true));
    }

    /**
     * The folders directly inside the open one, by address; at the top, those of the top level and the Media in no folder.
     *
     * @return array<string, string>
     */
    private function subfolders(): array
    {
        $folders = [];

        foreach ($this->folder === self::NONE ? [] : $this->trails() as $id => $trail) {
            if ($this->parentOf($trail) === $this->folder) {
                $folders[$this->folderUrl($id)] = $trail[$id];
            }
        }

        return $this->folder === null && $folders !== [] ? [...$folders, $this->folderUrl(self::NONE) => __('kami::admin.media.folders.none')] : $folders;
    }

    private function folderUrl(string $folder): string
    {
        return MediaResource::getUrl(parameters: ['folder' => $folder]);
    }

    /** @return array<string, array<string, string>> */
    private function trails(): array
    {
        return $this->trails ??= FolderTree::trails(Site::current()->handle);
    }

    private function refusal(UploadedFile $file, string $reason): string
    {
        return '<strong>' . e($file->getClientOriginalName()) . '</strong>: ' . e($reason);
    }

    /** @param  array<UploadedFile>  $files */
    private function upload(array $files): void
    {
        $saved = [];
        $refused = [];

        foreach ($files as $file) {
            try {
                $saved[] = resolve(SaveMedia::class)->handle($file, ['folder' => $this->openFolder()], actor: Filament::auth()->user());
            } catch (ValidationException $exception) {
                $refused[] = $this->refusal($file, $exception->validator->errors()->first());
            } catch (Throwable $exception) {
                // Logged, never shown: one file that fails for another reason does not cost the editor the others.
                report($exception);
                $refused[] = $this->refusal($file, __('kami::admin.media.upload.failed'));
            }
        }

        MediaResource::thumbnailsAfterResponse($saved);

        if ($saved !== []) {
            Notification::make()->success()->title(trans_choice('kami::admin.media.upload.saved', count($saved)))->send();
        }

        // Kept until dismissed, so the editor reads every reason at their own pace (WCAG 2.2.1).
        if ($refused !== []) {
            Notification::make()->danger()->persistent()
                ->title(trans_choice('kami::admin.media.upload.refused', count($refused)))
                ->body('<ul><li>' . implode('</li><li>', $refused) . '</li></ul>')
                ->send();
        }
    }
}
