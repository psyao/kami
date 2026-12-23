<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Workbench\App\Content\Project;

uses(RefreshDatabase::class);

it('shows a cover through x-kami::image at axe\'s strictest level', function (): void {
    Storage::fake('local');
    $cover = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'), ['alt' => 'Un carré rouge']);
    resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Refonte', 'status' => 'published', 'cover' => $cover->id], locale: 'fr');

    // The image itself is broken here: Conversion URLs use the Site URL, not the test server's host.
    assertAxeClean(visit('/project/refonte')->assertPresent('picture img[alt="Un carré rouge"][width][height]'))
        ->assertNoJavaScriptErrors();
});

it('shows a gallery of linked pictures, loaded as they are reached, at axe\'s strictest level', function (): void {
    Storage::fake('local');
    Storage::fake('public');
    $save = resolve(SaveMedia::class);
    $photo = fixture('media/Holiday Photo.JPG');
    // Described, decorative, and missing its alt text: each link keeps a name. An SVG links its own file, a document shows nothing.
    $gallery = [
        ...array_map(fn (int $number): string => $save->handle($photo, ['alt' => "Photo {$number}"], locale: 'fr')->id, range(1, 30)),
        $save->handle($photo, ['decorative' => true])->id,
        $save->handle($photo)->id,
        $save->handle(fixture('media/logo.svg'), ['alt' => 'Kami'], locale: 'fr')->id,
        $save->handle(fixture('media/brochure.pdf'))->id,
    ];
    resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Refonte', 'status' => 'published', 'gallery' => $gallery], locale: 'fr');

    $page = visit('/project/refonte');
    // Media are linked at the Site's address: the test server's, for the pictures to load.
    config(['kami.sites.default.url' => $page->script('location.origin')]);
    $page = $page->navigate('/project/refonte')->assertCount('.gallery a picture img[loading="lazy"][width][height]', 33);
    assertBecomes($page, "document.querySelector('.gallery img').naturalWidth > 0", true);

    assertAxeClean($page)->assertNoJavaScriptErrors();
});
