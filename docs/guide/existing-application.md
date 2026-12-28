# Existing application

Kami added to a Laravel application that already does other things. Kami takes nothing over: it adds its admin to your own Filament panel and leaves your routes, models and tables alone. A new site starts from the starter kit instead ([Installation](installation.md#creating-a-site)).

## Requirements

- Laravel 13.46 or later and Filament 5.12.7 or later
- Everything [Installation](installation.md#requirements) lists

## Install the package

```bash
composer require psyao/kami
```

If `composer audit` names `openspout/openspout`, or your `composer.json` ignores its advisory, see [When Composer refuses openspout](installation.md#when-composer-refuses-openspout).

## Add Kami to your panel

Kami ships no panel of its own. Add its plugin, and its local avatar provider, to your panel provider as [Installation](installation.md#installing-and-deploying) shows. An application without a panel creates one first:

```bash
php artisan make:filament-panel admin
```

Who may sign in stays your `User` model's `canAccessPanel()`: Kami does not touch it.

## Add Kami's security headers

Kami's own pages carry its Content Security Policy whatever you do. Your panel and your own pages get it only once you add the middleware, to the panel's `->middleware([...])` and to the `web` group, as [Security](security.md#your-own-pages) shows. Check first that your own pages load no inline script or style: the policy blocks them.

## Give your User model Kami's Roles

The model your panel signs Users in with implements `KamiUser`, with the `HasKamiRoles` trait, as [Users and roles](users-and-roles.md#the-user-model) shows. Its Roles live in Kami's own `kami_role_user` table: your `users` table is left alone. Users with no Kami Role, such as your own staff, see nothing of Kami.

## Run `kami:install`

```bash
php artisan kami:install --no-interaction
```

Until a panel carries `KamiPlugin` and its User model implements `KamiUser` and the two MFA contracts ([The user model](users-and-roles.md#the-user-model)), it stops before changing anything and prints the lines to add. It never edits your files. Run it on every deploy, as [Deployment](deployment.md#later-deploys) shows.

On its first run it makes sure someone can manage Users. Give it the email of one of your existing Users, with `--email` or at its prompt, and that User gets the `administrator` Role and keeps their password, after a confirmation in a terminal. An unknown email creates a new User with the Role, from `--email` and `--name` with a one-time link to set the password or the `KAMI_ADMIN_PASSWORD` environment variable, or at its prompts ([Installation](installation.md#the-first-user)).

## Serve cached pages before Laravel boots

Add one line to `public/index.php`, right after Laravel's maintenance check, so a cached page is sent before Laravel boots:

```php
// Serve a page from Kami's page cache...
(require __DIR__ . '/../vendor/psyao/kami/resources/page-cache.php')(__DIR__ . '/../storage');
```

It only answers what Kami has cached, its own pages, and lets every other request through. Without it the page cache still works, once Laravel has booted ([Page cache](page-cache.md#serving-before-laravel-boots)). Leave it out when you [keep your members signed in](#keep-your-members-signed-in): nothing is cached then, and the line would read a file on every request for nothing.

## Keep your members signed in

Kami's pages run without your `web` group: no session, no cookie, so the page cache can serve them. When your layout shows who is signed in, with `@auth` or a logout form, a signed-in member would appear signed out on them. Mount Kami's pages in your session instead, in `routes/web.php`:

<!-- kami:example -->
```php
use Psyao\Kami\Facades\Kami;

Kami::routes(session: true);
```

Kami's pages and its [form route](forms.md#a-form-with-a-session) then run in your `web` group, with your session, cookies and CSRF: `<x-kami::form>` emits `@csrf`. Media files, Preview links, the sitemap and the Tick URL stay out of it.

- **The cost.** A page in a session belongs to one visitor, so the page cache never stores it: each request boots Laravel and renders the page, within the uncached budget of 200 ms rather than the cached 30 ms ([Measuring](deployment.md#measuring-page-speed)). It costs the same on shared hosting and on a server; on shared hosting, without OPcache, the whole budget goes to it. `Kami::remember()` still caches fragments.
- **The Content Security Policy.** Your layout's scripts must fit Kami's front policy, which has no nonce so that a page can be cached ([Security](security.md#kamis-pages)). Kami's pages load Livewire's CSP build, which runs under it as long as your Alpine expressions stay within its subset ([Front stacks](front-stacks.md#under-the-front-policy)). An inline `<script>` or `<style>`, such as Livewire's style or a theme script, goes into `security.csp` as its `sha256` hash ([Extending the policy](security.md#extending-the-policy)). Otherwise add `'unsafe-eval'` or `'unsafe-inline'`, which `kami:doctor` reports as a weakening ([Weakening options](security.md#weakening-options)).

## Localise your error pages

Call `Kami::exceptions($exceptions)` first in `bootstrap/app.php`'s `withExceptions()`, so your error views render in the Locale of the URL, `/en/…` in English, on your routes as on Kami's. Kami ships no error views and leaves yours as they are ([Error pages](routing-and-rendering.md#error-pages)).

## What Kami changes in your application

- **The time zone.** Kami sets `app.timezone` to UTC, whatever `config/app.php` says, so dates are stored and computed in UTC.
- **Its configuration.** `config/kami.php` holds the Sites and the Roles. Publish it to change them:

  ```bash
  php artisan vendor:publish --tag=kami-config
  ```

- **Filament's assets.** `kami:install` copies them to `public/`, as `php artisan filament:assets` does.
- **Dashboard widgets.** `KamiPlugin` adds three widgets to the panel's dashboard, after your own: **Recently edited**, **Scheduled** and **Needs attention**, each shown only to a User allowed to see it. A dashboard page of yours that lists its own widgets in `getWidgets()` decides whether they appear. They cannot be turned off otherwise yet.
- **Global search on Kami's panel.** Filament's own search leaves Kami's types out, so the panel carrying `KamiPlugin` gets Kami's, which searches Entries first and then your Resources, as Filament's does. A provider of your own, or `->globalSearch(false)`, wins; your other panels keep Filament's.
- **Livewire's nesting limit on Kami's panel.** Livewire refuses a change more than 10 levels deep, which a link in a list of a `RichText` already exceeds. On the requests of the panel carrying `KamiPlugin`, Kami raises `livewire.payload.max_nesting_depth` to 100 when it is lower. A higher limit, or `null`, stays; your front and your other panels keep yours. To set a lower one on Kami's panel, use its `->bootUsing()`, which runs after Kami.

- **The sitemap.** Kami writes `public/sitemaps/` and, unless one of your routes answers `/sitemap.xml`, `public/sitemap.xml`. `Kami::schedule()` in your `routes/console.php` declares `kami:sitemap` `hourly()` beside your own tasks, which rebuilds them when stale; `kami:tick` from cron runs them all, in place of `schedule:run` ([Scheduler](scheduler.md)).

Kami adds no route to your application until you call `Kami::routes()`, and applies no middleware to your routes or your panel: it only names the `kami` middleware group and the `kami.security-headers` alias.

## Your own sitemap

When your application answers `/sitemap.xml` itself, Kami writes no index over it, and `kami:doctor` says so. List Kami's per-Locale files in your index with `Kami::sitemapUrls()`, which returns their absolute URLs ([SEO](seo.md#host-routes)).

## Testing your site

Kami answers the URLs your routes leave, and reads `kami_paths` to do so: a test reaching it needs the tables, and `RefreshDatabase` runs Kami's migrations with yours. Without it, Laravel's default `ExampleTest` fails with `no such table: kami_paths` once the `welcome` route is gone; with it, `/` answers 404 until something is published there:

```php
use App\Content\Home;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psyao\Kami\Content\Actions\SaveEntry;

uses(RefreshDatabase::class);

it('answers at the home page', function () {
    app(SaveEntry::class)->handle(Home::class, ['title' => 'Home', 'status' => 'published']);

    $this->get('/')->assertOk();
});
```

### Keep your tests off your site's files

`RefreshDatabase` keeps a test off your database, not off your files. Kami writes some from what the database holds: a test that runs `kami:install` or `kami:sitemap` replaces your `public/robots.txt` and sitemap, and one that publishes or opens a page changes the page cache and the sitemap's state under `storage/framework/kami/`. Your local site then serves what the tests left. Give the tests a `storage/` and a `public/` of their own in `tests/TestCase.php`:

<!-- kami:example -->
```php
namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require Application::inferBasePath() . '/bootstrap/app.php';
        $directory = $app->storagePath('framework/testing/site' . getmypid());
        $linked = ['build', 'favicon.ico']; // what your pages load from public/
        $files = new Filesystem;

        $clean = static function () use ($files, $directory, $linked): void {
            foreach ($linked as $path) {
                @rmdir("{$directory}/public/{$path}"); // a junction on Windows: deleteDirectory() could empty the real directory
            }

            $files->deleteDirectory($directory);
        };
        $clean();
        register_shutdown_function($clean);

        $files->makeDirectory("{$directory}/public", recursive: true);
        $files->makeDirectory("{$directory}/storage/framework/cache", recursive: true);
        $files->makeDirectory("{$directory}/storage/framework/views");

        foreach ($linked as $path) {
            $files->link($app->publicPath($path), "{$directory}/public/{$path}");
        }

        $app->useStoragePath("{$directory}/storage")->usePublicPath("{$directory}/public");
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
```

- **Before the application boots.** This `createApplication()` replaces Laravel's, as the configuration and the providers read both paths while booting. Set later, in `setUp()` or `beforeEach()`, they leave some files going to the real ones, Livewire's assets among them.
- **Empty at each test,** with a directory per process, so two runs at once, or `php artisan test --parallel`, do not share one. It is deleted when the process ends; a run that is killed leaves its own in `storage/framework/testing/`, which Laravel's `.gitignore` leaves out.
- **What your pages load from `public/`** is linked: in a browser test, a file missing from the test's `public/` answers 404. Add yours to `$linked`, files or directories at the top of `public/`, but none your tests write to, as a link leads to the real one. `kami:install` writes `robots.txt`, the `media` link, and assets in `css/`, `js/`, `fonts/` and `vendor/`; `kami:sitemap` writes `sitemap.xml` and `sitemaps/`.
- **A directory they share with your own files,** such as `css/`, is copied instead, after the links: `$files->copyDirectory($app->publicPath('css'), "{$directory}/public/css");`.
- **Without a Vite build,** call `$this->withoutVite()` as before.
- **On Windows,** Laravel links a directory with a junction, which PHP does not report as a link: `deleteDirectory()` could empty the real directory, so `rmdir()` removes the junction first.
- **Admin pages in a browser test** need Filament's assets too: run `$this->artisan('filament:assets')` first.
