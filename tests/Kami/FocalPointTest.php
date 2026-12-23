<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Facades\Kami;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\ImagePreset;
use Psyao\Kami\Media\Media;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Kami::routes();
    config(['kami.media.presets' => [
        ImagePreset::make('card')->ratio(4, 3)->widths([20, 40]),
        ImagePreset::make('square')->ratio(1, 1)->widths([30]),
    ]]);
});

/** A PNG in three equal bands, red, green then blue, along its longer side. */
function bands(int $width, int $height): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    foreach ([[255, 0, 0], [0, 255, 0], [0, 0, 255]] as $band => $rgb) {
        [$left, $top] = $width > $height ? [intdiv($width * $band, 3), 0] : [0, intdiv($height * $band, 3)];
        imagefilledrectangle($image, $left, $top, $width - 1, $height - 1, (int) imagecolorallocate($image, ...$rgb));
    }
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent('bands.png', (string) ob_get_clean());
}

/** @param  array{x: mixed, y: mixed}|null  $focal */
function focalPoint(Media $media, ?array $focal): Media
{
    return resolve(SaveMedia::class)->handle(null, ['focal' => $focal], $media);
}

/** @return list<string> The colour of the band at the start and at the end of a served `square`, along the axis cropped. */
function squareEnds(Media $media): array
{
    $served = test()->get($media->url('square'))->assertOk()->baseResponse->getFile()->getPathname();
    $image = imagecreatefromstring((string) file_get_contents($served)) ?: throw new RuntimeException('The response is not an image.');
    $last = imagesx($image) - 1;

    return array_map(function (array $at) use ($image): string {
        $rgb = imagecolorsforindex($image, imagecolorat($image, ...$at));

        // Exactly a band's: a crop past an edge would show padding.
        return match (array_slice(array_values($rgb), 0, 3)) {
            [255, 0, 0] => 'red',
            [0, 255, 0] => 'green',
            [0, 0, 255] => 'blue',
            default => 'no band',
        };
    }, $media->width > $media->height ? [[1, 1], [$last - 1, 1]] : [[1, 1], [1, $last - 1]]);
}

/** @return array<string, string> The version segment of a Media item's URL, by preset. */
function urlVersions(Media $media): array
{
    return collect($media->mime === 'image/svg+xml' || ! $media->isImage() ? ['file'] : ['card', 'admin-thumb', 'kami-social', 'original', 'kami-block'])
        ->mapWithKeys(fn (string $preset): array => [$preset => explode('/', $media->url($preset))[5]])
        ->all();
}

it('crops as close to the Focal point as the edges allow', function (int $width, int $height, ?array $focal, array $ends): void {
    expect(squareEnds(focalPoint(resolve(SaveMedia::class)->handle(bands($width, $height)), $focal)))->toBe($ends);
})->with([
    'centre' => [90, 30, null, ['green', 'green']],
    'left edge' => [90, 30, ['x' => 0, 'y' => 0.5], ['red', 'red']],
    'near the left edge' => [90, 30, ['x' => 0.1, 'y' => 0.5], ['red', 'red']],
    'between left and centre' => [90, 30, ['x' => 0.333, 'y' => 0.5], ['red', 'green']],
    'right edge' => [90, 30, ['x' => 1, 'y' => 0.5], ['blue', 'blue']],
    'between centre and right' => [90, 30, ['x' => 0.667, 'y' => 0.5], ['green', 'blue']],
    'the axis not cropped' => [90, 30, ['x' => 0.5, 'y' => 0], ['green', 'green']],
    'tall, centre' => [30, 90, null, ['green', 'green']],
    'tall, top edge' => [30, 90, ['x' => 0.5, 'y' => 0], ['red', 'red']],
    'tall, between top and centre' => [30, 90, ['x' => 0.5, 'y' => 0.333], ['red', 'green']],
    'tall, bottom edge' => [30, 90, ['x' => 0.5, 'y' => 1], ['blue', 'blue']],
]);

it('measures the Focal point on the image as it is shown, its EXIF orientation applied', function (string $driver, float $y, int $redRows): void {
    if (! extension_loaded($driver)) {
        $this->markTestSkipped("{$driver} is not loaded.");
    }

    config(['images.default' => $driver, 'kami.media.presets' => [ImagePreset::make('square')->ratio(1, 1)->widths([40])]]);
    // Stored 60 × 40, red on the left, with Orientation 6: shown 40 × 60, its top 30 rows red.
    $media = focalPoint(resolve(SaveMedia::class)->handle(fixture('media/rotated-gps.jpg')), ['x' => 0.5, 'y' => $y]);
    $image = imagecreatefromstring((string) file_get_contents($this->get($media->url('square'))->assertOk()->baseResponse->getFile()->getPathname()));

    $red = count(array_filter(range(0, 39), function (int $row) use ($image): bool {
        $rgb = imagecolorsforindex($image, imagecolorat($image, 20, $row));

        return $rgb['red'] > $rgb['blue'];
    }));

    // JPEG blurs the border by a row or so.
    expect($red)->toBeGreaterThanOrEqual($redRows - 1)->toBeLessThanOrEqual($redRows + 1);
})->with(['gd', 'imagick'])->with(['near the top' => [0.1, 30], 'near the bottom' => [0.9, 10]]);

it('keeps every URL of an image at the centre, and of a file never cropped, as Kami built it before the Focal point', function (string $fixture, array $versions): void {
    $media = resolve(SaveMedia::class)->handle(fixture("media/{$fixture}"));

    expect(urlVersions($media))->toBe($versions)
        ->and(urlVersions(focalPoint($media, null)))->toBe($versions);

    if ($media->mime === 'image/jpeg') {
        expect(urlVersions(focalPoint($media, ['x' => 0.5, 'y' => 0.5])))->toBe($versions)
            // A point set, then taken back.
            ->and(urlVersions(focalPoint(focalPoint($media, ['x' => 0.1, 'y' => 0.5]), ['x' => 0.4999, 'y' => 0.5001])))->toBe($versions);
    }
})->with([
    // Read from 7ccb01e, the last commit without a Focal point: never recompute them.
    'JPEG' => ['rotated-gps.jpg', ['card' => 'f9da51f6', 'admin-thumb' => '86049560', 'kami-social' => 'fea324a0', 'original' => '559cad8f', 'kami-block' => '559cad8f']],
    'PNG' => ['pixel.png', ['card' => '3a3216de', 'admin-thumb' => '971bb7c7', 'kami-social' => 'f94af676', 'original' => 'a62102c3', 'kami-block' => 'a62102c3']],
    'document' => ['brochure.pdf', ['file' => 'd5fc0e31']],
    'SVG' => ['logo.svg', ['file' => 'c1e5adf6']],
]);

it('gives every cropped Conversion a new URL when the Focal point changes, on either axis, and no other', function (): void {
    $media = resolve(SaveMedia::class)->handle(fixture('media/rotated-gps.jpg'));
    $centre = urlVersions($media);
    $top = urlVersions(focalPoint($media, ['x' => 0.5, 'y' => 0.1]));
    // Each differs from another by one axis alone.
    $bottom = urlVersions(focalPoint($media, ['x' => 0.5, 'y' => 0.9]));
    $left = urlVersions(focalPoint($media, ['x' => 0.1, 'y' => 0.5]));
    $right = urlVersions(focalPoint($media, ['x' => 0.9, 'y' => 0.5]));

    foreach (['card', 'admin-thumb', 'kami-social'] as $cropped) {
        expect(array_unique(array_column([$centre, $top, $bottom, $left, $right], $cropped)))->toHaveCount(5);
    }

    foreach (['original', 'kami-block'] as $whole) {
        expect([$top[$whole], $left[$whole]])->toBe([$centre[$whole], $centre[$whole]]);
    }
});

it('answers 404 at the former URL of a crop, generating nothing', function (): void {
    $media = resolve(SaveMedia::class)->handle(bands(90, 30));
    $centre = $media->url('square');
    $left = focalPoint($media, ['x' => 0.1, 'y' => 0.5])->url('square');
    $right = focalPoint($media, ['x' => 0.9, 'y' => 0.5])->url('square');

    $this->get($centre)->assertNotFound();
    $this->get($left)->assertNotFound();
    expect(Storage::disk('public')->allFiles())->toBe([]);

    $this->get($right)->assertOk();
});

it('stores the Focal point with three decimals and leaves it alone when a save does not mention it', function (): void {
    $media = resolve(SaveMedia::class)->handle(bands(90, 30), ['focal' => ['x' => 0.12345, 'y' => '0.9996']]);

    expect([$media->focal_x, $media->focal_y])->toBe([0.123, 1.0]);

    $saved = resolve(SaveMedia::class)->handle(null, ['credit' => 'Ada'], $media);

    expect([$saved->focal_x, $saved->focal_y])->toBe([0.123, 1.0]);
});

it('writes the Focal point given, whatever the caller\'s copy of the Media item holds', function (?array $focal, array $stored): void {
    $stale = resolve(SaveMedia::class)->handle(bands(90, 30), ['focal' => $focal]);
    focalPoint(Media::query()->findOrFail($stale->id), ['x' => 0.1, 'y' => 0.2]);

    $saved = focalPoint($stale, $focal);

    expect([$saved->focal_x, $saved->focal_y])->toBe($stored);
})->with([
    'back to the centre' => [null, [null, null]],
    'back to a point' => [['x' => 0.7, 'y' => 0.2], [0.7, 0.2]],
]);

it('keeps the Focal point through a replacement of the same dimensions only, unless it is given one', function (UploadedFile $file, array $values, array $stored): void {
    $media = resolve(SaveMedia::class)->handle(bands(90, 30), ['focal' => ['x' => 0.1, 'y' => 0.2]]);
    $former = $media->checksum;

    $replaced = resolve(SaveMedia::class)->handle($file, $values, $media);

    expect($replaced->checksum)->not->toBe($former)
        ->and([$replaced->focal_x, $replaced->focal_y])->toBe($stored);
})->with([
    'same dimensions' => [fn (): UploadedFile => UploadedFile::fake()->image('retouched.png', 90, 30), [], [0.1, 0.2]],
    'another width' => [fn (): UploadedFile => UploadedFile::fake()->image('other.png', 91, 30), [], [null, null]],
    'another height' => [fn (): UploadedFile => UploadedFile::fake()->image('other.png', 90, 31), [], [null, null]],
    'turned' => [fn (): UploadedFile => bands(30, 90), [], [null, null]],
    'other dimensions, with a point' => [fn (): UploadedFile => bands(30, 90), ['focal' => ['x' => 0.3, 'y' => 0.4]], [0.3, 0.4]],
    'an SVG of the same dimensions' => [fn (): UploadedFile => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="90" height="30"/>'), [], [null, null]],
]);

it('resets the Focal point a replacement does not suit, though the caller\'s copy never held it', function (): void {
    $stale = resolve(SaveMedia::class)->handle(bands(90, 30));
    focalPoint(Media::query()->findOrFail($stale->id), ['x' => 0.1, 'y' => 0.2]);

    $replaced = resolve(SaveMedia::class)->handle(bands(30, 90), media: $stale);

    expect([$replaced->focal_x, $replaced->focal_y])->toBe([null, null]);
});

it('compares a replacement with the dimensions stored now, not those of the caller\'s copy', function (UploadedFile $file, array $stored): void {
    $stale = resolve(SaveMedia::class)->handle(bands(90, 30));
    resolve(SaveMedia::class)->handle(bands(30, 90), ['focal' => ['x' => 0.1, 'y' => 0.2]], Media::query()->findOrFail($stale->id));

    $replaced = resolve(SaveMedia::class)->handle($file, media: $stale);

    expect([$replaced->focal_x, $replaced->focal_y])->toBe($stored);
})->with([
    'those of the stored file' => [fn (): UploadedFile => UploadedFile::fake()->image('retouched.png', 30, 90), [0.1, 0.2]],
    'those of the caller\'s copy' => [fn (): UploadedFile => bands(90, 30), [null, null]],
]);

it('refuses a Focal point on a file never cropped, on its creation, its update and its replacement, changing nothing', function (string $fixture): void {
    $point = ['focal' => ['x' => 0.1, 'y' => 0.2]];
    $message = __('kami::admin.media.refused.not_cropped');
    $save = resolve(SaveMedia::class);

    expect(fn (): Media => $save->handle(fixture("media/{$fixture}"), $point))->toThrow(ValidationException::class, $message)
        ->and(Media::query()->count())->toBe(0);

    $media = $save->handle(fixture("media/{$fixture}"), ['focal' => null]);
    expect(fn (): Media => $save->handle(null, $point, $media))->toThrow(ValidationException::class, $message);

    if ($media->isImage()) {
        $photo = $save->handle(bands(90, 30));
        expect(fn (): Media => $save->handle(fixture("media/{$fixture}"), $point, $photo))->toThrow(ValidationException::class, $message)
            // The caller's copy still names its own file.
            ->and($photo->isDirty())->toBeFalse();
    }

    expect(Media::query()->whereNotNull('focal_x')->exists())->toBeFalse();
})->with(['document' => 'brochure.pdf', 'SVG' => 'logo.svg']);

it('refuses a replacement of another family on its file, a Focal point given with it or not', function (): void {
    $photo = resolve(SaveMedia::class)->handle(bands(90, 30));

    expect(fn (): Media => resolve(SaveMedia::class)->handle(fixture('media/brochure.pdf'), ['focal' => ['x' => 0.1, 'y' => 0.2]], $photo))
        ->toThrow(ValidationException::class, __('kami::admin.media.refused.family.image'));
});

it('refuses a Focal point that is not two coordinates between 0 and 1', function (mixed $focal, array $keys): void {
    $media = resolve(SaveMedia::class)->handle(bands(90, 30));

    try {
        resolve(SaveMedia::class)->handle(null, ['focal' => $focal], $media);
        $refused = [];
    } catch (ValidationException $exception) {
        $refused = array_keys($exception->errors());
    }

    expect($refused)->toBe($keys)
        ->and($media->fresh()?->focal_x)->toBeNull();
})->with([
    'below 0' => [['x' => -0.001, 'y' => 0.5], ['focal.x']],
    'above 1' => [['x' => 0.5, 'y' => 1.001], ['focal.y']],
    'one missing' => [['x' => 0.1], ['focal.y']],
    'one null' => [['x' => null, 'y' => 0.1], ['focal.x']],
    'one blank' => [['x' => 0.1, 'y' => ' '], ['focal.y']],
    'no number' => [['x' => 'left', 'y' => true], ['focal.x', 'focal.y']],
    'a list' => [[0.1, 0.2], ['focal', 'focal.x', 'focal.y']],
    'another key' => [['x' => 0.1, 'y' => 0.2, 'z' => 0.3], ['focal']],
    'empty' => [[], ['focal.x', 'focal.y']],
    'a string' => ['left', ['focal', 'focal.x', 'focal.y']],
]);
