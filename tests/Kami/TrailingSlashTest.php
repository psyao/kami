<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Support\SessionKey;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Facades\Kami;
use Psyao\Kami\Redirects\Actions\SaveRedirect;
use Psyao\Kami\Tests\Fixtures\Inertia\HandleInertiaRequests;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Workbench\App\Content\Article;
use Workbench\App\Content\Home;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeSecond();
    // A `storage/` of the test's own, with the page cache on, as in PageCacheTest.
    $this->app->useStoragePath($this->storage = temporaryPath());
    config(['kami.page_cache.enabled' => true]);
    Kami::routes();
});

afterEach(function () {
    File::deleteDirectory($this->storage);
});

/**
 * Through the kernel, `terminate()` included: the test client trims the slash.
 *
 * @param  array<string, string>  $cookies
 */
function answerTo(string $uri, string $method = 'GET', array $cookies = []): Response
{
    $kernel = app(HttpKernel::class);
    $request = Request::create(str_starts_with($uri, '/') ? config('kami.sites.default.url') . $uri : $uri, $method, cookies: $cookies);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
}

/** @param array<string, mixed> $values */
function slashedArticle(array $values = [], ?string $locale = null): Entry
{
    return resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Hello world', 'status' => 'published', 'author' => 'Ada Lovelace', ...$values], locale: $locale);
}

it('answers one 301 to the address without its trailing slash', function (string $uri, string $location, string $method = 'GET') {
    slashedArticle(['slug' => 'café']);
    $url = config('kami.sites.default.url');

    $response = answerTo($uri, $method);

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toBe($url . $location)
        ->and($response->headers->has('Content-Security-Policy'))->toBeTrue()
        ->and(answerTo($url . $location)->getStatusCode())->toBe(200);
})->with([
    'an Entry' => ['/articles/caf%C3%A9/', '/articles/café'],
    'an Entry, by HEAD' => ['/articles/caf%C3%A9/', '/articles/café', 'HEAD'],
    'several slashes and capitals' => ['/Articles/Caf%C3%A9//', '/articles/café'],
    'a query string, kept as sent' => ['/articles/caf%C3%A9/?utm_source=a%20b&a=1', '/articles/café?utm_source=a%20b&a=1'],
    'an Archive' => ['/articles/', '/articles'],
    'a Feed' => ['/articles/feed/', '/articles/feed'],
    'an Archive in another Locale' => ['/en/articles/', '/en/articles'],
    'another host, to the Site\'s own' => ['http://forged.test/articles/', '/articles'],
]);

it('leaves every other answer as it is, with or without the slash', function (string $path, int $status, ?string $location = null) {
    slashedArticle();
    slashedArticle(['title' => 'Draft', 'status' => 'draft']);
    slashedArticle(['title' => 'Scheduled', 'published_at' => now()->addDay()]);
    resolve(TrashEntry::class)->handle(slashedArticle(['title' => 'Trashed']));
    resolve(SaveRedirect::class)->handle('/old', 301, '/articles/hello-world');
    resolve(SaveRedirect::class)->handle('/moved', 302, 'https://example.com/');
    resolve(SaveRedirect::class)->handle('/gone', 410);

    foreach ([$path, "{$path}/"] as $uri) {
        $response = answerTo($uri);

        expect($response->getStatusCode())->toBe($status)
            ->and($response->headers->get('Location'))->toBe($location);
    }
})->with([
    'an unknown path' => ['/nowhere', 404],
    'a Draft' => ['/articles/draft', 404],
    'a Scheduled Entry' => ['/articles/scheduled', 404],
    'a trashed Entry' => ['/articles/trashed', 404],
    'a 301' => ['/old', 301, '/articles/hello-world'],
    'a 302' => ['/moved', 302, 'https://example.com/'],
    'a 410' => ['/gone', 410],
]);

it('leaves the home at / alone, and redirects another Locale\'s home to its address without the slash', function () {
    $home = resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Accueil', 'status' => 'published'], locale: 'fr');
    resolve(SaveEntry::class)->handle(Home::class, ['title' => 'Home', 'status' => 'published'], $home, 'en');

    expect(answerTo('/')->getStatusCode())->toBe(200)
        ->and(answerTo('/?utm_source=a')->getStatusCode())->toBe(200)
        ->and(answerTo('/en')->getStatusCode())->toBe(200);
    $english = answerTo('/en/');
    expect([$english->getStatusCode(), $english->headers->get('Location')])->toBe([301, config('kami.sites.default.url') . '/en']);
});

it('sends a Redirect to an address of the Site straight to its canonical form', function (string $target, string $location) {
    resolve(SaveRedirect::class)->handle('/old', 301, $target);

    foreach (['/old', '/old/'] as $uri) {
        expect(answerTo($uri)->headers->get('Location'))->toBe($location);
    }
})->with([
    'a slash' => ['/articles/', '/articles'],
    'a slash before a query string and a fragment' => ['/articles/?a=b/#c/', '/articles?a=b/#c/'],
    'the home' => ['/', '/'],
    'another site\'s, as written' => ['https://example.com/a/', 'https://example.com/a/'],
]);

it('leaves a site\'s own route in the kami group alone', function () {
    Route::middleware('kami')->get('/download/{token}', fn (string $token): string => $token);
    // Registered again: the fallback of `beforeEach` came first.
    Kami::routes();

    expect(answerTo('/download/AbC/')->getContent())->toBe('AbC');
});

it('redirects on a mount in the host\'s session too', function () {
    Kami::routes(session: true);
    slashedArticle();

    $response = answerTo('/articles/hello-world/');

    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([301, config('kami.sites.default.url') . '/articles/hello-world']);
});

it('keeps the session\'s flash data for the page it redirects to', function (string $uri) {
    Route::middleware('web')->get('/save', function () {
        session()->flash('status', 'Saved');
        // Where `Inertia::flash()` keeps its data: in 3.0.0, the lowest allowed, it lasts past the request on a redirect alone.
        session()->flash(SessionKey::FLASH_DATA, ['toast' => 'Sent']);
    });
    Route::middleware('web')->get('/status', fn (): array => [session('status'), session(SessionKey::FLASH_DATA, [])]);
    Kami::routes(session: true, middleware: [HandleInertiaRequests::class]);
    slashedArticle();
    inertiaPage(middleware: false);
    $session = collect(answerTo('/save')->headers->getCookies())->firstWhere(fn (Cookie $cookie): bool => $cookie->getName() === config('session.cookie'));
    $cookies = [$session->getName() => $session->getValue()];

    expect(answerTo($uri, cookies: $cookies)->getStatusCode())->toBe(301)
        ->and(answerTo('/status', cookies: $cookies)->getContent())->toBe('["Saved",{"toast":"Sent"}]')
        ->and(answerTo('/status', cookies: $cookies)->getContent())->toBe('[null,[]]');
})->with([
    'a page that leaves it' => '/articles/hello-world/',
    'an Inertia page, which pulls it' => '/inertia_page/hello-world/',
]);

it('never stores a slashed address in the page cache', function () {
    slashedArticle();

    foreach (range(1, 2) as $_) {
        expect(answerTo('/articles/hello-world/')->getStatusCode())->toBe(301);
    }

    expect(glob("{$this->storage}/framework/kami/pages/*/*"))->toBe([]);

    answerTo('/articles/hello-world');

    // The cached page takes nothing from the redirect.
    expect(glob("{$this->storage}/framework/kami/pages/*/*"))->toHaveCount(1)
        ->and(answerTo('/articles/hello-world/')->getStatusCode())->toBe(301);
});
