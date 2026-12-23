<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Psyao\Kami\Admin\Internal\AuditEventResource;
use Psyao\Kami\Admin\Internal\AuditEventResource\ListAuditEvents;
use Psyao\Kami\Admin\Internal\EntryResource;
use Psyao\Kami\Audit\Actions\RecordAuditEvent;
use Psyao\Kami\Audit\Internal\AuditEvent;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Menus\Actions\DeleteMenuItem;
use Psyao\Kami\Menus\Actions\SaveMenuItem;
use Psyao\Kami\Menus\MenuItem;
use Psyao\Kami\Redirects\Actions\DeleteRedirect;
use Psyao\Kami\Redirects\Actions\SaveRedirect;
use Psyao\Kami\Redirects\Redirect;
use Psyao\Kami\Users\Internal\Permissions;
use Workbench\App\Content\Article;
use Workbench\App\Content\Page;
use Workbench\App\Models\User;

uses(RefreshDatabase::class);

/** The Audit log in the admin, for a User holding the Role, or these Permissions under a Role of their own. */
function auditLog(string | array $role = 'administrator'): Testable
{
    signInWith($role);
    Filament::setCurrentPanel('admin');

    return Livewire::test(ListAuditEvents::class);
}

function auditRecord(string $event, mixed $subject = null, array $context = [], mixed $actor = null): AuditEvent
{
    resolve(RecordAuditEvent::class)->handle($event, $subject, $context, $actor);

    return AuditEvent::query()->latest('id')->firstOrFail();
}

it('takes kami.audit.view, which administrator holds and the Workbench editor does not', function () {
    signInWith('editor');
    $this->get('/admin/audit-events')->assertForbidden();

    signInWith(['kami.audit.view']);
    $this->get('/admin/audit-events')->assertOk();

    signInWith('administrator');
    $this->get('/admin/audit-events')->assertOk();
});

it('reads each row on its own: when in the Site’s time zone, who, what, on which subject, the Site, the IP and the context, newest first', function () {
    config(['kami.sites.default.timezone' => 'Europe/Zurich']);
    $ada = auditUser();
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello'], actor: $ada);
    $this->travelTo('2026-07-01 08:00:00');
    $published = auditRecord('kami.entries.published', $entry, ['locale' => 'en', 'featured' => true], $ada);
    $this->travelTo('2026-07-01 09:00:00');
    $cli = auditRecord('acme.cache.cleared');
    $this->travelBack();

    auditLog()
        ->assertCanSeeTableRecords([$cli, $published], inOrder: true)
        ->assertTableColumnFormattedStateSet('occurred_at', 'Jul 1, 2026 10:00:00', $published)
        ->assertTableColumnStateSet('actor', 'Ada Lovelace', $published)
        ->assertTableColumnStateSet('actor', 'Command line', $cli)
        ->assertTableColumnFormattedStateSet('event', 'Entry published', $published)
        ->assertTableColumnFormattedStateSet('event', 'acme.cache.cleared', $cli)
        ->assertTableColumnStateSet('subject', 'Entry: Hello', $published)
        ->assertTableColumnStateSet('site', 'default', $published)
        ->assertTableColumnStateSet('context', 'featured: true, locale: en', $published)
        ->assertSeeHtml(EntryResource::withConfiguration('article', fn (): string => EntryResource::editUrl($entry, null)));
});

it('names a deleted User by id, and shows a subject gone, or out of the User’s reach, by its id', function () {
    $gone = auditUser();
    $goneId = $gone->getKey();
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Secret']);
    $granted = auditRecord('kami.roles.granted', $gone, ['role' => 'editor'], $gone);
    $published = auditRecord('kami.entries.published', $entry, ['locale' => 'en']);
    $forgotten = auditRecord('kami.entries.force-deleted', ['entry', '01ARZ3NDEKTSV4RRFFQ69G5FAV']);
    User::withoutEvents(fn () => $gone->delete());

    auditLog(['kami.audit.view'])
        ->assertTableColumnStateSet('actor', "Deleted User ({$goneId})", $granted)
        ->assertTableColumnStateSet('subject', "User: Deleted User ({$goneId})", $granted)
        ->assertTableColumnStateSet('subject', "Entry: {$entry->id}", $published)
        ->assertTableColumnStateSet('subject', 'Entry: 01ARZ3NDEKTSV4RRFFQ69G5FAV', $forgotten)
        ->assertDontSeeHtml('Secret');
});

it('titles an Entry in the Trash, marked, with no link: it has no edit page', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello']);
    resolve(TrashEntry::class)->handle($entry);
    $trashed = AuditEvent::query()->where('event', 'kami.entries.trashed')->sole();

    auditLog()
        ->assertTableColumnStateSet('subject', 'Entry: Hello (in the Trash)', $trashed)
        ->assertDontSeeHtml(EntryResource::withConfiguration('article', fn (): string => EntryResource::editUrl($entry, null)));
});

// Its edit page would answer 403: titled, as one in the Trash is (#667).
it('titles, with no link, an Entry the User may not edit', function (string $status, array $permissions) {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello', 'author' => 'Ada', 'status' => $status]);
    $saved = auditRecord('kami.entries.saved', $entry);

    auditLog(['kami.audit.view', ...$permissions])
        ->assertTableColumnStateSet('subject', 'Entry: Hello', $saved)
        ->assertDontSeeHtml(EntryResource::withConfiguration('article', fn (): string => EntryResource::editUrl($entry, null)));
})->with([
    'without update' => ['draft', ['kami.entries.article.view']],
    'published, without publish (ADR 0019)' => ['published', ['kami.entries.article.view', 'kami.entries.article.update']],
]);

it('filters by a User acting or acted upon, deleted ones included, by event and by days of the Site’s time zone', function () {
    config(['kami.sites.default.timezone' => 'Europe/Zurich']);
    $ada = auditUser();
    $grace = auditUser();
    $this->travelTo('2026-07-01 22:30:00'); // 2 July in Zurich
    $byAda = auditRecord('acme.invoices.exported', actor: $ada);
    $this->travelTo('2026-07-03 10:00:00');
    $onAda = auditRecord('kami.auth.sign-in-failed', $ada);
    $byGrace = auditRecord('kami.roles.granted', $grace, ['role' => 'editor'], $grace);
    $this->travelBack();
    $graceId = (string) $grace->getKey();
    User::withoutEvents(fn () => $grace->delete());

    auditLog(['kami.audit.view'])
        ->filterTable('user', (string) $ada->getKey())
        ->assertCanSeeTableRecords([$byAda, $onAda])
        ->assertCanNotSeeTableRecords([$byGrace])
        ->resetTableFilters()
        ->filterTable('event', 'kami.roles.granted')
        ->assertCanSeeTableRecords([$byGrace])
        ->assertCanNotSeeTableRecords([$byAda, $onAda])
        ->resetTableFilters()
        ->filterTable('occurred_at', ['from' => '2026-07-02', 'until' => '2026-07-02'])
        ->assertCanSeeTableRecords([$byAda])
        ->assertCanNotSeeTableRecords([$onAda, $byGrace]);
});

it('searches Users by name as the editor types, a typed key of a deleted User included, reading no option from the log', function () {
    $katherine = auditUser('Katherine Johnson');
    auditUser('Grace Hopper');
    $gone = auditUser('Gone');
    $goneId = (string) $gone->getKey();
    User::withoutEvents(fn () => $gone->delete());
    auditRecord('kami.auth.sign-in-failed', $katherine);
    DB::enableQueryLog();
    $list = auditLog()->assertSuccessful();

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'distinct') && preg_match('/user_id|subject_id/', $sql) === 1))->toBeEmpty();

    $field = $list->instance()->getTable()->getFilter('user')?->getFormField();

    // A number past an integer key's range is no key: PostgreSQL would refuse it.
    expect(array_map(fn (string $search): array => $field?->getSearchResults($search) ?? [], ['kath', $goneId, 'nobody', '99999999999999999999']))
        ->toBe([[$katherine->getKey() => 'Katherine Johnson'], [$goneId => "Deleted User ({$goneId})"], [], []]);

    $list->filterTable('user', (string) $katherine->getKey())
        ->assertTableFilterExists('user', fn (SelectFilter $filter): bool => $filter->getIndicators()[0]->getLabel() === 'User: Katherine Johnson');
});

it('offers no way to create, edit or delete an event', function () {
    auditRecord('acme.cache.cleared');

    auditLog()
        ->assertActionDoesNotExist('create')
        ->assertTableActionDoesNotExist('edit')
        ->assertTableActionDoesNotExist('delete')
        ->assertTableBulkActionDoesNotExist('delete');

    expect(AuditEventResource::getPages())->toHaveKeys(['index'])->toHaveCount(1);
});

/** @param array<string, mixed> $values */
function auditMenuItem(array $values): AuditEvent
{
    resolve(SaveMenuItem::class)->handle('primary', $values);

    return AuditEvent::query()->where('event', 'kami.menu-items.created')->latest('id')->firstOrFail();
}

function auditRedirect(string $source): AuditEvent
{
    resolve(SaveRedirect::class)->handle($source, 410);

    return AuditEvent::query()->where('event', 'kami.redirects.created')->latest('id')->firstOrFail();
}

it('names a Menu item as its Menu’s list does, and a Redirect by its source, read now', function () {
    $page = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'À propos'], locale: 'fr');
    $labelled = auditMenuItem(['entry' => $page, 'label' => ['fr' => 'Avant', 'en' => 'Before']]);
    $titled = auditMenuItem(['entry' => $page]);
    $untitled = auditMenuItem(['entry' => resolve(SaveEntry::class)->handle(Page::class, [], locale: 'fr')]);
    $archive = auditMenuItem(['archive' => 'article']);
    $address = auditMenuItem(['url' => '/histoire', 'label' => ['en' => 'History']]);
    $redirect = auditRedirect('/?p=2');
    resolve(SaveMenuItem::class)->handle('primary', ['label' => ['fr' => 'Maintenant']], MenuItem::query()->findOrFail($labelled->subject_id));

    auditLog(['kami.audit.view', 'kami.menus.manage', 'kami.redirects.manage', 'kami.entries.page.view'])
        ->assertTableColumnStateSet('subject', 'Menu item: Maintenant', $labelled)
        ->assertTableColumnStateSet('subject', 'Menu item: À propos', $titled)
        ->assertTableColumnStateSet('subject', 'Menu item: Untitled', $untitled)
        ->assertTableColumnStateSet('subject', 'Menu item: Archive: Articles', $archive)
        ->assertTableColumnStateSet('subject', 'Menu item: /histoire', $address)
        ->assertTableColumnStateSet('subject', 'Redirect: /?p=2', $redirect);
});

it('shows a Menu item or a Redirect gone, or out of the User’s reach, by its id, and never the title of an Entry they may not view', function () {
    $page = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Secret'], locale: 'fr');
    $item = auditMenuItem(['entry' => $page]);
    $redirect = auditRedirect('/ancien');

    auditLog(['kami.audit.view'])
        ->assertTableColumnStateSet('subject', "Menu item: {$item->subject_id}", $item)
        ->assertTableColumnStateSet('subject', "Redirect: {$redirect->subject_id}", $redirect)
        ->assertDontSeeHtml('Secret');

    auditLog(['kami.audit.view', 'kami.menus.manage'])
        ->assertTableColumnStateSet('subject', 'Menu item: Restricted Entry', $item)
        ->assertDontSeeHtml('Secret');

    resolve(DeleteMenuItem::class)->handle(MenuItem::query()->findOrFail($item->subject_id));
    resolve(DeleteRedirect::class)->handle(Redirect::query()->findOrFail($redirect->subject_id));

    auditLog()
        ->assertTableColumnStateSet('subject', "Menu item: {$item->subject_id}", $item)
        ->assertTableColumnStateSet('subject', "Redirect: {$redirect->subject_id}", $redirect);
});

it('reads the subjects in one query per type, however many events the page holds', function () {
    $pages = array_map(fn (int $n): Entry => resolve(SaveEntry::class)->handle(Page::class, ['title' => "Page {$n}"], locale: 'fr'), range(1, 3));
    $record = function (int $n) use ($pages): void {
        auditMenuItem(['entry' => $pages[$n]]);
        auditRedirect("/ancien-{$n}");
        auditRecord('kami.media.deleted', resolve(SaveMedia::class)->handle(uploadedFixture('pixel.png', "photo-{$n}.png")));
    };
    $queries = function (): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        auditLog()->assertSee(['Menu item: Page 1', 'Media: photo-0']);
        $queries = array_column(DB::getQueryLog(), 'query');

        return [count($queries), ...array_map(
            fn (string $table): int => count(array_filter($queries, fn (string $sql): bool => preg_match("/from [`\"]{$table}[`\"]/", $sql) === 1)),
            ['kami_menu_items', 'kami_paths', 'kami_media', 'kami_entries', 'kami_translations'],
        )];
    };
    $record(0);
    $one = $queries();
    $record(1);
    $record(2);

    expect($one)->toBe([$one[0], 1, 1, 1, 1, 1])
        ->and($queries())->toBe($one);
});

// Read from the code, so an event added later is found with nothing to add here. A `kami.x.y` string that names no event fails too, and joins the exclusions (#721).
it('labels every event and subject type Kami records, and no other, in English and French', function (string $locale) {
    $source = collect(File::allFiles(dirname(__DIR__, 2) . '/src'))->map(fn (SplFileInfo $file): string => File::get($file->getPathname()))->implode("\n");
    $names = fn (string $pattern): array => array_values(array_unique(preg_match_all($pattern, $source, $matches) > 0 ? $matches[1] : []));
    $notEvents = [...Permissions::all(), 'kami.preview.banner'];
    $events = array_filter($names('/[\'"](kami\.[a-z-]+\.[a-z-]+)[\'"]/'), fn (string $name): bool => ! in_array($name, $notEvents, true) && ! Config::has($name));
    // The short names of `RecordAuditEvent`: `$subject instanceof Entry => 'entry'`.
    $subjects = $names('/\$subject instanceof \w+ => \[?\'([a-z-]+)\'/');

    $labelled = array_map(fn (string $key): string => "kami.{$key}", array_keys(Arr::dot(trans('kami::admin.audit.events', [], $locale))));
    $labelledSubjects = array_keys(trans('kami::admin.audit.subjects', [], $locale));

    // Compared as differences: a failure names the missing line, or the one no event reads.
    expect(array_values(array_diff($events, $labelled)))->toBe([])
        ->and(array_values(array_diff($labelled, $events)))->toBe([])
        ->and(array_values(array_diff($subjects, $labelledSubjects)))->toBe([])
        ->and(array_values(array_diff($labelledSubjects, $subjects)))->toBe([]);
})->with(['en', 'fr']);
