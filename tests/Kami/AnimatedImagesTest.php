<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Facades\Kami;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\ImagePreset;
use Psyao\Kami\Media\Internal\Conversion;
use Psyao\Kami\Media\Internal\ImageFormats;
use Psyao\Kami\Media\Media;

uses(RefreshDatabase::class);

// `animated.gif`, `.webp` and `.avif`: 60 × 40, three frames, the first one red, the others blue.
const ANIMATED_FORMATS = ['gif', 'webp', 'avif'];

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Kami::routes();
    config(['kami.media.presets' => [ImagePreset::make('card')->ratio(1, 1)->widths([20])]]);
});

function animation(string $format): string
{
    return (string) file_get_contents(fixture("media/animated.{$format}"));
}

/** `animated.*`'s first frame, as a still image of its own. */
function stillImage(string $format): string
{
    return (string) file_get_contents(fixture("media/still.{$format}"));
}

function savedAnimation(string $contents): Media
{
    $path = temporaryPath() . '/animation-' . bin2hex(random_bytes(4));
    is_dir(dirname($path)) || mkdir(dirname($path));
    file_put_contents($path, $contents);

    return resolve(SaveMedia::class)->handle($path);
}

function animationRefusal(string $contents): ?string
{
    try {
        savedAnimation($contents);
    } catch (ValidationException $exception) {
        return $exception->errors()['file'][0];
    }

    return null;
}

/** Makes this driver the default one, and skips where it does not read that format, even still. */
function readingWith(string $driver, string $format): void
{
    if (! extension_loaded($driver)) {
        test()->markTestSkipped("{$driver} is not loaded.");
    }

    config(['images.default' => $driver]);

    if ($format === 'avif' && rescue(fn (): array => Image::driver()->dimensions(stillImage('avif')), report: false) === null) {
        test()->markTestSkipped("{$driver} does not read AVIF on this host.");
    }
}

it('counts every frame towards the pixel limit, naming them when it refuses', function (string $format, string $locale, string $sentence): void {
    app()->setLocale($locale);
    config(['kami.media.max_pixels' => 5_000]);

    expect(animationRefusal(animation($format)))->toBe($sentence)
        ->and(Media::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(ANIMATED_FORMATS)->with([
    'en' => ['en', 'This animated image has 3 frames, 0.007 megapixels in all, over the limit of 0.005: reduce its size or its number of frames.'],
    'fr' => ['fr', 'Cette image animée compte 3 images, soit 0,007 mégapixels en tout, au-delà de la limite de 0,005 : réduisez ses dimensions ou son nombre d’images.'],
]);

it('accepts an animated image within the limit and stores its original unchanged', function (string $driver, string $format): void {
    readingWith($driver, $format);
    config(['kami.media.max_pixels' => 7_200]);

    $media = savedAnimation(animation($format));

    expect($media)->width->toBe(60)->height->toBe(40)
        ->and(Storage::disk('local')->get($media->file))->toBe(animation($format));
})->with(['gd', 'imagick'])->with(ANIMATED_FORMATS);

it('makes every Conversion from the first frame, still, in every format', function (string $driver, string $format): void {
    readingWith($driver, $format);
    $media = savedAnimation(animation($format));
    // As for Media stored before its frames were counted.
    config(['kami.media.max_pixels' => 1]);

    $this->artisan('kami:media:warm')->assertSuccessful();

    $files = Storage::disk('public')->allFiles("media/{$media->id}");
    expect(array_unique(array_map(fn (string $file): string => pathinfo($file, PATHINFO_EXTENSION), $files)))->toContain('png', 'webp');

    foreach ($files as $file) {
        $bytes = (string) Storage::disk('public')->get($file);
        // As a PNG through the driver that wrote it: GD may not read AVIF.
        $image = imagecreatefromstring(Image::fromBytes($bytes)->using(resolve(ImageFormats::class)->available()[pathinfo($file, PATHINFO_EXTENSION)] ?? 'gd')->toFormat('png')->toBytes());
        $pixel = imagecolorsforindex($image, imagecolorat($image, intdiv(imagesx($image), 2), intdiv(imagesy($image), 2)));

        expect($bytes)->not->toContain('ANMF')->not->toContain('moov')->not->toContain('acTL')
            ->and($pixel['red'])->toBeGreaterThan(180)->and($pixel['blue'])->toBeLessThan(80);
    }
})->with(['gd', 'imagick'])->with(ANIMATED_FORMATS);

it('places a first WebP frame trimmed to its visible part back on the whole picture', function (string $driver): void {
    readingWith($driver, 'webp');
    // 200 × 200, a red disc on a transparent background: its first frame is 121 × 121, at 40, 40.
    $media = savedAnimation((string) file_get_contents(fixture('media/animated-trimmed.webp')));
    $image = imagecreatefromstring((string) file_get_contents((string) Conversion::find($media, 'original', 200, 'png')?->write()));
    $at = fn (int $x, int $y): array => imagecolorsforindex($image, imagecolorat($image, $x, $y));

    expect($media)->width->toBe(200)->height->toBe(200)
        ->and([imagesx($image), imagesy($image)])->toBe([200, 200])
        ->and($at(10, 10)['alpha'])->toBe(127)
        ->and($at(100, 100))->toMatchArray(['red' => 220, 'green' => 30, 'blue' => 30, 'alpha' => 0]);
})->with(['gd', 'imagick']);

it('decodes no frame hidden in the first one\'s data', function (string $driver): void {
    readingWith($driver, 'gif');
    // Without the empty block ending the first frame's data, that frame seems to run to the end of the file, and Imagick finds the others in it.
    $gif = substr_replace(animation('gif'), "\xDF", (int) strpos(animation('gif'), "!\xF9", (int) strpos(animation('gif'), ',')) - 1, 1);

    expect(animationRefusal($gif))->toBe('This image cannot be read: the file is damaged or not an image.');

    // Stored before this was refused: nothing is generated.
    $media = savedAnimation(animation('gif'));
    Storage::disk('local')->put($media->file, $gif);

    expect(fn () => Conversion::find($media, 'original', 60, 'png')?->write())->toThrow(Exception::class)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with(['gd', 'imagick']);

it('leaves Imagick\'s own limits as they were', function (): void {
    readingWith('imagick', 'gif');
    $limit = Imagick::getResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH);

    Conversion::find(savedAnimation(animation('gif')), 'original', 60, 'png')?->write();

    expect(Imagick::getResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH))->toBe($limit);
});

it('answers a request for a Conversion of an animated image with a still one', function (string $format): void {
    $media = savedAnimation(animation($format));

    $response = $this->get($media->url('card', 20, 'webp'))->assertOk()->assertHeader('Content-Type', 'image/webp');

    expect((string) file_get_contents($response->baseResponse->getFile()->getPathname()))->toStartWith('RIFF')->not->toContain('ANMF');
})->with(['gif', 'webp']);

it('decodes the first frame alone, so a long animation costs the memory of one', function (): void {
    config(['images.default' => 'gd']);
    $canvas = imagecreate(1000, 1000);
    imagecolorallocate($canvas, 220, 30, 30);
    ob_start();
    imagegif($canvas);
    $gif = (string) ob_get_clean();
    $frame = substr($gif, (int) strpos($gif, ','), -1);
    $gif = substr($gif, 0, -1) . str_repeat($frame, 39) . ';';
    unset($canvas);

    memory_reset_peak_usage();
    $before = memory_get_usage();
    $media = savedAnimation($gif);
    Conversion::find($media, 'card', 20, 'png')->write();

    // One decoded frame takes 4 MB, forty 160 MB.
    expect(memory_get_peak_usage() - $before)->toBeLessThan(40_000_000);
});

it('still counts the frames of a file damaged or lying about them', function (string $contents): void {
    // One frame passes, two do not.
    config(['kami.media.max_pixels' => 3_000]);

    expect(animationRefusal($contents))->toStartWith('This animated image has ');
})->with([
    'GIF cut in its last frame' => fn (): string => substr(animation('gif'), 0, -20),
    'GIF with stray bytes between frames' => fn (): string => substr_replace(animation('gif'), "\0\x07", (int) strrpos(animation('gif'), "!\xF9"), 0),
    'WebP cut in its last frame' => fn (): string => substr(animation('webp'), 0, -20),
    'WebP announcing a shorter file' => fn (): string => substr_replace(animation('webp'), pack('V', 60), 4, 4),
    'WebP not flagged as animated' => fn (): string => substr_replace(animation('webp'), "\0", 20, 1),
    'AVIF cut in its frames' => fn (): string => substr(animation('avif'), 0, -20),
    'AVIF announcing four billion frames' => fn (): string => substr_replace(animation('avif'), "\xFF\xFF\xFF\xFF", strpos(animation('avif'), 'stsz') + 12, 4),
]);

it('counts a GIF frame at its real size when the header announces a smaller image', function (): void {
    config(['kami.media.max_pixels' => 3_000]);
    $still = substr(animation('gif'), 0, (int) strpos(animation('gif'), "!\xF9", (int) strpos(animation('gif'), ',')));
    $larger = substr_replace($still, pack('vv', 600, 400), (int) strpos($still, ',') + 5, 4);

    expect(animationRefusal($larger . ';'))->toBe('This image is larger than 0.003 megapixels: reduce it before uploading.');
});

it('refuses as unreadable a file with nothing after its header', function (string $contents): void {
    expect(animationRefusal($contents))->toBe('This image cannot be read: the file is damaged or not an image.');
})->with([
    'GIF' => fn (): string => substr(animation('gif'), 0, 13),
    'GIF whose blocks run past its end' => fn (): string => substr(animation('gif'), 0, 13) . str_repeat("!\xFF\xFF", 50),
    'WebP' => fn (): string => substr(animation('webp'), 0, 30),
    'AVIF' => fn (): string => substr(animation('avif'), 0, 44) . "\0\0\0\1moov\xFF\xFF\xFF\xFF",
]);

it('keeps a still image as it was, whatever its format', function (string $driver, string $format): void {
    readingWith($driver, $format);
    config(['kami.media.max_pixels' => 2_400]);

    expect(savedAnimation(stillImage($format)))->width->toBe(60)->height->toBe(40);

    config(['kami.media.max_pixels' => 2_399]);

    expect(animationRefusal(stillImage($format)))->toBe('This image is larger than 0.002 megapixels: reduce it before uploading.');
})->with(['gd', 'imagick'])->with(ANIMATED_FORMATS);
