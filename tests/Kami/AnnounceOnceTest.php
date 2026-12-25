<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Psyao\Kami\Content\Actions\RestoreEntry;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Events\EntryPublished;
use Workbench\App\Content\Article;

// Not RefreshDatabase: a second connection sees nothing of its transaction.
uses(DatabaseMigrations::class);

const MOMENT = '2026-11-10 09:30:20';

beforeEach(function (): void {
    $this->app->useStoragePath(temporaryPath());
    openOtherConnection($this);

    if (DB::getDriverName() === 'mariadb') {
        snapshotIsolation();
    }

    $this->travelTo('2026-11-10 09:30:00');
    Artisan::call('kami:announce-publications');
    $this->entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Raced', 'author' => 'Ada', 'status' => 'published', 'published_at' => MOMENT]);
    $this->seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $this->seen->append($event->scheduled));
});

afterEach(fn () => closeOtherConnection($this));

/** What a request does with the Entry, read again as each request does. */
function racing(string $name, Entry $entry): Closure
{
    $read = fn (): Entry => Entry::query()->withUnpublished()->withTrashed()->findOrFail($entry->id);

    return match ($name) {
        'command' => fn () => Artisan::call('kami:announce-publications'),
        'save' => fn () => resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Edited.'], $read()),
        'restore' => fn () => resolve(RestoreEntry::class)->handle($read()),
        'save in a transaction' => fn () => DB::transaction(function () use ($read): void {
            resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Edited.'], $read());
            DB::table('kami_audit_events')->count();
        }),
    };
}

it('announces a Translation once when two requests meet after its moment', function (string $request, string $query, string $meanwhile) {
    if ($request === 'restore' || $meanwhile === 'restore') {
        $this->travelTo('2026-11-10 09:30:10');
        resolve(TrashEntry::class)->handle($this->entry);
    }

    $this->travelTo('2026-11-10 09:30:40');
    $staged = $wentThrough = false;
    onceAfterQuery($query, function () use ($meanwhile, &$staged, &$wentThrough): void {
        $staged = true;
        $wentThrough = anotherWrites(racing($meanwhile, $this->entry));
    });

    racing($request, $this->entry)();

    // Held back by a lock, the other request runs once this one is done.
    if (! $wentThrough) {
        racing($meanwhile, $this->entry)();
    }

    $this->travelTo('2026-11-10 09:31:00');
    Artisan::call('kami:announce-publications');

    expect($staged)->toBeTrue()
        ->and($this->seen->getArrayCopy())->toBe([true]);
})->with([
    'the command, during a save' => ['save', '/^update .kami_entries. /', 'command'],
    'the command, once a save has claimed it' => ['save', '/^update .kami_translations. /', 'command'],
    'the command, before a caller\'s transaction commits' => ['save in a transaction', '/^select count\(\*\) as .?aggregate.? from .kami_audit_events./', 'command'],
    'a save, during the command' => ['command', '/^select .*.entry_id., .locale. from .kami_translations. /', 'save'],
    'two saves' => ['save', '/^select \* from .kami_translations. where \(/', 'save'],
    'two runs of the command' => ['command', '/^select .*.entry_id., .locale. from .kami_translations. /', 'command'],
    'a restore, during the command' => ['command', '/^select .*.entry_id., .locale. from .kami_translations. /', 'restore'],
    'the command, during a restore' => ['restore', '/^insert into .kami_audit_events. /', 'command'],
    'the command, once a restore has read what it missed' => ['restore', '/^select .id., .locale. from .kami_translations. /', 'command'],
]);

it('announces a Translation once when its moment comes during a save', function (string $query) {
    $this->travelTo('2026-11-10 09:30:19');
    onceAfterQuery($query, fn () => $this->travelTo(MOMENT));

    racing('save', $this->entry)();
    $this->travelTo('2026-11-10 09:31:00');
    Artisan::call('kami:announce-publications');

    expect($this->seen->getArrayCopy())->toBe([true]);
})->with([
    'before its Translation is written' => ['/^update .kami_entries. /'],
    'as it finds nothing to claim' => ['/^update .kami_translations. .* .announces_at. <= /'],
    'once its Translation is written' => ['/^update .kami_translations. (?!.* .announces_at. <= )/'],
]);
