<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TableSelect\Livewire\TableSelectLivewireComponent;
use Filament\Livewire\GlobalSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Psyao\Kami\Admin\Internal\EntryResource\EditEntry;
use Psyao\Kami\Admin\Internal\MediaResource\ListMedia;
use Psyao\Kami\Admin\Internal\MediaResource\PickMedia;
use Psyao\Kami\Audit\Internal\AuditEvent;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Internal\ContentModelDrift;
use Psyao\Kami\Content\Internal\ContentTypes;
use Psyao\Kami\Content\Internal\ReorderEntries;
use Psyao\Kami\Facades\Kami;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\ImagePreset;
use Psyao\Kami\Media\Internal\ImageFormats;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Routing\Internal\Path;
use Psyao\Kami\Routing\Internal\SyncPaths;
use Psyao\Kami\Seo\Internal\Sitemap;
use Psyao\Kami\Tests\Volume\Dataset;
use Workbench\App\Content\Article;
use Workbench\App\Content\Project;
use Workbench\App\Content\Tag;
use Workbench\App\Models\User;

/**
 * The query counts at the small size, measured before the dataset grows.
 *
 * @return array{page: int, gallery: int, archives: list<int>}|null
 */
function smallDatasetQueries(?array $set = null): ?array
{
    static $counts = null;

    return $counts = $set ?? $counts;
}

/** Runs and reports its duration and peak memory: the suite's numbers are read from the job's log. */
function measure(string $what, Closure $run): mixed
{
    memory_reset_peak_usage();
    $start = microtime(true);
    $result = $run();
    fwrite(STDERR, sprintf("\n[volume] %-44s %8.3f s %6d MB", $what, microtime(true) - $start, memory_get_peak_usage(true) / 1048576));

    return $result;
}

function pageQueries(): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get('/project/project-30')->assertOk()->assertSee('Tag 1');
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

/** `measure()`, within half of Infomaniak's web `max_execution_time` and `memory_limit`: a runner is no shared host. */
function measureWithinLimits(string $what, Closure $run): mixed
{
    $start = microtime(true);
    $result = measure($what, $run);

    expect(microtime(true) - $start)->toBeLessThan(30)
        ->and(memory_get_peak_usage(true))->toBeLessThan(320 * 1024 * 1024);

    return $result;
}

/** The query count of the page of 718 pictures. */
function galleryQueries(): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = measureWithinLimits('GET /project/gallery, 718 pictures', fn () => test()->get('/project/gallery')->assertOk()->getContent());
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect(substr_count($page, '<img'))->toBe(718);

    return $count;
}

/**
 * Workbench's Article Archive, Tag 1's Term Archive, its Tag given an address for the test (a Term Archive needs a routable Taxonomy), then the Site's Feed and Article's in English.
 *
 * @return list<int>
 */
function archiveQueries(): array
{
    (fn () => $this->routable = true)->call(resolve(ContentTypes::class)->find(Tag::class));
    View::addLocation(dirname(__DIR__) . '/Fixtures/archive');
    // Tag 1's address in both Locales, as `SaveEntry` would store it for a routable Tag, gone afterwards: `SyncPaths` would delete it.
    $tag = DB::table('kami_translations')->where('title', 'Tag 1')->value('entry_id');
    DB::table('kami_translations')->where('entry_id', $tag)->update(['slug' => 'tag-1']);
    DB::table('kami_paths')->insert(array_map(fn (string $locale): array => ['id' => (string) Str::ulid(), 'site' => 'default', 'locale' => $locale, 'path' => 'tag/tag-1', 'entry_id' => $tag, 'status' => 200], ['fr', 'en']));
    $counts = [];

    try {
        foreach (['/articles' => 'Article', '/tag/tag-1' => 'Project', '/feed' => 'Article', '/en/articles/feed' => 'Article'] as $uri => $listed) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            measure("GET {$uri}", fn () => test()->get($uri)->assertOk()->assertSee($listed));
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }
    } finally {
        DB::table('kami_paths')->where('entry_id', $tag)->delete();
        DB::table('kami_translations')->where('entry_id', $tag)->update(['slug' => null]);
    }

    return $counts;
}

/** The engine's plan of a query, on one line. */
function plan(Builder $query): string
{
    return explain($query->toBase()->toSql(), $query->toBase()->getBindings());
}

function explain(string $sql, array $bindings): string
{
    $explain = DB::getDriverName() === 'sqlite' ? 'explain query plan ' : 'explain ';

    // Without the indexes MySQL and MariaDB only considered: a plan names the one it uses.
    return collect(DB::select($explain . $sql, $bindings))->map(fn (object $row): string => (string) json_encode(array_diff_key((array) $row, ['possible_keys' => null])))->implode(' | ');
}

/** The plan of the one query the library sends for its rows, in the open folder when one is, beside one each for the folders, the count and the Translations. */
function libraryPlan(string $what, ?string $folder = null): string
{
    // In the query string, as `mount()` reads it.
    $library = Livewire::withQueryParams(array_filter(['folder' => $folder]));
    $listed = $folder === null ? Media::query()->count() : Dataset::GALLERY;
    DB::flushQueryLog();
    DB::enableQueryLog();
    measureWithinLimits($what, fn () => $library->test(ListMedia::class)->assertCountTableRecords($listed));
    DB::disableQueryLog();
    $queries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'kami_media'));
    expect($queries)->toHaveCount(4);
    $listing = $queries->sole(fn (array $query): bool => preg_match('/from .kami_media. .*order by .created_at. desc/', $query['query']) === 1);

    return explain($listing['query'], $listing['bindings']);
}

function galleryFolder(): string
{
    return DB::table('kami_media_folders')->where('name', 'Gallery')->value('id');
}

/** The Entry of 718 pictures. */
function galleryEntry(): Entry
{
    return Entry::query()->ofType(Project::class)->inLocale('fr')->whereSlug('gallery')->sole();
}

/** @return list<string> The ids of its pictures, in the order it shows them. */
function galleryIds(): array
{
    return galleryEntry()->gallery->modelKeys();
}

/** A public disk on which every file asked for exists and each directory of `media/` holds one stale file, so no test writes 50,000. */
function stubPublicDisk(array $ids): FilesystemAdapter
{
    // Its root is never created: nothing is written.
    $adapter = new LocalFilesystemAdapter($root = temporaryPath(), lazyRootCreation: true);
    $disk = new class(new Flysystem($adapter), $adapter, ['root' => $root]) extends FilesystemAdapter
    {
        /** @var array<string, true> */
        public array $stale = [];

        public function exists($path): bool
        {
            return true;
        }

        public function directories($directory = null, $recursive = false): array
        {
            return $directory === 'media' ? array_keys($this->stale) : [];
        }

        public function allFiles($directory = null): array
        {
            return isset($this->stale[$directory]) ? ["{$directory}/former.jpg"] : [];
        }

        public function delete($paths): bool
        {
            unset($this->stale[dirname($paths)]);

            return true;
        }
    };
    $disk->stale = array_fill_keys(array_map(fn (string $id): string => "media/{$id}", $ids), true);
    Storage::set('public', $disk);

    return $disk;
}

beforeEach(function () {
    Kami::routes();

    if (smallDatasetQueries() === null) {
        Artisan::call('migrate:fresh');
        $dataset = new Dataset;
        $dataset->fill(120);
        $dataset->fillMedia(Dataset::GALLERY);
        $pictures = Media::query()->where('folder_id', galleryFolder())->orderBy('id')->limit(718)->pluck('id')->all();
        resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Gallery', 'slug' => 'gallery', 'status' => 'published', 'gallery' => $pictures], locale: 'fr');
        smallDatasetQueries(['page' => pageQueries(), 'gallery' => galleryQueries(), 'archives' => archiveQueries()]);
        measure('Generate 30,000 Entries', fn () => $dataset->fill(Dataset::ENTRIES));
        measure('Generate 50,000 Media', fn () => $dataset->fillMedia(Dataset::MEDIA));

        // Statistics as a site that has been running has them. PostgreSQL's arrive with autovacuum, some time later. MySQL and
        // MariaDB recalculate theirs in the background at a moment the suite cannot predict: one taken halfway through the
        // inserts made MySQL read every Translation for each Entry's visibility check, 24 s for 2,000 Entries (#222).
        match (DB::getDriverName()) {
            'pgsql' => DB::statement('analyze'),
            'mysql', 'mariadb' => DB::statement('analyze table kami_entries, kami_translations, kami_paths, kami_references, kami_type_project, kami_type_article, kami_media, kami_media_translations, kami_media_folders'),
            default => null,
        };
    }
});

it('holds Entries and Media in two Locales, with relations and nested folders', function () {
    expect(DB::table('kami_entries')->count())->toBeGreaterThanOrEqual(Dataset::ENTRIES)
        ->and(DB::table('kami_translations')->where('locale', 'en')->count())->toBeGreaterThan(29_000)
        ->and(DB::table('kami_references')->count())->toBeGreaterThan(100_000)
        ->and(DB::table('kami_media')->count())->toBeGreaterThanOrEqual(Dataset::MEDIA)
        ->and(DB::table('kami_media_translations')->where('locale', 'en')->count())->toBeGreaterThan(47_000)
        ->and(DB::table('kami_media_folders')->whereNotNull('parent_id')->count())->toBeGreaterThanOrEqual(200);
});

it('answers a page in the same number of queries as the small dataset', function () {
    expect(measure('Page', fn () => pageQueries()))->toBe(smallDatasetQueries()['page']);
});

it('answers a page of 718 pictures in the same number of queries as with a small library', function () {
    expect(galleryQueries())->toBe(smallDatasetQueries()['gallery']);
});

// 1.8 s for the Term Archive on SQLite while its links were read through a correlated `exists`, 47 ms through an `in`: the times are reported only.
it('answers an Archive, a Term Archive and Feeds in the same number of queries as the small dataset', function () {
    expect(archiveQueries())->toBe(smallDatasetQueries()['archives']);
});

it('walks a listing in its index, sorting nothing, the Trash left out', function () {
    $query = Entry::query()->ofType(Project::class)->ordered()->limit(50);

    expect($query->toBase()->toSql())->toContain('deleted_at')
        ->and(plan($query))->toContain('kami_entries_type_position_id_index')->not->toContain('filesort')->not->toContain('Sort')->not->toContain('TEMP B-TREE')
        ->and(measure('Listing, 50 rows', fn () => (clone $query)->get()))->toHaveCount(50);

    // #222: an `exists` made MariaDB materialise every published Translation, and MySQL sort the type through the Site index.
    $inSite = Entry::query()->where('site', 'default')->ofType(Project::class)->ordered()->limit(50);
    expect(plan($inSite))->toContain('kami_entries_type_position_id_index')->not->toContain('MATERIALIZED')->not->toContain('filesort');
    // 138 ms before #222's fix on MariaDB, 5 to 10 ms after: the plan above holds the fix, the time is reported only, as a
    // shared runner took 0.62 s (#454).
    expect(measure('Listing in a Site', fn () => (clone $inSite)->get()))->toHaveCount(50);
    measure('Listing with Drafts', fn () => Entry::query()->withUnpublished()->ofType(Project::class)->ordered()->limit(50)->get());
});

it('finds an Entry by its slug in the slug\'s index, and reports the publication order', function () {
    $slug = Entry::query()->ofType(Project::class)->inLocale('fr')->whereSlug('project-30');

    expect(plan($slug))->toContain('kami_translations_slug_index')
        ->and(measure('An Entry by its slug', fn () => (clone $slug)->get()))->toHaveCount(1);

    // Reported only: SQLite, MySQL and MariaDB read the type's Entries through its index and sort them, whichever index the date has;
    // PostgreSQL walks the date's (#711).
    $entry = measure('10 latest of 29,000 Entries', fn () => Entry::query()->ofType(Project::class)->newestFirst()->limit(10)->get())->last();
    measure('10 latest of 500 Entries', fn () => Entry::query()->ofType(Article::class)->newestFirst()->limit(10)->get());
    expect(measure('Previous Entry of 29,000', fn () => $entry->previousEntry()))->not->toBeNull()
        ->and(measure('Next Entry of 29,000', fn () => $entry->nextEntry()))->not->toBeNull();
});

it('checks drift and reports stranded values', function () {
    $drift = resolve(ContentModelDrift::class);

    expect(measure('ContentModelDrift::problems()', fn () => $drift->problems()))->toBe([])
        ->and(measure('ContentModelDrift::strandedValues()', fn () => $drift->strandedValues()))->toBe([]);

    // The doctor expects the shared cache store and the `public/media` link `kami:install` leaves.
    withConversionsServed();
    withRunningSite();
    expect(measure('kami:doctor', fn () => Artisan::call('kami:doctor')))->toBe(0)
        // One in ten of the images, the Workbench seeder's own aside.
        ->and(preg_match('/(\d+) images have no alt text/', Artisan::output(), $match))->toBe(1)
        ->and((int) $match[1])->toBeGreaterThanOrEqual(5000)->toBeLessThan(5010)
        ->and(measureWithinLimits('Its count of images with no alt text', fn () => Media::query()->missingAlt()->count()))->toBe((int) $match[1]);
});

it('completes SyncPaths, with nothing to do and with every row to write', function () {
    $nothing = ['created' => 0, 'rewritten' => 0, 'deleted' => 0, 'clashes' => [], 'tooLong' => []];
    $sync = resolve(SyncPaths::class);

    expect(measure('SyncPaths, nothing to do', fn () => $sync()))->toBe($nothing);

    // SyncPaths owns the 200 rows: a deleted Entry's 301 or 410 has no Translation left to rebuild it from.
    $paths = Path::query()->where('status', 200)->count();
    Path::query()->where('status', 200)->delete();

    expect(measure('SyncPaths, every row to write', fn () => $sync())['created'])->toBe($paths)
        ->and($sync())->toBe($nothing);
});

it('reads Fields at a cost a page does not see', function () {
    $entries = measure('Hydrate 2,000 Entries', fn () => Entry::query()->ofType(Project::class)->limit(2000)->get());

    measure('Read 3 Fields of 2,000 Entries', fn () => $entries->each(fn (Entry $entry) => [$entry->client, $entry->story, $entry->kind]));
    expect($entries)->toHaveCount(2000);
});

it('reorders a type whose Positions tie within a shared host\'s limits', function () {
    $type = resolve(ContentTypes::class)->find(Project::class);
    $ids = Entry::query()->withUnpublished()->ofType(Project::class)->ordered()->limit(50)->pluck('id')->all();

    DB::beginTransaction();

    try {
        measureWithinLimits('First reorder of tied Positions', fn () => resolve(ReorderEntries::class)->handle($type, array_reverse($ids)));

        expect(Entry::query()->withUnpublished()->ofType(Project::class)->ordered()->limit(50)->pluck('id')->all())->toBe(array_reverse($ids));

        measure('Next reorder', fn () => resolve(ReorderEntries::class)->handle($type, $ids));
    } finally {
        DB::rollBack();
    }
});

it('builds the sitemap in one run within a shared host\'s memory', function () {
    app()->usePublicPath($public = temporaryPath());
    app()->useStoragePath($storage = temporaryPath());
    File::ensureDirectoryExists($public);

    try {
        // Two Locales of every Project and Article, Tags having no address, beside the Workbench seeder's pages.
        expect(measure('Sitemap of 30,000 Entries', fn () => Sitemap::build()))->toBeGreaterThanOrEqual(59_000)
            // Half of Infomaniak's web `memory_limit`: a missing sitemap is built in a request.
            ->and(memory_get_peak_usage(true))->toBeLessThan(320 * 1024 * 1024)
            ->and(array_map(fn (string $url) => basename($url), Kami::sitemapUrls()))->toBe(['fr-1.xml', 'fr-2.xml', 'fr-3.xml', 'en-1.xml', 'en-2.xml', 'en-3.xml'])
            ->and(substr_count(File::get("{$public}/sitemaps/fr-1.xml"), '<url>'))->toBe(Sitemap::URLS_PER_FILE);
    } finally {
        File::deleteDirectory($public);
        File::deleteDirectory($storage);
    }
});

function signInAsAdministrator(): void
{
    // Filament opens its panel to a User that is not a `FilamentUser` in the local environment only.
    config(['app.env' => 'local']);
    // A manager without MFA is sent to set it up (#362).
    test()->actingAs(withMfa(User::forceCreate(['name' => 'Ada', 'email' => uniqid() . '@example.test', 'password' => 'secret'])));
    DB::table('kami_role_user')->insert(['id' => (string) Str::ulid(), 'user_id' => auth()->id(), 'role' => 'administrator']);
}

it('opens the admin table', function () {
    signInAsAdministrator();

    measure('Admin table', fn () => $this->get('/admin/projects')->assertOk());
});

it('opens the Audit log over 12 months of events, its User filter reading nothing from the log', function () {
    signInAsAdministrator();
    $events = ['kami.auth.signed-in', 'kami.auth.sign-in-failed', 'kami.entries.saved', 'kami.media.saved', 'acme.invoices.imported'];

    // One event every four minutes for a year, a sign-in site's retention: sign-ins and failures name a User as subject.
    foreach (array_chunk(range(1, 131_400), 500) as $numbers) {
        DB::table('kami_audit_events')->insert(array_map(fn (int $number): array => [
            'id' => (string) Str::ulid(), 'occurred_at' => now('UTC')->subMinutes($number * 4), 'user_id' => $number % 3 === 0 ? null : auth()->id(),
            'actor' => $number % 3 === 0 ? 'system' : 'user', 'event' => $events[$number % 5], 'subject_type' => 'user', 'subject_id' => (string) ($number % 200),
            'site' => 'default', 'ip' => '192.0.2.0', 'context' => '{}',
        ], $numbers));
    }

    if (DB::getDriverName() !== 'sqlite') {
        DB::statement(DB::getDriverName() === 'pgsql' ? 'analyze kami_audit_events' : 'analyze table kami_audit_events');
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $start = microtime(true);
    measure('Audit log, 131,400 events', fn () => $this->get('/admin/audit-events')->assertOk());
    // 0.2 to 0.4 s on every engine; loose, as a shared runner is slower (#454).
    expect(microtime(true) - $start)->toBeLessThan(5);
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'kami_audit_events'));
    DB::disableQueryLog();

    // #378's two scans for the User filter's options are gone; the Event filter's read its index.
    expect($queries->filter(fn (string $sql): bool => preg_match('/distinct.*(user_id|subject_id)/', $sql) === 1))->toBeEmpty()
        ->and(plan(AuditEvent::query()->latest('occurred_at')->orderByDesc('id')->limit(10)))->toContain('kami_audit_events_occurred_at_index');
});

it('lists the library newest first by walking an index, sorting nothing, as a whole and in a folder', function () {
    signInWith('administrator');
    Filament::setCurrentPanel('admin');

    foreach (['kami_media_created_at_id_index' => libraryPlan('Library'), 'kami_media_folder_id_created_at_id_index' => libraryPlan('Library, in a folder', galleryFolder())] as $index => $plan) {
        expect($plan)->toContain($index)->not->toContain('filesort')->not->toContain('Sort')->not->toContain('TEMP B-TREE');
    }

    // Its plan is not asserted: PostgreSQL walks the whole library's index for it, as `is null` gives its planner no order.
    measureWithinLimits('Library, in no folder', fn () => Livewire::withQueryParams(['folder' => ListMedia::NONE])->test(ListMedia::class)->assertOk());
});

it('filters and searches the library, and finds Media from everywhere the admin searches them', function () {
    signInWith('administrator');
    Filament::setCurrentPanel('admin');
    // A request boots the panel through its middleware, which `Livewire::test()` skips.
    Filament::bootCurrentPanel();
    $found = fn (Testable $search): int => $search->instance()->getResults()->getCategories()->flatten()->count();

    $missing = measureWithinLimits('Library, alt text missing', fn () => Livewire::test(ListMedia::class)->filterTable('alt_missing'));
    expect($missing->instance()->getAllTableRecordsCount())->toBeGreaterThanOrEqual(5000)->toBeLessThan(5010);
    // 4999, and 49990 to 49999.
    measureWithinLimits('Library, searched by name', fn () => Livewire::test(ListMedia::class)->searchTable('picture-4999')->assertCountTableRecords(11));

    $global = Livewire::test(GlobalSearch::class);
    expect($found(measureWithinLimits('Global search, by name', fn () => $global->set('search', 'picture-4999'))))->toBe(11)
        // Each word on its own: 14999, 24999, 34999 and 44999 too.
        ->and($found(measureWithinLimits('Global search, by alt text', fn () => $global->set('search', 'scene 4999'))))->toBe(15);

    $picker = entriesPage(EditEntry::class, 'administrator', ['record' => Entry::query()->ofType(Project::class)->inLocale('fr')->whereSlug('project-30')->sole()->id], 'project')->instance()->getSchema('form')->getComponent('cover');
    expect(measureWithinLimits('Picker, by name', fn () => $picker->getSearchResults('picture-4999')))->toHaveCount(11)
        ->and(measureWithinLimits('Picker, by alt text', fn () => $picker->getSearchResults('scene 4999')))->toHaveCount(11);
});

it('adds a folder to an Entry that holds 718 of its pictures', function () {
    $held = galleryIds();
    signInWith('administrator');
    Filament::setCurrentPanel('admin');
    $modal = measureWithinLimits('Add modal, 718 held', fn () => Livewire::test(TableSelectLivewireComponent::class, ['tableConfiguration' => base64_encode(PickMedia::class), 'tableArguments' => ['held' => $held, 'images' => false], 'state' => []]));

    // The whole library is counted, and refused past 1,000 without its ids being read.
    expect(measureWithinLimits('Add all, count of the library', fn () => $modal->instance()->getAllSelectableTableRecordsCount()))->toBe(Media::query()->count() - 718);

    $modal->set('tableFilters.folder.value', galleryFolder());
    expect(measureWithinLimits('Add all, count of a folder', fn () => $modal->instance()->getAllSelectableTableRecordsCount()))->toBe(482);
    $picked = measureWithinLimits('Add all, ids of a folder', fn () => $modal->instance()->getAllSelectableTableRecordKeys());

    $form = measureWithinLimits('Open the form of 718 pictures', fn () => entriesPage(EditEntry::class, 'administrator', ['record' => galleryEntry()->id], 'project'));
    measureWithinLimits('Add 482 pictures', fn () => $form->callAction(TestAction::make('add')->schemaComponent('gallery', 'form'), ['selection' => $picked])->assertHasNoErrors());
    expect($form->get('data.gallery'))->toHaveCount(Dataset::GALLERY);
});

it('saves and reads 718 pictures in order', function () {
    $reversed = array_reverse(galleryIds());
    // On an Entry read anew each time: a second save finds loaded what the first had to read.
    $save = function (string $what, array $ids): int {
        $entry = galleryEntry();
        DB::flushQueryLog();
        DB::enableQueryLog();
        measureWithinLimits($what, fn () => resolve(SaveEntry::class)->handle(Project::class, ['gallery' => $ids], $entry, 'fr'));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    // The first save also writes the Entry's dates, which the next ones, at the same moment, leave alone.
    $this->freezeTime();
    DB::beginTransaction();

    try {
        $save('Save 1 picture', array_slice($reversed, 0, 1));
        $two = $save('Save 2 pictures', array_slice($reversed, 0, 2));
        expect($save('Save 718 pictures', $reversed))->toBe($two);

        expect(measureWithinLimits('Read 718 pictures', fn () => galleryIds()))->toBe($reversed);
    } finally {
        DB::rollBack();
    }
});

// One Image Preset and `file`: every preset is the same walk, in 19 s rather than 3 (#733).
it('warms and prunes 50,000 Media within a shared host\'s memory', function () {
    $ids = DB::table('kami_media')->pluck('id')->all();
    $disk = stubPublicDisk($ids);

    expect(measure('kami:media:warm, 50,000 Media', fn () => Artisan::call('kami:media:warm', ['--preset' => ['admin-thumb', 'file']])))->toBe(0)
        ->and(memory_get_peak_usage(true))->toBeLessThan(320 * 1024 * 1024)
        ->and(Artisan::output())->toContain(count($ids) . ' Media items: 0 files written')
        ->and(measure('kami:media:prune, 50,000 directories', fn () => Artisan::call('kami:media:prune')))->toBe(0)
        ->and(memory_get_peak_usage(true))->toBeLessThan(320 * 1024 * 1024)
        ->and($disk->stale)->toBe([]);
});

// Pictures of a real size: at 40 px, the 450th AVIF still passed where at 320 px the 292nd failed (#757). No engine plays a part, so SQLite's job alone runs it.
it('makes every Conversion of 310 cropped pictures in one run', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Encoding pictures is the same on every engine.');
    }

    config(['images.default' => 'imagick', 'kami.media.presets' => [ImagePreset::make('large')->ratio(4, 3)->widths([320])]]);
    // The pages read before this test found GD first, where it encodes AVIF, as on CI.
    Cache::memo()->flush();

    if ((resolve(ImageFormats::class)->available()['avif'] ?? null) !== 'imagick') {
        // CI has Imagick with AVIF: there, losing it fails rather than skips.
        getenv('CI') ? $this->fail('Imagick encodes no AVIF on this CI image.') : $this->markTestSkipped('Imagick encodes no AVIF on this host.');
    }

    Storage::fake('public');
    Storage::fake(config()->string('kami.media.originals_disk'));
    $picture = new Imagick;
    $picture->newPseudoImage(400, 400, 'plasma:red-blue');
    $picture->setImageFormat('jpg');

    DB::beginTransaction();

    try {
        $folder = resolve(SaveMediaFolder::class)->handle(['name' => 'Real pictures']);

        foreach (range(1, 310) as $number) {
            resolve(SaveMedia::class)->handle(UploadedFile::fake()->createWithContent("picture-{$number}.jpg", $picture->getImageBlob()), ['folder' => $folder->id]);
        }

        expect(measure('kami:media:warm, 310 cropped pictures', fn () => Artisan::call('kami:media:warm', ['--preset' => ['large'], '--folder' => $folder->id])))->toBe(0)
            ->and(collect(Storage::disk('public')->allFiles())->filter(fn (string $file): bool => str_ends_with($file, '.avif')))->toHaveCount(310);
    } finally {
        DB::rollBack();
    }
});
