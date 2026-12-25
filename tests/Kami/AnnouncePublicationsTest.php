<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Psyao\Kami\Content\Actions\RestoreEntry;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Events\EntryPublished;
use Psyao\Kami\Facades\Kami;
use Psyao\Kami\Routing\Internal\PageCache;
use Workbench\App\Content\Article;
use Workbench\App\Content\Label;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Parallel processes share the skeleton's public/, and an earlier test leaves its state in storage/.
    $this->app->usePublicPath($public = temporaryPath());
    $this->app->useStoragePath(temporaryPath());
    File::ensureDirectoryExists($public);
    Kami::routes();
});

function scheduledArticle(string $title, string $at, string $locale = 'fr'): Entry
{
    return resolve(SaveEntry::class)->handle(Article::class, ['title' => $title, 'author' => 'Ada', 'status' => 'published', 'published_at' => $at], locale: $locale);
}

/** @return list<string> The titles announced, each `scheduled`, with no actor. */
function announce(object $test, string $at): array
{
    $test->travelTo($at);
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event));

    $test->artisan('kami:announce-publications')->assertSuccessful();

    return array_map(function (EntryPublished $event): string {
        expect([$event->scheduled, $event->actor])->toBe([true, null]);

        return "{$event->locale}:{$event->entry->translation($event->locale)?->title}";
    }, $seen->getArrayCopy());
}

it('announces nothing on its first run, only what comes due after it', function () {
    $this->travelTo('2026-11-10 09:00:00');
    scheduledArticle('Passée', '2026-11-10 09:30:00');
    scheduledArticle('À venir', '2026-11-10 10:30:00');

    expect(announce($this, '2026-11-10 10:00:00'))->toBe([])
        ->and(announce($this, '2026-11-10 10:30:00'))->toBe(['fr:À venir']);
});

it('announces each Translation whose moment came since the last run, once', function () {
    $this->travelTo('2026-11-10 08:59:00');
    scheduledArticle('À la seconde du run', '2026-11-10 09:00:00');
    announce($this, '2026-11-10 09:00:00');
    $this->travelTo('2026-11-10 09:00:00');
    scheduledArticle('Juste après', '2026-11-10 09:00:01');
    $bilingual = scheduledArticle('À la minute', '2026-11-10 09:01:00');
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'On the minute', 'status' => 'published', 'published_at' => '2026-11-10 09:01:00'], $bilingual, 'en');
    resolve(SaveEntry::class)->handle(Label::class, ['title' => 'Partout', 'status' => 'published', 'published_at' => '2026-11-10 09:01:00'], locale: 'fr');
    scheduledArticle('Une seconde trop tard', '2026-11-10 09:01:01');

    expect(announce($this, '2026-11-10 09:01:00'))->toEqualCanonicalizing(['fr:Juste après', 'fr:À la minute', 'en:On the minute', '*:Partout'])
        ->and(announce($this, '2026-11-10 09:01:00'))->toBe([])
        ->and(announce($this, '2026-11-10 09:02:00'))->toBe(['fr:Une seconde trop tard']);
});

it('leaves out what a save already announced, Drafts and the Trash', function () {
    announce($this, '2026-11-10 09:00:00');
    $this->travelTo('2026-11-10 09:00:00');
    $edited = scheduledArticle('Modifiée après son heure', '2026-11-10 09:30:00');
    $trashed = scheduledArticle('Corbeille', '2026-11-10 09:30:00');
    $draft = scheduledArticle('Brouillon', '2026-11-10 09:30:00');
    resolve(SaveEntry::class)->handle(Article::class, ['status' => 'draft'], $draft);
    resolve(TrashEntry::class)->handle($trashed);
    $this->travelTo('2026-11-10 09:45:00');
    resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Encore.'], $edited);
    // Published by its save, since the last run: `SaveEntry` announced it.
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Antidatée', 'author' => 'Ada', 'status' => 'published', 'published_at' => '2026-11-10 09:15:00']);

    expect(announce($this, '2026-11-10 10:00:00'))->toBe([]);
});

it('lets a save after the moment announce a Translation the command has not, once', function () {
    $ada = User::forceCreate(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'secret']);
    announce($this, '2026-11-10 09:00:00');
    $this->travelTo('2026-11-10 09:00:00');
    $pending = scheduledArticle('En attente', '2026-11-10 09:30:00');
    $announced = scheduledArticle('Annoncée', '2026-11-10 09:10:00');
    announce($this, '2026-11-10 09:20:00');
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event));

    $this->travelTo('2026-11-10 09:45:00');
    resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Encore.'], $pending, actor: $ada);
    resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Encore.'], $pending);
    resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Encore.'], $announced);

    expect(array_map(fn (EntryPublished $event) => [$event->entry->id, $event->scheduled, $event->actor?->getAuthIdentifier()], $seen->getArrayCopy()))->toBe([[$pending->id, true, $ada->id]])
        ->and(announce($this, '2026-11-10 10:00:00'))->toBe([]);
});

it('leaves the announcement to the command\'s first run, which starts after the moment', function () {
    $this->travelTo('2026-11-10 09:00:00');
    $entry = scheduledArticle('Avant tout run', '2026-11-10 09:30:00');
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event));

    $this->travelTo('2026-11-10 09:45:00');
    resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Encore.'], $entry);

    expect($seen->getArrayCopy())->toBe([]);
});

it('lets a restore announce a Translation whose moment the command passed while it was in the Trash, once', function () {
    $ada = User::forceCreate(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'secret']);
    announce($this, '2026-11-10 09:00:00');
    $this->travelTo('2026-11-10 09:00:00');
    $passed = scheduledArticle('Passée dans la Corbeille', '2026-11-10 09:30:00');
    $uncovered = scheduledArticle('Après le dernier run', '2026-11-10 09:42:00');
    $upcoming = scheduledArticle('À venir', '2026-11-10 09:50:00');
    $visible = scheduledArticle('Déjà visible', '2026-11-10 09:05:00');
    $draft = scheduledArticle('Brouillon', '2026-11-10 09:30:00');
    resolve(SaveEntry::class)->handle(Article::class, ['status' => 'draft'], $draft);
    announce($this, '2026-11-10 09:06:00');
    $this->travelTo('2026-11-10 09:10:00');
    $entries = [$passed, $uncovered, $upcoming, $visible, $draft];
    foreach ($entries as $entry) {
        resolve(TrashEntry::class)->handle($entry);
    }
    announce($this, '2026-11-10 09:40:00');
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event));

    $this->travelTo('2026-11-10 09:45:00');
    foreach ($entries as $entry) {
        resolve(RestoreEntry::class)->handle(Entry::query()->withUnpublished()->withTrashed()->findOrFail($entry->id), $ada);
    }

    expect(array_map(fn (EntryPublished $event) => [$event->entry->id, $event->locale, $event->scheduled, $event->actor?->getAuthIdentifier()], $seen->getArrayCopy()))->toBe([[$passed->id, 'fr', true, $ada->id]])
        ->and(announce($this, '2026-11-10 10:00:00'))->toBe(['fr:Après le dernier run', 'fr:À venir']);
});

it('announces a Translation trashed, restored and trashed again around its moment once', function () {
    announce($this, '2026-11-10 09:00:00');
    $this->travelTo('2026-11-10 09:00:00');
    $entry = scheduledArticle('Deux fois', '2026-11-10 09:30:00');
    resolve(TrashEntry::class)->handle($entry);
    $this->travelTo('2026-11-10 09:10:00');
    resolve(RestoreEntry::class)->handle($entry);

    expect(announce($this, '2026-11-10 09:40:00'))->toBe(['fr:Deux fois']);

    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event));
    $this->travelTo('2026-11-10 09:42:00');
    resolve(TrashEntry::class)->handle($entry);
    $this->travelTo('2026-11-10 09:45:00');
    resolve(RestoreEntry::class)->handle($entry);

    expect($seen->getArrayCopy())->toBe([]);
});

it('lets a restore announce a Translation trashed after its moment, before the next run, once', function () {
    announce($this, '2026-11-10 09:30:00');
    $entry = scheduledArticle('Corbeille trop tôt', '2026-11-10 09:30:20');
    $this->travelTo('2026-11-10 09:30:40');
    resolve(TrashEntry::class)->handle($entry);
    announce($this, '2026-11-10 09:31:00');
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event->scheduled));

    $this->travelTo('2026-11-10 09:45:00');
    resolve(RestoreEntry::class)->handle($entry);

    expect($seen->getArrayCopy())->toBe([true])
        ->and(announce($this, '2026-11-10 09:46:00'))->toBe([]);
});

it('announces a Translation at its last date when it moves before its moment', function () {
    announce($this, '2026-11-10 09:00:00');
    $this->travelTo('2026-11-10 09:00:00');
    $later = scheduledArticle('Repoussée', '2026-11-10 09:30:00');
    $now = scheduledArticle('Avancée', '2026-11-10 09:30:00');
    resolve(SaveEntry::class)->handle(Article::class, ['published_at' => '2026-11-10 10:30:00'], $later);
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event->scheduled));
    resolve(SaveEntry::class)->handle(Article::class, ['published_at' => '2026-11-10 09:00:00'], $now);

    expect($seen->getArrayCopy())->toBe([false])
        ->and(announce($this, '2026-11-10 09:40:00'))->toBe([])
        ->and(announce($this, '2026-11-10 10:40:00'))->toBe(['fr:Repoussée']);
});

it('announces once a Translation visible before, scheduled again and saved after its new moment', function () {
    $this->travelTo('2026-11-10 09:10:00');
    $entry = scheduledArticle('De retour', '2026-11-10 09:05:00');
    resolve(SaveEntry::class)->handle(Article::class, ['published_at' => '2026-11-10 09:30:20'], $entry);
    announce($this, '2026-11-10 09:30:00');
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event->scheduled));

    $this->travelTo('2026-11-10 09:30:40');
    resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Une coquille corrigée.'], $entry);
    resolve(SaveEntry::class)->handle(Article::class, ['summary' => 'Une autre.'], $entry);

    expect($seen->getArrayCopy())->toBe([true])
        ->and(announce($this, '2026-11-10 09:31:00'))->toBe([]);
});

it('leaves a restore before the command\'s first run unannounced, as a save', function () {
    $this->travelTo('2026-11-10 09:00:00');
    $entry = scheduledArticle('Avant tout run', '2026-11-10 09:30:00');
    resolve(TrashEntry::class)->handle($entry);
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event));

    $this->travelTo('2026-11-10 09:45:00');
    resolve(RestoreEntry::class)->handle(Entry::query()->withUnpublished()->withTrashed()->findOrFail($entry->id));

    expect($seen->getArrayCopy())->toBe([]);
});

it('reports a failing listener once, announcing the others and never replaying them', function () {
    Exceptions::fake();
    announce($this, '2026-11-10 09:00:00');
    $this->travelTo('2026-11-10 09:00:00');
    scheduledArticle('Refusée', '2026-11-10 09:10:00');
    scheduledArticle('Acceptée', '2026-11-10 09:20:00');
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $event->entry->title === 'Refusée' ? throw new RuntimeException('Webhook down.') : null);
    $seen = new ArrayObject;
    Event::listen(EntryPublished::class, fn (EntryPublished $event) => $seen->append($event->entry->title));
    $this->travelTo('2026-11-10 09:30:00');

    $this->artisan('kami:announce-publications')->expectsOutputToContain('1 announcement failed in a listener')->assertFailed();

    expect($seen->getArrayCopy())->toBe(['Acceptée'])
        ->and(announce($this, '2026-11-10 09:31:00'))->toBe([]);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'Webhook down.');
});

it('leaves what is due to the next run when a read fails', function (int $failing) {
    announce($this, '2026-11-10 09:00:00');
    $this->travelTo('2026-11-10 09:00:00');
    scheduledArticle('Rattrapée', '2026-11-10 09:03:00');
    $queries = 0;
    DB::beforeExecuting(function () use (&$queries, $failing): void {
        if (++$queries === $failing) {
            throw new RuntimeException('Database down.');
        }
    });
    $this->travelTo('2026-11-10 09:05:00');

    expect(fn () => $this->artisan('kami:announce-publications')->run())->toThrow(RuntimeException::class, 'Database down.')
        ->and(announce($this, '2026-11-10 09:06:00'))->toBe(['fr:Rattrapée']);
})->with(['the Translations' => 1, 'their Entries' => 2]);

it('marks the sitemap stale once something was announced, recording no task run and keeping the Content version', function () {
    $this->travelTo('2026-11-10 09:00:00');
    scheduledArticle('Première', '2026-11-10 09:30:00');
    scheduledArticle('Seconde', '2026-11-10 10:30:00');
    // Past the page cache manifest's next change, which the sitemap reads on its own.
    $this->travelTo('2026-11-10 09:40:00');
    // The Article and Workbench's Article Archive in both Locales.
    $this->artisan('kami:sitemap')->expectsOutputToContain('Wrote the sitemap: 3 URLs.')->assertSuccessful();
    announce($this, '2026-11-10 09:40:00');
    $this->travelTo('2026-11-10 10:40:00');
    $this->artisan('kami:sitemap')->expectsOutputToContain('The sitemap is up to date.')->assertSuccessful();
    [$version, $runs] = [PageCache::version(), DB::table('kami_task_runs')->count()];

    expect(announce($this, '2026-11-10 10:40:00'))->toBe(['fr:Seconde'])
        ->and([PageCache::version(), DB::table('kami_task_runs')->count()])->toBe([$version, $runs]);
    // A build in the second of a write rebuilds once more, to be safe: the steps stay a minute apart.
    $this->travelTo('2026-11-10 10:41:00');
    $this->artisan('kami:sitemap')->expectsOutputToContain('Wrote the sitemap: 4 URLs.')->assertSuccessful();

    announce($this, '2026-11-10 10:50:00');
    $this->artisan('kami:sitemap')->expectsOutputToContain('The sitemap is up to date.')->assertSuccessful();
});

it('runs every minute from Kami::schedule()', function () {
    Kami::schedule();

    $event = collect(resolve(Schedule::class)->events())->first(fn (ScheduledEvent $event) => str_ends_with((string) $event->command, 'kami:announce-publications'));

    expect($event?->expression)->toBe('* * * * *');
});
