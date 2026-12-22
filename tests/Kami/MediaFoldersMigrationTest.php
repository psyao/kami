<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Psyao\Kami\Content\Actions\SaveEntry;
use Workbench\App\Content\Project;

uses(DatabaseMigrations::class);

// The test migrates again in a batch of its own, which the trait's closing rollback alone would undo, leaving a half-built schema
// on a database that outlives the test (MariaDB, MySQL, PostgreSQL) for the next test that reads it without migrating.
afterEach(fn () => Artisan::call('migrate:fresh', ['--force' => true]));

/** @return array<string, list<array<string, mixed>>> The rows of a library in use, without the column the migration adds. */
function libraryRows(): array
{
    return collect(['kami_media', 'kami_media_translations', 'kami_references'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => array_diff_key((array) $row, ['folder_id' => null]))->all()])
        ->all();
}

it('adds the folders to a library in use, keeping every Media item, Translation and Reference, both ways', function (): void {
    // With the later migration that indexes its column, which a rollback undoes first.
    $migration = ['--path' => array_map(fn (string $file): string => realpath(__DIR__ . "/../../database/migrations/{$file}.php"), ['2026_12_22_000001_create_kami_media_folders_table', '2026_12_22_000002_index_kami_media_newest_first']), '--realpath' => true, '--force' => true];
    Artisan::call('migrate:rollback', $migration);

    // Rows as an earlier release left them: `SaveMedia` is today's.
    $ids = [];
    foreach (['one', 'two', 'three'] as $name) {
        $ids[] = $id = (string) Str::ulid();
        DB::table('kami_media')->insert(['id' => $id, 'site' => 'default', 'file' => "media/{$id}.png", 'name' => $name, 'mime' => 'image/png', 'family' => 'image', 'size' => 1, 'width' => 1, 'height' => 1, 'checksum' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['fr', 'en'] as $locale) {
            DB::table('kami_media_translations')->insert(['id' => (string) Str::ulid(), 'media_id' => $id, 'locale' => $locale, 'alt' => "{$name} {$locale}"]);
        }
    }
    resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'cover' => $ids[0], 'gallery' => [$ids[0], $ids[1]]], locale: 'fr');
    $before = libraryRows();
    expect(array_map(count(...), $before))->toBe(['kami_media' => 3, 'kami_media_translations' => 6, 'kami_references' => 3]);

    Artisan::call('migrate', $migration);

    expect(libraryRows())->toEqual($before)
        ->and(DB::table('kami_media')->whereNotNull('folder_id')->count())->toBe(0);

    // The keys still hold: an item in use, then a folder holding one, cannot go. Each in a transaction, as PostgreSQL aborts the one a query fails in.
    $parent = (string) Str::ulid();
    $child = (string) Str::ulid();
    DB::table('kami_media_folders')->insert(['id' => $parent, 'site' => 'default', 'parent_id' => null, 'name' => 'Events']);
    DB::table('kami_media_folders')->insert(['id' => $child, 'site' => 'default', 'parent_id' => $parent, 'name' => 'Events']);
    DB::table('kami_media')->where('id', $ids[2])->update(['folder_id' => $child]);

    expect(fn () => DB::transaction(fn () => DB::table('kami_media')->where('id', $ids[0])->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('kami_media_folders')->where('id', $child)->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('kami_media_folders')->where('id', $parent)->delete()))->toThrow(QueryException::class);

    Artisan::call('migrate:rollback', $migration);

    expect(libraryRows())->toEqual($before)
        ->and(Schema::hasColumn('kami_media', 'folder_id'))->toBeFalse()
        ->and(Schema::hasTable('kami_media_folders'))->toBeFalse();

    Artisan::call('migrate', $migration);
});

it('adds the Focal point to a library in use, at the centre, both ways', function (): void {
    $migration = ['--path' => realpath(__DIR__ . '/../../database/migrations/2026_12_22_000003_add_focal_point_to_kami_media_table.php'), '--realpath' => true, '--force' => true];
    Artisan::call('migrate:rollback', $migration);
    expect(Schema::hasColumns('kami_media', ['focal_x']))->toBeFalse();

    $id = (string) Str::ulid();
    DB::table('kami_media')->insert(['id' => $id, 'site' => 'default', 'file' => "media/{$id}.png", 'name' => 'one', 'mime' => 'image/png', 'family' => 'image', 'size' => 1, 'width' => 1, 'height' => 1, 'checksum' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('kami_media_translations')->insert(['id' => (string) Str::ulid(), 'media_id' => $id, 'locale' => 'fr', 'alt' => 'Un']);
    resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'cover' => $id], locale: 'fr');
    $before = libraryRows();

    Artisan::call('migrate', $migration);

    $added = ['focal_x' => null, 'focal_y' => null];
    expect(libraryRows())->toEqual([...$before, 'kami_media' => [[...$before['kami_media'][0], ...$added]]]);

    DB::table('kami_media')->where('id', $id)->update(['focal_x' => 0.123, 'focal_y' => 1]);
    Artisan::call('migrate:rollback', $migration);
    expect(libraryRows())->toEqual($before);

    Artisan::call('migrate', $migration);
});

it('indexes the library newest first in place of the folder\'s own index, both ways', function (): void {
    $migration = ['--path' => realpath(__DIR__ . '/../../database/migrations/2026_12_22_000002_index_kami_media_newest_first.php'), '--realpath' => true, '--force' => true];
    $indexed = fn (): array => collect(Schema::getIndexes('kami_media'))->pluck('columns')->filter(fn (array $columns): bool => array_intersect($columns, ['created_at', 'folder_id']) !== [])->values()->all();
    $new = [['created_at', 'id'], ['folder_id', 'created_at', 'id']];

    expect($indexed())->toEqualCanonicalizing($new);

    // The foreign key keeps an index: MySQL and MariaDB refuse to drop its last one.
    Artisan::call('migrate:rollback', $migration);
    expect($indexed())->toBe([['folder_id']]);

    Artisan::call('migrate', $migration);
    expect($indexed())->toEqualCanonicalizing($new);
});

it('holds one folder of a name under a parent in the database itself, comparing bytes', function (?string $parent): void {
    $insert = function (string $name, ?string $under): string {
        $id = (string) Str::ulid();
        DB::transaction(fn () => DB::table('kami_media_folders')->insert(['id' => $id, 'site' => 'default', 'parent_id' => $under, 'name' => $name]));

        return $id;
    };
    $under = $parent === null ? null : $insert($parent, null);
    $insert('Été', $under);

    // What the later of two concurrent creations meets, whatever it read before.
    expect(fn () => $insert('Été', $under))->toThrow(UniqueConstraintViolationException::class);

    $insert('été', $under);
    $insert('Ete', $under);
    expect(DB::table('kami_media_folders')->where('parent_id', $under)->count())->toBe(3);
})->with(['at the top level' => [null], 'inside a folder' => ['Events']]);
