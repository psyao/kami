<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Workbench\App\Content\Page;

uses(DatabaseMigrations::class);

beforeEach(fn () => $this->app->useStoragePath(temporaryPath()));

// As in `WasPublicMigrationTest`: the test migrates again in a batch of its own.
afterEach(fn () => Artisan::call('migrate:fresh', ['--force' => true]));

it('keeps what the former rule still had to announce, and nothing it had announced', function (?string $lastRun, array $awaiting) {
    $save = fn (string $title, string $publishedAt, string $status = 'published') => resolve(SaveEntry::class)
        ->handle(Page::class, ['title' => $title, 'status' => $status, 'published_at' => "2026-11-10 {$publishedAt}"], locale: 'fr');
    $this->travelTo('2026-11-10 09:00:00');
    $save('Announced', '09:10:00');
    $save('Since the last run', '09:59:30');
    $save('To come', '11:00:00');
    $save('Draft', '11:00:00', 'draft');
    $trashed = $save('Due in the Trash', '09:30:00');
    $announcedThenTrashed = $save('Trashed once announced', '09:10:00');
    $this->travelTo('2026-11-10 09:20:00');
    resolve(TrashEntry::class)->handle($trashed);
    resolve(TrashEntry::class)->handle($announcedThenTrashed);
    $this->travelTo('2026-11-10 10:00:00');
    $save('Published by its save', '09:59:40');
    $migration = ['--path' => realpath(__DIR__ . '/../../database/migrations') . '/2026_12_25_000000_add_announces_at_to_kami_translations_table.php', '--realpath' => true, '--force' => true];
    Artisan::call('migrate:rollback', $migration);

    if ($lastRun !== null) {
        File::ensureDirectoryExists(storage_path('framework/kami'));
        touch(storage_path('framework/kami/announced-at'), now()->setTimeFromTimeString($lastRun)->getTimestamp());
    }

    Artisan::call('migrate', $migration);

    expect(DB::table('kami_translations')->whereNotNull('announces_at')->orderBy('title')->get(['title', 'announces_at'])->map(fn (object $row): array => [$row->title, substr((string) $row->announces_at, 0, 19)])->all())
        ->toBe($awaiting);
})->with([
    'the command has run' => ['09:59:00', [['Due in the Trash', '2026-11-10 09:30:00'], ['Since the last run', '2026-11-10 09:59:30'], ['To come', '2026-11-10 11:00:00']]],
    'the command never ran' => [null, [['Due in the Trash', '2026-11-10 09:30:00'], ['To come', '2026-11-10 11:00:00']]],
]);
