<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\ContentType;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Internal\EntrySnapshot;
use Psyao\Kami\Content\Taxonomy;
use Psyao\Kami\Facades\Kami;

uses(RefreshDatabase::class);

/** What a home page lists the latest of, and links one to the next. */
final class Chronicle extends ContentType
{
    #[Override]
    protected bool $archive = true;
}

/** Dated too, never listed among the Chronicles. */
final class Circular extends ContentType
{
    #[Override]
    protected bool $translatable = false;
}

/** A hierarchical Taxonomy, whose Terms may share a slug under two Parents. */
final class Shelf extends Taxonomy
{
    #[Override]
    protected bool $hierarchical = true;
}

/** A tree with no address: no Entry of it has a URL, whatever its Parent. */
final class Drawer extends ContentType
{
    #[Override]
    protected bool $hierarchical = true;

    #[Override]
    protected bool $routable = false;
}

beforeEach(function (): void {
    config(['kami.types' => [Chronicle::class, Circular::class, Shelf::class, Drawer::class]]);
    $this->travelTo('2026-11-01 10:00:00');
    app()->setLocale('fr');
});

/** @param array<string, mixed> $values */
function chronicle(string $title, int $daysAgo, array $values = [], string $type = Chronicle::class): Entry
{
    $locale = $type === Circular::class ? null : 'fr';

    return resolve(SaveEntry::class)->handle($type, ['title' => $title, 'status' => 'published', 'published_at' => now()->subDays($daysAgo), ...$values], locale: $locale);
}

it('lists the visible Entries newest first, two of the same moment by id', function (): void {
    chronicle('Oldest', 3);
    chronicle('Newest', 1);
    chronicle('Twin, first saved', 2);
    chronicle('Twin, last saved', 2);
    chronicle('Draft', 0, ['status' => 'draft']);
    chronicle('Scheduled', -1);
    chronicle('Other type', 0, type: Circular::class);

    $query = Entry::query()->ofType(Chronicle::class)->newestFirst();

    expect((clone $query)->limit(3)->get()->pluck('title')->all())->toBe(['Newest', 'Twin, last saved', 'Twin, first saved'])
        ->and((clone $query)->count())->toBe(4)
        ->and((clone $query)->cursorPaginate(3)->pluck('title')->all())->toBe(['Newest', 'Twin, last saved', 'Twin, first saved']);
});

it('sorts by the date of the Translation read', function (): void {
    $save = resolve(SaveEntry::class);
    $early = chronicle('Tôt', 5);
    $late = chronicle('Tard', 4);
    $save->handle(Chronicle::class, ['title' => 'Early', 'status' => 'published', 'published_at' => now()->subDay()], $early, 'en');
    $save->handle(Chronicle::class, ['title' => 'Late', 'status' => 'published', 'published_at' => now()->subDays(2)], $late, 'en');

    expect(Entry::query()->ofType(Chronicle::class)->newestFirst()->get()->pluck('title')->all())->toBe(['Tard', 'Tôt'])
        ->and(Entry::query()->ofType(Chronicle::class)->inLocale('en')->newestFirst()->get()->pluck('title')->all())->toBe(['Early', 'Late']);
});

it('filters by publication date and by type, as the guide names their columns, on every page', function (): void {
    $limit = CarbonImmutable::parse('2026-01-01', 'Europe/Zurich')->utc();
    $before = chronicle('Just before', 0, ['published_at' => '2025-12-31 22:59:59']);
    resolve(SaveEntry::class)->handle(Chronicle::class, ['title' => 'Later in English', 'status' => 'published', 'published_at' => '2026-02-01'], $before, 'en');
    chronicle('On the limit', 0, ['published_at' => '2025-12-31 23:00:00']);
    chronicle('Since', 3);
    chronicle('Draft', 2, ['status' => 'draft']);
    chronicle('Scheduled', -1);
    chronicle('Other type, old', 0, ['published_at' => '2020-01-01'], Circular::class);
    chronicle('Other type, new', 2, type: Circular::class);
    chronicle('Type not listed', 1, type: Drawer::class);

    $chronicles = fn (string $locale) => Entry::query()->ofType(Chronicle::class)->inLocale($locale)->newestFirst();
    $both = Entry::query()->whereIn('kami_entries.type', ['chronicle', 'circular'])->newestFirst()->where(fn (Builder $query): Builder => $query
        ->where('kami_entries.type', 'circular')->orWhere('kami_translations.published_at', '>=', $limit));
    $first = (clone $both)->cursorPaginate(2);

    expect($chronicles('fr')->where('kami_translations.published_at', '<', $limit)->get()->pluck('title')->all())->toBe(['Just before'])
        ->and($chronicles('en')->where('kami_translations.published_at', '>=', $limit)->get()->pluck('title')->all())->toBe(['Later in English'])
        ->and($first->pluck('title')->all())->toBe(['Other type, new', 'Since'])
        ->and((clone $both)->cursorPaginate(2, cursor: $first->nextCursor())->pluck('title')->all())->toBe(['On the limit', 'Other type, old']);
});

it('keeps Drafts and Scheduled Entries with withUnpublished(), before or after the sort', function (): void {
    chronicle('Visible', 2);
    chronicle('Draft', 1, ['status' => 'draft']);
    chronicle('Scheduled', -1);

    expect(Entry::query()->ofType(Chronicle::class)->withUnpublished()->newestFirst()->get()->pluck('title')->all())->toBe(['Scheduled', 'Draft', 'Visible'])
        ->and(Entry::query()->ofType(Chronicle::class)->newestFirst()->withUnpublished()->get()->pluck('title')->all())->toBe(['Scheduled', 'Draft', 'Visible']);
});

it('gives an Entry the one published just before and just after it, in the listing\'s order', function (): void {
    chronicle('Oldest', 4);
    $first = chronicle('Twin, first saved', 3);
    $last = chronicle('Twin, last saved', 3);
    chronicle('Draft', 2, ['status' => 'draft']);
    chronicle('Other type', 2, type: Circular::class);
    $newest = chronicle('Newest', 1);
    chronicle('Scheduled', -1);

    expect([$first->previousEntry()?->title, $first->nextEntry()?->title])->toBe(['Oldest', 'Twin, last saved'])
        ->and([$last->previousEntry()?->title, $last->nextEntry()?->title])->toBe(['Twin, first saved', 'Newest'])
        ->and([$newest->previousEntry()?->title, $newest->nextEntry()?->title])->toBe(['Twin, last saved', null]);
});

it('reads the neighbours in the Locale of the Entry, the \'*\' Translation of an untranslatable type included', function (): void {
    $save = resolve(SaveEntry::class);

    foreach (['Un' => 3, 'Deux' => 2, 'Trois' => 1] as $title => $daysAgo) {
        $entry = chronicle($title, $daysAgo);

        if ($title !== 'Deux') {
            $save->handle(Chronicle::class, ['title' => "{$title} en", 'status' => 'published', 'published_at' => now()->subDays($daysAgo)], $entry, 'en');
        }
    }

    chronicle('Plain, old', 2, type: Circular::class);
    chronicle('Plain, new', 1, type: Circular::class);

    $english = Entry::query()->ofType(Chronicle::class)->inLocale('en')->newestFirst()->first();
    expect($english?->previousEntry()?->title)->toBe('Un en')
        ->and(Entry::query()->ofType(Circular::class)->newestFirst()->first()?->previousEntry()?->title)->toBe('Plain, old');
});

it('has no neighbours for an Entry with no publication date, or not saved', function (): void {
    chronicle('Visible', 1);
    $draft = resolve(SaveEntry::class)->handle(Chronicle::class, ['title' => 'Draft'], locale: 'fr');

    expect([$draft->previousEntry(), $draft->nextEntry(), (new Entry)->previousEntry()])->toBe([null, null, null]);
});

it('has no neighbours in the Preview of a dated Entry never saved', function (): void {
    chronicle('Visible', 1);
    $draft = ['locale' => 'fr', 'data' => ['title' => 'New', 'slug' => 'new', 'status' => 'draft', 'published_at' => '2026-11-01 09:00:00']];
    $entry = EntrySnapshot::rebuild(EntrySnapshot::capture(new Chronicle, null, $draft, 'fr'));

    expect([$entry->previousEntry(), $entry->nextEntry()])->toBe([null, null]);
});

it('skips the neighbours under a hidden Parent, as an Archive leaves them out, and keeps those of a type with no URL', function (): void {
    chronicle('Oldest', 40, type: Shelf::class);
    $hidden = chronicle('Hidden', 39, ['status' => 'draft'], Shelf::class);

    // More than one batch.
    foreach (range(1, 12) as $n) {
        chronicle("Under it {$n}", 38 - $n, ['parent' => $hidden->id], Shelf::class);
    }

    $newest = chronicle('Newest', 1, type: Shelf::class);
    chronicle('Loose, old', 2, type: Drawer::class);
    $loose = chronicle('Loose, new', 1, type: Drawer::class);

    expect($newest->previousEntry()?->title)->toBe('Oldest')
        ->and($newest->previousEntry()?->nextEntry()?->title)->toBe('Newest')
        ->and($loose->previousEntry()?->title)->toBe('Loose, old');
});

it('refuses a cursor over Drafts, whose date may be missing, and pages them with paginate()', function (): void {
    chronicle('Visible', 1);
    resolve(SaveEntry::class)->handle(Chronicle::class, ['title' => 'Draft'], locale: 'fr');
    $query = Entry::query()->ofType(Chronicle::class)->newestFirst()->withUnpublished();

    expect(fn () => (clone $query)->cursorPaginate(1))->toThrow(LogicException::class, 'paginate()')
        ->and((clone $query)->paginate(1)->total())->toBe(2);
});

it('finds an Entry by its slug in the Locale read, a Draft or an unknown one never', function (): void {
    $entry = chronicle('Mûr', 1, ['slug' => 'mûr']);
    resolve(SaveEntry::class)->handle(Chronicle::class, ['title' => 'Ripe', 'status' => 'published'], $entry, 'en');
    chronicle('Draft', 1, ['slug' => 'draft', 'status' => 'draft']);
    $find = fn (string $slug, string $locale = 'fr'): ?string => Entry::query()->ofType(Chronicle::class)->inLocale($locale)->whereSlug($slug)->first()?->title;

    expect($find('mûr'))->toBe('Mûr')
        // As an address, which Kami reads in lowercase.
        ->and($find('MÛR'))->toBe('Mûr')
        ->and($find('ripe', 'en'))->toBe('Ripe')
        ->and($find('ripe'))->toBeNull()
        // MySQL's and MariaDB's default collations would take it for `mûr`.
        ->and($find('mur'))->toBeNull()
        // MySQL's and MariaDB's binary collation ignores a trailing space.
        ->and($find('ripe ', 'en'))->toBeNull()
        ->and($find('draft'))->toBeNull()
        ->and($find('unknown'))->toBeNull()
        ->and(Entry::query()->ofType(Circular::class)->whereSlug('mûr')->first())->toBeNull()
        ->and(Entry::query()->ofType(Chronicle::class)->withUnpublished()->whereSlug('draft')->first()?->title)->toBe('Draft');
});

it('finds every Term sharing a slug under two Parents', function (): void {
    $save = resolve(SaveEntry::class);
    $term = fn (string $title, ?Entry $parent = null): Entry => $save->handle(Shelf::class, ['title' => $title, 'status' => 'published', 'parent' => $parent?->id], locale: 'fr');
    $term('Live', $term('Music'));
    $term('Live', $term('Video'));

    expect(Entry::query()->ofType(Shelf::class)->whereSlug('live')->get()->map->url()->sort()->values()->all())
        ->toBe([url('/shelf/music/live'), url('/shelf/video/live')]);
});

it('refuses another Locale once a scope has read the first', function (Closure $scope): void {
    expect(fn () => $scope(Entry::query()->ofType(Chronicle::class))->inLocale('en'))->toThrow(LogicException::class, 'inLocale()');
})->with([
    'newestFirst()' => [fn ($query) => $query->newestFirst()],
    'whereSlug()' => [fn ($query) => $query->whereSlug('one')],
]);

it('gives the address of an Archive in a Locale, none for a type without one or a Locale not declared', function (): void {
    expect(Kami::archiveUrl(Chronicle::class))->toBe(url('/chronicle'))
        ->and(Kami::archiveUrl('chronicle', 'en'))->toBe(url('/en/chronicle'))
        ->and(Kami::archiveUrl(Chronicle::class, 'xx'))->toBeNull()
        ->and(Kami::archiveUrl(Circular::class))->toBeNull()
        ->and(fn () => Kami::archiveUrl('chronicles'))->toThrow(InvalidArgumentException::class, 'chronicles');
});

it('reads a listing, both neighbours and a slug in a fixed number of queries', function (): void {
    foreach (range(1, 6) as $daysAgo) {
        chronicle("Day {$daysAgo}", $daysAgo);
    }

    $entry = Entry::query()->ofType(Chronicle::class)->whereSlug('day-3')->sole();

    // Two each: the Entries, then their Translations. A type with Fields adds one, for its table.
    $this->expectsDatabaseQueryCount(8);
    Entry::query()->ofType(Chronicle::class)->newestFirst()->limit(5)->get();
    Entry::query()->ofType(Chronicle::class)->whereSlug('day-3')->get();
    $entry->previousEntry();
    $entry->nextEntry();
});
