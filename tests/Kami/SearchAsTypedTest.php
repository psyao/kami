<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Livewire\GlobalSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Psyao\Kami\Admin\Internal\AuditEventResource\ListAuditEvents;
use Psyao\Kami\Admin\Internal\EntryResource\EditEntry;
use Psyao\Kami\Admin\Internal\EntryResource\ListEntries;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Workbench\App\Content\Article;
use Workbench\App\Content\Project;

uses(RefreshDatabase::class);

const MARKED = 'Rate 5_0% c\\d!';
const PLAIN = 'Rate 5x00 cxd';

/** What a select of the admin finds, by the keys of what it offers. */
function pickedFrom(string $field): Closure
{
    $project = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Site']);
    $select = entriesPage(EditEntry::class, parameters: ['record' => $project->id], type: 'project')->instance()->getSchema('form')->getComponent($field);

    return fn (string $search): array => array_keys($select->getSearchResults($search));
}

it('finds only what holds the text typed, wildcards included, whatever the case', function (Closure $create, Closure $searching): void {
    Storage::fake('local');
    $marked = $create(MARKED);
    $plain = $create(PLAIN);
    $search = $searching();

    foreach (['_', '%', '\\', '!', '5_0%'] as $typed) {
        expect($search($typed))->toBe([$marked], "Searching for {$typed}");
    }

    expect($search('RATE 5'))->toEqualCanonicalizing([$marked, $plain]);
})->with([
    'the Audit log\'s User filter' => [
        fn (string $name) => auditUser($name)->getKey(),
        function (): Closure {
            $filter = entriesPage(ListAuditEvents::class, type: null)->instance()->getTable()->getFilter('user')?->getFormField();

            return fn (string $search): array => array_keys($filter?->getSearchResults($search) ?? []);
        },
    ],
    'the list of Entries' => [
        fn (string $title) => resolve(SaveEntry::class)->handle(Article::class, ['title' => $title])->id,
        function (): Closure {
            $list = entriesPage(ListEntries::class);

            return fn (string $search): array => $list->searchTable($search)->instance()->getTableRecords()->modelKeys();
        },
    ],
    'an Entry picker' => [
        fn (string $title) => resolve(SaveEntry::class)->handle(Article::class, ['title' => $title])->id,
        fn (): Closure => pickedFrom('related'),
    ],
    'a Media picker' => [
        fn (string $alt) => resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['alt' => $alt])->id,
        fn (): Closure => pickedFrom('cover'),
    ],
    'the global search' => [
        function (string $title): string {
            resolve(SaveEntry::class)->handle(Article::class, ['title' => $title]);

            return $title;
        },
        function (): Closure {
            $page = entriesPage(GlobalSearch::class, type: null);
            Filament::bootCurrentPanel();

            return fn (string $search): array => $page->set('search', $search)->instance()->getResults()?->getCategories()->flatten()->map(fn ($result): string => (string) $result->title)->all() ?? [];
        },
    ],
]);
