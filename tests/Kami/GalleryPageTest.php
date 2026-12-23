<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Facades\Kami;
use Psyao\Kami\Tests\Volume\Dataset;
use Workbench\App\Content\Project;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // The page cache on, over a `storage/` of the test's own.
    $this->app->useStoragePath($this->storage = temporaryPath());
    config(['kami.page_cache.enabled' => true]);
    Kami::routes();
    // Every format offered, whatever this host encodes: the heaviest page.
    Cache::put('kami-media:formats:' . PHP_SAPI, ['avif' => 'gd', 'webp' => 'gd']);
    (new Dataset)->fillMedia(718);
    // Alt texts of seven random words, which compress less than a gallery's own sentences.
    fake()->seed(730);
    DB::table('kami_media_translations')->pluck('id')->each(fn (string $id) => DB::table('kami_media_translations')->where('id', $id)->update(['alt' => fake()->sentence(7, false)]));
    // The second half off centre, whose URLs say so.
    DB::table('kami_media')->where('size', '>', 2_000_359)->update(['focal_x' => 0.3, 'focal_y' => 0.4]);
});

afterEach(function (): void {
    File::deleteDirectory($this->storage);
});

/** The page of an Entry showing this many pictures, each linked to its whole image. */
function gallery(int $pictures): string
{
    $slug = "gallery-{$pictures}";
    $ids = DB::table('kami_media')->orderBy('id')->limit($pictures)->pluck('id')->all();
    resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Gallery', 'slug' => $slug, 'status' => 'published', 'gallery' => $ids], locale: 'fr');

    return "/project/{$slug}";
}

/** @return array{TestResponse, int} The answer and its number of queries. */
function answered(string $uri): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = test()->get($uri)->assertOk();
    DB::disableQueryLog();

    return [$response, count(DB::getQueryLog())];
}

it('shows 718 pictures on one page in the queries of a small gallery, within 90 KB gzip (ADR 0021)', function (): void {
    [$small, $large] = [gallery(3), gallery(718)];
    // The first page after a write also reads the next visibility change; a query string then bypasses the page cache, as in `kami:bench`.
    answered($small);
    [, $smallQueries] = answered("{$small}?render");
    [$page, $queries] = answered("{$large}?render");
    $html = (string) $page->getContent();

    expect(substr_count($html, '<picture class="kami-image">'))->toBe(718)
        // Four widths in each of the three formats, and the `src`.
        ->and(substr_count($html, '/card-'))->toBe(718 * 13)
        ->and($queries)->toBe($smallQueries)->toBe(12)
        ->and(strlen((string) gzencode($html)))->toBeLessThanOrEqual(90_000);
});

it('renders the page of 718 pictures once, then serves it from the page cache with no query', function (): void {
    $uri = gallery(718);
    // After a write, so one query more than above: the next visibility change.
    [$rendered, $renderQueries] = answered($uri);
    [$cached, $queries] = answered($uri);

    expect(substr_count((string) $rendered->getContent(), '<picture class="kami-image">'))->toBe(718)
        ->and($renderQueries)->toBe(13)
        ->and($queries)->toBe(0)
        ->and($cached->headers->get('ETag'))->not->toBeNull()
        ->and($cached->getContent())->toBe($rendered->getContent());
});
