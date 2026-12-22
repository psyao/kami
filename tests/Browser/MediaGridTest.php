<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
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

/**
 * Copies of one SVG, `photo-1` the newest, older than those above. An SVG is shown as its own file, where a photo's thumbnail would be generated on its first request, hundreds of them.
 *
 * @param  array<string, mixed>  $values
 * @param  list<string>|null  $names
 * @return list<string> Their ids, in the order of their names.
 */
function galleryMedia(int $count, array $values = [], ?array $names = null): array
{
    $row = [...(array) DB::table('kami_media')->where('id', resolve(SaveMedia::class)->handle(fixture('media/logo.svg'))->id)->first(), ...$values];
    $rows = array_map(fn (int $n): array => [...$row, 'id' => (string) Str::ulid(), 'name' => $names[$n - 1] ?? "photo-{$n}", 'created_at' => now()->subHours(2)->subMinutes($n)], range(1, $count));
    DB::table('kami_media')->where('id', $row['id'])->delete();
    array_map(DB::table('kami_media')->insert(...), array_chunk($rows, 50));

    return array_column($rows, 'id');
}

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

it('opens folders in the modal and adds all that one shows, every page of it, with the keyboard alone', function (): void {
    $events = resolve(SaveMediaFolder::class)->handle(['name' => 'Events']);
    $spring = resolve(SaveMediaFolder::class)->handle(['name' => 'Spring', 'parent' => $events->id]);
    // Eleven in the folder, one more than a page shows; `bob` and `ada` stay out of it.
    galleryMedia(8, ['folder_id' => $spring->id]);
    DB::table('kami_media')->whereIn('id', [$this->media['cleo'], $this->media['dan'], $this->media['eve']])->update(['folder_id' => $spring->id]);
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'gallery' => [$this->media['cleo']]]);
    $folder = fn (string $name): string => "internal:role=dialog >> internal:role=navigation[name=\"Folders\"s] >> internal:role=button[name=\"{$name}\"s]";
    $focused = "document.activeElement.getAttribute('aria-current') && document.activeElement.textContent";

    $page = idle(assertGridOrder(signIn()->navigate("/admin/projects/{$entry->id}/edit"), 'cleo')
        ->keys('internal:role=button[name="Add from the library: Gallery"s]', 'Enter')
        ->assertPresent($folder('No folder')))
        // Ticked before a folder is opened, and kept.
        ->keys('.fi-ta-record-checkbox[aria-label*="bob"]', 'Space')
        ->keys($folder('Events'), 'Enter')
        ->assertPresent($folder('Spring'));
    assertBecomes($page, $focused, 'Events');
    assertAxeClean(idle($page), admin: true)->keys($folder('Spring'), 'Enter')->assertMissing($folder('Spring'));
    assertBecomes($page, $focused, 'Spring');
    assertAxeClean(idle($page), admin: true)
        ->keys('internal:role=dialog >> internal:role=button[name="Add all"s]', 'Enter')
        ->assertSee('11 items added.');

    assertGridOrder($page, 'cleo eve dan bob photo-1 photo-2 photo-3 photo-4 photo-5 photo-6 photo-7 photo-8');

    // Everything in that folder is in the Field by now: nothing to add, until an item is ticked elsewhere.
    idle($page->keys('internal:role=button[name="Add from the library: Gallery"s]', 'Enter')->assertPresent($folder('Events')))
        ->keys($folder('Events'), 'Enter')
        ->assertPresent($folder('Spring'));
    idle($page)->keys($folder('Spring'), 'Enter')->assertMissing($folder('Spring'));
    idle($page)->keys('internal:role=dialog >> internal:role=button[name="Add all"s]', 'Enter')
        ->assertPresent('internal:role=alert >> text="Nothing to add: no item listed here is missing from this field."');
    idle($page)->keys('internal:role=dialog >> internal:role=navigation[name="Breadcrumb"s] >> internal:role=button[name="Media"s]', 'Enter')
        ->assertPresent($folder('No folder'));
    idle($page)->keys('.fi-ta-record-checkbox[aria-label*="ada"]', 'Space')->keys($folder('Events'), 'Enter')->assertPresent($folder('Spring'));
    idle($page)->keys('internal:role=dialog >> internal:role=button[name="Add all"s]', 'Enter')->assertSee('1 item added.');
    assertGridOrder($page, 'cleo eve dan bob photo-1 photo-2 photo-3 photo-4 photo-5 photo-6 photo-7 photo-8 ada')->assertNoJavaScriptErrors();

    foreach ([visit("/admin/projects/{$entry->id}/edit", ['reducedMotion' => 'reduce'])->inDarkMode(), visit("/admin/projects/{$entry->id}/edit", ['reducedMotion' => 'reduce'])->on()->mobile()] as $page) {
        assertAxeClean(idle(assertGridOrder($page, 'cleo')->click('internal:role=checkbox[name="Select cleo"s]')->assertSee('Selected: 1')), admin: true)
            ->click('internal:role=button[name="Add from the library: Gallery"s]')
            ->click($folder('Events'))
            ->assertPresent($folder('Spring'));
        assertAxeClean(idle($page), admin: true)->assertNoJavaScriptErrors();
    }
});

it('adds none of a library too large to add at once, and says why', function (): void {
    galleryMedia(1000);
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'gallery' => [$this->media['ada']]]);

    $page = idle(signIn()->navigate("/admin/projects/{$entry->id}/edit")
        ->click('internal:role=button[name="Add from the library: Gallery"s]')
        ->assertPresent('.fi-ta-record-checkbox[aria-label*="eve"]'));
    countRequests($page);
    assertAxeClean($page->click('internal:role=dialog >> internal:role=button[name="Add all"s]')
        ->assertSee('Nothing was added: that makes 1,004 items, and at most 1,000 can be added at once.'), admin: true);
    expect($page->script('window.requests'))->toBe(0);

    // The filters narrow it.
    idle($page->fill('internal:role=dialog >> input[type=search]', 'eve')->assertMissing('.fi-ta-record-checkbox[aria-label*="dan"]'))
        ->assertDontSee('Nothing was added')
        ->click('internal:role=dialog >> internal:role=button[name="Add all"s]')
        ->assertSee('1 item added.');
    assertGridOrder($page, 'ada eve')->assertNoJavaScriptErrors();
});

it('sorts by name and removes a selection at once, each taken back by Undo, sending nothing before the save', function (): void {
    $photos = galleryMedia(3, names: ['photo-10', 'photo-2', 'Photo-1']);
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'gallery' => [...$photos, $this->media['eve'], $this->media['ada']]]);
    $page = assertGridOrder(signIn()->navigate("/admin/projects/{$entry->id}/edit"), 'photo-10 photo-2 Photo-1 eve ada')->assertMissing('internal:role=button[name="Undo"s]');
    $focused = 'document.activeElement.textContent.trim()';
    countRequests($page);

    assertGridOrder($page->keys('internal:role=button[name="Sort by name"s]', 'Enter'), 'ada eve Photo-1 photo-2 photo-10')
        ->assertPresent('internal:role=status >> text="Sorted by name. Items: 5."');
    assertGridOrder($page->keys('internal:role=button[name="Undo"s]', 'Enter'), 'photo-10 photo-2 Photo-1 eve ada')->assertMissing('internal:role=button[name="Undo"s]');
    assertBecomes($page, $focused, 'Sort by name');

    // Any other change of the list ends it.
    $page->keys('internal:role=button[name="Sort by name"s]', 'Enter')->keys('internal:role=button[name="Move ada one place later"s]', 'Enter');
    assertGridOrder($page, 'eve ada Photo-1 photo-2 photo-10')->assertMissing('internal:role=button[name="Undo"s]');
    // For good, even once the list is as the sort left it.
    assertGridOrder($page->keys('internal:role=button[name="Move ada one place earlier"s]', 'Enter'), 'ada eve Photo-1 photo-2 photo-10')->assertMissing('internal:role=button[name="Undo"s]');
    assertGridOrder($page->keys('internal:role=button[name="Move ada one place later"s]', 'Enter'), 'eve ada Photo-1 photo-2 photo-10');

    $page->keys('internal:role=checkbox[name="Select ada"s]', 'Space')->assertSee('Selected: 1');
    $page->script("document.querySelector('[aria-label=\"Select photo-2\"]').dispatchEvent(new MouseEvent('click', { bubbles: true, shiftKey: true }))");
    assertAxeClean($page->assertSee('Selected: 3'), admin: true);
    assertGridOrder($page->keys('internal:role=button[name="Remove from this field"s]', 'Enter'), 'eve photo-10')
        ->assertPresent('internal:role=status >> text="Removed from this field: 3. Items: 2."')
        ->assertDontSee('Selected:');
    assertBecomes($page, $focused, 'Undo');
    // A sort that finds the list in order changes nothing: "Undo" still takes the removal back.
    $page->keys('internal:role=button[name="Sort by name"s]', 'Enter')->assertPresent('internal:role=button[name="Undo"s]');
    assertGridOrder($page->keys('internal:role=button[name="Undo"s]', 'Enter'), 'eve ada Photo-1 photo-2 photo-10');

    $page->keys('internal:role=checkbox[name="Select eve"s]', 'Space')->keys('internal:role=checkbox[name="Select ada"s]', 'Space')
        ->keys('internal:role=button[name="Deselect all"s]', 'Enter')->assertDontSee('Selected:')
        ->keys('internal:role=checkbox[name="Select photo-2"s]', 'Space')
        ->keys('internal:role=button[name="Remove from this field"s]', 'Enter');
    assertGridOrder($page, 'eve ada Photo-1 photo-10');
    expect($page->script('window.requests'))->toBe(0);

    $page->press('Save changes')->assertSee('Saved')->assertNoJavaScriptErrors();

    expect(Entry::query()->withUnpublished()->with('gallery')->findOrFail($entry->id)->gallery->pluck('name')->all())->toBe(['eve', 'ada', 'Photo-1', 'photo-10'])
        ->and(DB::table('kami_media')->count())->toBe(8);
});

it('opens, reorders, prunes and saves a gallery of 718 pictures, loading each as it scrolls into view', function (): void {
    $ids = galleryMedia(718);
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'gallery' => $ids]);
    $loaded = "[...document.querySelectorAll('.kami-admin-media-grid img')].filter((image) => image.complete && image.naturalWidth > 0).length";
    $lastLoaded = "[...document.querySelectorAll('.kami-admin-media-grid img')].at(-1).naturalWidth > 0";

    $page = signIn();
    // Media are linked at the Site's address: here the test server's, or no picture would load.
    config(['kami.sites.default.url' => $page->script('location.origin')]);
    assertBecomes($page->navigate("/admin/projects/{$entry->id}/edit"), "document.querySelectorAll('.kami-admin-media-grid img').length", 718);
    $page->script("document.querySelector('.kami-admin-media-grid').scrollIntoView()");
    assertBecomes($page, "{$loaded} > 0", true);
    expect($page->script($loaded))->toBeLessThan(300)
        ->and($page->script($lastLoaded))->toBeFalse();

    // A move copies the list a few times, never once per thumbnail, which took it 0.9 s in place of 0.07 s. Counted, as a time depends on the machine.
    expect($page->script(<<<'JS'
        async () => {
            const values = Object.values;
            let copies = 0;
            Object.values = (list) => { copies += list?.length === 718; return values(list) };
            document.querySelector('[aria-label="Move photo-1 one place later"]').click();
            await new Promise((resolve) => setTimeout(resolve, 200));
            Object.values = values;
            return copies;
        }
        JS))->toBeGreaterThan(0)->toBeLessThan(20);

    $position = 'internal:role=textbox[name="Position of photo-718, of 718"s]';
    $page->fill($position, '1')->keys($position, 'Enter');
    assertBecomes($page, "document.querySelector('.kami-admin-media-grid-name').textContent", 'photo-718');
    $page->script("document.querySelector('.kami-admin-media-grid li:last-child').scrollIntoView()");
    assertBecomes($page, $lastLoaded, true);
    $page->click('internal:role=checkbox[name="Select photo-717"s]');
    // The bar follows the scroll: seen from the last thumbnail.
    assertBecomes($page, "(() => { const bar = document.querySelector('.kami-admin-media-grid-bar').getBoundingClientRect(); return bar.top >= 0 && bar.bottom <= innerHeight })()", true)
        ->click('internal:role=button[name="Remove from this field"s]')
        ->press('Save changes')
        ->assertSee('Saved')
        ->assertNoJavaScriptErrors();

    expect(DB::table('kami_references')->where('source_entry_id', $entry->id)->orderBy('position')->pluck('target_media_id')->all())
        ->toBe([$ids[717], $ids[1], $ids[0], ...array_slice($ids, 2, 714)]);

    // The pictures are proven above: left out, they spare the test's one server hundreds of requests.
    config(['kami.sites.default.url' => 'http://localhost']);
    $page = visit("/admin/projects/{$entry->id}/edit", ['reducedMotion' => 'reduce'])->on()->mobile();
    assertBecomes($page, "document.querySelectorAll('.kami-admin-media-grid img').length", 717);
    // The bar at its tallest, "Undo" and a selection together: going back up, the focus never lands under it (WCAG 2.4.11).
    $page->script("document.querySelector('.kami-admin-media-grid li:nth-child(100)').scrollIntoView()");
    $page->click('.kami-admin-media-grid li:nth-child(102) .kami-admin-media-grid-check')->click('internal:role=button[name="Remove from this field"s]')
        ->click('.kami-admin-media-grid li:nth-child(102) .kami-admin-media-grid-check')->assertPresent('internal:role=button[name="Undo"s]')->assertSee('Selected: 1');
    expect($page->script(<<<'JS'
        () => {
            const bar = () => document.querySelector('.kami-admin-media-grid-bar').getBoundingClientRect();
            const check = document.querySelector('.kami-admin-media-grid li:nth-child(50) .kami-admin-media-grid-check');
            // On screen already, right under the bar's last line: the browser scrolls only for its margin.
            check.scrollIntoView();
            scrollBy({ top: check.getBoundingClientRect().bottom - bar().bottom + 1, behavior: 'instant' });
            check.focus({ focusVisible: true });
            return check.getBoundingClientRect().top - bar().bottom;
        }
        JS))->toBeGreaterThanOrEqual(0);
    $page->assertNoJavaScriptErrors();
});
