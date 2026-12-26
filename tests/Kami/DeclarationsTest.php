<?php

declare(strict_types=1);

use Psyao\Kami\Admin\Internal\EntryResource;
use Psyao\Kami\Admin\Internal\MediaResource;
use Psyao\Kami\Content\ContentType;
use Psyao\Kami\Content\Fields\Field;
use Psyao\Kami\Content\Fields\Select;
use Psyao\Kami\Content\Fields\Text;
use Psyao\Kami\Content\Fields\Textarea;
use Psyao\Kami\Content\Internal\Translation;
use Psyao\Kami\Content\Singleton;

/** A type whose handle and Fields each test declares. */
final class Declared extends ContentType
{
    public static string $declaredHandle = 'declared';

    /** @var list<Field> */
    public static array $declared = [];

    public function handle(): string
    {
        return self::$declaredHandle;
    }

    public function fields(): array
    {
        return self::$declared;
    }
}

final class HierarchicalSingleton extends Singleton
{
    protected bool $hierarchical = true;
}

/** A second type, to clash with the first. */
final class Twin extends ContentType
{
    public function handle(): string
    {
        return 'declared';
    }
}

/** A site's Field type on a column no index takes. */
final class Structured extends Field
{
    public function column(): string
    {
        return 'json';
    }
}

/** Runs a Kami command, the registry's first use, with these types. */
function runWithTypes(string ...$types): void
{
    config(['kami.types' => $types]);
    test()->artisan('kami:doctor')->run();
}

beforeEach(function () {
    Declared::$declaredHandle = 'declared';
    Declared::$declared = [];
});

it('accepts sound declarations', function () {
    Declared::$declared = [Text::make('summary'), Text::make('cover_alt_2')];

    expect(fn () => runWithTypes(Declared::class))->not->toThrow(Throwable::class);
});

it('boots with an invalid declaration, so Composer\'s package:discover can install the fix', function () {
    Declared::$declaredHandle = 'NewsItem';
    // Booting the panel's routes included; running package:discover here would rewrite Testbench's shared manifest.
    $this->bootConfig = ['kami.types' => [Declared::class]];
    $this->refreshApplication();

    expect($this->app->isBooted())->toBeTrue();
});

it('fails on an invalid declaration, naming the class and the handle', function (string $handle, array $fields, array $types, string $message) {
    Declared::$declaredHandle = $handle;
    Declared::$declared = $fields;

    expect(fn () => runWithTypes(...$types))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'type handle not snake_case' => ['NewsItem', [], [Declared::class], 'Declared: the handle "NewsItem" is not snake_case'],
    'type handle with a double underscore' => ['news__item', [], [Declared::class], 'Declared: the handle "news__item" is not snake_case'],
    'type handle too long' => [str_repeat('a', 41), [], [Declared::class], 'Declared: the handle "' . str_repeat('a', 41) . '" is longer than 40 characters'],
    'Prefix reserved for Media' => ['media', [], [Declared::class], 'Declared: the Prefix "media" takes a segment Kami answers itself'],
    'Prefix reserved for the sitemap' => ['sitemaps', [], [Declared::class], 'Declared: the Prefix "sitemaps" takes a segment Kami answers itself'],
    'Prefix reserved for Kami' => ['kami', [], [Declared::class], 'Declared: the Prefix "kami" takes a segment Kami answers itself'],
    'duplicate type handle' => ['declared', [], [Declared::class, Twin::class], 'Twin: the handle "declared" is already the handle of Declared'],
    'Field handle not snake_case' => ['declared', [Text::make('coverAlt')], [Declared::class], 'Declared: the Field handle "coverAlt" is not snake_case'],
    'Field handle too long' => ['declared', [Text::make(str_repeat('b', 41))], [Declared::class], 'Declared: the Field handle "' . str_repeat('b', 41) . '" is longer than 40 characters'],
    'duplicate Field handle' => ['declared', [Text::make('summary'), Text::make('summary')], [Declared::class], 'Declared: the Field handle "summary" appears twice'],
    'reserved Field handle' => ['declared', [Text::make('published_at')], [Declared::class], 'Declared: the Field handle "published_at" is reserved'],
    'Field handle of a type table column' => ['declared', [Text::make('entry_id')], [Declared::class], 'Declared: the Field handle "entry_id" is reserved'],
    'Field handle of a planned SEO attribute' => ['declared', [Text::make('noindex')], [Declared::class], 'Declared: the Field handle "noindex" is reserved'],
    'Field handle kept for V1, unpublished_at' => ['declared', [Text::make('unpublished_at')], [Declared::class], 'Declared: the Field handle "unpublished_at" is reserved'],
    'Field handle kept for V1, revisions' => ['declared', [Text::make('revisions')], [Declared::class], 'Declared: the Field handle "revisions" is reserved'],
    'Field handle kept for V1, version' => ['declared', [Text::make('version')], [Declared::class], 'Declared: the Field handle "version" is reserved'],
    'Field handle kept for V1, references' => ['declared', [Text::make('references')], [Declared::class], 'Declared: the Field handle "references" is reserved'],
    'filterable text column' => ['declared', [Textarea::make('body')->filterable()], [Declared::class], 'Declared: the Field "body" cannot be filterable or sortable: no engine indexes its text column whole'],
    'sortable text column' => ['declared', [Textarea::make('body')->sortable()], [Declared::class], 'Declared: the Field "body" cannot be filterable or sortable'],
    'filterable json column of a site Field type' => ['declared', [Structured::make('data')->filterable()], [Declared::class], 'Declared: the Field "data" cannot be filterable or sortable: no engine indexes its json column whole'],
    'Select with no option' => ['declared', [Select::make('kind')], [Declared::class], 'Declared: the Select "kind" has no options'],
    'Select with labels in the declaration' => ['declared', [Select::make('kind')->options(['news' => 'News'])], [Declared::class], 'Declared: the Select "kind" takes a list of option keys; its labels live in kami-types.php'],
    'Field handle of an Entry method' => ['declared', [Text::make('url')], [Declared::class], 'Declared: the Field handle "url" names a method of Psyao\\Kami\\Content\\Entry'],
]);

it('reads labels from kami-types by handle, or humanises the handle in sentence case', function () {
    app('translator')->addLines([
        'kami-types.news_item.label' => 'Story',
        'kami-types.news_item.fields.cover_alt.label' => 'Alternative text',
        'kami-types.news_item.fields.cover_alt.help' => 'Describe the image.',
    ], 'en');
    Declared::$declaredHandle = 'news_item';
    $type = new Declared;

    expect($type->label())->toBe('Story')
        ->and($type->pluralLabel())->toBe('News items')
        ->and($type->fieldLabel('cover_alt'))->toBe('Alternative text')
        ->and($type->fieldHelp('cover_alt'))->toBe('Describe the image.')
        ->and($type->fieldLabel('lead'))->toBe('Lead')
        ->and($type->fieldLabel('starts_on'))->toBe('Starts on')
        ->and($type->fieldHelp('lead'))->toBeNull();
});

it('reads a built-in Field\'s label from kami-types, or Kami\'s own', function () {
    app('translator')->addLines(['kami-types.declared.fields.title.label' => 'Name'], 'en');
    $type = new Declared;

    expect($type->fieldLabel('title'))->toBe('Name')
        ->and($type->fieldLabel('slug'))->toBe('Slug')
        ->and($type->fieldLabel('published_at'))->toBe('Publication date');
});

it('reads an option\'s label from kami-types by key, or humanises the key', function () {
    app('translator')->addLines(['kami-types.declared.fields.kind.options.news' => 'Latest news'], 'en');
    $type = new Declared;

    expect($type->optionLabel('kind', 'news'))->toBe('Latest news')
        ->and($type->optionLabel('kind', 'long_read'))->toBe('Long read');
});

it('reserves every Translation attribute as a Field handle', function () {
    expect(Field::RESERVED_HANDLES)->toContain(...Translation::ATTRIBUTES);
});

it('refuses a hierarchical Singleton', function () {
    expect(fn () => runWithTypes(HierarchicalSingleton::class))->toThrow(InvalidArgumentException::class, 'HierarchicalSingleton: a Singleton has one Entry');
});

it('keeps Kami\'s defaults for the options a site leaves out of a block', function (string $block, ?array $declared, array $kept) {
    $this->bootConfig = ["kami.{$block}" => $declared];
    $this->refreshApplication();

    expect(config("kami.{$block}"))->toMatchArray($kept);
})->with([
    'media, some keys' => ['media', ['avif' => false], ['avif' => false, 'public_disk' => 'public', 'originals_disk' => 'local', 'max_pixels' => 40_000_000]],
    'media, empty' => ['media', [], ['avif' => true, 'public_disk' => 'public', 'originals_disk' => 'local', 'max_pixels' => 40_000_000]],
    'media, null' => ['media', null, ['avif' => true, 'public_disk' => 'public', 'originals_disk' => 'local', 'max_pixels' => 40_000_000]],
    'security, some keys' => ['security', ['headers' => ['X-Frame-Options' => null]], ['csp' => [], 'headers' => ['X-Frame-Options' => null], 'csp_report_uri' => null, 'csp_report_only' => false]],
    'security, empty' => ['security', [], ['csp' => [], 'headers' => [], 'csp_report_uri' => null, 'csp_report_only' => false]],
    'security, null' => ['security', null, ['csp' => [], 'headers' => [], 'csp_report_uri' => null, 'csp_report_only' => false]],
    'audit, empty' => ['audit', [], ['retention' => 12]],
    'audit, null' => ['audit', null, ['retention' => 12]],
    'page_cache, empty' => ['page_cache', [], ['enabled' => true]],
    'page_cache, null' => ['page_cache', null, ['enabled' => true]],
    'tick, empty' => ['tick', [], ['token' => '']],
    'tick, null' => ['tick', null, ['token' => '']],
]);

it('takes the file types a site accepts as they are, adding none of Kami\'s', function () {
    $this->bootConfig = ['kami.media' => ['mimes' => ['image' => ['image/png']]]];
    $this->refreshApplication();

    expect(config('kami.media.mimes'))->toBe(['image' => ['image/png']]);
});

it('gives no Role back to a site that leaves it out', function () {
    $this->bootConfig = ['kami.roles' => ['editor' => ['kami.entries.*.view']]];
    $this->refreshApplication();

    expect(config('kami.roles'))->toBe(['editor' => ['kami.entries.*.view']]);
});

it('boots a site whose configuration still holds the resources key removed in 0.12.0', function () {
    $this->bootConfig = ['kami.resources' => ['entry' => EntryResource::class, 'media' => MediaResource::class]];
    $this->refreshApplication();

    $this->get('/admin/login')->assertOk();
});

/** An Archive at the root, where every Path would sit under it. */
final class RootArchive extends ContentType
{
    protected ?string $prefix = '';

    protected bool $archive = true;
}

/** An Archive on a type with no URL. */
final class UnroutedArchive extends ContentType
{
    protected bool $routable = false;

    protected bool $archive = true;
}

/** An Archive on a Singleton, whose one Path is its Prefix. */
final class SingletonArchive extends Singleton
{
    protected bool $archive = true;
}

/** An Archive whose pages hold nothing. */
final class EmptyPages extends ContentType
{
    protected bool $archive = true;

    protected int $perPage = 0;
}

it('fails on an Archive with no Prefix of its own, or no page size', function (string $type, string $message) {
    expect(fn () => runWithTypes($type))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'at the root' => [RootArchive::class, 'RootArchive: an Archive answers at its type\'s Prefix'],
    'with no URL' => [UnroutedArchive::class, 'UnroutedArchive: an Archive answers at its type\'s Prefix'],
    'on a Singleton' => [SingletonArchive::class, 'SingletonArchive: an Archive answers at its type\'s Prefix'],
    'with no Entry a page' => [EmptyPages::class, 'EmptyPages: $perPage is 0'],
]);

/** A Feed at the root, whose address would be the Site's own `/feed`. */
final class RootFeed extends ContentType
{
    protected ?string $prefix = '';

    protected bool $feed = true;
}

/** A Feed on a type with no URL, whose items would link nowhere. */
final class UnroutedFeed extends ContentType
{
    protected bool $routable = false;

    protected bool $feed = true;
}

/** A Feed on a Singleton, a single Entry. */
final class SingletonFeed extends Singleton
{
    protected bool $feed = true;
}

it('fails on a Feed with no Prefix of its own', function (string $type) {
    expect(fn () => runWithTypes($type))->toThrow(InvalidArgumentException::class, class_basename($type) . ': a Feed answers at its type\'s Prefix followed by /feed');
})->with([RootFeed::class, UnroutedFeed::class, SingletonFeed::class]);
