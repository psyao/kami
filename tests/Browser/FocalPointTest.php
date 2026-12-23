<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Media;
use Workbench\App\Content\Project;

uses(RefreshDatabase::class);

const FOCAL_MARKER = 'internal:role=slider[name="Focal point"s]';

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    // Twice as wide as high: the `card` preset, 4:3, crops its sides.
    $image = imagecreatetruecolor(640, 320);
    imagefilledrectangle($image, 0, 0, 319, 319, (int) imagecolorallocate($image, 200, 60, 40));
    ob_start();
    imagepng($image);
    $this->media = resolve(SaveMedia::class)->handle(UploadedFile::fake()->createWithContent('wide.png', (string) ob_get_clean()), ['alt' => 'Two halves']);
    resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'status' => 'published', 'cover' => $this->media->id]);
});

/** The image's edit page once its whole picture has loaded, from the test server, as Media are linked at the Site's address. */
function focalPage(mixed $page, Media $media): mixed
{
    config(['kami.sites.default.url' => $page->script('location.origin')]);

    return assertBecomes(idle(livewireStarted($page->navigate("/admin/media/{$media->id}/edit"))), "document.querySelector('.kami-admin-focal img').naturalWidth", 640);
}

/** A click there on the image, both from 0 to 1. */
function clickImage(mixed $page, float $x, float $y): mixed
{
    $size = $page->script("(() => { const { width, height } = document.querySelector('.kami-admin-focal-image').getBoundingClientRect(); return { width, height } })()");

    return $page->click('.kami-admin-focal-image', ['position' => ['x' => $size['width'] * $x, 'y' => $size['height'] * $y]]);
}

/** What a screen reader says of the marker, which holds the focus. */
function assertSaid(mixed $page, string $position): mixed
{
    return assertBecomes($page, "document.activeElement.getAttribute('aria-valuetext')", $position);
}

/** The address of the cover's `card` on the front, once it shows. */
function cardUrl(mixed $page): string
{
    assertBecomes($page->navigate('/project/kami'), "document.querySelector('picture.kami-image img').naturalWidth > 0", true);
    // The page's own Locale, French, stays set in the server the tests share.
    app()->setLocale('en');

    return $page->script("document.querySelector('picture.kami-image img').currentSrc");
}

it('sets the Focal point by a click, then by the keyboard, each giving the crop on the front a new URL', function (): void {
    $page = focalPage(signIn(), $this->media);
    $centred = cardUrl($page);

    $page = clickImage(focalPage($page, $this->media), 0.25, 0.4);
    // The click aims at a whole pixel.
    assertBecomes($page, "/^25(\\.\\d)?% from the left, (39\\.\\d|40(\\.\\d)?)% from the top$/.test(document.activeElement.getAttribute('aria-valuetext'))", true);
    assertAxeClean($page, admin: true)->press('Save changes')->assertSee('Saved');
    $clicked = cardUrl($page);

    expect($clicked)->not->toBe($centred)
        ->and(round((float) $this->media->fresh()?->focal_x, 2))->toBe(0.25);

    // The keyboard alone: back to the centre, then the arrows, a typed value, and Enter to save.
    $page = focalPage($page, $this->media)->keys('internal:role=button[name="Back to the centre"s]', 'Enter');
    assertBecomes($page, "document.querySelector('.kami-admin-focal [role=status]').textContent", 'Centre');
    $page->keys(FOCAL_MARKER, ['ArrowRight', 'ArrowRight', 'ArrowLeft', 'Shift+ArrowRight', 'ArrowUp', 'Shift+ArrowDown']);
    assertSaid($page, '61% from the left, 59% from the top');
    $page->fill('[id="form.focal-x"]', '80.5')->keys('[id="form.focal-x"]', 'Enter')->assertSee('Saved')->assertNoJavaScriptErrors();

    expect([$this->media->fresh()?->focal_x, $this->media->fresh()?->focal_y])->toBe([0.805, 0.59])
        ->and(cardUrl($page))->not->toBeIn([$centred, $clicked]);
});

it('keeps the point within the image and a typed value readable', function (): void {
    $page = focalPage(signIn(), $this->media);
    $input = '[id="form.focal-y"]';
    $value = "document.querySelector('[id=\"form.focal-y\"]').value";
    $status = "document.querySelector('.kami-admin-focal [role=status]').textContent";

    foreach (['150' => '100', '' => '100', '-3' => '0', '33.33' => '33.3'] as $typed => $kept) {
        $page->fill($input, (string) $typed)->keys($input, 'Tab');
        assertBecomes($page, $value, $kept);
        // Said, as it is not what was typed.
        assertBecomes($page, $status, "50% from the left, {$kept}% from the top");
    }

    $page->fill($input, '40')->keys($input, 'Tab');
    assertBecomes($page, $value, '40');
    assertBecomes($page, $status, '');

    // A click with no pointer, as assistive technology sends, has no position: it only takes the focus.
    $page->script("document.querySelector('.kami-admin-focal-marker').click()");
    assertSaid($page, '50% from the left, 40% from the top');

    clickImage($page, 0.999, 0.5);
    $page->keys(FOCAL_MARKER, ['Shift+ArrowRight']);
    assertBecomes($page, "document.activeElement.getAttribute('aria-valuenow')", '100');
});

it('places the point at the same spot on a phone, and passes axe there, in light and in dark', function (): void {
    signIn();

    foreach ([visit('/admin/media', ['reducedMotion' => 'reduce'])->inDarkMode(), visit('/admin/media', ['reducedMotion' => 'reduce'])->on()->mobile()] as $page) {
        $page = clickImage(focalPage($page, $this->media), 0.25, 0.5);
        assertBecomes($page, "Math.round(document.activeElement.getAttribute('aria-valuenow'))", 25);
        // The picture's own proportions, and no sideways scroll.
        assertBecomes($page, "(() => { const { width, height } = document.querySelector('.kami-admin-focal img').getBoundingClientRect(); return Math.round(width / height * 100) })()", 200);
        expect($page->script('document.documentElement.scrollWidth <= innerWidth'))->toBeTrue();
        assertAxeClean($page, admin: true)->assertNoJavaScriptErrors();
    }
});
