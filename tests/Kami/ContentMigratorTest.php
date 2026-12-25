<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Psyao\Kami\Content\Blocks\Block;
use Psyao\Kami\Content\ContentType;
use Psyao\Kami\Content\Fields\Entries;
use Psyao\Kami\Content\Fields\Field;
use Psyao\Kami\Content\Fields\Media as MediaField;
use Psyao\Kami\Content\Fields\Repeater;
use Psyao\Kami\Content\Fields\RichText;
use Psyao\Kami\Content\Fields\Text;
use Psyao\Kami\Content\Internal\MakeMigrationCommand;
use Psyao\Kami\Schema\ContentMigrator;

// Each test migrates for real, and DDL commits on MySQL: a transaction could not undo it.
uses(DatabaseMigrations::class);

/** A type whose handle and Fields each test declares. */
final class Memo extends ContentType
{
    public static string $name = 'memo';

    /** @var list<Field> */
    public static array $declared = [];

    public function handle(): string
    {
        return self::$name;
    }

    public function fields(): array
    {
        return self::$declared;
    }
}

/** A Block linking Memos, whose handle and text Field each test names. */
final class MigratedQuote extends Block
{
    public static string $name = 'quote';

    public static string $text = 'text';

    public function handle(): string
    {
        return self::$name;
    }

    public function fields(): array
    {
        return [Text::make(self::$text), Entries::make('source')->of(Memo::class), MediaField::make('image')];
    }

    public function view(): string
    {
        return 'quote';
    }
}

/** A second type holding documents. */
final class MigratedNotebook extends ContentType
{
    /** @var list<class-string<Block>> */
    public static array $offered = [MigratedQuote::class];

    public function handle(): string
    {
        return 'notebook';
    }

    public function fields(): array
    {
        return [RichText::make('notes')->blocks(self::$offered)];
    }
}

beforeEach(function () {
    $this->app->useDatabasePath($directory = sys_get_temp_dir() . '/kami-content-migrator-' . uniqid());
    File::ensureDirectoryExists("{$directory}/migrations");
    config(['kami.types' => [Memo::class], 'kami.sites.default.locales' => ['fr', 'en']]);
    Memo::$name = 'memo';
    Memo::$declared = [];
    $this->migrations = 0;

    /** Runs a statement of `up()` as a site's migration does. */
    $this->inMigration = function (string $statement): void {
        File::put(database_path('migrations/2100_01_01_' . str_pad((string) ++$this->migrations, 6, '0', STR_PAD_LEFT) . '_content.php'), <<<PHP
            <?php

            use Illuminate\\Database\\Migrations\\Migration;
            use Psyao\\Kami\\Schema\\ContentMigrator;

            return new class extends Migration
            {
                public function up(): void
                {
                    {$statement}
                }
            };
            PHP);

        Artisan::call('migrate', ['--force' => true]);
    };

    /** The same database behind a table prefix, as Laravel's own config names indexes. The core's explicit index names would collide with an unprefixed copy. */
    $this->underPrefix = function (): void {
        $connection = DB::getDefaultConnection();
        Schema::dropAllTables();
        // The next test's `migrate:fresh` wipes only tables under its own prefix. `DatabaseMigrations`' rollback runs after this and reads the migrations table.
        $this->beforeApplicationDestroyed(function (): void {
            Schema::dropAllTables();
            Artisan::call('migrate:install');
        });
        config(["database.connections.{$connection}.prefix" => 'p_', "database.connections.{$connection}.prefix_indexes" => true]);
        DB::purge($connection);
        Artisan::call('migrate', ['--force' => true]);
    };

    /** The type's table as `kami:make:migration` writes it. */
    $this->declare = function (Field ...$fields): void {
        Memo::$declared = array_values($fields);
        // The command refuses to write a second file in the same second.
        $this->travel(1)->seconds();
        Artisan::call('kami:make:migration', ['--no-interaction' => true]);
        Artisan::call('migrate', ['--force' => true]);
    };
});

afterEach(fn () => File::deleteDirectory(database_path()));

function memo(string $type = 'memo'): string
{
    $id = (string) Str::ulid();
    DB::table('kami_entries')->insert(['id' => $id, 'site' => 'default', 'type' => $type]);

    return $id;
}

/** @param  array<string, mixed>  $values */
function translated(string $entry, string $locale, array $values = []): void
{
    DB::table('kami_translations')->insert(['id' => (string) Str::ulid(), 'entry_id' => $entry, 'locale' => $locale, 'title' => "Title {$locale}", 'slug' => "slug-{$locale}", 'status' => 'published', 'updated_at' => '2020-01-01 00:00:00', ...$values]);
}

/** @param  array<string, mixed>  $values */
function memoRow(string $entry, string $locale, array $values, string $table = 'kami_type_memo'): void
{
    DB::table($table)->insert(['entry_id' => $entry, 'locale' => $locale, ...$values]);
}

function linked(string $source, string $field, ?string $locale, string $target, int $position = 0): void
{
    DB::table('kami_references')->insert(['id' => (string) Str::ulid(), 'source_entry_id' => $source, 'field' => $field, 'locale' => $locale, 'target_entry_id' => $target, 'position' => $position]);
}

/** @return array<string, mixed> One column of a type's rows, by Locale, leaving out nulls. */
function column(string $entry, string $field, string $table = 'kami_type_memo'): array
{
    return DB::table($table)->where('entry_id', $entry)->whereNotNull($field)->pluck($field, 'locale')->sortKeys()->all();
}

/** @return array<mixed> A stored Block node. */
function quote(string $text, ?string $source = null, string $handle = 'quote', string $field = 'text'): array
{
    return ['type' => 'block', 'attrs' => ['handle' => $handle, 'data' => [$field => $text, 'source' => $source === null ? null : [$source]]]];
}

/** @param  array<mixed>  ...$nodes */
function prose(array ...$nodes): string
{
    return json_encode(['type' => 'doc', 'content' => $nodes], JSON_THROW_ON_ERROR);
}

/** @return array<mixed>|null A row's document, decoded. */
function storedDocument(string $entry, string $locale, string $field = 'body', string $table = 'kami_type_memo'): ?array
{
    $stored = DB::table($table)->where(['entry_id' => $entry, 'locale' => $locale])->value($field);

    return is_string($stored) ? json_decode($stored, true) : null;
}

/** @return array<string, list<string>> A Field's targets, by Locale (`'*'` when shared), in pick order. */
function targets(string $entry, string $field): array
{
    $targets = [];

    foreach (DB::table('kami_references')->where(['source_entry_id' => $entry, 'field' => $field])->orderBy('position')->get() as $row) {
        $targets[$row->locale ?? '*'][] = $row->target_entry_id;
    }

    ksort($targets);

    return $targets;
}

describe('renameType', function () {
    it('moves the Entries and the table, and frees every name of the old handle for a new type', function () {
        ($this->declare)(Text::make('summary')->filterable());
        memoRow($entry = memo(), 'fr', ['summary' => 'Bonjour']);
        memo('other');

        ($this->inMigration)("ContentMigrator::renameType('memo', 'note');");

        expect(DB::table('kami_entries')->where('id', $entry)->value('type'))->toBe('note')
            ->and(DB::table('kami_entries')->where('type', 'other')->count())->toBe(1)
            ->and(Schema::hasTable('kami_type_memo'))->toBeFalse()
            ->and(column($entry, 'summary', 'kami_type_note'))->toBe(['fr' => 'Bonjour']);

        // What #194 is about: MySQL and MariaDB refuse a duplicate foreign key name, PostgreSQL a duplicate index name.
        ($this->declare)(Text::make('summary')->filterable());

        expect(array_map(fn (array $index): string => $index['name'], Schema::getIndexes('kami_type_memo')))->toHaveCount(2);

        // A foreign key still cascades after it has been written again.
        DB::table('kami_entries')->where('id', $entry)->delete();

        expect(DB::table('kami_type_note')->count())->toBe(0);
    });

    it('moves a type with no table', function () {
        $entry = memo();

        ($this->inMigration)("ContentMigrator::renameType('memo', 'note');");

        expect(DB::table('kami_entries')->where('id', $entry)->value('type'))->toBe('note');
    });

    it('renames the names Laravel gave an older table, and leaves an index written by hand', function () {
        Schema::create('kami_type_memo', function ($table) {
            $table->foreignUlid('entry_id')->constrained('kami_entries')->cascadeOnDelete();
            $table->string('locale', 20);
            $table->string('summary')->nullable();
            $table->unique(['entry_id', 'locale']);
            $table->index('summary', 'by_hand');
        });

        ($this->inMigration)("ContentMigrator::renameType('memo', 'note');");

        $names = array_column(Schema::getIndexes('kami_type_note'), 'name');

        expect($names)->toContain('by_hand')
            ->and(array_filter($names, fn (string $name): bool => str_contains($name, 'memo')))->toBe([]);
    });

    it('renames under a connection\'s table prefix, the foreign key still cascading', function () {
        ($this->underPrefix)();
        ($this->declare)(Text::make('summary')->filterable());
        memoRow($entry = memo(), 'fr', ['summary' => 'Bonjour']);

        ($this->inMigration)("ContentMigrator::renameType('memo', 'note');");

        $names = fn (string $table): array => [
            ...array_column(Schema::getIndexes($table), 'name'),
            ...array_filter(array_column(Schema::getForeignKeys($table), 'name')),
        ];

        expect(DB::table('kami_entries')->where('id', $entry)->value('type'))->toBe('note')
            ->and(column($entry, 'summary', 'kami_type_note'))->toBe(['fr' => 'Bonjour'])
            ->and($names('kami_type_note'))->not->toContain(MakeMigrationCommand::indexName('kami_type_memo', 'entry_id', MakeMigrationCommand::FOREIGN_KEY_PREFIX))->not->toContain(MakeMigrationCommand::indexName('kami_type_memo', 'entry_id.locale'));

        DB::table('kami_entries')->where('id', $entry)->delete();

        expect(DB::table('kami_type_note')->count())->toBe(0);
    });

    it('renames the names Laravel gave an older table under a table prefix', function () {
        ($this->underPrefix)();
        Schema::create('kami_type_memo', function ($table) {
            $table->foreignUlid('entry_id')->constrained('kami_entries')->cascadeOnDelete();
            $table->string('locale', 20);
            $table->unique(['entry_id', 'locale']);
        });

        ($this->inMigration)("ContentMigrator::renameType('memo', 'note');");

        expect(array_filter(array_column(Schema::getIndexes('kami_type_note'), 'name'), fn (string $name): bool => str_contains($name, 'memo')))->toBe([]);
    });

    it('finishes when it runs again after stopping once the table moved', function () {
        ($this->declare)(Text::make('summary')->filterable());
        memoRow($entry = memo(), 'fr', ['summary' => 'Bonjour']);
        Schema::rename('kami_type_memo', 'kami_type_note');

        ($this->inMigration)("ContentMigrator::renameType('memo', 'note');");

        expect(DB::table('kami_entries')->where('id', $entry)->value('type'))->toBe('note')
            ->and(array_column(Schema::getIndexes('kami_type_note'), 'name'))->not->toContain(MakeMigrationCommand::indexName('kami_type_memo', 'entry_id.locale'));

        ($this->declare)(Text::make('summary')->filterable());

        expect(Schema::hasTable('kami_type_memo'))->toBeTrue();
    });

    it('finishes when it runs again after stopping once the Entries moved', function () {
        ($this->declare)(Text::make('summary'));
        memoRow($entry = memo(), 'fr', ['summary' => 'Bonjour']);
        Schema::rename('kami_type_memo', 'kami_type_note');
        DB::table('kami_entries')->update(['type' => 'note']);

        ($this->inMigration)("ContentMigrator::renameType('memo', 'note');");

        expect(array_column(Schema::getIndexes('kami_type_note'), 'name'))->not->toContain(MakeMigrationCommand::indexName('kami_type_memo', 'entry_id.locale'))
            ->and(DB::table('kami_entries')->where('id', $entry)->value('type'))->toBe('note');
    });

    it('finishes when it runs again after stopping between the two foreign keys', function () {
        ($this->declare)(Text::make('summary'));
        memoRow($entry = memo(), 'fr', ['summary' => 'Bonjour']);
        Schema::rename('kami_type_memo', 'kami_type_note');
        Schema::table('kami_type_note', fn ($table) => $table->foreign('entry_id', MakeMigrationCommand::indexName('kami_type_note', 'entry_id', MakeMigrationCommand::FOREIGN_KEY_PREFIX))->references('id')->on('kami_entries')->cascadeOnDelete());

        ($this->inMigration)("ContentMigrator::renameType('memo', 'note');");

        expect(array_column(Schema::getForeignKeys('kami_type_note'), 'name'))->toBe([MakeMigrationCommand::indexName('kami_type_note', 'entry_id', MakeMigrationCommand::FOREIGN_KEY_PREFIX)]);

        DB::table('kami_entries')->where('id', $entry)->delete();

        expect(DB::table('kami_type_note')->count())->toBe(0);
    })->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite names no foreign key and adds none to a table.');

    it('still refuses a type with no table becoming another type with its own', function () {
        Memo::$name = 'note';
        ($this->declare)(Text::make('summary'));
        memo();

        expect(fn () => ($this->inMigration)("ContentMigrator::renameType('memo', 'note');"))->toThrow(Exception::class, 'kami_type_note')
            ->and(DB::table('kami_entries')->where('type', 'memo')->count())->toBe(1);
    });

    it('takes no table for its own when its names merely start with the old table\'s', function () {
        Schema::create('kami_type_memo_archive', function ($table) {
            $table->foreignUlid('entry_id')->constrained('kami_entries')->cascadeOnDelete();
            $table->string('locale', 20);
            $table->unique(['entry_id', 'locale']);
        });
        memo();

        expect(fn () => ($this->inMigration)("ContentMigrator::renameType('memo', 'memo_archive');"))->toThrow(Exception::class, 'kami_type_memo_archive')
            ->and(DB::table('kami_entries')->where('type', 'memo')->count())->toBe(1);

        // Its foreign key would stop the rollback dropping `kami_entries`.
        Schema::drop('kami_type_memo_archive');
    });

    it('refuses a target that is taken, or that is no handle', function (string $to, string $message) {
        Schema::create('kami_type_taken', fn ($table) => $table->string('locale'));
        memo('held');
        memo();

        expect(fn () => ($this->inMigration)("ContentMigrator::renameType('memo', '{$to}');"))->toThrow(Exception::class, $message)
            ->and(DB::table('kami_entries')->where('type', 'memo')->count())->toBe(1);
    })->with([
        ['taken', 'kami_type_taken'],
        ['held', 'held'],
        ['Not-A-Handle', 'snake_case'],
    ]);

    it('refuses a type that does not exist', function () {
        expect(fn () => ($this->inMigration)("ContentMigrator::renameType('ghost', 'note');"))->toThrow(Exception::class, 'ghost');
    });
});

describe('renameField', function () {
    it('renames a column with its values, and frees its index name for a new Field', function () {
        ($this->declare)(Text::make('summary')->filterable());
        memoRow($entry = memo(), 'fr', ['summary' => 'Bonjour']);

        ($this->inMigration)("ContentMigrator::renameField('memo', 'summary', 'intro');");

        expect(column($entry, 'intro'))->toBe(['fr' => 'Bonjour'])
            ->and(Schema::hasColumn('kami_type_memo', 'summary'))->toBeFalse();

        ($this->declare)(Text::make('intro')->filterable(), Text::make('summary')->filterable());

        expect(Schema::hasColumn('kami_type_memo', 'summary'))->toBeTrue()
            ->and(Schema::getIndexes('kami_type_memo'))->toHaveCount(3);
    });

    it('moves a RichText\'s References with its column', function () {
        ($this->declare)(RichText::make('body'));
        memoRow($entry = memo(), 'fr', ['body' => '{"type":"doc","content":[]}']);
        linked($entry, 'body', 'fr', $target = memo('target'));

        ($this->inMigration)("ContentMigrator::renameField('memo', 'body', 'content');");

        expect(targets($entry, 'content'))->toBe(['fr' => [$target]])
            ->and(targets($entry, 'body'))->toBe([]);
    });

    it('rewrites a relation Field\'s References, for this type alone', function () {
        ($first = memo()) && ($other = memo('other')) && ($target = memo('target'));
        linked($first, 'related', null, $target);
        linked($other, 'related', null, $target);
        linked($first, 'kept', null, $target);

        ($this->inMigration)("ContentMigrator::renameField('memo', 'related', 'see_also');");

        expect(targets($first, 'see_also'))->toBe(['*' => [$target]])
            ->and(targets($first, 'related'))->toBe([])
            ->and(targets($first, 'kept'))->toBe(['*' => [$target]])
            ->and(targets($other, 'related'))->toBe(['*' => [$target]]);
    });

    it('refuses a column of the table itself, and a target already there', function (string $from, string $to) {
        ($this->declare)(Text::make('summary'), Text::make('intro'));

        expect(fn () => ($this->inMigration)("ContentMigrator::renameField('memo', '{$from}', '{$to}');"))->toThrow(InvalidArgumentException::class)
            ->and(Schema::hasColumn('kami_type_memo', 'summary'))->toBeTrue()
            ->and(Schema::hasColumn('kami_type_memo', 'locale'))->toBeTrue();
    })->with([
        ['locale', 'language'],
        ['summary', 'entry_id'],
        ['summary', 'intro'],
        ['summary', 'Not-A-Handle'],
    ]);
});

describe('dropType', function () {
    it('removes the Entries, all that hangs off them and the table, whatever holds them', function () {
        ($this->declare)(Text::make('summary'));
        ($parent = memo()) && translated($parent, 'fr');
        $child = memo();
        DB::table('kami_entries')->where('id', $child)->update(['parent_id' => $parent]);
        DB::table('kami_paths')->insert(['id' => (string) Str::ulid(), 'site' => 'default', 'locale' => 'fr', 'path' => 'gone', 'entry_id' => $parent, 'status' => 200]);
        $source = memo('other');
        linked($source, 'related', null, $parent);
        linked($parent, 'related', null, $source);

        Memo::$name = 'other_name';
        ($this->inMigration)("ContentMigrator::dropType('memo');");

        expect(Schema::hasTable('kami_type_memo'))->toBeFalse()
            ->and(DB::table('kami_entries')->pluck('id')->all())->toBe([$source])
            ->and(DB::table('kami_translations')->count())->toBe(0)
            ->and(DB::table('kami_paths')->count())->toBe(0)
            ->and(DB::table('kami_references')->count())->toBe(0);
    });

    it('refuses a type still declared', function () {
        $entry = memo();

        expect(fn () => ($this->inMigration)("ContentMigrator::dropType('memo');"))->toThrow(InvalidArgumentException::class, 'memo')
            ->and(DB::table('kami_entries')->where('id', $entry)->exists())->toBeTrue();
    });
});

describe('dropLocale', function () {
    it('removes the Locale everywhere, undeclared types included, and leaves the Entry and other Locales', function () {
        ($this->declare)(Text::make('summary'));
        Schema::create('kami_type_former', function ($table) {
            $table->foreignUlid('entry_id')->constrained('kami_entries')->cascadeOnDelete();
            $table->string('locale', 20);
            $table->string('summary')->nullable();
        });
        $entry = memo();
        $former = memo('former');
        $target = memo('target');

        foreach (['de', 'fr', '*'] as $locale) {
            translated($entry, $locale);
            memoRow($entry, $locale, ['summary' => $locale]);
            memoRow($former, $locale, ['summary' => $locale], 'kami_type_former');
            linked($entry, 'related', $locale === '*' ? null : $locale, $target);
            DB::table('kami_paths')->insert(['id' => (string) Str::ulid(), 'site' => 'default', 'locale' => $locale, 'path' => 'here', 'entry_id' => $entry, 'status' => 200]);
        }

        ($this->inMigration)("ContentMigrator::dropLocale('de');");

        expect(DB::table('kami_translations')->pluck('locale')->sort()->values()->all())->toBe(['*', 'fr'])
            ->and(column($entry, 'summary'))->toBe(['*' => '*', 'fr' => 'fr'])
            ->and(column($former, 'summary', 'kami_type_former'))->toBe(['*' => '*', 'fr' => 'fr'])
            ->and(array_keys(targets($entry, 'related')))->toBe(['*', 'fr'])
            ->and(DB::table('kami_paths')->pluck('locale')->sort()->values()->all())->toBe(['*', 'fr'])
            ->and(DB::table('kami_entries')->where('id', $entry)->exists())->toBeTrue();
    });

    it('refuses the Shared sentinel and a declared Locale', function (string $locale) {
        translated($entry = memo(), $locale);

        expect(fn () => ($this->inMigration)("ContentMigrator::dropLocale('{$locale}');"))->toThrow(InvalidArgumentException::class, $locale)
            ->and(DB::table('kami_translations')->where('entry_id', $entry)->count())->toBe(1);
    })->with(['*', 'en']);
});

describe('makeTranslatable', function () {
    it('moves a Shared value to the Locales holding a Translation, the default Locale when none does', function () {
        ($this->declare)(Text::make('summary'), Text::make('other'));
        $both = memo();
        translated($both, 'fr');
        translated($both, 'en');
        memoRow($both, '*', ['summary' => 'Partout', 'other' => 'Stays']);
        memoRow($both, 'en', ['other' => 'Kept']);
        $english = memo();
        translated($english, 'en');
        memoRow($english, '*', ['summary' => 'English']);
        memoRow($none = memo(), '*', ['summary' => 'Alone']);
        $blank = memo();
        translated($blank, 'fr');
        memoRow($blank, '*', ['other' => 'Only other']);

        ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'summary');");

        expect(column($both, 'summary'))->toBe(['en' => 'Partout', 'fr' => 'Partout'])
            ->and(column($both, 'other'))->toBe(['*' => 'Stays', 'en' => 'Kept'])
            ->and(column($english, 'summary'))->toBe(['en' => 'English'])
            ->and(column($none, 'summary'))->toBe(['fr' => 'Alone'])
            ->and(column($blank, 'summary'))->toBe([]);
    });

    it('copies a relation Field\'s shared links to the same Locales, in pick order', function () {
        ($one = memo('target')) && ($two = memo('target'));
        $entry = memo();
        translated($entry, 'fr');
        translated($entry, 'en');
        linked($entry, 'related', null, $two);
        linked($entry, 'related', null, $one, 1);
        linked($entry, 'kept', null, $one);
        linked($none = memo(), 'related', null, $one);

        ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'related');");

        expect(targets($entry, 'related'))->toBe(['en' => [$two, $one], 'fr' => [$two, $one]])
            ->and(targets($entry, 'kept'))->toBe(['*' => [$one]])
            ->and(targets($none, 'related'))->toBe(['fr' => [$one]]);
    });
});

it('moves a RichText\'s References with its documents, both ways', function () {
    ($this->declare)(RichText::make('body'));
    translated($entry = memo(), 'fr');
    translated($entry, 'en');
    memoRow($entry, '*', ['body' => '{"type":"doc","content":[]}']);
    linked($entry, 'body', null, $target = memo('target'));

    ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'body');");

    expect(targets($entry, 'body'))->toBe(['en' => [$target], 'fr' => [$target]]);

    ($this->inMigration)("ContentMigrator::makeShared('memo', 'body', keep: 'fr');");

    expect(targets($entry, 'body'))->toBe(['*' => [$target]]);
});

describe('makeShared', function () {
    it('keeps one Locale\'s value and clears the others\' when they agree', function () {
        ($this->declare)(Text::make('summary'), Text::make('other'));
        memoRow($entry = memo(), 'fr', ['summary' => 'Pareil', 'other' => 'Stays']);
        memoRow($entry, 'en', ['summary' => 'Pareil']);
        memoRow($entry, 'de', ['summary' => null]);

        ($this->inMigration)("ContentMigrator::makeShared('memo', 'summary', keep: 'fr');");

        expect(column($entry, 'summary'))->toBe(['*' => 'Pareil'])
            ->and(column($entry, 'other'))->toBe(['fr' => 'Stays']);
    });

    it('undoes makeTranslatable', function () {
        ($this->declare)(Text::make('summary'));
        translated($entry = memo(), 'fr');
        translated($entry, 'en');
        memoRow($entry, '*', ['summary' => 'Partout']);

        ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'summary');");
        ($this->inMigration)("ContentMigrator::makeShared('memo', 'summary', keep: 'fr');");

        expect(column($entry, 'summary'))->toBe(['*' => 'Partout']);
    });

    it('refuses before writing anything while a differing value would be lost', function (?string $kept) {
        ($this->declare)(Text::make('summary'));
        memoRow($agrees = memo(), 'fr', ['summary' => 'Pareil']);
        memoRow($agrees, 'en', ['summary' => 'Pareil']);
        memoRow($differs = memo(), 'en', ['summary' => 'Different']);

        if ($kept !== null) {
            memoRow($differs, 'fr', ['summary' => $kept]);
        }

        expect(fn () => ($this->inMigration)("ContentMigrator::makeShared('memo', 'summary', keep: 'fr');"))->toThrow(RuntimeException::class, $differs)
            ->and(column($agrees, 'summary'))->toBe(['en' => 'Pareil', 'fr' => 'Pareil']);
    })->with(['another value' => 'Autre', 'no value in the kept Locale' => null]);

    it('discards the others when told to', function () {
        ($this->declare)(Text::make('summary'));
        memoRow($entry = memo(), 'fr', ['summary' => 'Garde']);
        memoRow($entry, 'en', ['summary' => 'Perdu']);
        memoRow($blank = memo(), 'en', ['summary' => 'Perdu']);

        ($this->inMigration)("ContentMigrator::makeShared('memo', 'summary', keep: 'fr', discardOthers: true);");

        expect(column($entry, 'summary'))->toBe(['*' => 'Garde'])
            ->and(column($blank, 'summary'))->toBe([]);
    });

    it('compares json decoded, whatever the order of its keys', function () {
        ($this->declare)(Repeater::make('links', [Text::make('label'), Text::make('url')]));
        memoRow($entry = memo(), 'fr', ['links' => '[{"label":"a","url":"b"}]']);
        memoRow($entry, 'en', ['links' => '[{"url":"b","label":"a"}]']);

        ($this->inMigration)("ContentMigrator::makeShared('memo', 'links', keep: 'fr');");

        expect(json_decode((string) DB::table('kami_type_memo')->where(['entry_id' => $entry, 'locale' => '*'])->value('links'), true))->toEqual([['label' => 'a', 'url' => 'b']]);
    });

    it('moves a relation Field\'s links, and compares them in pick order', function () {
        ($one = memo('target')) && ($two = memo('target'));
        $entry = memo();
        linked($entry, 'related', 'fr', $one);
        linked($entry, 'related', 'fr', $two, 1);
        linked($entry, 'related', 'en', $one);
        linked($entry, 'related', 'en', $two, 1);

        ($this->inMigration)("ContentMigrator::makeShared('memo', 'related', keep: 'fr');");

        expect(targets($entry, 'related'))->toBe(['*' => [$one, $two]]);

        $differs = memo();
        linked($differs, 'related', 'fr', $one);
        linked($differs, 'related', 'fr', $two, 1);
        linked($differs, 'related', 'en', $two);
        linked($differs, 'related', 'en', $one, 1);

        expect(fn () => ($this->inMigration)("ContentMigrator::makeShared('memo', 'related', keep: 'fr');"))->toThrow(RuntimeException::class, $differs);

        File::delete(File::glob(database_path('migrations/2100_*')));
        ($this->inMigration)("ContentMigrator::makeShared('memo', 'related', keep: 'fr', discardOthers: true);");

        expect(targets($differs, 'related'))->toBe(['*' => [$one, $two]]);
    });
});

describe('makeTypeTranslatable', function () {
    it('moves each shared Translation to the Locale, keeping its publication and leaving Field rows', function () {
        ($this->declare)(Text::make('summary'));
        translated($entry = memo(), '*', ['title' => 'Titre', 'status' => 'draft']);
        memoRow($entry, '*', ['summary' => 'Partout']);
        translated($other = memo('other'), '*');

        ($this->inMigration)("ContentMigrator::makeTypeTranslatable('memo', locale: 'fr');");

        $translation = DB::table('kami_translations')->where('entry_id', $entry)->sole();

        expect($translation->locale)->toBe('fr')
            ->and($translation->title)->toBe('Titre')
            ->and($translation->status)->toBe('draft')
            ->and($translation->updated_at)->toBe('2020-01-01 00:00:00')
            ->and(column($entry, 'summary'))->toBe(['*' => 'Partout'])
            ->and(DB::table('kami_translations')->where('entry_id', $other)->value('locale'))->toBe('*');
    });

    it('refuses a Locale no Site declares', function (string $locale) {
        translated($entry = memo(), '*');

        expect(fn () => ($this->inMigration)("ContentMigrator::makeTypeTranslatable('memo', locale: '{$locale}');"))->toThrow(InvalidArgumentException::class, $locale)
            ->and(DB::table('kami_translations')->where('entry_id', $entry)->value('locale'))->toBe('*');
    })->with(['de', '*']);
});

describe('makeTypeShared', function () {
    it('keeps the Locale\'s Translation as the shared one when the others hold the same', function () {
        translated($entry = memo(), 'fr', ['title' => 'Pareil', 'slug' => 'pareil']);
        // One of the two announced already: nothing the site would lose.
        translated($entry, 'en', ['title' => 'Pareil', 'slug' => 'pareil', 'announces_at' => now()]);

        ($this->inMigration)("ContentMigrator::makeTypeShared('memo', keep: 'fr');");

        $translation = DB::table('kami_translations')->where('entry_id', $entry)->sole();

        expect($translation->locale)->toBe('*')
            ->and($translation->title)->toBe('Pareil');
    });

    it('refuses before writing anything while another Locale\'s would be lost', function (array $kept, array $other) {
        translated($agrees = memo(), 'fr');
        $differs = memo();

        if ($kept !== []) {
            translated($differs, 'fr', $kept);
        }

        translated($differs, 'en', $other);

        expect(fn () => ($this->inMigration)("ContentMigrator::makeTypeShared('memo', keep: 'fr');"))->toThrow(RuntimeException::class, $differs)
            ->and(DB::table('kami_translations')->where('entry_id', $agrees)->value('locale'))->toBe('fr');
    })->with([
        'a title' => [['title' => 'Titre'], ['title' => 'Title']],
        'a status' => [['title' => 'Same', 'slug' => 's'], ['title' => 'Same', 'slug' => 's', 'status' => 'draft']],
        'none in the kept Locale' => [[], ['title' => 'Title']],
    ]);

    it('discards the others when told to, leaving an Entry with nothing kept without a Translation', function () {
        translated($entry = memo(), 'fr', ['title' => 'Garde']);
        translated($entry, 'en', ['title' => 'Perdu']);
        translated($alone = memo(), 'en');

        ($this->inMigration)("ContentMigrator::makeTypeShared('memo', keep: 'fr', discardOthers: true);");

        expect(DB::table('kami_translations')->where('entry_id', $entry)->sole()->title)->toBe('Garde')
            ->and(DB::table('kami_translations')->where('entry_id', $entry)->sole()->locale)->toBe('*')
            ->and(DB::table('kami_translations')->where('entry_id', $alone)->count())->toBe(0)
            ->and(DB::table('kami_entries')->where('id', $alone)->exists())->toBeTrue();
    });
});

describe('Blocks', function () {
    beforeEach(function () {
        MigratedQuote::$name = 'quote';
        MigratedQuote::$text = 'text';
        MigratedNotebook::$offered = [MigratedQuote::class];
        config(['kami.types' => [Memo::class, MigratedNotebook::class], 'kami.blocks' => [MigratedQuote::class]]);
        ($this->declare)(RichText::make('body')->blocks([MigratedQuote::class]));
        $this->paragraph = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Avant']]];
    });

    it('renames a Block in every type and Locale, nested or not, and re-indexes what it links but what is gone', function () {
        ($memo = memo()) && ($notebook = memo('notebook')) && ($target = memo());
        $gone = (string) Str::ulid();
        DB::table('kami_media')->insert(['id' => $media = (string) Str::ulid(), 'site' => 'default', 'file' => 'a.jpg', 'name' => 'a', 'mime' => 'image/jpeg', 'family' => 'image', 'size' => 1, 'checksum' => str_repeat('0', 64)]);
        $illustrated = quote('Image', handle: 'pullquote');
        $illustrated['attrs']['data']['image'] = [$media, (string) Str::ulid()];
        memoRow($memo, 'fr', ['body' => prose($this->paragraph, quote('Un', $target, 'pullquote'), $illustrated)]);
        memoRow($memo, 'en', ['body' => prose(['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [quote('Two', handle: 'pullquote')]]]])]);
        memoRow($notebook, '*', ['notes' => prose(quote('Partout', $gone, 'pullquote'), quote('Kept', $target, 'other'))], 'kami_type_notebook');

        ($this->inMigration)("ContentMigrator::renameBlock('pullquote', 'quote');");

        // `toEqual`: MySQL's JSON keeps no key order.
        $illustrated['attrs']['handle'] = 'quote';
        expect(storedDocument($memo, 'fr'))->toEqual(json_decode(prose($this->paragraph, quote('Un', $target), $illustrated), true))
            ->and(storedDocument($memo, 'en')['content'][0]['content'][0]['content'][0])->toEqual(quote('Two'))
            ->and(storedDocument($notebook, '*', 'notes', 'kami_type_notebook'))->toEqual(json_decode(prose(quote('Partout', $gone), quote('Kept', $target, 'other')), true))
            ->and(targets($memo, 'body'))->toBe(['fr' => [$target, null]])
            // The gone Media item stores no row either.
            ->and(DB::table('kami_references')->where(['source_entry_id' => $memo, 'field' => 'body'])->orderBy('position')->pluck('target_media_id')->all())->toBe([null, $media])
            // The gone Entry stores no row; the unavailable Block links nothing.
            ->and(targets($notebook, 'notes'))->toBe([]);
    });

    it('renames a Block\'s Field in every type and Locale, leaving another Block\'s alone', function () {
        ($memo = memo()) && ($notebook = memo('notebook')) && ($target = memo());
        MigratedQuote::$text = 'quoted';
        // A blank Field is stored as null: it holds nothing to keep.
        $blank = quote('Un', $target);
        $blank['attrs']['data']['quoted'] = null;
        memoRow($memo, 'fr', ['body' => prose($blank)]);
        memoRow($memo, 'en', ['body' => prose(quote('Two'), quote('Other', handle: 'other'))]);
        memoRow($notebook, '*', ['notes' => prose(quote('Partout'))], 'kami_type_notebook');

        ($this->inMigration)("ContentMigrator::renameBlockField('quote', 'text', 'quoted');");

        // `toEqual`: MySQL's JSON keeps no key order.
        expect(storedDocument($memo, 'fr')['content'])->toEqual([quote('Un', $target, field: 'quoted')])
            ->and(storedDocument($memo, 'en')['content'])->toEqual([quote('Two', field: 'quoted'), quote('Other', handle: 'other')])
            ->and(storedDocument($notebook, '*', 'notes', 'kami_type_notebook')['content'])->toEqual([quote('Partout', field: 'quoted')])
            ->and(targets($memo, 'body'))->toBe(['fr' => [$target]]);
    });

    it('refuses to rename a Block\'s Field to itself', function () {
        expect(fn () => ContentMigrator::renameBlockField('quote', 'text', 'text'))->toThrow(InvalidArgumentException::class, 'cannot be renamed to itself');
    });

    it('refuses to rename a Block\'s Field onto one a document holds, before writing anything', function () {
        ($first = memo()) && ($notebook = memo('notebook'));
        memoRow($first, 'fr', ['body' => $untouched = prose(quote('Un'))]);
        $held = quote('Deux');
        $held['attrs']['data']['quoted'] = 'Déjà';
        memoRow($notebook, '*', ['notes' => prose($held)], 'kami_type_notebook');

        expect(fn () => ($this->inMigration)("ContentMigrator::renameBlockField('quote', 'text', 'quoted');"))->toThrow(InvalidArgumentException::class, 'already holds quoted')
            ->and(storedDocument($first, 'fr'))->toEqual(json_decode($untouched, true));
    });

    it('drops a Block from every document, a document left empty becoming null, with its References', function () {
        ($memo = memo()) && ($notebook = memo('notebook')) && ($target = memo());
        memoRow($memo, 'fr', ['body' => prose($this->paragraph, quote('Un', $target))]);
        memoRow($notebook, '*', ['notes' => prose(quote('Partout', $target))], 'kami_type_notebook');
        linked($memo, 'body', 'fr', $target);
        linked($notebook, 'notes', null, $target);
        // The code shipping with the migration no longer declares it.
        config(['kami.blocks' => []]);
        Memo::$declared = [RichText::make('body')];
        MigratedNotebook::$offered = [];

        ($this->inMigration)("ContentMigrator::dropBlock('quote');");

        expect(storedDocument($memo, 'fr')['content'])->toEqual([$this->paragraph])
            ->and(DB::table('kami_type_notebook')->where('entry_id', $notebook)->value('notes'))->toBeNull()
            ->and(targets($memo, 'body'))->toBe([])
            ->and(targets($notebook, 'notes'))->toBe([]);
    });

    it('refuses to drop a Block still declared', function () {
        memoRow($memo = memo(), 'fr', ['body' => $kept = prose(quote('Un'))]);

        expect(fn () => ContentMigrator::dropBlock('quote'))->toThrow(InvalidArgumentException::class, 'still declared in kami.blocks')
            ->and(storedDocument($memo, 'fr'))->toEqual(json_decode($kept, true));
    });

    it('goes through more Entries than one batch holds', function () {
        $ids = array_map(fn (): array => ['id' => (string) Str::ulid(), 'site' => 'default', 'type' => 'memo'], range(1, 501));

        foreach (array_chunk($ids, 100) as $chunk) {
            DB::table('kami_entries')->insert($chunk);
            DB::table('kami_type_memo')->insert(array_map(fn (array $entry): array => ['entry_id' => $entry['id'], 'locale' => 'fr', 'body' => prose(quote('Un', handle: 'pullquote'))], $chunk));
        }

        ContentMigrator::renameBlock('pullquote', 'quote');

        expect(DB::table('kami_type_memo')->pluck('body')->map(fn (string $body): mixed => json_decode($body, true)['content'][0]['attrs']['handle'])->unique()->all())->toBe(['quote']);
    });
});

it('goes through more Entries than one batch holds', function () {
    ($this->declare)(Text::make('summary'));
    $ids = [];

    foreach (range(1, 501) as $_) {
        $ids[] = ['id' => (string) Str::ulid(), 'site' => 'default', 'type' => 'memo'];
    }

    foreach (array_chunk($ids, 100) as $chunk) {
        DB::table('kami_entries')->insert($chunk);
    }

    foreach (array_chunk($ids, 100) as $chunk) {
        DB::table('kami_type_memo')->insert(array_map(fn (array $entry): array => ['entry_id' => $entry['id'], 'locale' => '*', 'summary' => 'Partout'], $chunk));
    }

    ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'summary');");

    expect(DB::table('kami_type_memo')->where(['locale' => 'fr', 'summary' => 'Partout'])->count())->toBe(501)
        ->and(DB::table('kami_type_memo')->where('locale', '*')->whereNotNull('summary')->count())->toBe(0);
});

describe('an unknown Field', function () {
    it('fails the migration before it is recorded, naming the type and the Field', function (string $call) {
        ($this->declare)(Text::make('summary'), Entries::make('related')->of(Memo::class));
        memoRow($entry = memo(), 'fr', ['summary' => 'Bonjour']);

        expect(fn () => ($this->inMigration)("ContentMigrator::{$call};"))->toThrow(InvalidArgumentException::class, 'The type memo has no Field sumary')
            ->and(DB::table('migrations')->where('migration', 'like', '%_content')->exists())->toBeFalse()
            ->and(DB::table('kami_audit_events')->exists())->toBeFalse()
            ->and(column($entry, 'summary'))->toBe(['fr' => 'Bonjour']);
    })->with([
        "renameField('memo', 'sumary', 'abstract')",
        "makeShared('memo', 'sumary', keep: 'fr')",
        "makeTranslatable('memo', 'sumary')",
    ]);

    it('takes a declared relation Field holding no link yet, under its new name for a rename', function (string $call) {
        ($this->declare)(Text::make('summary'), Entries::make('related')->of(Memo::class));
        memo();

        ($this->inMigration)("ContentMigrator::{$call};");

        expect(DB::table('migrations')->where('migration', 'like', '%_content')->exists())->toBeTrue();
    })->with([
        "renameField('memo', 'see_also', 'related')",
        "makeShared('memo', 'related', keep: 'fr')",
        "makeTranslatable('memo', 'related')",
    ]);

    it('refuses the row\'s own key columns, which hold no Field', function (string $call) {
        ($this->declare)(Text::make('summary'));
        memoRow(memo(), 'fr', ['summary' => 'Bonjour']);

        expect(fn () => ($this->inMigration)("ContentMigrator::{$call};"))->toThrow(InvalidArgumentException::class, 'hold no Field');
    })->with([
        "makeShared('memo', 'locale', keep: 'fr')",
        "makeTranslatable('memo', 'entry_id')",
    ]);

    it('names the declaration a rename looks for', function () {
        ($this->declare)(Text::make('summary'));
        memo();

        expect(fn () => ($this->inMigration)("ContentMigrator::renameField('memo', 'relatd', 'see_also');"))->toThrow(InvalidArgumentException::class, 'no relation Field see_also is declared');
    });

    it('passes on a type with no Entry, where there is nothing to move', function () {
        ($this->declare)(Text::make('summary'));

        ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'sumary');");

        expect(DB::table('migrations')->where('migration', 'like', '%_content')->exists())->toBeTrue();
    });
});

describe('what must not be lost', function () {
    it('tells json values apart strictly', function (string $kept, string $other) {
        ($this->declare)(Text::make('summary'));
        memoRow($entry = memo(), 'fr', ['summary' => $kept]);
        memoRow($entry, 'en', ['summary' => $other]);

        expect(fn () => ($this->inMigration)("ContentMigrator::makeShared('memo', 'summary', keep: 'fr');"))->toThrow(RuntimeException::class, $entry);
    })->with([
        'an empty list and text' => ['[]', 'Plain text'],
        'an empty list and null' => ['[]', 'null'],
        'a string and a number' => ['{"a":"1"}', '{"a":1}'],
        'null and false' => ['{"a":null}', '{"a":false}'],
    ]);

    it('refuses to keep the shared sentinel, or a Locale nothing holds, discarding or not', function (string $operation) {
        ($this->declare)(Text::make('summary'));
        translated($entry = memo(), 'fr');
        memoRow($entry, 'fr', ['summary' => 'Bonjour']);

        foreach (['*', 'xx'] as $keep) {
            expect(fn () => ($this->inMigration)(sprintf($operation, $keep)))->toThrow(InvalidArgumentException::class, $keep);
            File::delete(File::glob(database_path('migrations/2100_*')));
        }

        expect(column($entry, 'summary'))->toBe(['fr' => 'Bonjour'])
            ->and(DB::table('kami_translations')->where('entry_id', $entry)->value('locale'))->toBe('fr');
    })->with([
        "ContentMigrator::makeShared('memo', 'summary', keep: '%s', discardOthers: true);",
        "ContentMigrator::makeTypeShared('memo', keep: '%s', discardOthers: true);",
    ]);

    it('keeps a Locale no longer declared, when Entries hold it', function () {
        ($this->declare)(Text::make('summary'));
        memoRow($entry = memo(), 'de', ['summary' => 'Hallo']);

        ($this->inMigration)("ContentMigrator::makeShared('memo', 'summary', keep: 'de');");

        expect(column($entry, 'summary'))->toBe(['*' => 'Hallo']);
    });

    it('counts a shared value makeShared would overwrite, and runs again over what is already shared', function () {
        ($this->declare)(Text::make('summary'));
        memoRow($shared = memo(), '*', ['summary' => 'Partout']);
        memoRow($differs = memo(), '*', ['summary' => 'Partout']);
        memoRow($differs, 'fr', ['summary' => 'Autre']);

        expect(fn () => ($this->inMigration)("ContentMigrator::makeShared('memo', 'summary', keep: 'fr');"))->toThrow(RuntimeException::class, $differs)
            ->and(column($differs, 'summary'))->toBe(['*' => 'Partout', 'fr' => 'Autre']);

        DB::table('kami_type_memo')->where('entry_id', $differs)->delete();
        memoRow($other = memo(), 'fr', ['summary' => 'Bonjour']);
        File::delete(File::glob(database_path('migrations/2100_*')));
        ($this->inMigration)("ContentMigrator::makeShared('memo', 'summary', keep: 'fr');");

        expect(column($shared, 'summary'))->toBe(['*' => 'Partout'])
            ->and(column($other, 'summary'))->toBe(['*' => 'Bonjour']);
    });

    it('counts shared links makeShared would delete', function () {
        ($one = memo('target')) && ($two = memo('target'));
        linked($entry = memo(), 'related', null, $one);
        linked($entry, 'related', 'fr', $two);

        expect(fn () => ($this->inMigration)("ContentMigrator::makeShared('memo', 'related', keep: 'fr');"))->toThrow(RuntimeException::class, $entry)
            ->and(targets($entry, 'related'))->toBe(['*' => [$one], 'fr' => [$two]]);
    });

    it('replaces a shared Translation holding the same as the kept one', function () {
        translated($entry = memo(), 'fr');
        translated($entry, '*', ['title' => 'Title fr', 'slug' => 'slug-fr']);

        ($this->inMigration)("ContentMigrator::makeTypeShared('memo', keep: 'fr');");

        expect(DB::table('kami_translations')->where('entry_id', $entry)->sole()->locale)->toBe('*');
    });

    it('refuses to overwrite a Locale value with makeTranslatable, before writing anything', function () {
        ($this->declare)(Text::make('summary'));
        translated($first = memo(), 'fr');
        memoRow($first, '*', ['summary' => 'Partout']);
        translated($second = memo(), 'fr');
        memoRow($second, '*', ['summary' => 'Partout']);
        memoRow($second, 'fr', ['summary' => 'Autre']);

        expect(fn () => ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'summary');"))->toThrow(RuntimeException::class, $second)
            ->and(column($first, 'summary'))->toBe(['*' => 'Partout']);
    });

    it('does not double links makeTranslatable finds already there', function () {
        $target = memo('target');
        translated($entry = memo(), 'fr');
        linked($entry, 'related', null, $target);
        linked($entry, 'related', 'fr', $target);

        ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'related');");

        expect(targets($entry, 'related'))->toBe(['fr' => [$target]]);
    });

    it('sends a value to the default Locale when the Entry\'s only Translation is in an undeclared one', function () {
        ($this->declare)(Text::make('summary'));
        translated($entry = memo(), 'de');
        memoRow($entry, '*', ['summary' => 'Partout']);

        ($this->inMigration)("ContentMigrator::makeTranslatable('memo', 'summary');");

        expect(column($entry, 'summary'))->toBe(['fr' => 'Partout']);
    });

    it('refuses renaming a relation Field onto links or a column already there', function (string $to) {
        ($this->declare)(Text::make('summary'));
        $target = memo('target');
        linked($entry = memo(), 'related', null, $target);
        linked($entry, 'taken', null, $target);

        expect(fn () => ($this->inMigration)("ContentMigrator::renameField('memo', 'related', '{$to}');"))->toThrow(InvalidArgumentException::class, $to)
            ->and(targets($entry, 'related'))->toBe(['*' => [$target]]);
    })->with(['taken', 'summary']);
});

it('records each operation as one Audit event from the CLI, and nothing for a refused one', function () {
    ($this->declare)(Text::make('summary'));
    memo();
    memo();

    ($this->inMigration)("ContentMigrator::renameField('memo', 'summary', 'abstract');");
    expect(fn () => ContentMigrator::makeTypeTranslatable('memo', 'de'))->toThrow(InvalidArgumentException::class);

    $event = DB::table('kami_audit_events')->sole(['event', 'actor', 'user_id', 'context']);
    expect([$event->event, $event->actor, $event->user_id])->toBe(['kami.content.migrated', 'cli', null])
        // `toEqual`: MySQL's JSON keeps no key order.
        ->and(json_decode((string) $event->context, true))->toEqual(['operation' => 'renameField', 'type' => 'memo', 'from' => 'summary', 'to' => 'abstract']);
});

it('runs in a site migration older than the Audit log table, recording nothing', function () {
    ($this->declare)(Text::make('summary'));
    memo();
    Schema::drop('kami_audit_events');

    expect(fn () => ($this->inMigration)("ContentMigrator::renameField('memo', 'summary', 'abstract');"))->not->toThrow(Throwable::class);
});
