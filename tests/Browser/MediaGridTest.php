<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Workbench\App\Content\Article;
use Workbench\App\Content\Project;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');

    // From the oldest, `ada`, to the newest, `eve`: the modal lists them the other way round.
    foreach (['ada', 'bob', 'cleo', 'dan', 'eve'] as $age => $name) {
        $this->media[$name] = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'))->id;
        DB::table('kami_media')->where('id', $this->media[$name])->update(['name' => $name, 'created_at' => now()->subHour()->addMinutes($age)]);
    }
});

/** The page once this expression gives this value: Alpine redraws the grid, then returns the focus, just after the click or the key. */
function assertBecomes(mixed $page, string $expression, mixed $expected): mixed
{
    for ($tries = 0; $tries < 40 && $page->script($expression) !== $expected; $tries++) {
        usleep(50_000);
    }

    expect($page->script($expression))->toBe($expected);

    return $page;
}

/** The names the grid shows, in order. */
function assertGridOrder(mixed $page, string $names): mixed
{
    return assertBecomes($page, "[...document.querySelectorAll('.kami-admin-media-grid-name')].map((name) => name.textContent).join(' ')", $names);
}

/** The accessible name of the control holding the focus. */
function assertFocused(mixed $page, string $name): mixed
{
    return assertBecomes($page, "document.activeElement.getAttribute('aria-label')", $name);
}

/** Counts Livewire's requests from now on, in `window.requests`. */
function countRequests(mixed $page): void
{
    $page->script("() => { window.requests = 0; Livewire.hook('request', () => { window.requests++ }) }");
}

it('builds a gallery from the library and reorders it with the keyboard alone, sending nothing before the save', function (): void {
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'gallery' => [$this->media['ada']]]);

    $page = assertGridOrder(signIn()->navigate("/admin/projects/{$entry->id}/edit"), 'ada')
        ->keys('internal:role=button[name="Add from the library: Gallery"s]', 'Enter')
        ->assertSee('Already added')
        // Named after the item, not its id, in a table that arrives with its modal (`kami.js`).
        ->assertPresent('.fi-ta-record-checkbox[aria-label*="cleo"]')
        ->assertMissing('.fi-ta-record-checkbox[aria-label*="ada"]');
    assertAxeClean(idle($page), admin: true)
        ->keys('.fi-ta-record-checkbox[aria-label*="bob"]', 'Space')
        ->keys('.fi-ta-record-checkbox[aria-label*="eve"]', 'Space')
        ->keys('.fi-ta-record-checkbox[aria-label*="cleo"]', 'Space')
        ->keys('internal:role=dialog >> internal:role=button[name="Add"s]', 'Enter')
        ->assertSee('3 items added.');

    assertAxeClean(idle(assertGridOrder($page, 'ada eve cleo bob')), admin: true);
    countRequests($page);

    assertGridOrder($page->keys('internal:role=button[name="Move ada one place later"s]', 'Enter'), 'eve ada cleo bob')
        ->assertPresent('internal:role=status >> text="ada moved to position 2 of 4."');
    assertFocused($page, 'Move ada one place later');

    // At an end, the button used is disabled: the focus goes to the other one.
    assertGridOrder($page->keys('internal:role=button[name="Move ada one place earlier"s]', 'Enter'), 'ada eve cleo bob');
    assertFocused($page, 'Move ada one place later');

    $position = 'internal:role=textbox[name="Position of bob, of 4"s]';
    assertGridOrder($page->fill($position, '2')->keys($position, 'Enter'), 'ada bob eve cleo');
    assertFocused($page, 'Position of bob, of 4');

    // Past the end is the last place; what is no number changes nothing; Tab takes the place typed, and goes on to the item's next control, past the button disabled at the end.
    assertGridOrder($page->fill($position, '99')->keys($position, 'Enter'), 'ada eve cleo bob');
    $page->fill($position, 'x')->keys($position, 'Enter');
    expect($page->script('document.activeElement.value'))->toBe('4');
    assertGridOrder($page->fill($position, '1')->keys($position, 'Tab'), 'bob ada eve cleo');
    assertFocused($page, 'Remove bob');

    assertGridOrder($page->keys('internal:role=button[name="Remove eve"s]', 'Enter'), 'bob ada cleo')
        ->assertPresent('internal:role=status >> text="eve removed from this field. Items: 3."');
    assertFocused($page, 'Remove cleo');
    expect($page->script('window.requests'))->toBe(0);

    $page->press('Save changes')->assertSee('Saved')->assertNoJavaScriptErrors();

    expect(Entry::query()->withUnpublished()->with('gallery')->findOrFail($entry->id)->gallery->pluck('name')->all())->toBe(['bob', 'ada', 'cleo'])
        ->and(DB::table('kami_media')->count())->toBe(5);

    foreach ([visit("/admin/projects/{$entry->id}/edit", ['reducedMotion' => 'reduce'])->inDarkMode(), visit("/admin/projects/{$entry->id}/edit", ['reducedMotion' => 'reduce'])->on()->mobile()] as $page) {
        assertAxeClean(idle(assertGridOrder($page, 'bob ada cleo')), admin: true);
        assertAxeClean(idle($page->click('internal:role=button[name="Add from the library: Gallery"s]')->assertPresent('.fi-ta-record-checkbox[aria-label*="dan"]')), admin: true)
            ->assertNoJavaScriptErrors();
    }
});

it('reorders by dragging, several times over, sending nothing before the save', function (): void {
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'gallery' => array_values($this->media)]);
    $page = assertGridOrder(signIn()->navigate("/admin/projects/{$entry->id}/edit"), 'ada bob cleo dan eve');
    $item = fn (int $position): string => ".kami-admin-media-grid li:nth-of-type({$position}) .kami-admin-media-grid-preview";
    countRequests($page);

    assertGridOrder($page->drag($item(1), $item(3)), 'bob cleo ada dan eve')
        ->assertPresent('internal:role=status >> text="ada moved to position 3 of 5."');
    assertGridOrder($page->drag($item(5), $item(1)), 'eve bob cleo ada dan');
    assertGridOrder($page->drag($item(2), $item(4)), 'eve cleo ada bob dan');
    expect($page->script('window.requests'))->toBe(0);

    $page->press('Save changes')->assertSee('Saved')->assertNoJavaScriptErrors();

    expect(Entry::query()->withUnpublished()->with('gallery')->findOrFail($entry->id)->gallery->pluck('name')->all())->toBe(['eve', 'cleo', 'ada', 'bob', 'dan']);
});

it('says which item left the library before the save, once it is refused', function (): void {
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'gallery' => [$this->media['ada']]]);

    $page = signIn()->navigate("/admin/projects/{$entry->id}/edit")
        ->click('internal:role=button[name="Add from the library: Gallery"s]')
        ->click('.fi-ta-record-checkbox[aria-label*="eve"]')
        ->press('internal:role=dialog >> internal:role=button[name="Add"s]');
    assertGridOrder($page, 'ada eve');
    DB::table('kami_media')->where('id', $this->media['eve'])->delete();

    assertGridOrder($page->press('Save changes'), 'ada Item no longer in the library')
        ->click('internal:role=button[name="Remove Item no longer in the library"s]')
        ->press('Save changes')
        ->assertSee('Saved')
        ->assertNoJavaScriptErrors();
});

it('works in a Block\'s form, its library opened several times', function (): void {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada']);

    $page = signIn()->navigate("/admin/articles/{$entry->id}/edit")
        ->click('button[aria-label="Blocks"]')
        ->click('Slideshow')
        ->click('internal:role=button[name="Add from the library: Slides"s]')
        ->click('.fi-ta-record-checkbox[aria-label*="ada"]')
        ->click('.fi-ta-record-checkbox[aria-label*="bob"]')
        ->press('internal:role=dialog >> internal:role=button[name="Add"s]');
    // Given up once, then used: each opening shows the table, its marks up to date.
    assertGridOrder($page, 'bob ada')
        ->click('internal:role=button[name="Add from the library: Slides"s]')
        ->assertPresent('.fi-ta-record-checkbox[aria-label*="cleo"]')
        ->assertMissing('.fi-ta-record-checkbox[aria-label*="bob"]')
        ->press('internal:role=dialog[name="Add from the library: Slides"s] >> internal:role=button[name="Cancel"s]')
        ->assertMissing('.fi-ta-record-checkbox')
        ->click('internal:role=button[name="Add from the library: Slides"s]')
        ->click('.fi-ta-record-checkbox[aria-label*="cleo"]')
        ->press('internal:role=dialog >> internal:role=button[name="Add"s]');
    assertAxeClean(idle(assertGridOrder($page, 'bob ada cleo')), admin: true)
        ->click('internal:role=button[name="Move cleo one place earlier"s]');
    assertGridOrder($page, 'bob cleo ada');
    $item = fn (int $position): string => ".kami-admin-media-grid li:nth-of-type({$position}) .kami-admin-media-grid-preview";
    assertGridOrder($page->drag($item(1), $item(2)), 'cleo bob ada')
        ->press('Insert')
        ->assertMissing('.kami-admin-media-grid')
        ->press('Save changes')
        ->assertSee('Saved')
        ->assertNoJavaScriptErrors();

    expect(json_decode((string) DB::table('kami_type_article')->where(['entry_id' => $entry->id, 'locale' => 'fr'])->value('body'), true)['content'][0]['attrs'])
        ->toBe(['handle' => 'slideshow', 'data' => ['slides' => [$this->media['cleo'], $this->media['bob'], $this->media['ada']]]]);
});
