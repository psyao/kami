<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Psyao\Kami\Admin\Internal\EntryResource\CreateEntry;
use Psyao\Kami\Admin\Internal\EntryResource\EditEntry;
use Psyao\Kami\Admin\Internal\EntryResource\ListEntries;
use Psyao\Kami\Audit\Actions\RecordAuditEvent;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\ContentType;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Fields\Entries;
use Psyao\Kami\Content\Fields\Field as KamiField;
use Psyao\Kami\Content\Fields\Group;
use Psyao\Kami\Content\Fields\Repeater;
use Psyao\Kami\Content\Fields\Terms;
use Psyao\Kami\Content\Fields\Text;
use Psyao\Kami\Content\Fields\Textarea;
use Psyao\Kami\Content\GlobalSet;
use Psyao\Kami\Content\Internal\Translation;
use Psyao\Kami\Content\Singleton;
use Psyao\Kami\Content\Taxonomy;
use Psyao\Kami\Content\Term;
use Psyao\Kami\Facades\Kami;
use Psyao\Kami\Forms\Actions\StoreSubmission;
use Symfony\Component\Finder\SplFileInfo;
use Workbench\App\Content\Article;
use Workbench\App\Content\ArticleWithDefaults;
use Workbench\App\Content\Footer;
use Workbench\App\Content\Home;
use Workbench\App\Content\Page;
use Workbench\App\Content\Project;
use Workbench\App\Content\Tag;
use Workbench\App\Content\Testimonial;
use Workbench\App\Models\User;

// A User committed here would outlive the test on MySQL, MariaDB and PostgreSQL and clash with the next one's.
uses(RefreshDatabase::class);

/** A Field type no plugin registers a component for. */
final class Rumour extends KamiField {}

final class Unregistered extends ContentType
{
    public function fields(): array
    {
        return [Rumour::make('whisper')];
    }
}

/** Translatable and with an address, unlike the Workbench's `Tag`. */
final class Genre extends Taxonomy {}

/** A Taxonomy the panel knows, on a registered handle with nothing required. */
final class PageAsGenre extends Taxonomy
{
    public function handle(): string
    {
        return 'page';
    }
}

final class ProjectWithPickers extends ContentType
{
    public function handle(): string
    {
        return 'project';
    }

    public function fields(): array
    {
        return [
            Terms::make('genres')->of(Genre::class),
            Entries::make('pages')->of(Page::class)->creatable(),
            Terms::make('tags')->of(Tag::class)->creatable(false),
        ];
    }
}

final class UnregisteredInside extends ContentType
{
    public function fields(): array
    {
        return [Group::make('place', [Rumour::make('whisper')])];
    }
}

/** On Project's handle and table: tests list it in place of Project. */
final class ProjectWithStructuredOptions extends ContentType
{
    public function handle(): string
    {
        return 'project';
    }

    public function fields(): array
    {
        return [
            Group::make('address', [Text::make('street'), Text::make('city')])->default(['city' => 'Vevey']),
            Repeater::make('links', [Text::make('label')])->translatable(),
        ];
    }
}

/** On Project's handle and table, with structured defaults each Locale has its own of. */
final class ProjectWithTranslatableDefaults extends ContentType
{
    public function handle(): string
    {
        return 'project';
    }

    public function fields(): array
    {
        return [
            Group::make('address', [Text::make('street'), Text::make('city')])->translatable()->default(['city' => 'Vevey']),
            Repeater::make('links', [Text::make('label')])->translatable()->default([['label' => 'Site']]),
        ];
    }
}

/** On Label's handle and table. */
final class LabelWithDefault extends ContentType
{
    #[Override]
    protected bool $translatable = false;

    public function handle(): string
    {
        return 'label';
    }

    public function fields(): array
    {
        return [Text::make('colour')->default('red')];
    }
}

/** On Home's handle and table. */
final class HomeWithDefault extends Singleton
{
    #[Override]
    protected ?string $prefix = '';

    public function handle(): string
    {
        return 'home';
    }

    public function fields(): array
    {
        return [Textarea::make('intro')->default('Welcome.')];
    }
}

/** On Footer's handle and table. */
final class FooterWithDefault extends GlobalSet
{
    public function handle(): string
    {
        return 'footer';
    }

    public function fields(): array
    {
        return [Text::make('tagline')->default('Made here.')];
    }
}

function userWithRole(string $role): User
{
    $user = User::forceCreate(['name' => 'Ada Lovelace', 'email' => uniqid() . '@example.test', 'password' => 'secret']);
    DB::table('kami_role_user')->insert(['id' => (string) Str::ulid(), 'user_id' => $user->getKey(), 'role' => $role]);

    return withMfa($user);
}

/**
 * A page of the type's Entries, as the panel serves it at the type's URL.
 *
 * @param  class-string  $page
 * @param  array<string, mixed>  $parameters
 */
function entryPage(string $page, string $type = 'article', array $parameters = []): Testable
{
    Filament::setCurrentPanel('admin');
    Filament::setCurrentResourceConfigurationKey($type);

    return Livewire::test($page, $parameters);
}

/** A button under the form: Save draft, Publish, Unpublish. */
function formAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('form-actions', schema: 'content');
}

/** The type's only Entry, whatever its state, read in the default Locale. */
function onlyEntry(string $type = 'article'): Entry
{
    return Entry::query()->withUnpublished()->ofType($type)->sole();
}

beforeEach(function () {
    // Filament opens its panel to a User that is not a `FilamentUser` in the local environment only.
    config(['app.env' => 'local']);
    // Everything on Articles but publish: Drafts only (ADR 0019).
    config(['kami.roles.writer' => ['kami.entries.article.view', 'kami.entries.article.create', 'kami.entries.article.update']]);
    Kami::routes();
    $this->actingAs(userWithRole('administrator'));
});

it('creates a Draft in the default Locale, hidden from the front', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', 'summary' => 'Un premier article.'])
        ->call('create')
        ->assertHasNoFormErrors();

    $entry = onlyEntry();

    expect($entry->title)->toBe('Bonjour')
        ->and($entry->slug)->toBe('bonjour')
        ->and($entry->status)->toBe('draft')
        ->and($entry->summary)->toBe('Un premier article.')
        ->and($entry->created_by)->toBe(auth()->id());

    $this->get('/articles/bonjour')->assertNotFound();
});

it('fills the slug from the title on the create form, as SaveEntry would derive it, and follows the title while untouched', function () {
    $page = entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Été à Genève'])
        ->assertSchemaStateSet(['slug' => 'ete-a-geneve'])
        ->fillForm(['title' => 'Hiver à Genève'])
        ->assertSchemaStateSet(['slug' => 'hiver-a-geneve']);

    $page->call('create')->assertHasNoFormErrors();

    expect(onlyEntry()->slug)->toBe('hiver-a-geneve');
});

it('asks the server on leaving the title only while there is a slug to fill', function () {
    entryPage(CreateEntry::class)->assertSeeHtml('wire:model.live.blur="data.title"')->fillForm(['title' => 'Bonjour'])->call('create');

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])->assertDontSeeHtml('wire:model.live.blur="data.title"');
});

it('never overwrites a slug typed by hand, and resumes filling once it is emptied', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour'])
        ->fillForm(['slug' => 'a-la-main'])
        ->fillForm(['title' => 'Bonsoir'])
        ->assertSchemaStateSet(['slug' => 'a-la-main'])
        ->fillForm(['slug' => ''])
        ->fillForm(['title' => 'Bonne nuit'])
        ->assertSchemaStateSet(['slug' => 'bonne-nuit']);
});

it('fills the slug on the screen of a Locale with no Translation yet, and saves what it showed', function () {
    entryPage(CreateEntry::class)->fillForm(['title' => 'Bonjour'])->call('create');

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id, 'locale' => 'en'])
        ->fillForm(['title' => 'Hello there', 'author' => 'Ada Lovelace'])
        ->assertSchemaStateSet(['slug' => 'hello-there'])
        ->callAction(formAction('publish'))
        ->assertHasNoFormErrors();

    $this->get('/en/articles/hello-there')->assertOk();
});

it('derives the slug in the screen\'s Locale', function () {
    entryPage(CreateEntry::class)->fillForm(['title' => 'Bonjour'])->call('create');

    // German transliterates ü to ue, the default Locale's rules to u.
    config(['kami.sites.default.locales' => ['fr', 'de']]);

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id, 'locale' => 'de'])
        ->fillForm(['title' => 'Grüße'])
        ->assertSchemaStateSet(['slug' => 'gruesse']);
});

it('fills the slug of a Draft saved without a title, which has none stored', function () {
    entryPage(CreateEntry::class)->fillForm(['summary' => 'Sans titre'])->call('create')->assertHasNoFormErrors();

    expect(onlyEntry()->slug)->toBeNull();

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])
        ->fillForm(['title' => 'Enfin un titre'])
        ->assertSchemaStateSet(['slug' => 'enfin-un-titre']);
});

it('never changes a stored slug from the title, in any Locale, and says the old address redirects', function () {
    entryPage(CreateEntry::class)->fillForm(['title' => 'Bonjour'])->call('create');
    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id, 'locale' => 'en'])->fillForm(['title' => 'Hello'])->call('save');

    foreach (['fr' => 'bonjour', 'en' => 'hello'] as $locale => $slug) {
        entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id, ...($locale === 'fr' ? [] : ['locale' => $locale])])
            ->assertSee(__('kami::admin.fields.slug_moves'))
            ->fillForm(['title' => 'Autre titre'])
            ->assertSchemaStateSet(['slug' => $slug])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    expect(onlyEntry()->slug)->toBe('bonjour');
});

it('keeps the blank-slug help text until a slug is stored, then warns, on the same screen', function () {
    entryPage(CreateEntry::class)->assertSee(__('kami::admin.fields.slug_help'))->assertDontSee(__('kami::admin.fields.slug_moves'));

    entryPage(CreateEntry::class)->fillForm(['title' => 'Bonjour'])->call('create');

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id, 'locale' => 'en'])
        ->assertSee(__('kami::admin.fields.slug_help'))
        ->fillForm(['title' => 'Hello'])
        ->call('save')
        ->assertSee(__('kami::admin.fields.slug_moves'))
        ->assertDontSee(__('kami::admin.fields.slug_help'))
        ->fillForm(['title' => 'Hello again'])
        ->assertSchemaStateSet(['slug' => 'hello']);
});

it('fills and protects the slug of an untranslatable type the same way', function () {
    entryPage(CreateEntry::class, 'label')
        ->fillForm(['title' => 'À propos'])
        ->assertSchemaStateSet(['slug' => 'a-propos'])
        ->call('create')
        ->assertHasNoFormErrors();

    entryPage(EditEntry::class, 'label', ['record' => onlyEntry('label')->id])
        ->fillForm(['title' => 'Qui sommes-nous'])
        ->assertSchemaStateSet(['slug' => 'a-propos']);
});

it('publishes now, and the front shows the Entry', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', 'author' => 'Ada Lovelace'])
        ->callAction(formAction('publish'))
        ->assertHasNoFormErrors();

    expect(onlyEntry()->published_at->timestamp)->toBeGreaterThanOrEqual(now()->subMinute()->timestamp);
    $this->get('/articles/bonjour')->assertOk()->assertSee('Bonjour');
});

it('schedules at a date to come, read in the Site\'s time zone, and the front waits for it', function () {
    $this->travelTo('2026-10-28 10:00:00');

    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', 'author' => 'Ada Lovelace', 'published_at' => '2026-10-28 12:30:00'])
        ->callAction(formAction('publish'))
        ->assertHasNoFormErrors();

    // Zurich is UTC+1 on 28 October.
    expect(onlyEntry()->published_at->toDateTimeString())->toBe('2026-10-28 11:30:00');
    $this->get('/articles/bonjour')->assertNotFound();

    $this->travelTo('2026-10-28 11:30:00');
    $this->get('/articles/bonjour')->assertOk();
});

it('shows the edit page\'s state, a Scheduled one\'s date in the Site\'s time zone', function () {
    $this->travelTo('2026-10-28 10:00:00');
    $save = fn (array $values) => resolve(SaveEntry::class)->handle(Article::class, [...$values, 'author' => 'Ada Lovelace']);
    $subheading = fn (Entry $entry): ?string => entryPage(EditEntry::class, parameters: ['record' => $entry->id])->instance()->getSubheading();

    expect($subheading($save(['title' => 'Brouillon'])))->toBe('Translation: FR · Draft · Created by Nobody · Last modified by Nobody')
        ->and($subheading($save(['title' => 'Programmé', 'status' => 'published', 'published_at' => '2026-10-29 08:00:00'])))->toBe('Translation: FR · Scheduled for Oct 29, 2026 09:00:00 · Created by Nobody · Last modified by Nobody')
        ->and($subheading($save(['title' => 'Publié', 'status' => 'published'])))->toBe('Translation: FR · Published · Created by Nobody · Last modified by Nobody');
});

it('reads Schedule while the date given is to come, then shows the Translation Scheduled', function () {
    $this->travelTo('2026-10-28 10:00:00');
    entryPage(CreateEntry::class)
        ->assertActionHasLabel(formAction('publish'), 'Publish')
        ->fillForm(['published_at' => '2026-10-28 12:30:00'])
        ->assertActionHasLabel(formAction('publish'), 'Schedule');
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace']);

    entryPage(EditEntry::class, parameters: ['record' => $entry->id])
        // Zurich is UTC+1 on 28 October: 11:00 there.
        ->fillForm(['published_at' => '2026-10-28 11:30:00'])
        ->assertActionHasLabel(formAction('publish'), 'Schedule')
        ->fillForm(['published_at' => '2026-10-28 10:30:00'])
        ->assertActionHasLabel(formAction('publish'), 'Publish')
        ->fillForm(['published_at' => '2026-10-28 12:30:00'])
        ->callAction(formAction('publish'))
        ->assertHasNoFormErrors()
        ->assertSee('Scheduled for Oct 28, 2026 12:30:00');
});

it('reads Publish on a date it cannot read, leaving the error to the save', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', 'author' => 'Ada Lovelace'])
        // A client may send any string: the picker's state is live and not locked.
        ->set('data.published_at', 'garbage')
        ->assertActionHasLabel(formAction('publish'), 'Publish')
        ->callAction(formAction('publish'))
        ->assertHasFormErrors(['published_at' => 'date']);
});

it('backdates, keeping the date given', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', 'author' => 'Ada Lovelace', 'published_at' => '2020-01-01 09:00:00'])
        ->callAction(formAction('publish'))
        ->assertHasNoFormErrors();

    expect(onlyEntry()->published_at->toDateTimeString())->toBe('2020-01-01 08:00:00');
    $this->get('/articles/bonjour')->assertOk();
});

it('unpublishes, keeping the publication date, and the front hides the Entry', function () {
    entryPage(CreateEntry::class)->fillForm(['title' => 'Bonjour', 'author' => 'Ada Lovelace'])->callAction(formAction('publish'));
    $publishedAt = onlyEntry()->published_at;

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])
        ->callAction(formAction('unpublish'))
        ->assertHasNoFormErrors()
        ->assertActionVisible(formAction('publish'));

    expect(onlyEntry()->status)->toBe('draft')
        ->and(onlyEntry()->published_at?->equalTo($publishedAt))->toBeTrue();
    $this->get('/articles/bonjour')->assertNotFound();
});

it('edits a Draft, keeping it a Draft, and fills the form with its values', function () {
    entryPage(CreateEntry::class)->fillForm(['title' => 'Bonjour', 'summary' => 'Avant'])->call('create');

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])
        ->assertSchemaStateSet(['title' => 'Bonjour', 'slug' => 'bonjour', 'summary' => 'Avant'])
        ->fillForm(['summary' => 'Après'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(onlyEntry()->summary)->toBe('Après')
        ->and(onlyEntry()->status)->toBe('draft');
});

it('checks required() on Publish only, with the error on the Field concerned', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour'])
        ->callAction(formAction('publish'))
        ->assertHasFormErrors(['author'])
        ->assertHasNoFormErrors(['title', 'summary']);

    expect(Entry::query()->withUnpublished()->count())->toBe(0);

    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour'])
        ->call('create')
        ->assertHasNoFormErrors();
});

it('shows SaveEntry\'s other errors on their field', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', 'summary' => str_repeat('a', 201)])
        ->call('create')
        ->assertHasFormErrors(['summary']);
});

it('pre-fills the create form with the Fields\' defaults, which the Entry stores', function () {
    config(['kami.types' => [ArticleWithDefaults::class]]);

    entryPage(CreateEntry::class)
        ->assertSchemaStateSet(['summary' => 'To be written.', 'author' => 'The newsroom'])
        ->fillForm(['title' => 'Bonjour'])
        ->callAction(formAction('publish'))
        ->assertHasNoFormErrors();

    expect([onlyEntry()->summary, onlyEntry()->author])->toBe(['To be written.', 'The newsroom']);
});

it('titles a row with the default Locale\'s title, or the first Translation having one, in the Site\'s Locale order, and finds it by any', function () {
    config(['kami.sites.default.locales' => ['fr', 'en', 'de']]);
    $save = resolve(SaveEntry::class);
    $both = $save->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace']);
    $save->handle(Article::class, ['title' => 'Hello'], $both, 'en');
    // German written first: the Site's order decides, not the order of writing.
    $foreign = $save->handle(Article::class, ['title' => 'Hallo'], locale: 'de');
    $save->handle(Article::class, ['title' => 'Salut'], $foreign, 'en');
    $untitled = $save->handle(Article::class, ['author' => 'Ada Lovelace']);

    entryPage(ListEntries::class)
        ->assertTableColumnStateSet('title', 'Bonjour', $both)
        ->assertTableColumnStateSet('title', 'Salut', $foreign)
        ->assertTableColumnStateSet('title', 'Untitled', $untitled)
        ->searchTable('Hello')
        ->assertCanSeeTableRecords([$both])
        ->assertCanNotSeeTableRecords([$foreign, $untitled]);
});

it('titles a row from a Locale no longer declared only when no other has a title', function () {
    config(['kami.sites.default.locales' => ['fr', 'en', 'de']]);
    $save = resolve(SaveEntry::class);
    $entry = $save->handle(Article::class, ['title' => 'Hallo'], locale: 'de');
    $save->handle(Article::class, ['title' => 'Salut'], $entry, 'en');
    $only = $save->handle(Article::class, ['title' => 'Nur Deutsch'], locale: 'de');
    config(['kami.sites.default.locales' => ['fr', 'en']]);

    entryPage(ListEntries::class)
        ->assertTableColumnStateSet('title', 'Salut', $entry)
        ->assertTableColumnStateSet('title', 'Nur Deutsch', $only);
});

it('lists the type\'s Entries with their state, a Scheduled one\'s date in the Site\'s time zone beside it, searchable by title', function () {
    $this->travelTo('2026-10-28 10:00:00');
    $save = fn (array $values) => resolve(SaveEntry::class)->handle(Article::class, [...$values, 'author' => 'Ada Lovelace']);
    $draft = $save(['title' => 'Brouillon']);
    $scheduled = $save(['title' => 'Programmé', 'status' => 'published', 'published_at' => '2026-10-29 08:00:00']);
    $published = $save(['title' => 'Publié', 'status' => 'published']);
    $page = resolve(SaveEntry::class)->handle(Page::class, ['title' => 'Une page']);

    entryPage(ListEntries::class)
        ->assertCanSeeTableRecords([$draft, $scheduled, $published])
        ->assertCanNotSeeTableRecords([$page])
        ->assertTableColumnStateSet('state_fr', 'Draft', $draft)
        ->assertTableColumnStateSet('state_fr', 'Scheduled', $scheduled)
        ->assertTableColumnStateSet('state_fr', 'Published', $published)
        ->assertTableColumnHasDescription('state_fr', 'Oct 29, 2026 09:00:00', $scheduled)
        ->assertTableColumnExists('state_fr', fn (TextColumn $column): bool => $column->getDescriptionBelow() === null, $published)
        ->assertTableColumnExists('state_fr', fn (TextColumn $column): bool => $column->getDescriptionBelow() === null, $draft)
        ->assertTableColumnDoesNotExist('published_at')
        ->searchTable('progr')
        ->assertCanSeeTableRecords([$scheduled])
        ->assertCanNotSeeTableRecords([$draft, $published]);
});

it('shows each Locale\'s state in its own column, or one column for an untranslatable type', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace', 'status' => 'published']);
    $other = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Salut']);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello'], $entry, 'en');
    $label = resolve(SaveEntry::class)->handle('label', ['title' => 'Rouge', 'status' => 'published']);

    entryPage(ListEntries::class)
        ->assertTableColumnStateSet('state_fr', 'Published', $entry)
        ->assertTableColumnStateSet('state_en', 'Draft', $entry)
        ->assertTableColumnStateSet('state_fr', 'Draft', $other)
        ->assertTableColumnStateSet('state_en', 'Missing', $other);

    entryPage(ListEntries::class, 'label')
        ->assertTableColumnExists('state')
        ->assertTableColumnDoesNotExist('state_fr')
        ->assertTableColumnStateSet('state', 'Published', $label);
});

it('names the Creator and Last modifier in columns hidden by default, a deleted User as nobody', function () {
    $grace = User::forceCreate(['name' => 'Grace Hopper', 'email' => 'grace@example.test', 'password' => 'secret']);
    $linus = User::forceCreate(['name' => 'Linus Torvalds', 'email' => 'linus@example.test', 'password' => 'secret']);
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace'], actor: $grace);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour !'], $entry, actor: $linus);
    $orphan = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Salut', 'author' => 'Ada Lovelace'], actor: $linus);
    $linus->delete();

    entryPage(ListEntries::class)
        ->assertCanNotRenderTableColumn('creator.name')
        ->assertCanNotRenderTableColumn('lastModifier.name')
        ->toggleAllTableColumns()
        ->assertTableColumnStateSet('creator.name', 'Grace Hopper', $entry)
        ->assertTableColumnStateSet('lastModifier.name', 'Nobody', $entry)
        ->assertTableColumnStateSet('creator.name', 'Nobody', $orphan);
});

it('lists Entries in a fixed number of queries, whatever their number', function (int $entries) {
    for ($i = 1; $i <= $entries; $i++) {
        resolve(SaveEntry::class)->handle(Article::class, ['title' => "Article {$i}"]);
    }

    DB::enableQueryLog();
    $this->get('/admin/articles')->assertOk()->assertSee('Article 1');

    // The manager's authenticator, read once by the MFA requirement, is one of them, as is the navigation's count of unread Submissions.
    expect(DB::getQueryLog())->toHaveCount(7);
})->with([1, 10]);

it('loads the Creators and Last modifiers in one query each, whatever the number of Entries', function (int $entries) {
    for ($i = 1; $i <= $entries; $i++) {
        $user = User::forceCreate(['name' => "User {$i}", 'email' => "user{$i}@example.test", 'password' => 'secret']);
        resolve(SaveEntry::class)->handle(Article::class, ['title' => "Article {$i}"], actor: $user);
    }

    $page = entryPage(ListEntries::class)->toggleAllTableColumns();
    DB::enableQueryLog();
    $page->call('$refresh')->assertSee('User 1');

    // Entries, their count, Translations, type rows, then Creators and Last modifiers.
    expect(DB::getQueryLog())->toHaveCount(6);
})->with([1, 10]);

it('names each type in the navigation from kami-types, or from its handle', function () {
    app('translator')->addLines(['kami-types.article.plural' => 'Blog posts'], 'en');

    $this->get('/admin')
        ->assertOk()
        ->assertSee('Blog posts')
        ->assertSee('Pages')
        ->assertSee('Labels');
});

it('shows a User with no Role no Kami navigation item, and refuses every Kami page', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour']);
    $this->actingAs(User::forceCreate(['name' => 'Nobody', 'email' => uniqid() . '@example.test', 'password' => 'secret']));

    $this->get('/admin')->assertOk()->assertDontSee('/admin/articles', escape: false);
    $this->get('/admin/articles')->assertForbidden();
    $this->get('/admin/articles/create')->assertForbidden();
    $this->get("/admin/articles/{$entry->id}/edit")->assertForbidden();
});

it('hides Publish and Unpublish from a User without publish, who saves Drafts only', function () {
    $this->actingAs(userWithRole('writer'));

    entryPage(CreateEntry::class)
        ->assertActionVisible(formAction('create'))
        ->assertActionDoesNotExist(formAction('publish'))
        ->fillForm(['title' => 'Bonjour'])
        ->call('create')
        ->assertHasNoFormErrors();

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])
        ->assertActionDoesNotExist(formAction('publish'));
});

it('keeps a Scheduled Translation and a Draft\'s publication date from a User without publish (ADR 0019)', function () {
    $scheduled = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace', 'status' => 'published', 'published_at' => now()->addDay()]);
    $draft = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Brouillon']);
    $this->actingAs(userWithRole('writer'));

    $this->get("/admin/articles/{$scheduled->id}/edit")->assertForbidden();
    entryPage(EditEntry::class, parameters: ['record' => $draft->id])->assertFormFieldDisabled('published_at');
});

it('adds English from the French screen, each Locale publishing on its own', function () {
    entryPage(CreateEntry::class)->fillForm(['title' => 'Bonjour', 'author' => 'Ada Lovelace'])->callAction(formAction('publish'));

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])
        ->assertActionHasUrl('locale_en', url('/admin/articles/' . onlyEntry()->id . '/edit/en'));

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id, 'locale' => 'en'])
        ->assertSchemaStateSet(['title' => null, 'author' => 'Ada Lovelace'])
        ->fillForm(['title' => 'Hello'])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->get('/en/articles/hello')->assertNotFound();
    $this->get('/articles/bonjour')->assertOk();

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id, 'locale' => 'en'])
        ->assertSchemaStateSet(['title' => 'Hello'])
        ->callAction(formAction('publish'))
        ->assertHasNoFormErrors();

    $this->get('/en/articles/hello')->assertOk()->assertSee('Hello');

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])->callAction(formAction('unpublish'));

    $this->get('/articles/bonjour')->assertNotFound();
    $this->get('/en/articles/hello')->assertOk();
});

it('refuses a save over another editor\'s, from any Locale\'s screen, naming them on a notification, and saves again from its own', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 09:00:00', 'UTC'));
    entryPage(CreateEntry::class)->fillForm(['title' => 'Bonjour'])->call('create');
    $french = entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id]);
    $english = entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id, 'locale' => 'en']);

    // Minutes apart, so the second save checks the date the first one wrote.
    $this->travel(1)->minutes();
    $french->fillForm(['title' => 'Salut'])->call('save')->assertHasNoFormErrors();
    $this->travel(1)->minutes();
    $french->fillForm(['title' => 'Coucou'])->call('save')->assertHasNoFormErrors();

    $this->travel(3)->minutes();
    $grace = User::forceCreate(['name' => 'Grace Hopper', 'email' => 'grace@example.test', 'password' => 'secret']);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Allô'], onlyEntry(), actor: $grace);

    $english->fillForm(['title' => 'Hello'])
        ->call('save')
        ->assertHasFormErrors(['updated_at'])
        ->assertNotified('Grace Hopper changed this Entry on November 2, 2026 10:05 AM, after you opened it. Nothing was saved: reload the page to see the changes.');

    expect(onlyEntry()->translations->pluck('title', 'locale')->all())->toBe(['fr' => 'Allô']);
});

it('saves a Shared Field once, whichever Locale\'s screen changes it', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace']);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello'], $entry, 'en');

    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])
        ->assertSchemaStateSet(['title' => 'Hello', 'author' => 'Ada Lovelace'])
        ->fillForm(['author' => 'Grace Hopper'])
        ->call('save')
        ->assertHasNoFormErrors();

    entryPage(EditEntry::class, parameters: ['record' => $entry->id])
        ->assertSchemaStateSet(['title' => 'Bonjour', 'author' => 'Grace Hopper']);
    expect(DB::table('kami_type_article')->where('entry_id', $entry->id)->whereNotNull('author')->pluck('locale')->all())->toBe(['*']);
});

it('opens a new Locale with its Translatable Fields\' defaults and the stored Shared values, which saving writes', function () {
    config(['kami.types' => [ArticleWithDefaults::class]]);
    $entry = resolve(SaveEntry::class)->handle(ArticleWithDefaults::class, ['title' => 'Bonjour', 'summary' => 'Un résumé.', 'author' => 'Ada Lovelace']);

    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])
        ->assertSchemaStateSet(['title' => null, 'summary' => 'To be written.', 'author' => 'Ada Lovelace'])
        ->fillForm(['title' => 'Hello'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Entry::query()->inLocale('en')->withUnpublished()->sole()->summary)->toBe('To be written.');
});

it('leaves a Translatable Field blanked on an existing Translation blank, whatever its default', function () {
    config(['kami.types' => [ArticleWithDefaults::class]]);
    $entry = resolve(SaveEntry::class)->handle(ArticleWithDefaults::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace']);
    resolve(SaveEntry::class)->handle(ArticleWithDefaults::class, ['title' => 'Hello', 'summary' => null], $entry, 'en');

    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])->assertSchemaStateSet(['summary' => null]);
});

it('opens a new Locale with a Group\'s and a Repeater\'s defaults, which saving stores', function () {
    config(['kami.types' => [ProjectWithTranslatableDefaults::class]]);
    $entry = resolve(SaveEntry::class)->handle(ProjectWithTranslatableDefaults::class, ['title' => 'Bonjour', 'address' => ['city' => 'Lausanne'], 'links' => [['label' => 'Lien']]]);

    $page = entryPage(EditEntry::class, 'project', ['record' => $entry->id, 'locale' => 'en']);

    expect($page->get('data.address.city'))->toBe('Vevey');

    $page->set('data.title', 'Hello')->call('save')->assertHasNoFormErrors();

    $saved = Entry::query()->inLocale('en')->withUnpublished()->sole();

    expect($saved->address['city'])->toBe('Vevey')->and($saved->links)->toBe([['label' => 'Site']]);
});

it('opens a Singleton\'s and a Global Set\'s new Locale with their defaults', function (string $class, string $type, string $field, string $default) {
    config(['kami.types' => [$class]]);
    resolve(SaveEntry::class)->handle($class, [$field => 'Stored'], locale: 'fr');

    entryPage(EditEntry::class, $type, ['locale' => 'en'])->assertSchemaStateSet([$field => $default]);
})->with([
    'Singleton' => [HomeWithDefault::class, 'home', 'intro', 'Welcome.'],
    'Global Set' => [FooterWithDefault::class, 'footer', 'tagline', 'Made here.'],
]);

it('gives an untranslatable type\'s one Translation no default once it exists', function () {
    config(['kami.types' => [LabelWithDefault::class]]);
    $label = resolve(SaveEntry::class)->handle(LabelWithDefault::class, ['title' => 'Rouge', 'colour' => null]);

    entryPage(EditEntry::class, 'label', ['record' => $label->id])->assertSchemaStateSet(['colour' => null]);
});

it('marks a Shared Field as shared across languages, and leaves a Translatable one unmarked', function () {
    $shared = 'Shared by every language: changing it here changes it everywhere.';

    entryPage(CreateEntry::class)
        ->assertFormFieldExists('author', fn (Field $field): bool => $field->getHint() === $shared)
        ->assertFormFieldExists('summary', fn (Field $field): bool => $field->getHint() === null);
});

it('labels the built-in Fields as the type relabels them in kami-types, and with Kami\'s strings otherwise', function () {
    app('translator')->addLines(['kami-types.article.fields.title.label' => 'Headline', 'kami-types.article.fields.published_at.label' => 'Goes live'], 'en');

    entryPage(CreateEntry::class)
        ->assertFormFieldExists('title', fn (Field $field): bool => $field->getLabel() === 'Headline')
        ->assertFormFieldExists('slug', fn (Field $field): bool => $field->getLabel() === 'Slug')
        ->assertFormFieldExists('published_at', fn (Field $field): bool => $field->getLabel() === 'Goes live');
    entryPage(ListEntries::class)->assertTableColumnExists('title', fn (TextColumn $column): bool => $column->getLabel() === 'Headline');
    expect(fn () => resolve(SaveEntry::class)->handle(Article::class, ['status' => 'published', 'slug' => 'hello']))
        ->toThrow(ValidationException::class, 'The headline field is required.');
});

it('lists every Locale in one menu with its state, the edited one unlinked', function () {
    $this->travelTo('2026-10-28 10:00:00');
    config(['kami.sites.default.locales' => ['fr', 'en', 'de']]);
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace']);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello', 'status' => 'published', 'published_at' => '2026-10-29 08:00:00'], $entry, 'en');

    entryPage(EditEntry::class, parameters: ['record' => $entry->id])
        ->assertActionHasLabel('locale_fr', 'FR · Draft')
        ->assertActionDisabled('locale_fr')
        ->assertActionHasLabel('locale_en', 'EN · Scheduled')
        ->assertActionHasUrl('locale_en', url("/admin/articles/{$entry->id}/edit/en"))
        ->assertActionHasLabel('locale_de', 'DE · No translation yet')
        ->assertActionHasUrl('locale_de', url("/admin/articles/{$entry->id}/edit/de"));

    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])
        ->assertActionHasUrl('locale_fr', url("/admin/articles/{$entry->id}/edit"))
        ->assertActionDisabled('locale_en')
        ->assertSee('EN · Scheduled');
});

// Editing a published Translation takes `publish` (ADR 0019): its link would answer 403, so it stays listed with its state, disabled (#667).
it('disables a Locale the User may not edit, keeping its state', function () {
    config(['kami.sites.default.locales' => ['fr', 'en', 'de']]);
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace']);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello', 'status' => 'published'], $entry, 'en');
    signInWith(['kami.entries.article.view', 'kami.entries.article.update']);

    entryPage(EditEntry::class, parameters: ['record' => $entry->id])
        ->assertActionHasLabel('locale_en', 'EN · Published')
        ->assertActionDisabled('locale_en')
        ->assertDontSeeHtml("/admin/articles/{$entry->id}/edit/en")
        ->assertActionHasUrl('locale_de', url("/admin/articles/{$entry->id}/edit/de"));
});

it('names the Creator and Last modifier on the edit page, a deleted User as nobody, and the editor once they save', function () {
    $grace = User::forceCreate(['name' => 'Grace Hopper', 'email' => 'grace@example.test', 'password' => 'secret']);
    $linus = User::forceCreate(['name' => 'Linus Torvalds', 'email' => 'linus@example.test', 'password' => 'secret']);
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace'], actor: $grace);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour !'], $entry, actor: $linus);
    $page = entryPage(EditEntry::class, parameters: ['record' => $entry->id]);

    expect($page->instance()->getSubheading())->toBe('Translation: FR · Draft · Created by Grace Hopper · Last modified by Linus Torvalds');

    $grace->delete();
    $this->travel(1)->seconds();
    $page->call('save');

    expect($page->instance()->getSubheading())->toBe('Translation: FR · Draft · Created by Nobody · Last modified by Ada Lovelace');
});

it('shows the new state in the menu after publishing from the page', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace']);

    entryPage(EditEntry::class, parameters: ['record' => $entry->id])
        ->assertSee('FR · Draft')
        ->callAction(formAction('publish'))
        ->assertSee('FR · Published');
});

it('offers no menu on a Site with one Locale', function () {
    config(['kami.sites.default.locales' => ['fr']]);
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace']);

    entryPage(EditEntry::class, parameters: ['record' => $entry->id])->assertActionDoesNotExist('locale_fr');
});

it('leaves a blank Translatable Field blank on its screen, not filled with the default Locale\'s value', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'summary' => 'Un résumé.', 'author' => 'Ada Lovelace', 'status' => 'published']);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello'], $entry, 'en');

    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])
        ->assertSchemaStateSet(['title' => 'Hello', 'summary' => null]);
});

it('keeps Shared Fields from a User without publish while another Translation is visible (ADR 0019)', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace', 'status' => 'published']);
    $this->actingAs(userWithRole('writer'));

    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])
        ->assertFormFieldDisabled('author')
        ->fillForm(['title' => 'Hello', 'author' => 'Grace Hopper'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Entry::query()->inLocale('en')->withUnpublished()->sole()->title)->toBe('Hello')
        ->and(onlyEntry()->author)->toBe('Ada Lovelace');
});

it('keeps Shared Fields from a User without publish while another Translation is Scheduled (ADR 0019)', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace', 'status' => 'published', 'published_at' => now()->addDay()]);
    $this->actingAs(userWithRole('writer'));

    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])->assertFormFieldDisabled('author');
});

it('refuses a Locale the Site does not declare', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour']);

    $this->get("/admin/articles/{$entry->id}/edit/en")->assertOk();
    $this->get("/admin/articles/{$entry->id}/edit/de")->assertNotFound();
    $this->get("/admin/articles/{$entry->id}/edit/fr")->assertNotFound();
});

it('edits an untranslatable type\'s one Translation, with no other Locale to reach', function () {
    $label = resolve(SaveEntry::class)->handle('label', ['title' => 'Rouge', 'colour' => 'red']);

    entryPage(EditEntry::class, 'label', ['record' => $label->id])
        ->assertSchemaStateSet(['title' => 'Rouge', 'colour' => 'red'])
        ->assertActionDoesNotExist('locale_en')
        ->fillForm(['colour' => 'crimson'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(DB::table('kami_translations')->where('entry_id', $label->id)->pluck('locale')->all())->toBe(['*'])
        ->and(onlyEntry('label')->colour)->toBe('crimson');
    $this->get("/admin/labels/{$label->id}/edit/en")->assertNotFound();
});

it('links to the public URL of the Locale edited, only while it is visible', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada Lovelace', 'status' => 'published']);
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello'], $entry, 'en');

    entryPage(EditEntry::class, parameters: ['record' => $entry->id])
        ->assertActionVisible('view')
        ->assertActionHasUrl('view', 'http://localhost/articles/bonjour');
    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])
        ->assertActionHidden('view');

    resolve(SaveEntry::class)->handle(Article::class, ['status' => 'published'], $entry, 'en');

    entryPage(EditEntry::class, parameters: ['record' => $entry->id, 'locale' => 'en'])
        ->assertActionHasUrl('view', 'http://localhost/en/articles/hello');
});

it('renders every Kami admin page in English and French with no raw translation key', function (string $locale) {
    config(['app.locale' => $locale]);
    $entries = collect(['article', 'page', 'label'])->mapWithKeys(fn (string $type) => [$type => resolve(SaveEntry::class)->handle($type, ['title' => "Une {$type}"])]);

    foreach ($entries as $type => $entry) {
        $slug = "{$type}s";

        foreach (["/admin/{$slug}", "/admin/{$slug}/create", "/admin/{$slug}/{$entry->id}/edit", ...($type === 'label' ? [] : ["/admin/{$slug}/{$entry->id}/edit/en"])] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();

            expect(Str::contains($html, ['kami::', 'kami-types.']))->toBeFalse("{$url} shows a raw translation key");
        }
    }

    // A row naming a subject and a User gone since, each label of its own.
    resolve(RecordAuditEvent::class)->handle('kami.roles.granted', ['user', '999999'], ['role' => 'editor']);
    resolve(RecordAuditEvent::class)->handle('kami.entries.trashed', $entries['article']);
    resolve(RecordAuditEvent::class)->handle('kami.form-submissions.deleted', null, ['form' => 'contact', 'count' => 1]);
    expect((string) $this->get('/admin/audit-events')->assertOk()->getContent())->not->toContain('kami::');

    // A Submission with a delivery, unread so the navigation counts it.
    $submission = resolve(StoreSubmission::class)->handle('contact', ['name' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hi'], 'fr');
    foreach (['/admin/submissions', "/admin/submissions/{$submission->id}"] as $url) {
        expect(str_contains((string) $this->get($url)->assertOk()->getContent(), 'kami::'))->toBeFalse("{$url} shows a raw translation key");
    }
})->with(['en', 'fr']);

it('throttles repeated failed sign-ins, as Filament does, refusing even the right password', function () {
    $user = User::forceCreate(['name' => 'Grace', 'email' => uniqid() . '@example.test', 'password' => Hash::make('right-password')]);
    $this->app['auth']->forgetGuards();
    Filament::setCurrentPanel('admin');
    $login = Livewire::test(Login::class);

    foreach (range(1, 5) as $attempt) {
        $login->fillForm(['email' => $user->email, 'password' => 'wrong'])->call('authenticate')->assertHasFormErrors(['email']);
    }

    $login->fillForm(['email' => $user->email, 'password' => 'right-password'])->call('authenticate')
        ->assertNotified();

    $this->assertGuest();
});

it('never writes a Kami model itself from Admin: every write goes through SaveEntry (ADR 0011)', function () {
    $writes = collect(File::allFiles(dirname(__DIR__, 2) . '/src/Admin'))
        ->filter(fn (SplFileInfo $file) => preg_match('/(?<!\$this)->(save|update|delete|push|forceFill|fill)\(|::(create|forceCreate|insert)\(|DB::/', $file->getContents()) === 1)
        ->map->getRelativePathname();

    expect($writes->values()->all())->toBe([]);
});

it('edits a Boolean with a toggle and reads a bool back', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', 'featured' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(onlyEntry()->featured)->toBeTrue();

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])
        ->assertSchemaStateSet(['featured' => true])
        ->fillForm(['featured' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(onlyEntry()->featured)->toBeFalse();
});

it('stores false for a Boolean whose toggle the form never touches', function () {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(onlyEntry()->featured)->toBeFalse();
});

it('edits a site\'s own Field type with the component it registered', function () {
    entryPage(CreateEntry::class)
        ->assertFormFieldExists('accent', fn (Field $field): bool => $field instanceof ColorPicker)
        ->fillForm(['title' => 'Bonjour', 'accent' => '#ABCDEF'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(onlyEntry()->accent)->toBe('#abcdef');

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])->assertSchemaStateSet(['accent' => '#abcdef']);
});

it('edits each scalar Field with its usual input and reads the value back', function () {
    entryPage(CreateEntry::class)
        ->assertFormFieldExists('website', fn (Field $field): bool => $field instanceof TextInput && $field->getType() === 'url')
        ->assertFormFieldExists('contact', fn (Field $field): bool => $field instanceof TextInput && $field->getType() === 'email')
        ->assertFormFieldExists('pages', fn (Field $field): bool => $field instanceof TextInput && $field->getType() === 'number')
        ->assertFormFieldExists('rating', fn (Field $field): bool => $field instanceof TextInput && $field->getType() === 'number')
        ->assertFormFieldExists('starts_on', fn (Field $field): bool => $field instanceof DatePicker && ! $field->hasTime())
        ->assertFormFieldExists('starts_at', fn (Field $field): bool => $field instanceof DateTimePicker && $field->hasTime())
        ->assertFormFieldExists('kind', fn (Field $field): bool => $field instanceof Select && $field->getOptions() === ['news' => 'News', 'review' => 'Review'])
        ->fillForm(['title' => 'Bonjour', 'website' => 'https://example.test', 'contact' => 'ada@example.test', 'pages' => 12, 'rating' => '4.50', 'starts_on' => '2026-03-15', 'kind' => 'review'])
        ->call('create')
        ->assertHasNoFormErrors();

    $entry = onlyEntry();

    expect($entry->pages)->toBe(12)
        ->and($entry->rating)->toBe('4.50')
        ->and($entry->starts_on->toDateString())->toBe('2026-03-15')
        ->and($entry->kind)->toBe('review');

    entryPage(EditEntry::class, parameters: ['record' => $entry->id])
        ->assertSchemaStateSet(['pages' => 12, 'rating' => '4.50', 'starts_on' => '2026-03-15', 'kind' => 'review'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(onlyEntry()->starts_on->toDateString())->toBe('2026-03-15');
});

it('shows a DateTime in the Display time zone and stores it in UTC; a Date moves with no zone', function () {
    config(['kami.sites.default.timezone' => 'Europe/Zurich']);

    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', 'starts_at' => '2026-03-15 10:30:00', 'starts_on' => '2026-03-15'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(onlyEntry()->starts_at->toDateTimeString())->toBe('2026-03-15 09:30:00')
        ->and(onlyEntry()->starts_on->toDateString())->toBe('2026-03-15');

    entryPage(EditEntry::class, parameters: ['record' => onlyEntry()->id])
        ->assertSet('data.starts_at', '2026-03-15 10:30:00')
        ->assertSet('data.starts_on', '2026-03-15')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(onlyEntry()->starts_at->toDateTimeString())->toBe('2026-03-15 09:30:00')
        ->and(onlyEntry()->starts_on->toDateString())->toBe('2026-03-15');
});

it('refuses an invalid value on its input', function (string $field, mixed $value) {
    entryPage(CreateEntry::class)
        ->fillForm(['title' => 'Bonjour', $field => $value])
        ->call('create')
        ->assertHasFormErrors([$field]);
})->with([
    'Url' => ['website', 'nope'],
    'Email' => ['contact', 'nope'],
    'Select' => ['kind', 'gossip'],
]);

it('fails on the panel, naming the type, when a Field type has no registered component', function () {
    config(['kami.types' => [...config('kami.types'), Unregistered::class]]);

    $this->withoutExceptionHandling()->get('/admin');
})->throws(LogicException::class, 'No admin component for the Field type ' . Rumour::class);

it('arranges the form in the declared tabs and sections, titled from kami-types', function () {
    entryPage(CreateEntry::class, 'project')
        ->assertSee(['Details', 'Story', 'Highlight'])
        ->assertFormFieldExists('client')
        ->assertFormFieldExists('featured')
        ->assertFormFieldExists('story')
        ->assertFormFieldExists('launched_on');
});

it('shows a conditional Field as the editor fills its target', function () {
    entryPage(CreateEntry::class, 'project')
        ->assertFormFieldHidden('featured_note')
        ->assertFormFieldHidden('source')
        ->assertFormFieldHidden('story')
        ->fillForm(['featured' => true, 'kind' => 'essay', 'client' => 'Ada'])
        ->assertFormFieldVisible('featured_note')
        ->assertFormFieldVisible('source')
        ->assertFormFieldVisible('story')
        ->fillForm(['featured' => false, 'kind' => 'news', 'client' => ''])
        ->assertFormFieldHidden('featured_note')
        ->assertFormFieldHidden('source')
        ->assertFormFieldHidden('story');
});

it('clears a Field the form hid, as SaveEntry does for anyone', function () {
    entryPage(CreateEntry::class, 'project')
        ->fillForm(['title' => 'Kami', 'featured' => true, 'featured_note' => 'Why', 'client' => 'Ada', 'story' => 'Once'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(onlyEntry('project')->featured_note)->toBe('Why');

    entryPage(EditEntry::class, 'project', ['record' => onlyEntry('project')->id])
        ->assertFormFieldVisible('featured_note')
        ->fillForm(['featured' => false])
        ->assertFormFieldHidden('featured_note')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(onlyEntry('project')->featured_note)->toBeNull()
        ->and(onlyEntry('project')->story)->toBe('Once');
});

it('shows a row\'s required error on its input, with the sub-Field\'s label', function () {
    $this->actingAs(userWithRole('administrator'));

    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'links' => [['label' => 'One', 'url' => 'https://one.test'], ['label' => 'Two', 'url' => 'https://two.test']]], locale: 'fr');
    $page = entryPage(EditEntry::class, 'project', ['record' => $entry->getKey()]);
    $row = array_keys($page->get('data.links'))[1];

    $page->set("data.links.{$row}.url", '')->callAction(formAction('publish'))
        ->assertHasErrors(["data.links.{$row}.url"]);

    expect($page->errors()->get("data.links.{$row}.url"))->toBe(['The address field is required.']);
});

it('adds, removes and reorders a Repeater\'s rows, and fills its Group', function () {
    $this->actingAs(userWithRole('administrator'));

    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'links' => [['label' => 'One', 'url' => 'https://one.test'], ['label' => 'Two', 'url' => 'https://two.test']], 'address' => ['street' => 'Rue du Lac', 'city' => 'Vevey']], locale: 'fr');

    $page = entryPage(EditEntry::class, 'project', ['record' => $entry->getKey()])
        ->assertSet('data.address.city', 'Vevey');
    $rows = array_keys($page->get('data.links'));

    $page->callAction(TestAction::make('reorder')->schemaComponent('links', 'form'), arguments: ['items' => array_reverse($rows)])
        ->callAction(TestAction::make('delete')->schemaComponent('links', 'form'), arguments: ['item' => $rows[0]])
        ->callAction(TestAction::make('add')->schemaComponent('links', 'form'));

    $added = array_key_last($page->get('data.links'));

    $page->set("data.links.{$added}.label", 'Three')->set("data.links.{$added}.url", 'https://three.test')
        ->set('data.address.city', 'Montreux')
        ->call('save')
        ->assertHasNoFormErrors();

    $saved = Entry::query()->withUnpublished()->findOrFail($entry->getKey());

    expect($saved->links)->toBe([['label' => 'Two', 'url' => 'https://two.test'], ['label' => 'Three', 'url' => 'https://three.test']])
        ->and($saved->address)->toBe(['street' => 'Rue du Lac', 'city' => 'Montreux']);
});

it('opens a new Entry with a Group\'s default on its sub-Fields', function () {
    config(['kami.types' => [ProjectWithStructuredOptions::class]]);
    $this->actingAs(userWithRole('administrator'));

    $page = entryPage(CreateEntry::class, 'project');

    expect($page->get('data.address.city'))->toBe('Vevey');

    $page->set('data.title', 'Kami')->call('create')->assertHasNoFormErrors();

    expect(Entry::query()->withUnpublished()->sole()->address)->toBe(['street' => null, 'city' => 'Vevey']);
});

it('fills a translatable Repeater with the Locale edited, and leaves a fallen-back one empty', function () {
    config(['kami.types' => [ProjectWithStructuredOptions::class]]);
    $this->actingAs(userWithRole('administrator'));
    $save = resolve(SaveEntry::class);
    $entry = $save->handle('project', ['title' => 'Kami', 'slug' => 'kami', 'status' => 'published', 'links' => [['label' => 'Site']]], locale: 'fr');
    $save->handle('project', ['title' => 'Kami', 'slug' => 'kami-en'], $entry, 'en');

    expect(array_values(entryPage(EditEntry::class, 'project', ['record' => $entry->id])->get('data.links')))->toBe([['label' => 'Site']])
        ->and(entryPage(EditEntry::class, 'project', ['record' => $entry->id, 'locale' => 'en'])->get('data.links'))->toBeEmpty();
});

it('opens a new Entry with no row, and stores neither that nor an emptied Group', function () {
    $this->actingAs(userWithRole('administrator'));

    $page = entryPage(CreateEntry::class, 'project');

    expect($page->get('data.links'))->toBeEmpty();

    $page->set('data.title', 'Kami')->set('data.address.city', null)->call('create')->assertHasNoFormErrors();

    expect(DB::table('kami_type_project')->where('locale', '*')->first())->links->toBeNull()->address->toBeNull();
});

it('puts SaveEntry\'s error on the input of the row concerned', function () {
    $this->actingAs(userWithRole('administrator'));

    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'links' => [['label' => 'One', 'url' => 'https://one.test'], ['label' => 'No address']]], locale: 'fr');
    $page = entryPage(EditEntry::class, 'project', ['record' => $entry->getKey()]);
    $rows = array_keys($page->get('data.links'));

    $page->callAction(formAction('publish'))->assertHasErrors(["data.links.{$rows[1]}.url"])->assertHasNoErrors(["data.links.{$rows[0]}.url"]);
});

it('shows a Repeater and a Group with their labels, sub-Fields included', function () {
    $this->actingAs(userWithRole('administrator'));

    entryPage(CreateEntry::class, 'project')->assertSee('Links')->assertSee('Address')->assertSee('City')->assertDontSee('kami-types');
});

it('stops the panel on a sub-Field type with no component', function () {
    config(['kami.types' => [UnregisteredInside::class]]);

    expect(fn () => Filament::getPanel('admin')->getPlugin('kami')->boot(Filament::getPanel('admin')))->toThrow(LogicException::class, Rumour::class);
});

describe('a Singleton in the admin', function () {
    it('opens on its one Entry, under its own name, in each Locale', function () {
        $home = resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil', 'intro' => 'Bienvenue'], locale: 'fr');
        $this->actingAs(userWithRole('administrator'));

        $this->get('/admin/home')->assertOk()->assertSee('Bienvenue')->assertDontSee('Homes')->assertSee('/admin/home/en');
        $this->get('/admin/home/en')->assertOk()->assertDontSee('Bienvenue');
        $this->get("/admin/home/{$home->id}/edit")->assertNotFound();
    });

    it('has no list, create or delete', function () {
        resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil'], locale: 'fr');
        $this->actingAs(userWithRole('administrator'));

        $this->get('/admin/homes')->assertNotFound();
        $this->get('/admin/home/create')->assertNotFound();
        entryPage(EditEntry::class, 'home')->assertActionDoesNotExist('delete');
    });

    it('answers 404 before its Entry exists', function () {
        $this->actingAs(userWithRole('administrator'));

        $this->get('/admin/home')->assertNotFound();
    });

    it('still takes its Permissions', function () {
        resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil'], locale: 'fr');
        $this->actingAs(userWithRole('ghost'));

        $this->get('/admin/home')->assertForbidden();
    });

    it('is an edit form: a User who may not edit its published Entry gets a 403', function () {
        $home = resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil'], locale: 'fr');
        $this->actingAs(userWithRole('editor'));
        $this->get('/admin/home')->assertOk();

        resolve(SaveEntry::class)->handle(Home::class, ['status' => 'published'], $home, 'fr');
        $this->get('/admin/home')->assertForbidden();
    });

    it('saves and publishes with no slug field', function () {
        $home = resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil'], locale: 'fr');
        $this->actingAs(userWithRole('administrator'));

        entryPage(EditEntry::class, 'home')
            ->assertFormFieldDoesNotExist('slug')
            ->fillForm(['title' => 'Bienvenue', 'intro' => 'Bonjour'])
            ->callAction(formAction('publish'))
            ->assertHasNoFormErrors();

        expect(Home::entry()?->id)->toBe($home->id)
            ->and(Home::entry()?->title)->toBe('Bienvenue')
            ->and(Home::entry()?->slug)->toBeNull();
        $this->get('/')->assertOk()->assertSee('Bonjour');
    });

    it('creates another Locale\'s Translation from its page', function () {
        resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil'], locale: 'fr');
        $this->actingAs(userWithRole('administrator'));

        entryPage(EditEntry::class, 'home', ['locale' => 'en'])->fillForm(['title' => 'Home'])->callAction(formAction('publish'))->assertHasNoFormErrors();

        $this->get('/en')->assertOk()->assertSee('Home');
    });
});

describe('a Global Set in the admin', function () {
    it('shows no publication controls, no state and no title, and its save applies', function () {
        resolve(SaveEntry::class)->handle(Footer::class, [], locale: 'fr');

        expect(entryPage(EditEntry::class, 'footer')->instance()->getSubheading())->toBe('Translation: FR · Created by Nobody · Last modified by Nobody');

        entryPage(EditEntry::class, 'footer')
            ->assertFormFieldDoesNotExist('title')
            ->assertFormFieldDoesNotExist('slug')
            ->assertFormFieldDoesNotExist('published_at')
            ->assertActionDoesNotExist(formAction('publish'))
            ->assertActionDoesNotExist(formAction('unpublish'))
            ->fillForm(['tagline' => 'Bonjour'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(Footer::entry()?->tagline)->toBe('Bonjour')
            ->and(Footer::entry()?->status)->toBe('published');
    });

    it('applies another Locale\'s values on its first save, with no title to type', function () {
        resolve(SaveEntry::class)->handle(Footer::class, [], locale: 'fr');

        entryPage(EditEntry::class, 'footer', ['locale' => 'en'])->fillForm(['tagline' => 'Hello'])->call('save')->assertHasNoFormErrors();

        expect(onlyEntry('footer')->translations->pluck('status', 'locale')->sortKeys()->all())->toBe(['en' => 'published', 'fr' => 'published']);
    });

    it('takes publish: a User with update alone neither reaches it nor sees its navigation item', function () {
        resolve(SaveEntry::class)->handle(Footer::class, [], locale: 'fr');
        resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil'], locale: 'fr');

        $this->actingAs(userWithRole('editor'));

        $this->get('/admin/footer')->assertForbidden();
        $this->get('/admin/home')->assertOk()->assertDontSee('/admin/footer');
    });

    it('hides its navigation item from a User holding publish without update', function () {
        config(['kami.roles.publisher' => ['kami.entries.*.view', 'kami.entries.*.publish', 'kami.entries.home.update']]);
        resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil'], locale: 'fr');
        $this->actingAs(userWithRole('publisher'));

        $this->get('/admin/home')->assertOk()->assertDontSee('/admin/footer');
    });

    it('has a navigation item for a User holding publish', function () {
        resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil'], locale: 'fr');

        $this->get('/admin/home')->assertSee('/admin/footer');
    });

    it('lists SiteSettings on every Site, with the package\'s labels', function () {
        resolve(SaveEntry::class)->handle('site_settings', [], locale: 'fr');

        $this->get('/admin/site-settings')->assertOk()->assertSee('Site settings')->assertSee('Site name');
    });
});

it('hides the slug of a type with no URL and saves it without one', function () {
    $entry = resolve(SaveEntry::class)->handle(Testimonial::class, ['title' => 'Une cliente'], locale: 'fr');
    $this->actingAs(userWithRole('administrator'));

    entryPage(EditEntry::class, 'testimonial', ['record' => $entry->id])
        ->assertFormFieldDoesNotExist('slug')
        ->assertActionHidden('view')
        ->fillForm(['title' => 'Une autre', 'quote' => 'Soigné.'])
        ->callAction(formAction('publish'))
        ->assertHasNoFormErrors();

    expect(DB::table('kami_paths')->count())->toBe(0)
        ->and(Entry::query()->findOrFail($entry->id)->quote)->toBe('Soigné.');
});

/** @return array{0: Entry, 1: Entry, 2: Entry} A Project and two Articles it may link to. */
function projectAndTargets(): array
{
    $save = resolve(SaveEntry::class);

    return [
        $save->handle(Project::class, ['title' => 'Kami'], locale: 'fr'),
        $save->handle(Article::class, ['title' => 'Bonjour', 'status' => 'draft'], locale: 'fr'),
        $save->handle(Article::class, ['title' => 'Salut', 'status' => 'draft'], locale: 'fr'),
    ];
}

it('saves picked Entries in the order given, and fills them back so', function () {
    [$project, $hello, $hi] = projectAndTargets();

    entryPage(EditEntry::class, 'project', ['record' => $project->id])
        ->set('data.related', [$hi->id, $hello->id])
        ->call('save')
        ->assertHasNoErrors();

    $page = entryPage(EditEntry::class, 'project', ['record' => $project->id]);

    expect($page->get('data.related'))->toBe([$hi->id, $hello->id]);

    $page->set('data.related', [$hello->id, $hi->id])->call('save')->assertHasNoErrors();

    expect(entryPage(EditEntry::class, 'project', ['record' => $project->id])->get('data.related'))->toBe([$hello->id, $hi->id]);
});

it('shows a refused target as an error on the picker', function () {
    [$project] = projectAndTargets();

    entryPage(EditEntry::class, 'project', ['record' => $project->id])
        ->set('data.related', ['01JAAAAAAAAAAAAAAAAAAAAAAA'])
        ->call('save')
        ->assertHasErrors(['data.related.0']);
});

it('shows a target of the wrong type as an error on the picker', function () {
    [$project] = projectAndTargets();
    $other = resolve(SaveEntry::class)->handle(Testimonial::class, ['title' => 'Une cliente'], locale: 'fr');

    entryPage(EditEntry::class, 'project', ['record' => $project->id])
        ->set('data.related', [$other->id])
        ->call('save')
        ->assertHasErrors(['data.related']);
});

it('searches targets on the server, among the named types and the Site, and labels picks by title', function () {
    [$project, $hello] = projectAndTargets();
    $picker = entryPage(EditEntry::class, 'project', ['record' => $project->id])->instance()->getSchema('form')->getComponent('related');

    expect($picker->getSearchResults('bon'))->toBe([$hello->id => 'Bonjour'])
        ->and($picker->getSearchResults('Kami'))->toBe([])
        ->and($picker->getOptionLabels())->toBe([]);
});

it('labels a pick with the Locale edited, or the default one', function () {
    [$project, $hello, $hi] = projectAndTargets();
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello'], $hello, 'en');
    resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'slug' => 'kami-en'], $project, 'en');
    resolve(SaveEntry::class)->handle(Project::class, ['related' => [$hello->id, $hi->id]], $project, 'fr');

    $picker = entryPage(EditEntry::class, 'project', ['record' => $project->id, 'locale' => 'en'])->instance()->getSchema('form')->getComponent('related');

    expect($picker->getOptionLabels())->toEqualCanonicalizing([$hello->id => 'Hello', $hi->id => 'Salut']);
});

it('finds and labels a target titled only in another Locale, and lists a target once', function () {
    [$project, $hello] = projectAndTargets();
    $english = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Only English'], locale: 'en');
    resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour you'], $hello, 'en');

    $picker = entryPage(EditEntry::class, 'project', ['record' => $project->id])->instance()->getSchema('form')->getComponent('related');

    expect($picker->getSearchResults('Only'))->toBe([$english->id => 'Only English'])
        ->and($picker->getSearchResults('Bonjour'))->toBe([$hello->id => 'Bonjour']);
});

describe('a target type the User may not view', function () {
    beforeEach(function () {
        [$this->project, $this->hello] = projectAndTargets();
        resolve(SaveEntry::class)->handle(Project::class, ['related' => [$this->hello->id]], $this->project, 'fr');
        config(['kami.roles.picker' => ['kami.entries.project.view', 'kami.entries.project.update']]);
        $this->actingAs(userWithRole('picker'));
    });

    it('is not searched, and a pick of it is labelled as restricted, with no title', function () {
        $picker = entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->instance()->getSchema('form')->getComponent('related');

        expect($picker->getSearchResults('bon'))->toBe([])
            ->and($picker->getOptionLabels())->toBe([$this->hello->id => 'Restricted Entry']);
    });

    it('is searched and titled once the User may view it', function () {
        config(['kami.roles.picker' => ['kami.entries.project.view', 'kami.entries.project.update', 'kami.entries.article.view']]);
        $picker = entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->instance()->getSchema('form')->getComponent('related');

        expect($picker->getSearchResults('bon'))->toBe([$this->hello->id => 'Bonjour'])
            ->and($picker->getOptionLabels())->toBe([$this->hello->id => 'Bonjour']);
    });

    it('keeps a restricted pick on save, and removes it on request', function () {
        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->call('save')->assertHasNoErrors();
        expect(entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->get('data.related'))->toBe([$this->hello->id]);

        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->set('data.related', [])->call('save')->assertHasNoErrors();
        expect(entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->get('data.related'))->toBe([]);
    });

    it('accepts an id of it sent by the client, its title never shown', function () {
        $other = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Secret', 'status' => 'draft'], locale: 'fr');

        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->set('data.related', [$this->hello->id, $other->id])->call('save')->assertHasNoErrors();

        expect(entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->get('data.related'))->toBe([$this->hello->id, $other->id]);
    });

    it('still refuses an id no Entry has', function () {
        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])
            ->set('data.related', ['01JAAAAAAAAAAAAAAAAAAAAAAA'])
            ->call('save')
            ->assertHasErrors(['data.related.0']);
    });
});

it('opens an Entry page in an exact number of queries, with relations', function (int $targets) {
    [$project] = projectAndTargets();
    $ids = [];

    for ($i = 1; $i <= $targets; $i++) {
        $ids[] = resolve(SaveEntry::class)->handle(Article::class, ['title' => "Article {$i}"], locale: 'fr')->id;
    }

    resolve(SaveEntry::class)->handle(Project::class, ['related' => $ids], $project, 'fr');

    DB::enableQueryLog();
    $this->get("/admin/projects/{$project->id}/edit")->assertOk();

    // The manager's authenticator, read once by the MFA requirement, is one of them, as are the targets' types, which decide who sees their titles,
    // the Site settings, read once for the SEO section's placeholders, and the navigation's count of unread Submissions.
    expect(DB::getQueryLog())->toHaveCount(13);
})->with([1, 5]);

function quickCreate(string $field): TestAction
{
    return TestAction::make('createOption')->schemaComponent($field, 'form');
}

describe('quick create', function () {
    beforeEach(function () {
        config(['kami.types' => [Page::class, Genre::class, Tag::class, ProjectWithPickers::class]]);
        $this->project = resolve(SaveEntry::class)->handle(ProjectWithPickers::class, ['title' => 'Refonte'], locale: 'fr');
    });

    it('creates a published Term from the picker and picks it', function () {
        $page = entryPage(EditEntry::class, 'project', ['record' => $this->project->id])
            ->callAction(quickCreate('genres'), ['title' => 'Essai'])
            ->assertHasNoErrors();

        $term = Entry::query()->ofType(Genre::class)->sole();

        expect($term)->toBeInstanceOf(Term::class)->title->toBe('Essai')->status->toBe('published')
            ->and($term->created_by)->toBe(auth()->id())
            ->and($page->get('data.genres'))->toBe([$term->id]);
    });

    it('creates the Term in the Locale edited', function () {
        entryPage(EditEntry::class, 'project', ['record' => $this->project->id, 'locale' => 'en'])
            ->callAction(quickCreate('genres'), ['title' => 'Essay'])
            ->assertHasNoErrors();

        expect(Entry::query()->withUnpublished()->ofType(Genre::class)->sole()->translations->pluck('locale')->all())->toBe(['en']);
    });

    it('labels the title as the target type relabels it', function () {
        app('translator')->addLines(['kami-types.page.fields.title.label' => 'Heading'], 'en');

        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])
            ->mountAction(quickCreate('pages'))
            ->assertFormFieldExists('title', 'mountedActionSchema0', fn (Field $field): bool => $field->getLabel() === 'Heading');
    });

    it('creates a related Entry as a Draft', function () {
        $page = entryPage(EditEntry::class, 'project', ['record' => $this->project->id])
            ->callAction(quickCreate('pages'), ['title' => 'À propos'])
            ->assertHasNoErrors();

        $created = Entry::query()->withUnpublished()->ofType(Page::class)->sole();

        expect($created->status)->toBe('draft')->and($page->get('data.pages'))->toBe([$created->id]);
    });

    it('offers no creation on a Field that turns it off', function () {
        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->assertActionDoesNotExist(quickCreate('tags'));
    });

    it('takes the target type\'s create and view Permissions', function (array $target) {
        config(['kami.roles.picker' => ['kami.entries.project.view', 'kami.entries.project.update', ...$target]]);
        $this->actingAs(userWithRole('picker'));

        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->assertActionHidden(quickCreate('genres'));
        expect(Entry::query()->withUnpublished()->ofType(Genre::class)->exists())->toBeFalse();

        config(['kami.roles.picker' => ['kami.entries.project.view', 'kami.entries.project.update', 'kami.entries.genre.create', 'kami.entries.genre.view']]);

        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->callAction(quickCreate('genres'), ['title' => 'Essai'])->assertHasNoErrors();
        expect(Entry::query()->withUnpublished()->ofType(Genre::class)->exists())->toBeTrue();
    })->with([
        'neither' => [[]],
        'create alone' => [['kami.entries.genre.create']],
        'view alone' => [['kami.entries.genre.view']],
    ]);

    it('searches Terms only of a Taxonomy the User may view', function () {
        resolve(SaveEntry::class)->handle(Genre::class, ['title' => 'Essai'], locale: 'fr');
        config(['kami.roles.picker' => ['kami.entries.project.view', 'kami.entries.project.update']]);
        $this->actingAs(userWithRole('picker'));
        $search = fn (): array => entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->instance()->getSchema('form')->getComponent('genres')->getSearchResults('Ess');

        expect($search())->toBe([]);

        config(['kami.roles.picker' => ['kami.entries.project.view', 'kami.entries.project.update', 'kami.entries.genre.view']]);

        expect($search())->toHaveCount(1);
    });

    it('creates a Draft for an editor who may not publish the Taxonomy, leaving no public page', function () {
        config(['kami.roles.picker' => ['kami.entries.project.view', 'kami.entries.project.update', 'kami.entries.genre.create', 'kami.entries.genre.view']]);
        $this->actingAs(userWithRole('picker'));

        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])->callAction(quickCreate('genres'), ['title' => 'Essai'])->assertHasNoErrors();

        expect(Entry::query()->ofType(Genre::class)->exists())->toBeFalse()
            ->and(Entry::query()->withUnpublished()->ofType(Genre::class)->sole()->status)->toBe('draft');
    });

    it('shows on the title what SaveEntry refuses', function () {
        resolve(SaveEntry::class)->handle(Genre::class, ['title' => 'Essai'], locale: 'fr');

        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])
            ->callAction(quickCreate('genres'), ['title' => 'Essai'])
            ->assertHasActionErrors(['title']);

        expect(Entry::query()->ofType(Genre::class)->count())->toBe(1);
    });

    it('asks for a title', function () {
        entryPage(EditEntry::class, 'project', ['record' => $this->project->id])
            ->callAction(quickCreate('genres'), ['title' => ''])
            ->assertHasActionErrors(['title' => 'required']);
    });
});

it('saves a Draft from a Taxonomy\'s own form, and publishes with the button', function () {
    entryPage(CreateEntry::class, 'tag')->fillForm(['title' => 'Brouillon'])->call('create')->assertHasNoErrors();
    expect(onlyEntry('tag')->status)->toBe('draft');

    entryPage(EditEntry::class, 'tag', ['record' => onlyEntry('tag')->id])->callAction(formAction('publish'))->assertHasNoErrors();
    expect(onlyEntry('tag')->status)->toBe('published');
});

it('adds a Taxonomy\'s new Translation from the form as a Draft', function () {
    config(['kami.types' => [PageAsGenre::class]]);
    $term = resolve(SaveEntry::class)->handle(PageAsGenre::class, ['title' => 'Essai'], locale: 'fr');

    entryPage(EditEntry::class, 'page', ['record' => $term->id, 'locale' => 'en'])->fillForm(['title' => 'Essay'])->call('save')->assertHasNoErrors();

    expect(Translation::query()->where(['entry_id' => $term->id, 'locale' => 'en'])->sole()->status)->toBe('draft');
});
