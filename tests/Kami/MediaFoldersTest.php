<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Media\Actions\DeleteMediaFolder;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\Events\MediaFolderDeleted;
use Psyao\Kami\Media\Events\MediaFolderSaved;
use Psyao\Kami\Media\Events\MediaSaved;
use Psyao\Kami\Media\Internal\FolderTree;
use Psyao\Kami\Media\Internal\MoveMedia;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Media\MediaFolder;
use Psyao\Kami\Routing\Internal\PageCache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
});

function mediaFolder(string $name, ?MediaFolder $parent = null): MediaFolder
{
    return resolve(SaveMediaFolder::class)->handle(['name' => $name, 'parent' => $parent?->id]);
}

/** A folder of another Site, which no action of this one writes. */
function foreignMediaFolder(): string
{
    $id = (string) Str::ulid();
    DB::table('kami_media_folders')->insert(['id' => $id, 'site' => 'elsewhere', 'name' => 'Elsewhere']);

    return $id;
}

/** @return array<string, list<string>> What an action refuses, by key. */
function mediaRefusal(Closure $action): array
{
    try {
        $action();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

it('creates a folder at the top level and one inside it, read back both ways', function (): void {
    $events = mediaFolder('  Events ');
    $spring = mediaFolder('Spring', $events);
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $spring->id]);

    expect($events->fresh()?->only(['site', 'name', 'parent_id']))->toBe(['site' => 'default', 'name' => 'Events', 'parent_id' => null])
        ->and($events->children()->sole()->is($spring))->toBeTrue()
        ->and($spring->parent?->is($events))->toBeTrue()
        ->and($spring->media()->sole()->is($media))->toBeTrue()
        ->and($media->folder?->is($spring))->toBeTrue();
});

it('renames a folder and moves it with everything in it, back to the top level too', function (): void {
    $events = mediaFolder('Events');
    $archive = mediaFolder('Archive');
    $spring = mediaFolder('Spring', $events);
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $spring->id]);

    $renamed = resolve(SaveMediaFolder::class)->handle(['name' => 'Festivals'], $events);
    resolve(SaveMediaFolder::class)->handle(['parent' => $archive->id], $events);

    // The caller's own model is the one saved.
    expect($renamed)->toBe($events)
        ->and($events->fresh()?->only(['name', 'parent_id']))->toBe(['name' => 'Festivals', 'parent_id' => $archive->id])
        ->and($spring->fresh()?->parent_id)->toBe($events->id)
        ->and($media->fresh()?->folder_id)->toBe($spring->id);

    resolve(SaveMediaFolder::class)->handle(['parent' => null], $events);

    expect($events->fresh()?->only(['name', 'parent_id']))->toBe(['name' => 'Festivals', 'parent_id' => null]);
});

it('changes the folder as stored, not as the caller loaded it', function (): void {
    $events = mediaFolder('Events');
    $archive = mediaFolder('Archive');
    $loaded = MediaFolder::query()->findOrFail($events->id);
    resolve(SaveMediaFolder::class)->handle(['parent' => $archive->id], $events);

    resolve(SaveMediaFolder::class)->handle(['parent' => null], $loaded);

    expect($events->fresh()?->parent_id)->toBeNull();
});

it('refuses a name already taken under the same parent, and only there', function (): void {
    $events = mediaFolder('Events');
    $spring = mediaFolder('Spring', $events);
    $inner = mediaFolder('Events', $events);
    $taken = ['name' => [__('kami::admin.media.folders.taken')]];

    expect(mediaRefusal(fn () => mediaFolder(' Events ')))->toBe($taken)
        ->and(mediaRefusal(fn () => mediaFolder('Spring', $events)))->toBe($taken)
        ->and(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle(['name' => 'Events'], $spring)))->toBe($taken)
        // A move meets the names where it lands.
        ->and(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle(['parent' => null], $inner)))->toBe($taken)
        ->and($spring->name)->toBe('Spring')
        ->and($spring->fresh()?->name)->toBe('Spring')
        ->and($inner->fresh()?->parent_id)->toBe($events->id)
        ->and(MediaFolder::query()->count())->toBe(3);
});

it('refuses a move into the folder itself or one of its descendants', function (): void {
    $events = mediaFolder('Events');
    $spring = mediaFolder('Spring', $events);
    $stage = mediaFolder('Stage', $spring);
    $inside = ['parent' => [__('kami::admin.media.folders.inside')]];

    expect(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle(['parent' => $events->id], $events)))->toBe($inside)
        ->and(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle(['parent' => $stage->id], $events)))->toBe($inside)
        ->and($events->fresh()?->parent_id)->toBeNull();
});

it('refuses a move into the folder itself whatever the letter case of its id', function (): void {
    $events = mediaFolder('Events');

    // MySQL and MariaDB find the folder, SQLite and PostgreSQL none: refused either way.
    expect(array_keys(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle(['parent' => strtoupper($events->id)], $events))))->toBe(['parent'])
        ->and($events->fresh()?->parent_id)->toBeNull();
});

it('refuses a parent of another Site or that does not exist', function (Closure $parent): void {
    $events = mediaFolder('Events');
    $refused = ['parent' => [__('kami::admin.media.folders.elsewhere')]];
    $parent = $parent();

    expect(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle(['name' => 'Spring', 'parent' => $parent])))->toBe($refused)
        ->and(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle(['parent' => $parent], $events)))->toBe($refused)
        ->and(MediaFolder::query()->where('site', 'default')->pluck('parent_id', 'name')->all())->toBe(['Events' => null]);
})->with(['another Site' => [fn () => foreignMediaFolder()], 'unknown' => [fn () => '01jd0000000000000000000000']]);

it('refuses to change a folder of another Site', function (): void {
    $folder = MediaFolder::query()->findOrFail(foreignMediaFolder());

    resolve(SaveMediaFolder::class)->handle(['name' => 'Events'], $folder);
})->throws(InvalidArgumentException::class);

it('refuses values it cannot store', function (array $values, string $key): void {
    expect(array_keys(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle($values))))->toBe([$key])
        ->and(MediaFolder::query()->count())->toBe(0);
})->with([
    'no name' => [[], 'name'],
    'a blank name' => [['name' => '  '], 'name'],
    'a name too long' => [['name' => str_repeat('a', 256)], 'name'],
    'a parent that is no id' => [['name' => 'Events', 'parent' => ['x']], 'parent'],
    'an unknown key' => [['name' => 'Events', 'site' => 'default'], 'site'],
]);

it('refuses to blank the name of a stored folder', function (): void {
    $events = mediaFolder('Events');

    expect(array_keys(mediaRefusal(fn () => resolve(SaveMediaFolder::class)->handle(['name' => ''], $events))))->toBe(['name']);
});

it('deletes an empty folder, and refuses one holding Media or folders', function (): void {
    $events = mediaFolder('Events');
    $spring = mediaFolder('Spring', $events);
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $spring->id]);
    $refused = ['folder' => [__('kami::admin.media.folders.not_empty')]];

    expect(mediaRefusal(fn () => resolve(DeleteMediaFolder::class)->handle($events)))->toBe($refused)
        ->and(mediaRefusal(fn () => resolve(DeleteMediaFolder::class)->handle($spring)))->toBe($refused)
        ->and(MediaFolder::query()->count())->toBe(2);

    resolve(SaveMedia::class)->handle(null, ['folder' => null], $media);
    resolve(DeleteMediaFolder::class)->handle($spring);
    resolve(DeleteMediaFolder::class)->handle($events);

    expect(MediaFolder::query()->count())->toBe(0)
        ->and(Media::query()->sole()->folder_id)->toBeNull();
});

it('dispatches one event per write that changes something, after commit, and records no Audit event', function (): void {
    $seen = new ArrayObject;
    Event::listen([MediaFolderSaved::class, MediaFolderDeleted::class], fn (object $event) => $seen->append($event));
    $actor = auditUser();

    $events = resolve(SaveMediaFolder::class)->handle(['name' => 'Events'], actor: $actor);
    resolve(SaveMediaFolder::class)->handle(['name' => 'Festivals'], $events);
    $before = DB::table('kami_media_folders')->get()->all();
    $this->travel(1)->minutes();
    // Nothing changes: the same values, a refusal, a rollback.
    resolve(SaveMediaFolder::class)->handle(['name' => 'Festivals ', 'parent' => null], $events);
    mediaRefusal(fn () => mediaFolder('Festivals'));
    rescue(fn () => DB::transaction(function (): never {
        mediaFolder('Spring');

        throw new RuntimeException('Rolled back');
    }), report: false);

    expect(DB::table('kami_media_folders')->get()->all())->toEqual($before);

    resolve(DeleteMediaFolder::class)->handle($events, $actor);
    resolve(DeleteMediaFolder::class)->handle($events, $actor);

    expect($seen)->toHaveCount(3)
        ->and([$seen[0]->folder->id, $seen[0]->created, $seen[0]->actor])->toBe([$events->id, true, $actor])
        ->and([$seen[1]->folder->name, $seen[1]->created, $seen[1]->actor])->toBe(['Festivals', false, null])
        ->and([$seen[2]->folderId, $seen[2]->site, $seen[2]->actor])->toBe([$events->id, 'default', $actor])
        ->and(auditEvents())->toBe([]);
});

it('files a Media item, moves it and takes it out, changing none of its URLs', function (): void {
    $events = mediaFolder('Events');
    $archive = mediaFolder('Archive');
    $photo = resolve(SaveMedia::class)->handle(fixture('media/rotated-gps.jpg'));
    $brochure = resolve(SaveMedia::class)->handle(fixture('media/brochure.pdf'));
    $urls = fn (): array => [$photo->fresh()?->url(), $photo->fresh()?->url('admin-thumb'), $brochure->fresh()?->url()];
    $before = $urls();

    foreach ([$events->id, $archive->id, '', null] as $folder) {
        resolve(SaveMedia::class)->handle(null, ['folder' => $folder], $photo);
        resolve(SaveMedia::class)->handle(null, ['folder' => $folder], $brochure);

        expect([$photo->fresh()?->folder_id, $brochure->fresh()?->folder_id])->toBe([$folder ?: null, $folder ?: null])
            ->and($urls())->toBe($before);
    }
});

it('keeps a Media item in its folder when the value is left out, a replaced file included', function (): void {
    $events = mediaFolder('Events');
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $events->id]);

    resolve(SaveMedia::class)->handle(null, ['credit' => 'Ada'], $media);
    resolve(SaveMedia::class)->handle(fixture('media/rotated-gps.jpg'), media: $media);

    expect($media->fresh()?->folder_id)->toBe($events->id);
});

it('refuses to file a Media item in a folder of another Site or that does not exist, storing nothing', function (Closure $folder): void {
    $refused = ['folder' => [__('kami::admin.media.folders.elsewhere')]];
    $folder = $folder();

    expect(mediaRefusal(fn () => resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $folder])))->toBe($refused)
        ->and(Media::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['another Site' => [fn () => foreignMediaFolder()], 'unknown' => [fn () => '01jd0000000000000000000000']]);

/** What another request does right after the action has read the folders. */
function afterFoldersRead(Closure $meanwhile): void
{
    $done = false;

    DB::listen(function (QueryExecuted $query) use ($meanwhile, &$done): void {
        if (! $done && preg_match('/^select .*kami_media_folders/', $query->sql) === 1) {
            $done = true;
            $meanwhile();
        }
    });
}

it('refuses a folder deleted since the action found it, changing nothing', function (Closure $write): void {
    $folder = mediaFolder('Spring');
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    $files = Storage::disk('local')->allFiles();
    Event::fake([MediaSaved::class]);
    afterFoldersRead(fn () => DB::table('kami_media_folders')->where('id', $folder->id)->delete());

    expect(mediaRefusal(fn () => $write($folder->id, $media)))->toBe(['folder' => [__('kami::admin.media.folders.elsewhere')]])
        ->and(Media::query()->pluck('folder_id', 'id')->all())->toBe([$media->id => null])
        ->and(Storage::disk('local')->allFiles())->toBe($files);
    Event::assertNothingDispatched();
})->with([
    'a move' => [fn (string $folder, Media $media) => resolve(MoveMedia::class)->handle([$media->id], $folder)],
    'a new Media item' => [fn (string $folder) => resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $folder])],
    'a stored Media item' => [fn (string $folder, Media $media) => resolve(SaveMedia::class)->handle(null, ['folder' => $folder], $media)],
]);

it('refuses to delete a folder filled since the action found it empty, with no event', function (Closure $fill): void {
    $folder = mediaFolder('Spring');
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    $moved = mediaFolder('Moved');
    Event::fake([MediaFolderDeleted::class]);
    // Its last check before the deletion is on the folders inside it.
    afterFoldersRead(fn () => $fill($folder->id, $media->id, $moved->id));

    expect(mediaRefusal(fn () => resolve(DeleteMediaFolder::class)->handle($folder)))->toBe(['folder' => [__('kami::admin.media.folders.not_empty')]])
        ->and($folder->fresh())->not->toBeNull();
    Event::assertNothingDispatched();
})->with([
    'with a Media item' => [fn (string $folder, string $media) => DB::table('kami_media')->where('id', $media)->update(['folder_id' => $folder])],
    'with a folder' => [fn (string $folder, string $media, string $moved) => DB::table('kami_media_folders')->where('id', $moved)->update(['parent_id' => $folder])],
]);

it('gives any other database error as it is', function (Closure $write): void {
    $folder = mediaFolder('Spring');
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    DB::beforeExecuting(function (string $query): void {
        preg_match('/^(update|delete from) .kami_media/', $query) === 1 && throw new QueryException('testing', $query, [], new PDOException('disk full'));
    });

    expect(fn () => $write($folder, $media))->toThrow(QueryException::class, 'disk full');
})->with([
    'a move' => [fn (MediaFolder $folder, Media $media) => resolve(MoveMedia::class)->handle([$media->id], $folder->id)],
    'a save' => [fn (MediaFolder $folder, Media $media) => resolve(SaveMedia::class)->handle(null, ['folder' => $folder->id], $media)],
    'a folder renamed' => [fn (MediaFolder $folder) => resolve(SaveMediaFolder::class)->handle(['name' => 'Autumn'], $folder)],
    'a deletion' => [fn (MediaFolder $folder) => resolve(DeleteMediaFolder::class)->handle($folder)],
]);

it('refuses a folder that is no id', function (): void {
    expect(array_keys(mediaRefusal(fn () => resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => ['x']]))))->toBe(['folder']);
});

it('moves Media items together to a folder or out of any, in one write and one new Content version, with no event', function (): void {
    // The test's own: parallel processes share the skeleton's storage/, and its Content version.
    $this->app->useStoragePath($storage = temporaryPath());
    $spring = mediaFolder('Spring');
    [$first, $second, $filed, $other] = array_map(fn (array $values): Media => resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), $values), [[], [], ['folder' => $spring->id], []]);
    $folderOf = fn (Media $media): ?string => $media->fresh()?->folder_id;
    $url = $first->url();
    Event::fake([MediaSaved::class]);
    $versions = [PageCache::version()];
    DB::enableQueryLog();

    // The one already there is not counted.
    expect(resolve(MoveMedia::class)->handle([$first->id, $second->id, $filed->id], $spring->id))->toBe(2);

    $writes = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_starts_with($query, 'update'));
    $versions[] = PageCache::version();
    expect($writes)->toHaveCount(1)
        ->and(array_map($folderOf, [$first, $second, $filed, $other]))->toBe([$spring->id, $spring->id, $spring->id, null])
        ->and($first->fresh()?->url())->toBe($url);

    expect(resolve(MoveMedia::class)->handle([$first->id, $filed->id, $other->id], null))->toBe(2);
    $versions[] = PageCache::version();
    expect(array_map($folderOf, [$first, $second, $filed, $other]))->toBe([null, $spring->id, null, null])
        ->and(array_unique($versions))->toHaveCount(3);

    // Nothing to move: no new version.
    expect(resolve(MoveMedia::class)->handle([$first->id], null))->toBe(0)
        ->and(PageCache::version())->toBe($versions[2]);
    Event::assertNotDispatched(MediaSaved::class);

    File::deleteDirectory($storage);
});

it('refuses to move Media items to a folder of another Site or that does not exist, moving none', function (Closure $folder): void {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));

    expect(mediaRefusal(fn () => resolve(MoveMedia::class)->handle([$media->id], $folder())))->toBe(['folder' => ['This folder does not exist in this Site.']])
        ->and($media->fresh()?->folder_id)->toBeNull();
})->with(['another Site' => [fn (): string => foreignMediaFolder()], 'unknown' => [fn (): string => (string) Str::ulid()]]);

it('reads the way down to every folder of the Site in one query, in the order of their paths', function (): void {
    $events = mediaFolder('événements');
    $spring = mediaFolder('Spring', $events);
    $zoo = mediaFolder('Zoo');
    $party = mediaFolder('Party', $spring);
    $brand = mediaFolder('Brand');
    foreignMediaFolder();

    $this->expectsDatabaseQueryCount(1);

    expect(FolderTree::trails('default'))->toBe([
        $brand->id => [$brand->id => 'Brand'],
        $events->id => [$events->id => 'événements'],
        $spring->id => [$events->id => 'événements', $spring->id => 'Spring'],
        $party->id => [$events->id => 'événements', $spring->id => 'Spring', $party->id => 'Party'],
        $zoo->id => [$zoo->id => 'Zoo'],
    ]);
});

it('still reads folders that concurrent moves left inside each other', function (): void {
    $first = mediaFolder('First');
    $second = mediaFolder('Second', $first);
    DB::table('kami_media_folders')->where('id', $first->id)->update(['parent_id' => $second->id]);

    expect(FolderTree::paths('default'))->toEqualCanonicalizing([$first->id => 'Second / First', $second->id => 'First / Second']);
});
