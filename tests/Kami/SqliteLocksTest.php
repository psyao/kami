<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Psyao\Kami\Content\Actions\DeleteEntry;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Menus\Actions\SaveMenuItem;
use Psyao\Kami\Menus\MenuItem;
use Workbench\App\Content\Page;

// A SQLite file of its own, whatever engine the suite runs on: in memory, a database has one connection only. In WAL, where a read alone holds no other request back.
beforeEach(function (): void {
    File::put($path = temporaryPath(), '');
    $this->file = ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true, 'journal_mode' => 'wal'];
    // Another request, which does not wait for its turn.
    config(['database.connections.file' => $this->file, 'database.connections.other' => [...$this->file, 'busy_timeout' => 0], 'database.default' => 'file']);
    $this->artisan('migrate')->assertSuccessful();
    DB::purge('file');
});

/** Saves a new Page while another request writes between its first read, of the last Position, and its first write; whether that write went through. */
function savePageWhileAnotherWrites(): bool
{
    $wrote = null;

    onceAfterQuery('/^select max\("position"\)/', function () use (&$wrote): void {
        try {
            $wrote = DB::connection('other')->table('kami_media_folders')->insert(['id' => '01', 'site' => 'default', 'name' => 'Another']);
        } catch (QueryException) {
            $wrote = false;
        }
    });

    resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Hello']);

    return $wrote ?? throw new LogicException('SaveEntry no longer reads the last Position before it writes.');
}

it('keeps another connection from writing between a read and a write of a save, with the settings kami:doctor names', function (): void {
    config(['database.connections.file' => [...$this->file, 'transaction_mode' => 'IMMEDIATE', 'busy_timeout' => 5000]]);

    expect(savePageWhileAnotherWrites())->toBeFalse()
        ->and(Entry::query()->withUnpublished()->count())->toBe(1);
});

it('loses a save to another connection that wrote between its read and its write, without them', function (): void {
    expect(fn () => savePageWhileAnotherWrites())->toThrow(QueryException::class, 'database is locked')
        ->and(DB::connection('other')->table('kami_media_folders')->count())->toBe(1)
        ->and(Entry::query()->withUnpublished()->count())->toBe(0);
});

it('deletes an Entry with a Menu item for good when another connection wrote between a read and a write of the deletion, without them', function (): void {
    $page = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Gone']);
    resolve(SaveMenuItem::class)->handle('primary', ['entry' => $page->id]);
    resolve(TrashEntry::class)->handle($page);
    onceAfterQuery('/^select "id", "parent_id", "position" from "kami_menu_items"/', fn () => DB::connection('other')->table('kami_media_folders')->insert(['id' => '01', 'site' => 'default', 'name' => 'Another']));

    resolve(DeleteEntry::class)->handle($page);

    expect(DB::connection('other')->table('kami_media_folders')->count())->toBe(1)
        ->and(Entry::query()->withUnpublished()->withTrashed()->count())->toBe(0)
        ->and(MenuItem::query()->count())->toBe(0);
});
