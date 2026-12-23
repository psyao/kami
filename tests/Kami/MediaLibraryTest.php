<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Psyao\Kami\Admin\Internal\MediaResource;
use Psyao\Kami\Admin\Internal\MediaResource\ListMedia;
use Psyao\Kami\Media\Actions\DeleteMediaFolder;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Media\MediaFolder;
use Psyao\Kami\Routing\Internal\PageCache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
});

/** The Media library in the admin, at a folder's address when given, for a User holding the Role, or these Permissions under a Role of their own. */
function mediaLibrary(string | array $role = 'administrator', ?string $folder = null): Testable
{
    signInWith($role);
    Filament::setCurrentPanel('admin');

    return Livewire::withQueryParams(array_filter(['folder' => $folder]))->test(ListMedia::class);
}

function libraryFolder(string $name, ?MediaFolder $parent = null): MediaFolder
{
    return resolve(SaveMediaFolder::class)->handle(['name' => $name, 'parent' => $parent?->id]);
}

function filedMedia(?MediaFolder $folder = null, string $name = 'pixel.png', string $fixture = 'pixel.png'): Media
{
    return resolve(SaveMedia::class)->handle(uploadedFixture($fixture, $name), ['folder' => $folder?->id]);
}

it('lists Media with their name, family, size and alt text state, filtered by family', function () {
    $save = resolve(SaveMedia::class);
    $photo = $save->handle(fixture('media/Holiday Photo.JPG'), ['alt' => 'Une plage']);
    $pixel = $save->handle(fixture('media/pixel.png'));
    $brochure = $save->handle(fixture('media/brochure.pdf'));

    mediaLibrary(['kami.media.view'])
        ->assertCanSeeTableRecords([$photo, $pixel, $brochure])
        ->assertTableColumnStateSet('alt', 'Described', $photo)
        ->assertTableColumnStateSet('alt', 'Missing', $pixel)
        ->assertTableColumnStateSet('alt', 'Not needed', $brochure)
        ->filterTable('family', 'document')
        ->assertCanSeeTableRecords([$brochure])
        ->assertCanNotSeeTableRecords([$photo, $pixel]);
});

it('shows a raster image\'s thumbnail, an SVG\'s own file, and nothing for a document', function () {
    $save = resolve(SaveMedia::class);
    $photo = $save->handle(fixture('media/pixel.png'));
    $logo = $save->handle(fixture('media/logo.svg'));
    $brochure = $save->handle(fixture('media/brochure.pdf'));

    mediaLibrary(['kami.media.view'])
        ->assertTableColumnStateSet('thumbnail', MediaResource::thumbnail($photo)->url(), $photo)
        ->assertTableColumnStateSet('thumbnail', $logo->url(), $logo)
        ->assertTableColumnStateNotSet('thumbnail', $logo->url(), $brochure);
});

it('filters on missing alt text: an image, not decorative, with a blank alt text in the default Locale', function () {
    config(['kami.sites.default.locales' => ['en', 'fr']]);
    $save = resolve(SaveMedia::class);
    $missing = [
        'none' => $save->handle(fixture('media/pixel.png')),
        'blank' => $save->handle(fixture('media/pixel.png'), ['alt' => '   ']),
        'in another Locale only' => $save->handle(fixture('media/pixel.png'), ['alt' => 'Un pixel'], locale: 'fr'),
    ];
    $notMissing = [
        'described' => $save->handle(fixture('media/pixel.png'), ['alt' => 'A pixel']),
        'decorative' => $save->handle(fixture('media/pixel.png'), ['decorative' => true]),
        'a document' => $save->handle(fixture('media/brochure.pdf')),
    ];

    expect(Media::query()->missingAlt()->pluck('id')->sort()->values()->all())
        ->toBe(collect($missing)->pluck('id')->sort()->values()->all());

    mediaLibrary(['kami.media.view'])
        ->filterTable('alt_missing')
        ->assertCanSeeTableRecords($missing)
        ->assertCanNotSeeTableRecords($notMissing);
});

it('saves each file of a multiple upload and reports a refused one with its reason, generating thumbnails after the response', function () {
    mediaLibrary(['kami.media.view', 'kami.media.create'])
        ->callAction('upload', ['files' => [uploadedFixture('Holiday Photo.JPG'), uploadedFixture('script.jpg', '<evil>.jpg'), uploadedFixture('brochure.pdf')]])
        ->assertHasNoFormErrors()
        ->assertNotified(Notification::make()->danger()->persistent()->title('1 file refused')
            ->body('<ul><li><strong>&lt;evil&gt;.jpg</strong>: Files of type text/x-php are not accepted.</li></ul>'));

    $photo = Media::query()->where('name', 'holiday-photo')->sole();
    $thumbnail = MediaResource::thumbnail($photo);

    expect(Media::query()->pluck('name')->sort()->values()->all())->toBe(['brochure', 'holiday-photo'])
        ->and(Storage::disk('public')->exists($thumbnail->path()))->toBeFalse();

    app(DeferredCallbackCollection::class)->invoke();

    expect(Storage::disk('public')->exists($thumbnail->path()))->toBeTrue();
});

it('says which uploaded images are animated and will be shown still', function (string $locale, string $title, string $sentence) {
    app()->setLocale($locale);

    mediaLibrary()
        ->callAction('upload', ['files' => [uploadedFixture('animated.gif', '<b>.gif'), uploadedFixture('still.gif'), uploadedFixture('animated.webp'), uploadedFixture('brochure.pdf')]])
        ->assertNotified(Notification::make()->warning()->persistent()->title($title)
            ->body("{$sentence}<ul><li><strong>&lt;b&gt;.gif</strong></li><li><strong>animated.webp</strong></li></ul>"));

    expect(Media::query()->count())->toBe(4);
})->with([
    'en' => ['en', '2 animated images will be shown still', 'Visitors will only see the first frame.'],
    'fr' => ['fr', '2 images animées seront affichées fixes', 'Les visiteurs n’en verront que la première image.'],
]);

it('says nothing of animation when no image uploaded is animated', function () {
    mediaLibrary()->callAction('upload', ['files' => [uploadedFixture('still.gif'), uploadedFixture('pixel.png')]])
        ->assertNotNotified('1 animated image will be shown still');
});

it('says in a sentence that a type is refused, a single family accepted', function (string $locale, string $title, string $sentence) {
    app()->setLocale($locale);
    config(['kami.media.mimes' => ['image' => ['image/png']]]);

    mediaLibrary(['kami.media.view', 'kami.media.create'])
        ->callAction('upload', ['files' => [uploadedFixture('brochure.pdf')]])
        ->assertNotified(Notification::make()->danger()->persistent()->title($title)->body("<ul><li><strong>brochure.pdf</strong>: {$sentence}</li></ul>"));
})->with([
    'English' => ['en', '1 file refused', 'Files of type application/pdf are not accepted.'],
    'French' => ['fr', '1 fichier refusé', 'Les fichiers de type application/pdf ne sont pas acceptés.'],
]);

it('reports a file that fails to save for another reason without saying why, logging it', function () {
    $path = Storage::disk('local')->path('media');
    File::ensureDirectoryExists(dirname($path));
    // A file where the originals' directory should be: writing an original there fails.
    File::put($path, '');
    Exceptions::fake();

    mediaLibrary()->callAction('upload', ['files' => [uploadedFixture('pixel.png')]])
        ->assertNotified(Notification::make()->danger()->persistent()->title('1 file refused')
            ->body('<ul><li><strong>pixel.png</strong>: This file could not be saved: try again, or tell the site&#039;s administrator.</li></ul>'));

    Exceptions::assertReportedCount(1);
    expect(Media::query()->count())->toBe(0);
});

it('confirms an upload with no refusal', function () {
    mediaLibrary(['kami.media.view', 'kami.media.create'])
        ->callAction('upload', ['files' => [uploadedFixture('pixel.png')]])
        ->assertNotified('1 file uploaded.');
});

it('takes kami.media.view to open the library and kami.media.create to upload', function () {
    signInWith(['kami.entries.*.view']);
    $this->get('/admin/media')->assertForbidden();

    mediaLibrary(['kami.media.view'])->assertActionHidden('upload');
    mediaLibrary(['kami.media.view', 'kami.media.create'])->assertActionVisible('upload');
});

it('limits each file to the lowest of PHP\'s and Livewire\'s upload limits', function () {
    config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:1024']]);

    mediaLibrary()->mountAction('upload')->assertFormFieldExists('files', fn (FileUpload $field): bool => $field->getMaxSize() === 1024);

    // Without a rule of Livewire's own, PHP's limit alone.
    config(['livewire.temporary_file_upload.rules' => ['required', 'file']]);
    mediaLibrary()->mountAction('upload')->assertFormFieldExists('files', fn (FileUpload $field): bool => $field->getMaxSize() === intdiv(UploadedFile::getMaxFilesize(), 1024));
});

it('reports a thumbnail that fails to generate, keeping the upload', function () {
    Exceptions::fake();
    failingToEncode('jpg', 'png');

    mediaLibrary()->callAction('upload', ['files' => [uploadedFixture('pixel.png')]])->assertNotified('1 file uploaded.');
    app(DeferredCallbackCollection::class)->invoke();

    expect(Media::query()->count())->toBe(1);
    Exceptions::assertReportedCount(1);
    failingToEncode();
});

it('renders the library and its upload form in English and French with no raw translation key', function (string $locale) {
    config(['app.locale' => $locale]);
    resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    signInWith();

    expect((string) $this->get('/admin/media')->assertOk()->getContent())->not->toContain('kami::');

    // Filament renders an action's modal apart from the page.
    $raw = fn (?string $text): bool => $text !== null && ! str_contains($text, 'kami::');
    mediaLibrary()
        ->assertActionExists('upload', fn (Action $action): bool => $raw($action->getLabel()) && $raw($action->getModalSubmitAction()?->getLabel()))
        ->mountAction('upload')
        ->assertFormFieldExists('files', fn (FileUpload $field): bool => $raw($field->getLabel()));

    expect([trans_choice('kami::admin.media.upload.saved', 2), trans_choice('kami::admin.media.upload.refused', 1), __('kami::admin.media.upload.limits'), __('kami::admin.media.upload.failed')])
        ->each->not->toContain('kami::');
})->with(['en', 'fr']);

it('searches by name from its URL, where global search leads a User who may not edit', function () {
    $save = resolve(SaveMedia::class);
    $beach = $save->handle(uploadedFixture('pixel.png', 'vevey-beach.png'));
    $pixel = $save->handle(fixture('media/pixel.png'));

    signInWith(['kami.media.view']);
    Filament::setCurrentPanel('admin');

    Livewire::withQueryParams(['search' => 'vevey-beach'])->test(ListMedia::class)
        ->assertCanSeeTableRecords([$beach])
        ->assertCanNotSeeTableRecords([$pixel]);
});

describe('folders', function () {
    beforeEach(function () {
        $this->events = libraryFolder('Events');
        $this->spring = libraryFolder('Spring', $this->events);
        $this->brand = libraryFolder('Brand');
        $this->loose = filedMedia(name: 'loose.png');
        $this->poster = filedMedia($this->events, 'poster.png');
        $this->tulip = filedMedia($this->spring, 'tulip.png');
        $this->folderUrl = fn (MediaFolder $folder): string => MediaResource::getUrl(parameters: ['folder' => $folder->id]);
    });

    it('lists all Media by default, the own Media of an open folder, or those in no folder', function (?string $folder, array $seen, array $unseen) {
        $id = $folder === 'events' ? $this->events->id : $folder;

        mediaLibrary(['kami.media.view'], $id)
            ->assertCanSeeTableRecords(array_map(fn (string $name): Media => $this->{$name}, $seen))
            ->assertCanNotSeeTableRecords(array_map(fn (string $name): Media => $this->{$name}, $unseen));
    })->with([
        'all' => [null, ['loose', 'poster', 'tulip'], []],
        'a folder' => ['events', ['poster'], ['loose', 'tulip']],
        'no folder' => ['none', ['loose'], ['poster', 'tulip']],
    ]);

    it('links the top-level folders and the Media in no folder, then an open folder\'s path and its subfolders', function () {
        signInWith(['kami.media.view']);
        $page = fn (array $query = []): Testable => Livewire::withQueryParams($query)->test(ListMedia::class);
        Filament::setCurrentPanel('admin');
        $link = fn (MediaFolder $folder): string => 'href="' . e(($this->folderUrl)($folder)) . '"';

        $page()->assertSeeHtml([$link($this->brand), $link($this->events), 'href="' . e(MediaResource::getUrl(parameters: ['folder' => 'none'])) . '"'])
            ->assertDontSeeHtml($link($this->spring));

        $page(['folder' => $this->events->id])->assertSeeHtml($link($this->spring))->assertDontSeeHtml($link($this->brand));

        $open = $page(['folder' => $this->spring->id])->instance();
        expect($open->getBreadcrumbs())->toBe([MediaResource::getUrl() => 'Media', ($this->folderUrl)($this->events) => 'Events', 0 => 'Spring'])
            ->and($open->getTitle())->toBe('Spring');
    });

    it('answers 404 for a folder that does not exist', function (array | string $folder) {
        signInWith();

        $this->get('/admin/media?' . http_build_query(['folder' => $folder]))->assertNotFound();
    })->with(['unknown' => '01jd0000000000000000000000', 'an array' => [['x']]]);

    it('filters, searches and orders inside the open folder, and searches the whole library with none open', function () {
        $brochure = filedMedia($this->events, 'poster-text.pdf', 'brochure.pdf');
        $elsewhere = filedMedia($this->spring, 'poster-spring.png');

        mediaLibrary(['kami.media.view'], $this->events->id)
            ->assertCanSeeTableRecords([$brochure, $this->poster])
            ->searchTable('poster')
            ->assertCanSeeTableRecords([$brochure, $this->poster])
            ->assertCanNotSeeTableRecords([$elsewhere])
            ->filterTable('family', 'document')
            ->assertCanSeeTableRecords([$brochure])
            ->assertCanNotSeeTableRecords([$this->poster, $elsewhere]);

        mediaLibrary(['kami.media.view'])->searchTable('poster')->assertCanSeeTableRecords([$brochure, $this->poster, $elsewhere]);

        Media::query()->whereKey($this->poster->id)->update(['created_at' => now()->addMinute()]);
        mediaLibrary(['kami.media.view'], $this->events->id)->assertCanSeeTableRecords([$this->poster, $brochure], inOrder: true);
    });

    it('uploads into the open folder, and into none from the other views', function (?string $folder, bool $filed) {
        mediaLibrary(['kami.media.view', 'kami.media.create'], $folder === 'open' ? $this->events->id : $folder)
            ->callAction('upload', ['files' => [uploadedFixture('brochure.pdf')]])
            ->assertNotified('1 file uploaded.');

        expect(Media::query()->where('name', 'brochure')->sole()->folder_id)->toBe($filed ? $this->events->id : null);
    })->with(['a folder' => ['open', true], 'all' => [null, false], 'no folder' => ['none', false]]);

    it('refuses an upload into a folder deleted meanwhile, saying so', function () {
        $page = mediaLibrary(folder: $this->brand->id);
        resolve(DeleteMediaFolder::class)->handle($this->brand);

        $page->callAction('upload', ['files' => [uploadedFixture('brochure.pdf')]])
            ->assertNotified(Notification::make()->danger()->persistent()->title('1 file refused')
                ->body('<ul><li><strong>brochure.pdf</strong>: This folder does not exist in this Site.</li></ul>'));

        expect(Media::query()->where('name', 'brochure')->exists())->toBeFalse();
    });

    it('creates a folder in the open one, or at the top level, showing a taken name on its field', function () {
        $role = ['kami.media.view', 'kami.media.create'];
        mediaLibrary($role, $this->events->id)
            ->callAction('createFolder', ['name' => 'Spring'])
            ->assertHasFormErrors(['name'])
            ->assertMountedActionModalSee('A folder with this name already exists here.')
            ->fillForm(['name' => 'Autumn'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertSee('Autumn');
        mediaLibrary($role)->callAction('createFolder', ['name' => 'Autumn'])->assertHasNoFormErrors();

        expect(MediaFolder::query()->where('name', 'Autumn')->pluck('parent_id')->all())->toEqualCanonicalizing([$this->events->id, null]);
    });

    it('renames the open folder, showing its new name', function () {
        mediaLibrary(['kami.media.view', 'kami.media.update'], $this->events->id)
            ->mountAction('renameFolder')
            ->assertSchemaStateSet(['name' => 'Events'])
            ->fillForm(['name' => 'Brand'])
            ->callMountedAction()
            ->assertHasFormErrors(['name'])
            ->fillForm(['name' => 'Festivals'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertSeeInOrder(['Media', 'Festivals']);

        expect($this->events->fresh()?->name)->toBe('Festivals');
    });

    it('moves the open folder into another or to the top level, never offering itself or a folder inside it', function () {
        $role = ['kami.media.view', 'kami.media.update'];
        mediaLibrary($role, $this->events->id)
            ->mountAction('moveFolder')
            ->assertSchemaStateSet(['parent' => 'none'])
            ->assertFormFieldExists('parent', fn (Select $field): bool => $field->getOptionsLimit() === 1000 && $field->getOptions() === ['none' => 'Top level', $this->brand->id => 'Brand'])
            // A client sending one not offered.
            ->fillForm(['parent' => $this->spring->id])
            ->callMountedAction()
            ->assertHasFormErrors(['parent'])
            ->fillForm(['parent' => $this->brand->id])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        expect($this->events->fresh()?->parent_id)->toBe($this->brand->id);

        mediaLibrary($role, $this->spring->id)->callAction('moveFolder', ['parent' => 'none'])->assertHasNoFormErrors();
        expect($this->spring->fresh()?->parent_id)->toBeNull();

        // A name taken there shows on the only field there is.
        $namesake = libraryFolder('Spring', $this->events);
        mediaLibrary($role, $namesake->id)->callAction('moveFolder', ['parent' => 'none'])->assertHasFormErrors(['parent'])->assertMountedActionModalSee('A folder with this name already exists here.');
    });

    it('deletes the open folder when empty, back to its parent, and says why it cannot otherwise', function () {
        mediaLibrary(['kami.media.view', 'kami.media.delete'], $this->events->id)
            ->callAction('deleteFolder')
            ->assertNotified('This folder still holds Media or folders: move or delete them first.')
            ->assertNoRedirect();

        $empty = libraryFolder('Empty', $this->events);
        mediaLibrary(folder: $empty->id)->callAction('deleteFolder')->assertRedirect(($this->folderUrl)($this->events));
        mediaLibrary(folder: $this->brand->id)->callAction('deleteFolder')->assertRedirect(MediaResource::getUrl());

        expect(MediaFolder::query()->pluck('id')->all())->toEqualCanonicalizing([$this->events->id, $this->spring->id]);
    });

    it('says that the open folder is gone when it was deleted meanwhile', function (string $action, array $data, ?string $input) {
        $page = mediaLibrary(folder: $this->brand->id)->mountAction($action);
        $data === [] || $page->fillForm($data);
        resolve(DeleteMediaFolder::class)->handle($this->brand);
        $page->callMountedAction();

        $input === null
            ? $page->assertNotified('This folder does not exist in this Site.')
            : $page->assertHasFormErrors([$input])->assertMountedActionModalSee('This folder does not exist in this Site.');
    })->with([
        'rename' => ['renameFolder', ['name' => 'Festivals'], 'name'],
        'move' => ['moveFolder', ['parent' => 'none'], 'parent'],
        'delete' => ['deleteFolder', [], null],
    ]);

    it('shows the refusal when another request changes the folder during the write', function () {
        $during = function (string $read, Closure $meanwhile): void {
            $done = false;
            DB::listen(function (QueryExecuted $query) use ($read, $meanwhile, &$done): void {
                if (! $done && preg_match($read, $query->sql) === 1) {
                    $done = true;
                    $meanwhile();
                }
            });
        };

        $during('/^select .id. from .kami_media_folders/', fn () => $this->brand->newQuery()->whereKey($this->brand->id)->delete());
        mediaLibrary()
            ->selectTableRecords([$this->loose->id])
            ->mountAction(TestAction::make('move')->table()->bulk())
            ->fillForm(['folder' => $this->brand->id])
            ->callMountedAction()
            ->assertHasFormErrors(['folder'])
            ->assertMountedActionModalSee('This folder does not exist in this Site.');

        $empty = libraryFolder('Empty');
        $page = mediaLibrary(folder: $empty->id);
        $during('/^select exists.*kami_media_folders/', fn () => DB::table('kami_media')->where('id', $this->loose->id)->update(['folder_id' => $empty->id]));
        $page->callAction('deleteFolder')
            ->assertNotified('This folder still holds Media or folders: move or delete them first.')
            ->assertNoRedirect();
    });

    it('moves a selection to a folder or to none, with one new Content version', function () {
        // The test's own: parallel processes share the skeleton's storage/, and its Content version.
        $this->app->useStoragePath($storage = temporaryPath());
        $role = ['kami.media.view', 'kami.media.update'];
        $version = PageCache::version();

        mediaLibrary($role)
            ->selectTableRecords([$this->loose->id, $this->tulip->id])
            ->mountAction(TestAction::make('move')->table()->bulk())
            ->assertFormFieldExists('folder', fn (Select $field): bool => $field->getOptionsLimit() === 1000 && $field->getOptions() === ['none' => 'No folder', $this->brand->id => 'Brand', $this->events->id => 'Events', $this->spring->id => 'Events / Spring'])
            ->fillForm(['folder' => $this->brand->id])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('2 items moved.');

        expect($this->brand->media()->pluck('id')->all())->toEqualCanonicalizing([$this->loose->id, $this->tulip->id])
            ->and(PageCache::version())->not->toBe($version);

        mediaLibrary($role, $this->brand->id)
            ->selectTableRecords([$this->loose->id])
            ->callAction(TestAction::make('move')->table()->bulk(), ['folder' => 'none'])
            ->assertNotified('1 item moved.')
            ->assertCanNotSeeTableRecords([$this->loose]);

        expect($this->loose->fresh()?->folder_id)->toBeNull();

        File::deleteDirectory($storage);
    });

    it('asks where to move a selection, rather than taking it out of its folder by default', function () {
        mediaLibrary()
            ->selectTableRecords([$this->tulip->id])
            ->callAction(TestAction::make('move')->table()->bulk(), [])
            ->assertHasFormErrors(['folder' => 'required']);
    });

    it('selects up to 1,000 Media across pages', function () {
        $table = mediaLibrary()->instance()->getTable();

        expect($table->getMaxSelectableRecords())->toBe(1000)->and($table->selectsCurrentPageOnly())->toBeFalse();
    });

    it('offers each action under its own Permission only', function (array $permissions, array $offered) {
        $page = mediaLibrary(['kami.media.view', ...$permissions], $this->events->id);

        foreach (['createFolder', 'upload', 'renameFolder', 'moveFolder', 'deleteFolder'] as $action) {
            in_array($action, $offered, true) ? $page->assertActionVisible($action) : $page->assertActionHidden($action);
        }

        $move = TestAction::make('move')->table()->bulk();
        in_array('move', $offered, true) ? $page->assertActionVisible($move) : $page->assertActionHidden($move);
    })->with([
        'view' => [[], []],
        'create' => [['kami.media.create'], ['createFolder', 'upload']],
        'update' => [['kami.media.update'], ['renameFolder', 'moveFolder', 'move']],
        'delete' => [['kami.media.delete'], ['deleteFolder']],
    ]);

    it('offers no folder to change where none is open', function (?string $folder) {
        mediaLibrary(folder: $folder)->assertActionHidden('renameFolder')->assertActionHidden('moveFolder')->assertActionHidden('deleteFolder');
    })->with(['all' => null, 'no folder' => 'none']);

    it('reads the folders in the same number of queries whatever their number', function () {
        signInWith(['kami.media.view']);
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get(($this->folderUrl)($this->events))->assertOk();

            return count(DB::getQueryLog());
        };
        // The first request alone reads the User's Permissions.
        $count();
        $before = $count();

        foreach (range(1, 5) as $number) {
            libraryFolder("Folder {$number}", $this->events);
        }

        expect($count())->toBe($before);
    });

    it('renders folders in English and French with no raw translation key', function (string $locale) {
        config(['app.locale' => $locale]);
        signInWith();

        foreach ([[], ['folder' => 'none'], ['folder' => $this->events->id]] as $query) {
            expect((string) $this->get(MediaResource::getUrl(parameters: $query))->assertOk()->getContent())->not->toContain('kami::');
        }

        foreach (['createFolder', 'renameFolder', 'moveFolder', 'deleteFolder'] as $action) {
            mediaLibrary(folder: $this->events->id)->mountAction($action)->assertMountedActionModalDontSee('kami::');
        }

        mediaLibrary()->selectTableRecords([$this->loose->id])->mountAction(TestAction::make('move')->table()->bulk())->assertMountedActionModalDontSee('kami::');

        expect(array_map(fn (string $key): string => trans_choice("kami::admin.media.folders.{$key}", 0), ['created', 'renamed', 'folder_moved', 'deleted', 'moved']))->each->not->toContain('kami::');
    })->with(['en', 'fr']);
});
