<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TableSelect\Livewire\TableSelectLivewireComponent;
use Filament\Notifications\Notification;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Psyao\Kami\Admin\Internal\EntryResource\EditEntry;
use Psyao\Kami\Admin\Internal\MediaResource;
use Psyao\Kami\Admin\Internal\MediaResource\PickMedia;
use Psyao\Kami\Content\Actions\DuplicateEntry;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\ContentType;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Fields\Group;
use Psyao\Kami\Content\Fields\Media as MediaField;
use Psyao\Kami\Content\Fields\Text;
use Psyao\Kami\Content\Internal\ContentTypes;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Media\MediaFolder;
use Workbench\App\Content\Article;
use Workbench\App\Content\Page;
use Workbench\App\Content\Project;
use Workbench\App\Content\Tag;

uses(RefreshDatabase::class);

/** Media Fields only, so no table; what each test declares in `$declared`. */
final class Illustrated extends ContentType
{
    /** @var array<mixed> */
    public static array $declared = [];

    public function fields(): array
    {
        return self::$declared; // @phpstan-ignore return.type
    }
}

/** On `Project`'s table and permissions, as the panel registers it: one multiple Media Field, as each test declares it. */
final class Gallery extends ContentType
{
    public static bool $images = false;

    public static bool $required = false;

    public function handle(): string
    {
        return 'project';
    }

    public function fields(): array
    {
        $items = MediaField::make('items')->multiple();

        $items = self::$images ? $items->images() : $items;

        return [self::$required ? $items->required() : $items];
    }
}

beforeEach(function (): void {
    Storage::fake('local');
    Illustrated::$declared = [MediaField::make('cover')->images(), MediaField::make('gallery')->multiple()];
    config(['kami.types' => [Article::class, Illustrated::class]]);
});

function storedMedia(string $fixture = 'media/pixel.png'): Media
{
    return resolve(SaveMedia::class)->handle(fixture($fixture));
}

/** @param array<string, mixed> $values */
function saveIllustrated(array $values, ?Entry $entry = null): Entry
{
    return resolve(SaveEntry::class)->handle(Illustrated::class, ['title' => 'Source', 'status' => 'published', ...$values], $entry, 'fr');
}

/** @param array<string, mixed> $values */
function illustratedErrors(array $values): array
{
    try {
        saveIllustrated($values);
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

function readIllustrated(): Entry
{
    return Entry::query()->ofType('illustrated')->with('cover', 'gallery')->sole();
}

it('reads a single Field as a Media item, a multiple one as a Collection in pick order', function (): void {
    [$photo, $pixel, $brochure] = [storedMedia('media/Holiday Photo.JPG'), storedMedia(), storedMedia('media/brochure.pdf')];
    saveIllustrated(['cover' => $photo->id, 'gallery' => [$brochure->id, $photo->id, $pixel->id]]);

    $read = readIllustrated();

    expect($read->cover)->toBeInstanceOf(Media::class)
        ->and($read->cover->id)->toBe($photo->id)
        ->and($read->gallery)->toBeInstanceOf(Collection::class)
        ->and($read->gallery->pluck('id')->all())->toBe([$brochure->id, $photo->id, $pixel->id]);
});

it('reads an empty single Field as null and an empty multiple one as an empty Collection', function (): void {
    $entry = saveIllustrated(['cover' => storedMedia()->id, 'gallery' => [storedMedia()->id]]);
    saveIllustrated(['cover' => null, 'gallery' => []], $entry);

    $read = readIllustrated();

    expect($read->cover)->toBeNull()
        ->and($read->gallery)->toBeEmpty();
});

it('keeps one pick per Locale on a translatable Field, a blank Locale falling back to the default one', function (): void {
    Illustrated::$declared = [MediaField::make('cover')->translatable()];
    [$photo, $pixel] = [storedMedia('media/Holiday Photo.JPG'), storedMedia()];
    $entry = saveIllustrated(['cover' => $photo->id]);
    resolve(SaveEntry::class)->handle(Illustrated::class, ['title' => 'Source', 'status' => 'published'], $entry, 'en');

    $read = fn (string $locale) => Entry::query()->ofType('illustrated')->inLocale($locale)->with('cover')->sole();

    expect($read('en')->cover?->id)->toBe($photo->id)
        ->and($read('en')->fallbackLocale('cover'))->toBe('fr');

    resolve(SaveEntry::class)->handle(Illustrated::class, ['cover' => $pixel->id], $entry, 'en');

    expect($read('en')->cover?->id)->toBe($pixel->id)
        ->and($read('fr')->cover?->id)->toBe($photo->id);
});

it('refuses an unknown id, another Site, a document under images(), a duplicate and a second id on a single Field, on the Field', function (Closure $given): void {
    [$handle, $value] = $given();

    expect(array_keys(illustratedErrors([$handle => $value])))->toBe([$handle]);
})->with([
    'unknown' => fn () => ['cover', '01JAAAAAAAAAAAAAAAAAAAAAAA'],
    'other Site' => function () {
        $media = storedMedia();
        DB::table('kami_media')->where('id', $media->id)->update(['site' => 'other']);

        return ['gallery', [$media->id]];
    },
    'document' => fn () => ['cover', storedMedia('media/brochure.pdf')->id],
    'duplicate' => function () {
        $id = storedMedia()->id;

        return ['gallery', [$id, $id]];
    },
    'two on a single Field' => fn () => ['cover', [storedMedia()->id, storedMedia('media/Holiday Photo.JPG')->id]],
    'not an id' => fn () => ['cover', 42],
]);

it('checks existence, Site and family in one query per Field', function (): void {
    $ids = [storedMedia()->id, storedMedia('media/brochure.pdf')->id];

    DB::enableQueryLog();
    saveIllustrated(['gallery' => $ids]);

    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'kami_media'))->count())->toBe(1);
});

it('loads with the Entries in two queries, the Media items and their Translations, whatever their number', function (): void {
    [$photo, $pixel] = [storedMedia('media/Holiday Photo.JPG'), storedMedia()];
    saveIllustrated(['cover' => $photo->id, 'gallery' => [$pixel->id]]);
    saveIllustrated(['title' => 'Second', 'cover' => $pixel->id, 'gallery' => [$photo->id, $pixel->id]]);

    DB::enableQueryLog();
    $entries = Entry::query()->ofType('illustrated')->with('cover', 'gallery')->get();
    $entries->each(fn (Entry $entry) => [$entry->cover?->alt(), $entry->gallery->each(fn (Media $media) => $media->alt())]);

    // Sources, their Translations; rows; Media items, their Translations.
    expect(DB::getQueryLog())->toHaveCount(5);
});

it('throws on an unloaded read among several Entries under strict mode, and loads a single one', function (): void {
    $media = storedMedia();
    $illustrated = saveIllustrated(['cover' => $media->id]);
    saveIllustrated(['title' => 'Second']);

    // By key: an unordered first() may return the Entry without a cover on PostgreSQL (#433).
    expect(fn () => Entry::query()->ofType('illustrated')->get()->first()->cover)->toThrow(LazyLoadingViolationException::class)
        ->and(Entry::query()->ofType('illustrated')->find($illustrated->getKey())->cover?->id)->toBe($media->id);
});

it('keeps its links in a duplicate', function (): void {
    [$photo, $pixel] = [storedMedia('media/Holiday Photo.JPG'), storedMedia()];
    $entry = saveIllustrated(['cover' => $photo->id, 'gallery' => [$pixel->id, $photo->id]]);

    $copy = resolve(DuplicateEntry::class)->handle($entry);
    $read = Entry::query()->withUnpublished()->with('cover', 'gallery')->findOrFail($copy->id);

    expect($read->cover?->id)->toBe($photo->id)
        ->and($read->gallery->pluck('id')->all())->toBe([$pixel->id, $photo->id]);
});

it('refuses what a Media Field cannot honour, at first read', function (Closure $fields, string $message): void {
    Illustrated::$declared = $fields();

    expect(fn () => resolve(ContentTypes::class)->all())->toThrow(InvalidArgumentException::class, $message);
})->with([
    'filterable' => [fn () => [MediaField::make('cover')->filterable()], 'the Media Field "cover" cannot be filterable'],
    'default' => [fn () => [MediaField::make('cover')->default('x')], 'cannot take a default'],
    'in a Group' => [fn () => [Group::make('rows', [MediaField::make('cover')])], 'cannot hold the Media Field "cover"'],
    'as a target' => [fn () => [MediaField::make('cover'), Text::make('note')->visibleWhenFilled('cover')], 'according to the Media Field "cover"'],
]);

it('keeps a Media item an Entry links, through an indexed foreign key', function (): void {
    $media = storedMedia();
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Source', 'author' => 'Ada'], locale: 'fr');
    DB::table('kami_references')->insert(['id' => (string) str()->ulid(), 'source_entry_id' => $entry->id, 'field' => 'cover', 'target_media_id' => $media->id, 'position' => 0]);

    // In a savepoint: a refused statement aborts PostgreSQL's whole transaction otherwise.
    expect(fn () => DB::transaction(fn () => $media->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('kami_references')->insert(['id' => (string) str()->ulid(), 'source_entry_id' => $entry->id, 'field' => 'cover', 'target_media_id' => (string) str()->ulid(), 'position' => 1])))->toThrow(QueryException::class)
        ->and(collect(Schema::getIndexes('kami_references'))->pluck('columns')->contains(['target_media_id']))->toBeTrue();

    // The source's deletion still takes its References along.
    DB::table('kami_paths')->delete();
    Entry::query()->withUnpublished()->findOrFail($entry->id)->forceDelete();
    expect(DB::table('kami_references')->count())->toBe(0);
});

describe('picker', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        config(['kami.types' => [Article::class, Page::class, Tag::class, Project::class]]);
        $this->project = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami'], locale: 'fr');
    });

    /** The Project's edit page, for a User holding these Permissions, or the administrator. */
    function illustratedProject(string | array $role = 'administrator'): Testable
    {
        return entriesPage(EditEntry::class, $role, ['record' => test()->project->id], 'project');
    }

    function pickerUpload(string $field): TestAction
    {
        return TestAction::make('createOption')->schemaComponent($field, 'form');
    }

    it('saves a single pick and a multiple one in the order given, and fills them back so', function (): void {
        [$photo, $pixel] = [storedMedia('media/Holiday Photo.JPG'), storedMedia()];

        illustratedProject()->set('data.cover', $photo->id)->set('data.gallery', [$pixel->id, $photo->id])->call('save')->assertHasNoErrors();

        expect(illustratedProject()->get('data.cover'))->toBe($photo->id)
            ->and(illustratedProject()->get('data.gallery'))->toBe([$pixel->id, $photo->id]);

        illustratedProject()->set('data.gallery', [$photo->id, $pixel->id])->call('save')->assertHasNoErrors();

        expect(illustratedProject()->get('data.gallery'))->toBe([$photo->id, $pixel->id]);
    });

    it('shows a document picked for images as an error on the picker', function (): void {
        illustratedProject()->set('data.cover', storedMedia('media/brochure.pdf')->id)->call('save')->assertHasErrors(['data.cover']);
    });

    it('searches the Site\'s Media by name and alt text, images only under images(), and labels them with their thumbnail and name', function (): void {
        $photo = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'), ['alt' => 'Une plage au soleil']);
        storedMedia('media/brochure.pdf');
        $elsewhere = storedMedia();
        DB::table('kami_media')->where('id', $elsewhere->id)->update(['site' => 'other']);

        $form = illustratedProject()->instance()->getSchema('form');
        $cover = $form->getComponent('cover');

        expect(array_keys($cover->getSearchResults('plage')))->toBe([$photo->id])
            ->and(array_keys($cover->getSearchResults('holiday')))->toBe([$photo->id])
            ->and($cover->getSearchResults('brochure'))->toBe([])
            ->and($cover->getSearchResults('pixel'))->toBe([])
            ->and($cover->getSearchResults('plage')[$photo->id])->toContain(MediaResource::thumbnail($photo)->url(), 'holiday-photo');
    });

    it('says in a sentence that an upload for images takes nothing else', function (string $locale, string $sentence): void {
        app()->setLocale($locale);

        illustratedProject()
            ->callAction(pickerUpload('cover'), ['file' => uploadedFixture('brochure.pdf')])
            ->assertHasActionErrors(['file' => $sentence]);
    })->with([
        'English' => ['en', 'This field takes images only.'],
        'French' => ['fr', 'Ce champ n’accepte que des images.'],
    ]);

    it('labels a document with an icon, on a Field that takes documents', function (): void {
        $brochure = storedMedia('media/brochure.pdf');
        $label = MediaResource::picker(MediaField::make('file'))->getSearchResults('brochure')[$brochure->id];

        expect($label)->toContain('<svg', 'brochure')->not->toContain('<img');
    });

    it('labels an SVG with its own file', function (): void {
        $logo = resolve(SaveMedia::class)->handle(fixture('media/logo.svg'));

        expect(illustratedProject()->instance()->getSchema('form')->getComponent('cover')->getSearchResults('logo')[$logo->id])
            ->toContain('<img src="' . e($logo->url()) . '"');
    });

    /** What the cover's picker offers for this search, as text, in its order. */
    function pickerOptions(string $search = 'pixel'): array
    {
        return array_map(strip_tags(...), array_values(illustratedProject()->instance()->getSchema('form')->getComponent('cover')->getSearchResults($search)));
    }

    it('shows each item\'s folder, size and upload date under its name, "No folder" only once the Site has one', function (): void {
        $this->travelTo('2026-12-03 13:05:09');
        $pixel = storedMedia();
        DB::table('kami_media')->where('id', $pixel->id)->update(['size' => 1_258_291]);

        expect(pickerOptions())->toBe(['pixel, 1.2 MB · Dec 3, 2026']);

        $events = resolve(SaveMediaFolder::class)->handle(['name' => 'Events']);
        $spring = resolve(SaveMediaFolder::class)->handle(['name' => 'Spring', 'parent' => $events->id]);

        expect(pickerOptions())->toBe(['pixel, No folder · 1.2 MB · Dec 3, 2026']);

        resolve(SaveMedia::class)->handle(null, ['folder' => $spring->id], $pixel);

        expect(pickerOptions())->toBe(['pixel, Events / Spring · 1.2 MB · Dec 3, 2026']);
    });

    it('dates an item in the Site\'s time zone and the admin\'s language', function (): void {
        // Already the 4th in the Workbench Site's zone, Europe/Zurich.
        $this->travelTo('2026-12-03 23:30:00');
        DB::table('kami_media')->where('id', storedMedia()->id)->update(['size' => 1024]);
        app()->setLocale('fr');

        expect(pickerOptions())->toBe(['pixel, 1.0 KB · 4 déc. 2026']);
    });

    it('adds the time to options that would read the same, and the end of the id to those of the same second', function (): void {
        foreach (['2026-12-02 09:00:00', '2026-12-03 13:05:09', '2026-12-03 15:00:00', '2026-12-03 15:00:00'] as $moment) {
            $this->travelTo($moment);
            $ids[] = storedMedia()->id;
        }

        DB::table('kami_media')->update(['size' => 1024]);
        $ends = array_map(fn (string $id): string => strtoupper(substr($id, -4)), $ids);

        expect(pickerOptions())->toBe([
            'pixel, 1.0 KB · Dec 2, 2026',
            'pixel, 1.0 KB · Dec 3, 2026 2:05:09 PM',
            "pixel, 1.0 KB · Dec 3, 2026 4:00:00 PM · …{$ends[2]}",
            "pixel, 1.0 KB · Dec 3, 2026 4:00:00 PM · …{$ends[3]}",
        ]);
    });

    it('always shows the time of the item already picked', function (): void {
        $this->travelTo('2026-12-03 13:05:09');
        $pixel = storedMedia();
        DB::table('kami_media')->update(['size' => 1024]);

        $label = illustratedProject()->set('data.cover', $pixel->id)->instance()->getSchema('form')->getComponent('cover')->getOptionLabel();

        expect(strip_tags((string) $label))->toBe('pixel, 1.0 KB · Dec 3, 2026 2:05:09 PM');
    });

    it('reads its options in three queries, the Media, their Translations and the folders, whatever their number', function (int $items): void {
        for ($item = 0; $item < $items; $item++) {
            resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => resolve(SaveMediaFolder::class)->handle(['name' => "Folder {$item}"])->id]);
        }

        $picker = MediaResource::picker(MediaField::make('file'));
        $this->expectsDatabaseQueryCount(3);

        expect($picker->getSearchResults('pixel'))->toHaveCount($items);
    })->with([1, 6]);

    it('escapes a folder\'s name in its label', function (): void {
        $folder = resolve(SaveMediaFolder::class)->handle(['name' => '<b>bold</b>']);
        resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $folder->id]);

        $labels = MediaResource::picker(MediaField::make('file'))->getSearchResults('pixel');

        expect(implode('', $labels))->toContain('&lt;b&gt;bold&lt;/b&gt;')->not->toContain('<b>');
    });

    it('escapes a name in its label', function (): void {
        $media = storedMedia();
        DB::table('kami_media')->where('id', $media->id)->update(['name' => '<b>bold</b>']);

        expect(illustratedProject()->instance()->getSchema('form')->getComponent('cover')->getSearchResults('bold')[$media->id])
            ->toContain('&lt;b&gt;bold&lt;/b&gt;')->not->toContain('<b>');
    });

    it('uploads a file from the picker through SaveMedia and picks it, its thumbnail after the response', function (): void {
        $page = illustratedProject()
            ->callAction(pickerUpload('cover'), ['file' => UploadedFile::fake()->createWithContent('Holiday Photo.JPG', (string) file_get_contents(fixture('media/Holiday Photo.JPG')))])
            ->assertHasNoErrors();

        $media = Media::query()->sole();

        expect($page->get('data.cover'))->toBe($media->id)
            ->and($media->name)->toBe('holiday-photo');

        app(DeferredCallbackCollection::class)->invoke();
        expect(Storage::disk('public')->exists(MediaResource::thumbnail($media)->path()))->toBeTrue();
    });

    it('says that an animated image uploaded from the picker will be shown still', function (): void {
        illustratedProject()
            ->callAction(pickerUpload('cover'), ['file' => uploadedFixture('animated.gif')])
            ->assertHasNoErrors()
            ->assertNotified(Notification::make()->warning()->persistent()->title('1 animated image will be shown still')
                ->body('Visitors will only see the first frame.<ul><li><strong>animated.gif</strong></li></ul>'));
    });

    it('shows a refused upload as an error on the file', function (): void {
        illustratedProject()
            ->callAction(pickerUpload('cover'), ['file' => UploadedFile::fake()->createWithContent('script.jpg', (string) file_get_contents(fixture('media/script.jpg')))])
            ->assertHasErrors();

        expect(Media::query()->exists())->toBeFalse();
    });

    it('takes kami.media.create to upload from the picker', function (): void {
        illustratedProject(['kami.entries.project.view', 'kami.entries.project.update'])->assertActionHidden(pickerUpload('cover'));
        illustratedProject(['kami.entries.project.view', 'kami.entries.project.update', 'kami.media.create'])->assertActionVisible(pickerUpload('cover'));
    });
});

describe('grid', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Gallery::$images = false;
        Gallery::$required = false;
        config(['kami.types' => [Gallery::class]]);
    });

    /** An Entry's edit page whose `items` Field holds these Media, for a User holding these Permissions, or the administrator. */
    function galleryPage(array $media = [], string | array $role = 'administrator'): Testable
    {
        $entry = resolve(SaveEntry::class)->handle(Gallery::class, ['title' => 'Kami', 'slug' => uniqid(), 'items' => array_column($media, 'id')], locale: 'fr');

        return entriesPage(EditEntry::class, $role, ['record' => $entry->id], 'project');
    }

    function gridAction(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('items', 'form');
    }

    /** A stored fixture under a name and an age of its own, to tell items apart and order them. */
    function namedMedia(string $name, int $minutesAgo = 0, string $fixture = 'media/pixel.png'): Media
    {
        $media = storedMedia($fixture);
        DB::table('kami_media')->where('id', $media->id)->update(['name' => $name, 'created_at' => now()->subMinutes($minutesAgo)]);

        return $media->refresh();
    }

    /** The modal's table, on a Field holding these Media. */
    function libraryTable(array $taken = [], bool $images = false): Testable
    {
        signInWith('administrator');
        Filament::setCurrentPanel('admin');

        return Livewire::test(TableSelectLivewireComponent::class, ['tableConfiguration' => base64_encode(PickMedia::class), 'tableArguments' => ['held' => array_column($taken, 'id'), 'images' => $images], 'state' => []]);
    }

    it('shows the stored items with their thumbnail and escaped name, a document without one, in one query', function (): void {
        $photo = namedMedia('<b>plage</b>');
        $brochure = namedMedia('brochure', fixture: 'media/brochure.pdf');
        $grid = galleryPage([$brochure, $photo])->assertSet('data.items', [$brochure->id, $photo->id])->assertDontSeeHtml('<b>plage</b>')
            ->instance()->getSchema('form')->getComponent('items');

        $this->expectsDatabaseQueryCount(1);

        expect($grid->items())->toEqual([
            $photo->id => ['name' => '<b>plage</b>', 'url' => MediaResource::thumbnail($photo)->url()],
            $brochure->id => ['name' => 'brochure', 'url' => null],
        ]);
    });

    it('adds the items ticked after those it holds, newest first as listed, never twice', function (): void {
        [$old, $new, $held] = [namedMedia('old', 3), namedMedia('new', 1), namedMedia('held', 2)];

        $page = galleryPage([$held])->callAction(gridAction('add'), ['selection' => [$old->id, $held->id, $new->id]])->assertHasNoErrors();

        expect($page->get('data.items'))->toBe([$held->id, $new->id, $old->id]);

        $page->call('save')->assertHasNoErrors();
        expect(Entry::query()->withUnpublished()->with('items')->sole()->items->pluck('name')->all())->toBe(['held', 'new', 'old']);
    });

    it('adds nothing the modal does not list: another Site\'s item, or a document under images()', function (): void {
        Gallery::$images = true;
        $elsewhere = namedMedia('elsewhere');
        DB::table('kami_media')->where('id', $elsewhere->id)->update(['site' => 'other']);

        $page = galleryPage()->callAction(gridAction('add'), ['selection' => [$elsewhere->id, storedMedia('media/brochure.pdf')->id, 'forged']]);

        expect($page->get('data.items'))->toBe([]);
    });

    it('lists the library newest first, searched by name and alt text, marking the items held', function (): void {
        $old = namedMedia('old', 2);
        $beach = namedMedia('beach', 1);
        resolve(SaveMedia::class)->handle(null, ['alt' => 'Une plage au soleil'], $beach);
        $brochure = namedMedia('brochure', fixture: 'media/brochure.pdf');

        $table = libraryTable([$old])
            ->assertCanSeeTableRecords([$brochure, $beach, $old], inOrder: true)
            ->assertTableColumnStateSet('held', 'Already added', $old)
            ->assertTableColumnStateSet('held', null, $beach);

        expect($table->instance()->getTable()->isRecordSelectable($old))->toBeFalse()
            ->and($table->instance()->getTable()->isRecordSelectable($beach))->toBeTrue();

        $table->searchTable('plage')->assertCanSeeTableRecords([$beach])->assertCanNotSeeTableRecords([$old, $brochure])
            ->searchTable('broch')->assertCanSeeTableRecords([$brochure])->assertCanNotSeeTableRecords([$old, $beach]);
        libraryTable(images: true)->assertCanNotSeeTableRecords([$brochure])->assertCanSeeTableRecords([$old, $beach]);
    });

    it('loads the items of one page only, however large the library', function (): void {
        foreach (range(1, 12) as $n) {
            $media = namedMedia("item-{$n}", $n);
        }

        $loaded = 0;
        Event::listen('eloquent.retrieved: ' . Media::class, function () use (&$loaded): void {
            $loaded++;
        });
        libraryTable([$media])->assertCountTableRecords(12);

        expect($loaded)->toBe(10);
    });

    it('browses folders: an open one lists its own items, with the way back up and its subfolders', function (): void {
        $folder = fn (string $name, ?MediaFolder $parent = null): MediaFolder => resolve(SaveMediaFolder::class)->handle(['name' => $name, 'parent' => $parent?->id]);
        $events = $folder('<b>Events</b>');
        $spring = $folder('Spring', $events);
        [$loose, $poster, $tulip] = [namedMedia('loose'), namedMedia('poster'), namedMedia('tulip')];
        DB::table('kami_media')->where('id', $poster->id)->update(['folder_id' => $events->id]);
        DB::table('kami_media')->where('id', $tulip->id)->update(['folder_id' => $spring->id]);

        $table = libraryTable()->assertCanSeeTableRecords([$loose, $poster, $tulip])->assertSee(['<b>Events</b>', 'No folder'])->assertDontSeeHtml(['<b>Events</b>', "open('{$spring->id}')"])
            ->set('tableFilters.folder.value', $events->id)->assertCanSeeTableRecords([$poster])->assertCanNotSeeTableRecords([$loose, $tulip])->assertSeeHtml("open('{$spring->id}')")
            ->set('tableFilters.folder.value', $spring->id)->assertCanSeeTableRecords([$tulip])->assertCanNotSeeTableRecords([$loose, $poster])->assertSeeHtml("open('{$events->id}')");

        // Resetting the filters, or removing them all, leaves the folder open.
        $table->filterTable('alt_missing')->call('resetTableFiltersForm')->assertCanSeeTableRecords([$tulip])->assertCanNotSeeTableRecords([$loose, $poster])
            ->call('removeTableFilters')->assertCanNotSeeTableRecords([$loose, $poster])
            ->set('tableFilters.folder.value', 'none')->assertCanSeeTableRecords([$loose])->assertCanNotSeeTableRecords([$poster, $tulip])
            ->set('tableFilters.folder.value', '')->assertCanSeeTableRecords([$loose, $poster, $tulip]);
    });

    it('says an open folder is gone once deleted, and keeps the way back', function (): void {
        $events = resolve(SaveMediaFolder::class)->handle(['name' => 'Events']);
        resolve(SaveMediaFolder::class)->handle(['name' => 'Brand']);
        $table = libraryTable()->set('tableFilters.folder.value', $events->id);
        DB::table('kami_media_folders')->where('id', $events->id)->delete();

        $table->searchTable('photo')->assertSee('This folder does not exist in this Site.')->assertSeeHtml('x-on:click="open(\'\')"');
    });

    it('speaks French, the modal included', function (): void {
        app()->setLocale('fr');
        $photo = namedMedia('photo');
        resolve(SaveMediaFolder::class)->handle(['name' => 'Events']);

        galleryPage([$photo])->assertSee(['Trier par nom', 'Retirer de ce champ', 'Annuler'])->assertDontSee('kami::');
        libraryTable([$photo])->assertSee(['Tout ajouter', 'Déjà ajouté', 'Sans dossier'])->assertDontSee('kami::');
    });

    it('offers the library\'s filters, the type\'s only where documents can be picked', function (): void {
        $photo = namedMedia('photo');
        $described = resolve(SaveMedia::class)->handle(null, ['alt' => 'Une plage'], namedMedia('described'));
        $brochure = namedMedia('brochure', fixture: 'media/brochure.pdf');

        libraryTable()->filterTable('alt_missing')->assertCanSeeTableRecords([$photo])->assertCanNotSeeTableRecords([$described, $brochure])
            ->removeTableFilters()->filterTable('family', 'document')->assertCanSeeTableRecords([$brochure])->assertCanNotSeeTableRecords([$photo, $described]);
        libraryTable(images: true)->assertTableFilterHidden('family')->assertTableFilterVisible('alt_missing');
    });

    it('shows each item\'s folder, size and upload date, telling two alike apart, in as many queries for ten as for one', function (): void {
        $this->travelTo('2026-12-03 10:00:00');
        resolve(SaveMediaFolder::class)->handle(['name' => 'Events']);
        namedMedia('photo');
        $queries = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            libraryTable()->assertSee('No folder · 93.0 B · Dec 3, 2026');

            return count(DB::getQueryLog());
        };
        $one = $queries();

        foreach (range(1, 9) as $n) {
            namedMedia('photo', $n);
        }

        expect($queries())->toBe($one)
            // The tree, for the links and for the lines.
            ->and(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'kami_media_folders')))->toHaveCount(2);
        libraryTable()->assertSee(['10:59:00 AM', '10:58:00 AM']);
    });

    it('gives Add all what the open folder and the filters show, every page of it, without the items held nor a model loaded', function (): void {
        $events = resolve(SaveMediaFolder::class)->handle(['name' => 'Events']);
        $filed = array_map(fn (int $n): Media => namedMedia("photo-{$n}", $n), range(1, 12));
        $outside = namedMedia('photo-13');
        $brochure = namedMedia('brochure', fixture: 'media/brochure.pdf');
        DB::table('kami_media')->whereNot('id', $outside->id)->update(['folder_id' => $events->id]);

        $table = libraryTable([$filed[0]])->set('tableFilters.folder.value', $events->id)->filterTable('family', 'image');
        $loaded = 0;
        Event::listen('eloquent.retrieved: ' . Media::class, function () use (&$loaded): void {
            $loaded++;
        });

        expect($table->instance()->getAllSelectableTableRecordKeys())->toEqualCanonicalizing(array_column(array_slice($filed, 1), 'id'))
            ->and($loaded)->toBe(0);
    });

    it('adds none of more than 1,000 items at once', function (): void {
        $page = galleryPage()->callAction(gridAction('add'), ['selection' => [namedMedia('photo')->id, ...array_map(strval(...), range(1, 1000))]])->assertHasActionErrors(['selection']);

        expect($page->get('data.items'))->toBe([]);
    });

    it('opens the form in as many queries for hundreds of items as for two', function (): void {
        $row = (array) DB::table('kami_media')->where('id', namedMedia('photo')->id)->first();
        $rows = array_map(fn (int $n): array => [...$row, 'id' => (string) Str::ulid(), 'name' => "photo-{$n}"], range(1, 718));
        array_map(DB::table('kami_media')->insert(...), array_chunk($rows, 50));
        $queries = function (int $count) use ($rows): int {
            $entry = resolve(SaveEntry::class)->handle(Gallery::class, ['title' => 'Kami', 'slug' => "of-{$count}", 'items' => array_column(array_slice($rows, 0, $count), 'id')], locale: 'fr');
            DB::enableQueryLog();
            DB::flushQueryLog();
            expect(entriesPage(EditEntry::class, 'administrator', ['record' => $entry->id], 'project')->get('data.items'))->toHaveCount($count);

            return count(DB::getQueryLog());
        };

        // The first page of a process boots more than the next.
        $queries(1);
        expect($queries(718))->toBe($queries(2));
    });

    it('uploads several files and adds them, listing those refused with their reason', function (): void {
        $held = namedMedia('held');

        $page = galleryPage([$held])
            ->callAction(gridAction('upload'), ['files' => [uploadedFixture('brochure.pdf'), uploadedFixture('script.jpg'), uploadedFixture('pixel.png')]])
            ->assertHasNoErrors()
            ->assertNotified(Notification::make()->danger()->persistent()->title('1 file refused')
                ->body('<ul><li><strong>script.jpg</strong>: Files of type text/x-php are not accepted.</li></ul>'));

        expect($page->get('data.items'))->toBe([$held->id, ...array_map(fn (string $name): string => Media::query()->where('name', $name)->sole()->id, ['brochure', 'pixel'])]);
    });

    it('says that an animated image uploaded from the grid will be shown still', function (): void {
        galleryPage()->callAction(gridAction('upload'), ['files' => [uploadedFixture('animated.gif'), uploadedFixture('pixel.png')]])
            ->assertHasNoErrors()
            ->assertNotified(Notification::make()->warning()->persistent()->title('1 animated image will be shown still')
                ->body('Visitors will only see the first frame.<ul><li><strong>animated.gif</strong></li></ul>'));
    });

    it('refuses a document under images(), leaving nothing of it in the library', function (): void {
        Gallery::$images = true;

        $page = galleryPage()->callAction(gridAction('upload'), ['files' => [uploadedFixture('brochure.pdf', 'photo.png'), uploadedFixture('pixel.png'), uploadedFixture('logo.svg')]])
            ->assertNotified(Notification::make()->danger()->persistent()->title('1 file refused')
                ->body('<ul><li><strong>photo.png</strong>: This field takes images only.</li></ul>'));

        expect(Media::query()->orderBy('name')->pluck('name')->all())->toBe(['logo', 'pixel'])
            ->and($page->get('data.items'))->toHaveCount(2)
            ->and(Storage::disk('local')->allFiles('media'))->toHaveCount(2);
    });

    it('takes kami.media.create to upload, not to add', function (): void {
        $permissions = ['kami.entries.project.view', 'kami.entries.project.update'];

        galleryPage(role: $permissions)->assertActionHidden(gridAction('upload'))->assertActionVisible(gridAction('add'));
        galleryPage(role: [...$permissions, 'kami.media.create'])->assertActionVisible(gridAction('upload'));
    });

    it('shows a validation error on the grid, and says a required Field is', function (): void {
        Gallery::$required = true;
        $page = galleryPage()->callAction(TestAction::make('publish')->schemaComponent('form-actions', 'content'))->assertHasErrors(['data.items']);
        $grid = $page->instance()->getSchema('form')->getComponent('items');

        expect($grid->isMarkedAsRequired())->toBeTrue()
            ->and($page->html())->toContain('aria-describedby="' . $grid->getId() . '-error"', 'id="' . $grid->getId() . '-error"');
    });

    it('shows a locked Field\'s items and offers no change', function (): void {
        $entry = resolve(SaveEntry::class)->handle(Gallery::class, ['title' => 'Kami', 'items' => [namedMedia('photo')->id], 'status' => 'published'], locale: 'fr');

        entriesPage(EditEntry::class, ['kami.entries.project.view', 'kami.entries.project.create', 'kami.entries.project.update', 'kami.media.create'], ['record' => $entry->id, 'locale' => 'en'], 'project')
            ->assertFormFieldDisabled('items')
            ->assertSee('photo')
            ->assertDontSee('Add from the library')
            ->assertDontSeeHtml('data-control');
    });
});
