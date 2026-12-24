<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Content\Actions\DeleteEntry;
use Psyao\Kami\Content\Actions\DeleteTranslation;
use Psyao\Kami\Content\Actions\DuplicateEntry;
use Psyao\Kami\Content\Actions\RestoreEntry;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Events\EntryDeleted;
use Psyao\Kami\Content\Events\EntryDuplicated;
use Psyao\Kami\Content\Events\EntryPublished;
use Psyao\Kami\Content\Events\EntryRestored;
use Psyao\Kami\Content\Events\EntrySaved;
use Psyao\Kami\Content\Events\EntryTrashed;
use Psyao\Kami\Content\Events\TranslationDeleted;
use Psyao\Kami\Content\Fields\RichText;
use Psyao\Kami\Content\Internal\Translation;
use Psyao\Kami\Content\RichText\Document;
use Psyao\Kami\Forms\Actions\StoreSubmission;
use Psyao\Kami\Forms\Events\SubmissionStored;
use Psyao\Kami\Forms\Submission;
use Psyao\Kami\Media\Actions\DeleteMedia;
use Psyao\Kami\Media\Actions\DeleteMediaFolder;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\Events\MediaDeleted;
use Psyao\Kami\Media\Internal\MoveMedia;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Media\MediaFolder;
use Psyao\Kami\Menus\Actions\DeleteMenuItem;
use Psyao\Kami\Menus\Actions\SaveMenuItem;
use Psyao\Kami\Menus\Events\MenuItemDeleted;
use Psyao\Kami\Menus\Events\MenuItemSaved;
use Psyao\Kami\Menus\MenuItem;
use Psyao\Kami\Redirects\Actions\SaveRedirect;
use Psyao\Kami\Redirects\Events\RedirectSaved;
use Psyao\Kami\Redirects\Redirect;
use Psyao\Kami\Routing\Internal\Path;
use Workbench\App\Content\Article;
use Workbench\App\Content\Page;
use Workbench\App\Content\Project;

// Not RefreshDatabase: a second connection sees nothing of its transaction.
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    $this->default = config('database.default');

    // In memory, a SQLite database has one connection only.
    if (DB::getDriverName() === 'sqlite') {
        $this->path = temporaryPath();
        File::put($this->path, '');
        // WAL, where a read alone holds no other request back.
        config(['database.connections.file' => [...config("database.connections.{$this->default}"), 'database' => $this->path, 'journal_mode' => 'wal'], 'database.default' => 'file']);
        $this->artisan('migrate');
    }

    config(['database.connections.other' => [...config('database.connections.' . config('database.default')), 'busy_timeout' => 0]]);
});

afterEach(function (): void {
    DB::purge('other');

    if (isset($this->path)) {
        DB::purge('file');
        File::delete([$this->path, "{$this->path}-wal", "{$this->path}-shm"]);
    }

    // The migrations roll back on the database they ran on.
    config(['database.default' => $this->default]);
});

/** Whether another request can write the Media item now, without waiting for its turn. */
function anotherCanWrite(Media $media): bool
{
    $other = DB::connection('other');

    try {
        $other->getDriverName() === 'sqlite'
            ? $other->table('kami_media')->where('id', $media->id)->update(['credit' => 'Another'])
            : $other->select('select id from kami_media where id = ? for update nowait', [$media->id]);
    } catch (QueryException) {
        return false;
    }

    return true;
}

/** In the Trash, with an address and a Menu item. */
function trashedPage(): Entry
{
    $page = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Gone', 'status' => 'published']);
    resolve(SaveMenuItem::class)->handle('primary', ['entry' => $page->id]);
    resolve(TrashEntry::class)->handle($page);

    return $page;
}

/** As MariaDB is by default since 11.6.2: it locks no row changed since the transaction first read. */
function snapshotIsolation(): void
{
    DB::statement('set session innodb_snapshot_isolation = on');
}

/** Alone, each action answers the same on a recent MariaDB. Inside a transaction, only its caller can: see the last tests. */
function raceBench(bool $nested): void
{
    if ($nested && DB::getDriverName() === 'sqlite') {
        test()->markTestSkipped('SQLite refuses the write of a transaction that read before another wrote.');
    }

    if (! $nested && DB::getDriverName() === 'mariadb') {
        snapshotIsolation();
    }
}

/** As another request does: read again on its own connection. */
function deleteForGood(Entry | Media $target): void
{
    if ($target instanceof Media) {
        resolve(DeleteMedia::class)->handle(Media::query()->findOrFail($target->id));

        return;
    }

    $entry = Entry::query()->withUnpublished()->findOrFail($target->id);
    resolve(TrashEntry::class)->handle($entry);
    resolve(DeleteEntry::class)->handle($entry);
}

/** What the actions of these tests announce, faked by name: the races listen to the queries, which a fake of every event would silence. */
const CONTENT_EVENTS = [EntrySaved::class, EntryPublished::class, EntryTrashed::class, EntryRestored::class, EntryDeleted::class, TranslationDeleted::class, MediaDeleted::class, MenuItemSaved::class];

/** Another request deletes the row for good, with what keeps it: at once, or after the first query matching the pattern. */
function rowGone(Entry | Translation | Media | MenuItem $row, ?string $lastRead = null): void
{
    $delete = function () use ($row): void {
        $other = DB::connection('other');

        if ($row instanceof Entry) {
            $other->table('kami_menu_items')->where('entry_id', $row->id)->delete();
            $other->table('kami_paths')->where('entry_id', $row->id)->delete();
        }

        $other->table($row->getTable())->where('id', $row->id)->delete();
    };

    $lastRead === null ? $delete() : onceAfterQuery($lastRead, $delete);
}

/** Each of the first runs fails as a deadlock does, on what the action writes once the row is deleted. */
function failsOnceDeleted(string $table, int $runs): void
{
    $deleted = false;

    DB::listen(function (QueryExecuted $query) use ($table, &$runs, &$deleted): void {
        if (preg_match("/^delete from .{$table}. /", $query->sql) === 1) {
            $deleted = true;
        } elseif ($deleted && $runs > 0) {
            $deleted = false;
            $runs--;

            throw new PDOException('deadlock detected');
        }
    });
}

it('locks the row before it reads which file to delete, and reads what another request committed', function (Closure $write, int $left): void {
    raceBench(nested: false);

    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    $reads = [];

    expect(anotherCanWrite($media))->toBeTrue();

    DB::listen(function (QueryExecuted $query) use ($media, &$reads): void {
        if ($query->connectionName !== 'other' && DB::transactionLevel() === 1 && preg_match('/^select \* from .kami_media. where/', $query->sql) === 1) {
            $reads[] = anotherCanWrite($media);
        }
    });

    // The replacement of another request, committed since this one read the Media item.
    Storage::disk('local')->put('media/another.png', 'another');
    Storage::disk('local')->delete($media->file);
    DB::connection('other')->table('kami_media')->where('id', $media->id)->update(['file' => 'media/another.png', 'checksum' => str_repeat('0', 64)]);

    $write($media);

    expect($reads)->not->toBeEmpty()->not->toContain(true)
        ->and(Storage::disk('local')->allFiles())->toHaveCount($left)->not->toContain('media/another.png')
        ->and(Storage::disk('local')->allFiles())->toBe(Media::query()->pluck('file')->all());
})->with([
    'a replacement' => [fn (Media $media) => resolve(SaveMedia::class)->handle(fixture('media/rotated-gps.jpg'), media: $media), 1],
    'a deletion' => [fn (Media $media) => resolve(DeleteMedia::class)->handle($media), 0],
]);

it('returns the Media item another request changed after the transaction around it began', function (): void {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));

    $saved = DB::transaction(function () use ($media): Media {
        Media::query()->count();
        DB::connection('other')->table('kami_media')->where('id', $media->id)->update(['file' => 'media/another.png', 'checksum' => str_repeat('0', 64)]);

        return resolve(SaveMedia::class)->handle(null, ['alt' => 'A pixel'], $media);
    });

    expect($saved)->file->toBe('media/another.png')->alt()->toBe('A pixel');
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite refuses the write of a transaction that read before another wrote.');

it('reads the file another request committed after the transaction around it began', function (): void {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    Storage::disk('local')->put('media/another.png', 'another');

    DB::transaction(function () use ($media): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Media::query()->count();
        Storage::disk('local')->delete($media->file);
        DB::connection('other')->table('kami_media')->where('id', $media->id)->update(['file' => 'media/another.png', 'checksum' => str_repeat('0', 64)]);

        resolve(SaveMedia::class)->handle(fixture('media/rotated-gps.jpg'), media: $media);
    });

    expect(Storage::disk('local')->allFiles())->toBe([Media::query()->sole()->file]);
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite refuses the write of a transaction that read before another wrote.');

it('refuses what another request made impossible since the action read the folders, in a transaction around it too', function (Closure $meanwhile, Closure $write, string $refusal, bool $nested): void {
    raceBench($nested);

    $folder = resolve(SaveMediaFolder::class)->handle(['name' => 'Spring']);
    $moved = resolve(SaveMediaFolder::class)->handle(['name' => 'Moved']);
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    // Its last read before the write: the folder's id alone, or, for a deletion, the folders inside it.
    onceAfterQuery('/^select (.id. from .kami_media_folders.|exists.*kami_media_folders)/', fn () => $meanwhile(DB::connection('other'), $folder, $media));

    $refused = fn () => expect(fn () => $write($folder, $media, $moved))->toThrow(ValidationException::class, __("kami::admin.media.folders.{$refusal}"));

    $nested ? DB::transaction(function () use ($refused): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Media::query()->count();
        $refused();
    }) : $refused();

    expect($moved->fresh()?->parent_id)->toBeNull()
        ->and(MediaFolder::query()->whereKey($folder->id)->exists())->toBe($refusal === 'not_empty');
})->with([
    'a move of Media' => [fn (Connection $other, MediaFolder $folder) => $other->table('kami_media_folders')->delete($folder->id), fn (MediaFolder $folder, Media $media) => resolve(MoveMedia::class)->handle([$media->id], $folder->id), 'elsewhere'],
    'a save of Media' => [fn (Connection $other, MediaFolder $folder) => $other->table('kami_media_folders')->delete($folder->id), fn (MediaFolder $folder, Media $media) => resolve(SaveMedia::class)->handle(null, ['folder' => $folder->id], $media), 'elsewhere'],
    'a new folder' => [fn (Connection $other, MediaFolder $folder) => $other->table('kami_media_folders')->delete($folder->id), fn (MediaFolder $folder) => resolve(SaveMediaFolder::class)->handle(['name' => 'Inside', 'parent' => $folder->id]), 'elsewhere'],
    'a move of a folder' => [fn (Connection $other, MediaFolder $folder) => $other->table('kami_media_folders')->delete($folder->id), fn (MediaFolder $folder, Media $media, MediaFolder $moved) => resolve(SaveMediaFolder::class)->handle(['parent' => $folder->id], $moved), 'elsewhere'],
    'a deletion' => [fn (Connection $other, MediaFolder $folder, Media $media) => $other->table('kami_media')->where('id', $media->id)->update(['folder_id' => $folder->id]), fn (MediaFolder $folder) => resolve(DeleteMediaFolder::class)->handle($folder), 'not_empty'],
])->with(['alone' => [false], 'nested' => [true]]);

it('refuses a deletion another request made impossible since the action read, leaving everything as it was, in a transaction around it too', function (Closure $prepare, string $lastRead, Closure $late, Closure $delete, string $refusal, bool $nested): void {
    raceBench($nested);

    $deleted = $prepare();
    $files = Storage::disk('local')->allFiles();
    $stored = fn (): array => [Path::query()->orderBy('id')->get(['path', 'status', 'entry_id'])->toArray(), MenuItem::query()->orderBy('id')->pluck('entry_id')->all(), auditEvents()];
    $before = [];
    Event::fake([EntryDeleted::class, MediaDeleted::class, MenuItemDeleted::class]);

    $refused = function () use ($deleted, $lastRead, $late, $delete, $refusal, $stored, &$before): void {
        onceAfterQuery($lastRead, function () use ($deleted, $late, $stored, &$before): void {
            $before = DB::usingConnection('other', function () use ($deleted, $late, $stored): array {
                $late($deleted);

                return $stored();
            });
        });

        expect(fn () => $delete($deleted))->toThrow(ValidationException::class, $refusal);
    };

    $nested ? DB::transaction(function () use ($refused): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();
        $refused();
    }) : $refused();

    expect($deleted->newQueryWithoutScopes()->whereKey($deleted->getKey())->exists())->toBeTrue()
        ->and($stored())->toBe($before)
        ->and(Storage::disk('local')->allFiles())->toBe($files);
    Event::assertNothingDispatched();
})->with([
    'an Entry given a new child' => [
        trashedPage(...),
        '/^select exists.*parent_id/',
        fn (Entry $parent) => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Late'])->forceFill(['parent_id' => $parent->id])->save(),
        fn (Entry $parent) => resolve(DeleteEntry::class)->handle($parent),
        'Delete its children first: Late.',
    ],
    'an Entry given a Menu item' => [
        trashedPage(...),
        '/^select .* from .kami_menu_items. where .entry_id/',
        fn (Entry $entry) => MenuItem::query()->forceCreate(['site' => 'default', 'menu' => 'primary', 'position' => 2, 'entry_id' => $entry->id]),
        fn (Entry $entry) => resolve(DeleteEntry::class)->handle($entry),
        'A Menu item or an address was just added to this Entry.',
    ],
    'an Entry given an address' => [
        function (): Entry {
            match (DB::getDriverName()) {
                'sqlite' => test()->markTestSkipped('SQLite keeps another request from writing once the deletion has.'),
                // At their default level, the lock on the addresses just turned keeps another request from adding one.
                'mysql', 'mariadb' => DB::statement('set session transaction isolation level read committed'),
                default => null,
            };

            return trashedPage();
        },
        '/^update .kami_paths/',
        fn (Entry $entry) => Path::query()->forceCreate(['site' => 'default', 'locale' => 'en', 'path' => 'late', 'status' => 200, 'entry_id' => $entry->id]),
        fn (Entry $entry) => resolve(DeleteEntry::class)->handle($entry),
        'A Menu item or an address was just added to this Entry.',
    ],
    'an Entry whose replacement is gone' => [
        function (): Entry {
            resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Replacement']);

            return trashedPage();
        },
        '/^select exists.*parent_id/',
        function (): void {
            Path::query()->whereIn('entry_id', Entry::query()->withUnpublished()->select('id'))->delete();
            DB::table('kami_entries')->whereNull('deleted_at')->delete();
        },
        fn (Entry $entry) => resolve(DeleteEntry::class)->handle($entry, Entry::query()->withUnpublished()->sole()),
        'The selected Replacement is invalid.',
    ],
    'a Media item a new Entry uses' => [
        fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png')),
        '/^select count.*kami_references/',
        fn (Media $media) => resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Late', 'cover' => $media->id]),
        fn (Media $media) => resolve(DeleteMedia::class)->handle($media),
        'An Entry uses this item: Late.',
    ],
])->with(['alone' => [false], 'nested' => [true]]);

it('names a child saved once the deletion has begun, on a MariaDB that locks no row changed since the transaction first read', function (): void {
    snapshotIsolation();
    $parent = trashedPage();
    onceAfterQuery('/^select .id., .parent_id., .position. from .kami_menu_items./', fn () => DB::usingConnection('other', fn () => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Late'])->forceFill(['parent_id' => $parent->id])->save()));

    expect(fn () => resolve(DeleteEntry::class)->handle($parent))->toThrow(ValidationException::class, 'Delete its children first: Late.');
})->skip(fn (): bool => DB::getDriverName() !== 'mariadb', 'A setting of MariaDB alone.');

it('refuses a save whose link another request deleted for good since the action found it, in a transaction around it too', function (Closure $target, string $lastRead, string $type, Closure $values, array $errors, bool $nested): void {
    raceBench($nested);

    $target = $target();
    $stored = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), ['kami_entries', 'kami_translations', 'kami_paths', 'kami_references', 'kami_type_article', 'kami_type_project']);
    $before = [];
    Event::fake([EntrySaved::class, EntryPublished::class]);

    $refused = function () use ($target, $lastRead, $type, $values, $errors, $stored, &$before): void {
        onceAfterQuery($lastRead, function () use ($target, $stored, &$before): void {
            DB::usingConnection('other', fn () => deleteForGood($target));
            $before = DB::usingConnection('other', $stored);
        });

        expect(fn () => resolve(SaveEntry::class)->handle($type, ['title' => 'Late', 'status' => 'published', ...$values($target->id)]))
            ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe($errors));
    };

    $nested ? DB::transaction(function () use ($refused): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();
        $refused();
    }) : $refused();

    expect($stored())->toBe($before);
    Event::assertNothingDispatched();
})->with([
    'its Parent' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']),
        '/^select exists.*kami_entries/',
        Page::class,
        fn (string $id): array => ['parent' => $id],
        ['parent' => ['The selected parent is invalid.']],
    ],
    'an Entry of a relation Field' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']),
        '/^select count.*kami_entries/',
        Project::class,
        fn (string $id): array => ['related' => [$id]],
        ['related' => ['The selected related content is invalid.']],
    ],
    'a Media item' => [
        fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png')),
        '/^select count.*kami_media/',
        Project::class,
        fn (string $id): array => ['cover' => $id],
        ['cover' => ['The selected cover image is invalid.']],
    ],
    'an Entry a rich text links to' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']),
        '/^select .deleted_at., .id. from .kami_entries/',
        Article::class,
        fn (string $id): array => ['author' => 'Ada', 'body' => Document::fromHtml("<p><a href=\"kami://entry/{$id}\">Read</a></p>", RichText::make('body'))],
        ['body' => ['The selected body is invalid.']],
    ],
    'a Media item of a Block' => [
        fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png')),
        '/^select count.*kami_media/',
        Article::class,
        fn (string $id): array => ['author' => 'Ada', 'body' => ['type' => 'doc', 'content' => [['type' => 'block', 'attrs' => ['handle' => 'callout', 'data' => ['text' => 'Read', 'image' => [$id]]]]]]],
        ['body' => ['The selected body is invalid.']],
    ],
])->with(['alone' => [false], 'nested' => [true]]);

it('duplicates an Entry without what another request deleted for good since the action read it, in a transaction around it too', function (Closure $target, string $type, string $lastRead, Closure $values, ?Closure $without, bool $nested): void {
    raceBench($nested);

    $target = $target();
    $source = resolve(SaveEntry::class)->handle($type, ['title' => 'Source', ...$values($target->id)]);
    Event::fake([EntryDuplicated::class]);
    onceAfterQuery($lastRead, fn () => DB::usingConnection('other', function () use ($target, $type, $source, $without): void {
        // What the database keeps from going while the source uses it.
        if ($without instanceof Closure) {
            resolve(SaveEntry::class)->handle($type, $without(), Entry::query()->withUnpublished()->findOrFail($source->id));
        }

        deleteForGood($target);
    }));

    $copy = $nested ? DB::transaction(function () use ($source): Entry {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();

        return resolve(DuplicateEntry::class)->handle($source);
    }) : resolve(DuplicateEntry::class)->handle($source);

    expect($target->newQueryWithoutScopes()->whereKey($target->getKey())->exists())->toBeFalse()
        // The Parent the source has now.
        ->and($copy->parent_id)->toBe(DB::table('kami_entries')->where('id', $source->id)->value('parent_id'))
        ->and($copy->parent_id === null)->toBe($type !== Page::class)
        ->and(DB::table('kami_references')->where('source_entry_id', $copy->id)->count())->toBe(0)
        ->and(DB::table("kami_type_{$source->type}")->where('entry_id', $copy->id)->get()->toJson())->not->toContain($target->id);
    Event::assertDispatchedTimes(EntryDuplicated::class, 1);
})->with([
    'its Parent' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']),
        Page::class,
        '/^select \* from .kami_type_page. where .entry_id. = /',
        fn (string $id): array => ['parent' => $id],
        fn (): array => ['parent' => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'New Parent'])->id],
    ],
    'an Entry of a relation Field' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']),
        Project::class,
        '/^select \* from .kami_references. where/',
        fn (string $id): array => ['related' => [$id]],
        null,
    ],
    'an Entry gone once its transaction has begun' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']),
        Project::class,
        '/^select .id., .parent_id. from .kami_entries. where/',
        fn (string $id): array => ['related' => [$id]],
        null,
    ],
    'a Media item' => [
        fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png')),
        Project::class,
        '/^select \* from .kami_references. where/',
        fn (string $id): array => ['cover' => $id],
        fn (): array => ['cover' => null],
    ],
    'an Entry a rich text links to' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']),
        Article::class,
        '/^select \* from .kami_type_article. where .entry_id. = /',
        fn (string $id): array => ['author' => 'Ada', 'body' => Document::fromHtml("<p><a href=\"kami://entry/{$id}\">Read</a></p>", RichText::make('body'))],
        null,
    ],
    'a Media item of a Block' => [
        fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png')),
        Article::class,
        '/^select \* from .kami_type_article. where .entry_id. = /',
        fn (string $id): array => ['author' => 'Ada', 'body' => ['type' => 'doc', 'content' => [['type' => 'block', 'attrs' => ['handle' => 'callout', 'data' => ['text' => 'Read', 'image' => [$id]]]]]]],
        fn (): array => ['body' => null],
    ],
])->with(['alone' => [false], 'nested' => [true]]);

it('makes no copy of an Entry another request deleted for good since the action read it, in a transaction around it too', function (bool $nested): void {
    raceBench($nested);

    $source = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Source', 'parent' => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Parent'])->id]);
    Event::fake([EntryDuplicated::class]);
    onceAfterQuery('/^select \* from .kami_type_page. where .entry_id. = /', fn () => DB::usingConnection('other', fn () => deleteForGood($source)));
    $copy = fn (): Entry => resolve(DuplicateEntry::class)->handle($source);

    expect(fn () => $nested ? DB::transaction(function () use ($copy): Entry {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();

        return $copy();
    }) : $copy())->toThrow(ModelNotFoundException::class);

    expect(DB::table('kami_entries')->count())->toBe(1);
    Event::assertNotDispatched(EntryDuplicated::class);
})->with(['alone' => [false], 'nested' => [true]]);

it('refuses a Menu item whose target or Parent another request deleted for good since the action read it, in a transaction around it too', function (Closure $prepare, string $lastRead, Closure $late, Closure $values, array $errors, bool $nested): void {
    raceBench($nested);

    $gone = $prepare();
    $before = [];
    Event::fake([MenuItemSaved::class]);

    $refused = function () use ($gone, $lastRead, $late, $values, $errors, &$before): void {
        onceAfterQuery($lastRead, function () use ($gone, $late, &$before): void {
            $before = DB::usingConnection('other', function () use ($gone, $late): array {
                $late($gone);

                return [MenuItem::query()->count(), auditEvents()];
            });
        });

        expect(fn () => resolve(SaveMenuItem::class)->handle('primary', $values($gone)))
            ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe($errors));
    };

    $nested ? DB::transaction(function () use ($refused): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();
        $refused();
    }) : $refused();

    expect([MenuItem::query()->count(), auditEvents()])->toBe($before);
    Event::assertNotDispatched(MenuItemSaved::class);
})->with([
    'its target' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']),
        '/^select \* from .kami_translations. where/',
        fn (Entry $entry) => deleteForGood($entry),
        fn (Entry $entry): array => ['entry' => $entry->id],
        ['entry' => ['This Entry cannot be linked: it is gone, in the Trash, or has no address.']],
    ],
    'its Parent' => [
        fn (): MenuItem => resolve(SaveMenuItem::class)->handle('primary', ['url' => '/parent']),
        '/^select .id., .parent_id., .position. from .kami_menu_items./',
        fn (MenuItem $item) => resolve(DeleteMenuItem::class)->handle(MenuItem::query()->findOrFail($item->id)),
        fn (MenuItem $item): array => ['url' => '/child', 'parent' => $item->id],
        ['parent' => ['The parent is not an item of this Menu.']],
    ],
])->with(['alone' => [false], 'nested' => [true]]);

it('answers that a row another request deleted for good is not found, recording and announcing nothing, in a transaction around it too', function (Closure $prepare, ?string $lastRead, Closure $write, bool $nested): void {
    raceBench($nested);

    $gone = $prepare();
    $before = auditEvents();
    Event::fake(CONTENT_EVENTS);

    $refused = function () use ($gone, $lastRead, $write): void {
        rowGone($gone, $lastRead);

        expect(fn () => $write($gone))->toThrow(ModelNotFoundException::class);
    };

    $nested ? DB::transaction(function () use ($refused): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();
        $refused();
    }) : $refused();

    expect(auditEvents())->toBe($before);
    Event::assertNothingDispatched();
})->with([
    'an Entry published, its Translation read' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Gone']),
        '/^select \* from .kami_references./',
        fn (Entry $entry) => resolve(SaveEntry::class)->handle(Page::class, ['status' => 'published'], $entry),
    ],
    'an Entry saved, its Translation not read yet' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Gone']),
        null,
        fn (Entry $entry) => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Late'], $entry),
    ],
    'an Entry published, its Translation not read yet' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Gone']),
        null,
        fn (Entry $entry) => resolve(SaveEntry::class)->handle(Page::class, ['status' => 'published'], $entry),
    ],
    'an Entry whose type has columns' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Gone', 'author' => 'Ada']),
        '/^select \* from .kami_type_article./',
        fn (Entry $entry) => resolve(SaveEntry::class)->handle(Article::class, ['status' => 'published'], $entry),
    ],
    'an Entry moved to the Trash' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Gone']),
        '/^select exists.*parent_id/',
        fn (Entry $entry) => resolve(TrashEntry::class)->handle($entry),
    ],
    'an Entry restored' => [
        trashedPage(...),
        null,
        fn (Entry $entry) => resolve(RestoreEntry::class)->handle($entry),
    ],
    'a Menu item changed' => [
        fn (): MenuItem => resolve(SaveMenuItem::class)->handle('primary', ['url' => '/gone']),
        '/^select .id., .parent_id., .position. from .kami_menu_items./',
        fn (MenuItem $item) => resolve(SaveMenuItem::class)->handle('primary', ['label' => ['fr' => 'Late']], $item),
    ],
    'a Menu item gone with its Entry' => [
        fn (): MenuItem => resolve(SaveMenuItem::class)->handle('primary', ['entry' => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Gone'])]),
        null,
        function (MenuItem $item): MenuItem {
            rowGone(Entry::query()->withUnpublished()->findOrFail($item->entry_id));

            return resolve(SaveMenuItem::class)->handle('primary', ['label' => ['fr' => 'Late']], $item);
        },
    ],
    'a Menu item saved unchanged' => [
        fn (): MenuItem => resolve(SaveMenuItem::class)->handle('primary', ['url' => '/gone']),
        null,
        fn (MenuItem $item) => resolve(SaveMenuItem::class)->handle('primary', ['url' => '/gone'], $item),
    ],
])->with(['alone' => [false], 'nested' => [true]]);

it('deletes nothing twice when another request deleted it first, recording and announcing nothing, in a transaction around it too', function (Closure $prepare, ?string $lastRead, Closure $delete, bool $nested): void {
    raceBench($nested);

    $gone = $prepare();
    $before = auditEvents();
    Event::fake(CONTENT_EVENTS);

    $deleted = function () use ($gone, $lastRead, $delete): void {
        rowGone($gone, $lastRead);
        $delete($gone);
    };

    $nested ? DB::transaction(function () use ($deleted): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();
        $deleted();
    }) : $deleted();

    expect(auditEvents())->toBe($before);
    Event::assertNothingDispatched();
})->with([
    'an Entry' => [
        trashedPage(...),
        '/^select .id. from .kami_paths/',
        fn (Entry $entry) => resolve(DeleteEntry::class)->handle($entry),
    ],
    'a Media item' => [
        fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png')),
        '/^select count.*kami_references/',
        fn (Media $media) => resolve(DeleteMedia::class)->handle($media),
    ],
    'a Translation alone' => [
        function (): Translation {
            $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Disparu']);
            resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Gone'], $entry, 'en');

            return Translation::query()->where('locale', 'en')->sole();
        },
        '/^select \* from .kami_translations. where .entry_id./',
        fn () => resolve(DeleteTranslation::class)->handle(Entry::query()->withUnpublished()->sole(), 'en'),
    ],
    'a Translation, with its Entry' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Gone'], resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Disparu']), 'en'),
        '/^select \* from .kami_translations. where .entry_id./',
        fn (Entry $entry) => resolve(DeleteTranslation::class)->handle($entry, 'en'),
    ],
])->with(['alone' => [false], 'nested' => [true]]);

it('deletes an Entry on the second run, the first having failed once its row was deleted', function (bool $nested): void {
    $page = trashedPage();
    Event::fake([EntryDeleted::class]);
    failsOnceDeleted('kami_entries', runs: 1);

    // The second run is the action's own, or that of the transaction around it.
    $nested
        ? DB::transaction(fn () => resolve(DeleteEntry::class)->handle($page), attempts: 2)
        : resolve(DeleteEntry::class)->handle($page);

    expect(DB::table('kami_entries')->count())->toBe(0)
        ->and($page->exists)->toBeFalse()
        ->and(DB::table('kami_audit_events')->where('event', 'kami.entries.force-deleted')->count())->toBe(1);
    Event::assertDispatchedTimes(EntryDeleted::class, 1);
})->with(['alone' => [false], 'nested' => [true]]);

it('changes nothing when every run fails once the row is deleted, and deletes it when called again with the same model', function (Closure $prepare, string $table, int $runs, Closure $delete, string $recorded, string $event): void {
    $model = $prepare();
    $stored = fn (): array => [DB::table($table)->pluck('id')->all(), Path::query()->get(['path', 'status', 'entry_id'])->toArray(), MenuItem::query()->pluck('entry_id')->all(), Storage::disk('local')->allFiles(), auditEvents()];
    $before = $stored();
    Event::fake([$event]);
    failsOnceDeleted($table, $runs);

    expect(fn () => $delete($model))->toThrow(PDOException::class, 'deadlock detected')
        ->and($stored())->toBe($before)
        ->and($model->exists)->toBeTrue();
    Event::assertNotDispatched($event);

    $delete($model);

    expect(DB::table($table)->count())->toBe(0)
        ->and($model->exists)->toBeFalse()
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(DB::table('kami_audit_events')->where('event', $recorded)->count())->toBe(1);
    Event::assertDispatchedTimes($event, 1);
})->with([
    'an Entry' => [trashedPage(...), 'kami_entries', 2, fn (Entry $entry) => resolve(DeleteEntry::class)->handle($entry), 'kami.entries.force-deleted', EntryDeleted::class],
    'a Media item' => [fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png')), 'kami_media', 1, fn (Media $media) => resolve(DeleteMedia::class)->handle($media), 'kami.media.deleted', MediaDeleted::class],
]);

it('keeps a Menu item another request gave another target since the deletion of its Entry read it, in a transaction around it too', function (bool $nested): void {
    raceBench($nested);

    $page = trashedPage();
    $moved = MenuItem::query()->sole();
    // Another item, which still leads to the Entry.
    MenuItem::query()->forceCreate(['site' => 'default', 'menu' => 'primary', 'position' => 2, 'entry_id' => $page->id]);
    $target = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target', 'status' => 'published']);
    Event::fake([EntryDeleted::class, MenuItemDeleted::class]);
    onceAfterQuery('/^select .* from .kami_menu_items. where .entry_id/', fn () => DB::usingConnection('other', fn () => resolve(SaveMenuItem::class)->handle('primary', ['entry' => $target->id], MenuItem::query()->findOrFail($moved->id))));

    $nested ? DB::transaction(function () use ($page): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();
        resolve(DeleteEntry::class)->handle($page);
    }) : resolve(DeleteEntry::class)->handle($page);

    expect(MenuItem::query()->sole())->id->toBe($moved->id)->entry_id->toBe($target->id)
        ->and(DB::table('kami_entries')->pluck('id')->all())->toBe([$target->id]);
    Event::assertDispatchedTimes(EntryDeleted::class, 1);
    Event::assertDispatchedTimes(MenuItemDeleted::class, 1);
})->with(['alone' => [false], 'nested' => [true]]);

it('waits for its turn to delete an Entry with no Menu item, on a SQLite with Laravel\'s default transaction mode', function (): void {
    $page = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Gone']);
    resolve(TrashEntry::class)->handle($page);
    $write = Process::start([PHP_BINARY, '-r', '$other = new PDO("sqlite:{$argv[1]}"); $other->exec("BEGIN IMMEDIATE"); echo "locked\n"; usleep(300000); $other->exec("COMMIT");', $this->path]);
    $write->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'locked'));

    // A transaction that began with a read would be refused at once.
    resolve(DeleteEntry::class)->handle($page);

    expect(DB::table('kami_entries')->count())->toBe(0);
    $write->wait();
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'The other engines lock rows, not the whole database.')
    ->skip(! function_exists('proc_open'), 'proc_open is disabled (tests/infomaniak.ini).');

it('refuses a Redirect whose target another request deleted for good since the action found it, in a transaction around it too', function (bool $stored, bool $nested): void {
    raceBench($nested);

    $target = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Target']);
    if ($stored) {
        resolve(SaveRedirect::class)->handle('/old', 410);
    }
    $before = [Redirect::query()->pluck('status')->all(), auditEvents()];
    Event::fake([RedirectSaved::class]);

    $refused = function () use ($target): void {
        rowGone($target, '/^select \* from .kami_entries. where .*.site./');

        expect(fn () => resolve(SaveRedirect::class)->handle('/old', 301, $target))
            ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe(['target' => ['This Entry cannot be a target: it is gone, in the Trash, or has no address.']]));
    };

    $nested ? DB::transaction(function () use ($refused): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();
        $refused();
    }) : $refused();

    expect([Redirect::query()->pluck('status')->all(), auditEvents()])->toBe($before);
    Event::assertNotDispatched(RedirectSaved::class);
})->with(['new' => [false], 'changed' => [true]])->with(['alone' => [false], 'nested' => [true]]);

it('stores the Submission a visitor sent from a page another request deleted for good, in a transaction around it too', function (bool $nested): void {
    raceBench($nested);

    $page = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Contact', 'status' => 'published']);
    Event::fake([SubmissionStored::class]);

    $store = function () use ($page): Submission {
        rowGone($page);

        return resolve(StoreSubmission::class)->handle('contact', ['name' => 'Ada', 'email' => 'ada@example.test', 'message' => 'Hello'], 'fr', $page);
    };

    $submission = $nested ? DB::transaction(function () use ($store): Submission {
        // Its first read: InnoDB answers every later plain one as of now.
        Entry::query()->count();

        return $store();
    }) : $store();

    expect(Submission::query()->sole())->id->toBe($submission->id)->entry_id->toBeNull()->data->toEqual(['name' => 'Ada', 'email' => 'ada@example.test', 'message' => 'Hello'])
        ->and(DB::table('kami_form_deliveries')->where('submission_id', $submission->id)->exists())->toBeTrue();
    Event::assertDispatchedTimes(SubmissionStored::class, 1);
})->with(['alone' => [false], 'nested' => [true]]);

it('ends in the usual refusal when a transaction with several attempts runs again, on a MariaDB that locks no row changed since the transaction first read', function (Closure $prepare, string $lastRead, Closure $late, Closure $act, string $refusal): void {
    snapshotIsolation();
    $given = $prepare();
    $stored = fn (): array => [DB::table('kami_entries')->count(), DB::table('kami_media')->count(), auditEvents()];
    $before = [];
    onceAfterQuery($lastRead, function () use ($given, $late, $stored, &$before): void {
        $before = DB::usingConnection('other', function () use ($given, $late, $stored): array {
            $late($given);

            return $stored();
        });
    });
    $runs = 0;

    expect(function () use ($given, $act, &$runs): void {
        DB::transaction(function () use ($given, $act, &$runs): void {
            $runs++;
            // Its first read, which every later one answers as of.
            Entry::query()->count();
            $act($given);
        }, attempts: 3);
    })->toThrow(ValidationException::class, $refusal)
        // The first run ends in the database's error, the second in the refusal.
        ->and($runs)->toBe(2)
        ->and($stored())->toBe($before);
})->with([
    'a deletion of an Entry given a child' => [
        trashedPage(...),
        '/^select exists.*parent_id/',
        fn (Entry $parent) => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Late'])->forceFill(['parent_id' => $parent->id])->save(),
        fn (Entry $parent) => resolve(DeleteEntry::class)->handle(Entry::query()->withUnpublished()->withTrashed()->findOrFail($parent->id)),
        'Delete its children first: Late.',
    ],
    'a deletion of a Media item now used' => [
        fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png')),
        '/^select count.*kami_references/',
        fn (Media $media) => resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Late', 'cover' => $media->id]),
        fn (Media $media) => resolve(DeleteMedia::class)->handle(Media::query()->findOrFail($media->id)),
        'An Entry uses this item: Late.',
    ],
    'a save under a Parent now gone' => [
        fn (): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Parent']),
        '/^select exists.*kami_entries/',
        fn (Entry $parent) => deleteForGood($parent),
        fn (Entry $parent) => resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Child', 'parent' => $parent->id]),
        'The selected parent is invalid.',
    ],
])->skip(fn (): bool => DB::getDriverName() !== 'mariadb', 'A setting of MariaDB alone.');

it('moves an Entry on the second run of a transaction, the first having failed in SaveEntry once its row was written', function (): void {
    snapshotIsolation();
    $parent = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Parent']);
    $entry = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Child']);
    // The Translation, which `SaveEntry` writes after the Entry.
    onceAfterQuery('/^select exists.*kami_entries/', fn () => DB::connection('other')->table('kami_translations')->where('entry_id', $entry->id)->update(['meta_title' => 'Late']));
    $runs = 0;

    DB::transaction(function () use ($parent, $entry, &$runs): void {
        $runs++;
        Entry::query()->count();
        resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Moved', 'parent' => $parent->id], $entry);
    }, attempts: 3);

    expect($runs)->toBe(2)
        ->and(Entry::query()->withUnpublished()->findOrFail($entry->id))->parent_id->toBe($parent->id)->title->toBe('Moved')->meta_title->toBe('Late');
})->skip(fn (): bool => DB::getDriverName() !== 'mariadb', 'A setting of MariaDB alone.');
