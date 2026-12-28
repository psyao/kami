<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Contracts\Image\Driver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Image\Drivers\GdDriver;
use Illuminate\Image\Drivers\ImagickDriver;
use Illuminate\Image\ImageException;
use Illuminate\Image\ImagePipeline;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FAQRCode\Google2FA;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Internal\VideoFacade;
use Psyao\Kami\Facades\Kami;
use Psyao\Kami\Media\Internal\PublicMedia;
use Psyao\Kami\Support\Internal\WebEnvironment;
use Psyao\Kami\Tests\Fixtures\Inertia\HandleInertiaRequests;
use Psyao\Kami\Tests\Fixtures\Inertia\InertiaPage;
use Psyao\Kami\Tests\GuideExamples;
use Psyao\Kami\Tests\Install\InstallTestCase;
use Psyao\Kami\Tests\TestCase;
use Symfony\Component\Finder\SplFileInfo;
use Workbench\App\Models\User;

// Before anything calls it: PHP remembers which function an unqualified call found first.
require_once __DIR__ . '/Fixtures/posix_setrlimit.php';

// Each test process has a directory of its own, for its `storage/` and `temporaryPath()`, named before any application boots: neither a run's parallel
// processes nor two runs at once in one checkout touch each other's files there (#763). The skeleton's `public/` and `bootstrap/cache/` stay shared.
// Laravel's own subdirectories, as `config/view.php` needs `framework/views` to exist.
$process = sys_get_temp_dir() . '/kami-' . bin2hex(random_bytes(8));
$_ENV['LARAVEL_STORAGE_PATH'] = "{$process}/storage";

foreach (['app', 'framework/cache', 'framework/sessions', 'framework/views', 'logs'] as $directory) {
    mkdir("{$process}/storage/{$directory}", 0755, true);
}

// A run interrupted by Ctrl-C or killed leaves its directories to the system's cleaning of the temporary folder.
register_shutdown_function(fn (): bool => (new Filesystem)->deleteDirectory($process));

// One directory per suite: `Install/` boots without the Workbench.
// Livewire keeps static state between tests of a process: a component booted by one test leaves `disableBackButtonCache` set,
// and the next test's first response, a Conversion's for one, goes out with Livewire's `no-store` instead of its own Cache-Control.
pest()->extend(TestCase::class)->beforeEach(fn () => Livewire::flushState())->in('Kami', 'Volume');
// The browser loads Filament's and Livewire's scripts and Kami's stylesheet from the skeleton's public directory, as on a Site after `kami:install`.
// For every test of the suite, whichever runs first: the browser's server may keep the first test's application.
pest()->extend(TestCase::class)->beforeEach(function (): void {
    // Filament opens its panel to a User that is not a `FilamentUser` in the local environment only.
    config(['app.env' => 'local']);
    // The suite's array sessions end with each request: signing in needs one that lasts.
    config(['session.driver' => 'file']);
    Kami::routes();
    $this->artisan('filament:assets');
    $this->artisan('vendor:publish', ['--tag' => 'livewire:assets', '--force' => true]);
})->in('Browser');
pest()->extend(InstallTestCase::class)->in('Install');

/** A path of the test's own, not created yet, in the process's directory: whatever the test leaves there goes when the process ends. */
function temporaryPath(): string
{
    return dirname($_ENV['LARAVEL_STORAGE_PATH']) . '/' . bin2hex(random_bytes(8));
}

/** A published `InertiaPage` at `/inertia_page/hello-world`, behind the site's Inertia middleware on Kami's pages unless told otherwise. */
function inertiaPage(bool $middleware = true): void
{
    config(['kami.types' => [...config('kami.types'), InertiaPage::class]]);
    View::addNamespace('inertia-fixture', dirname(__DIR__) . '/tests/Fixtures/Inertia');

    if ($middleware) {
        // Replaces the routes the test registered: each one of Kami's takes the place of its earlier self.
        Kami::routes(middleware: [HandleInertiaRequests::class]);
    }

    resolve(SaveEntry::class)->handle(InertiaPage::class, ['title' => 'Hello world', 'status' => 'published']);
}

/** The headers of an Inertia visit, at the asset version given. */
function inertiaVisit(string $version = HandleInertiaRequests::VERSION): array
{
    return ['X-Inertia' => 'true', 'X-Inertia-Version' => $version];
}

/** An hourly callback task on `$test->schedule` that notes each run in `$test->runs`. */
function hourlyProbe(object $test, string $name = 'probe'): CallbackEvent
{
    return $test->schedule->call(function () use ($test, $name): void {
        $test->runs[] = $name;
    })->name($name)->hourly();
}

/** Registers the Forms guide's own Livewire component as `contact`, evaluated once per process, with the view the guide leaves to the site; returns its name. */
function registerGuideContact(): string
{
    static $class = null;

    if ($class === null) {
        [$name, , $code] = collect(GuideExamples::in(dirname(__DIR__) . '/docs/guide/forms.md'))->first(fn (array $example): bool => str_contains($example[2], 'final class Contact extends Component'))
            ?? throw new LogicException('forms.md marks no Contact component.');
        $class = GuideExamples::evaluate($name, $code) . '\\Contact';
    }

    config(['livewire.view_path' => fixture('livewire')]);
    Livewire::component('contact', $class);

    return 'contact';
}

/** The authenticator secret of the Users `withMfa()` sets up. */
const MFA_SECRET = 'JBSWY3DPEHPK3PXP';

/** The authenticator's code for the secret, `$step` periods of 30 seconds ahead, with time frozen from now on: the test sets the moment Filament checks the code at (#544). */
function totp(string $secret = MFA_SECRET, int $step = 0): string
{
    test()->freezeTime();
    $google2fa = app(Google2FA::class);

    return $google2fa->oathTotp($secret, $google2fa->getTimestamp() + $step);
}

/** MFA set up for `$user`, with these recovery codes in clear, or a manager is sent to set it up before any admin page. */
function withMfa(User $user, ?array $codes = null): User
{
    DB::table('kami_user_mfa')->insert([
        'user_id' => $user->getKey(),
        'secret' => Crypt::encryptString(MFA_SECRET),
        'recovery_codes' => $codes === null ? null : Crypt::encryptString(json_encode(array_map(Hash::make(...), $codes))),
    ]);

    return $user;
}

/** The admin's dashboard, signed in as an administrator. Filament's theme drops its transitions under reduced motion, so axe never measures a notification mid-fade. */
function signIn(): mixed
{
    // Without model events: a fixture, whose own `kami.users.created` row no test reads.
    $user = User::withoutEvents(fn () => User::forceCreate(['name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'password' => Hash::make('secret-password')]));
    DB::table('kami_role_user')->insert(['id' => (string) Str::ulid(), 'user_id' => $user->getKey(), 'role' => 'administrator']);
    withMfa($user);

    return passSignIn(visit('/admin/login', ['reducedMotion' => 'reduce']), 'ada@example.test')->assertSee('Dashboard');
}

/**
 * axe at its strictest, on a front page: every impact, plus the WCAG 2.2 AA rules `assertNoAccessibilityIssues()` leaves out (`target-size`).
 * Incomplete results fail too: a target covered by another one is only "incomplete" to axe (#494), except a textarea's
 * contrast, which axe never resolves past the textarea's own scroll box: a textarea covered by another element goes unseen.
 *
 * On an admin page (`admin: true`), Filament's markup sets the bar (#507): the WCAG tags without `best-practice`, after the
 * default rules at serious and critical impact, and violations only. Filament's best-practice findings and incomplete
 * results are its own: a target covered by another one goes unseen in the admin.
 */
function assertAxeClean(mixed $page, bool $admin = false): mixed
{
    $page->assertNoAccessibilityIssues($admin ? 1 : 3); // also injects axe

    $results = $page->script(str_replace('ADMIN', json_encode($admin), <<<'JS'
        async () => {
            const admin = ADMIN;
            const tags = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', ...(admin ? [] : ['best-practice'])];
            const { violations, incomplete } = await axe.run(document, { runOnly: { type: 'tag', values: tags }, elementRef: true });
            const kept = admin ? [] : incomplete.map(r => r.id === 'color-contrast' ? { ...r, nodes: r.nodes.filter(n => n.element.tagName !== 'TEXTAREA') } : r);
            return [...violations, ...kept].flatMap(r => r.nodes.map(n => `${r.id}: ${n.target.join(' ')}: ${[...n.any, ...n.all, ...n.none].map(c => c.message).join(' ')}`));
        }
        JS));

    expect($results)->toBe([]);

    return $page;
}

/** The sign-in page's first step, the email and password; a User with MFA is then asked a code, a manager without it sent to set it up. */
function signInPassword(mixed $page, string $email): mixed
{
    // Typed before the password field's lazy component loads or after, the password is kept (`Browser/SignInTest`, #128).
    // Not before Alpine starts, which empties the email: after a redirect, such as signing out, the page may still be loading (#369, #396).
    return livewireStarted($page)
        ->fill('[id="form.email"]', $email)
        ->fill('[id="form.password"]', 'secret-password')
        ->press('internal:role=button[name="Sign in"s]');
}

/**
 * The page once its document has loaded and Livewire has started its components, so a field filled now is not emptied by Alpine and a button pressed now acts.
 *
 * ponytail: stands in for `waitForEvent('load')`, which sends nothing in pest-plugin-browser 5.2.0 (`Page::waitForLoadState()` never runs the client's generator, #396); #420 drops it once that is fixed upstream.
 */
function livewireStarted(mixed $page): mixed
{
    $page->script(<<<'JS'
        () => new Promise((resolve, reject) => {
            const until = Date.now() + 5000;
            const started = () => document.readyState === 'complete' && [...document.querySelectorAll('[wire\\:id]')].every((element) => element.__livewire)
                ? resolve()
                : Date.now() > until ? reject(new Error('Livewire has not started after 5 seconds.')) : setTimeout(started, 20);
            started();
        })
        JS);

    return $page;
}

/** The page once Livewire has been idle for a moment: while a request runs, Filament fades the buttons, which axe would measure, and disables the checkboxes. */
function idle(mixed $page): mixed
{
    $page->script(<<<'JS'
        async () => {
            for (let calm = 0; calm < 6;) {
                calm = document.querySelector('.fi-ac-btn-action.fi-disabled, .fi-ta-record-checkbox:disabled') ? 0 : calm + 1
                await new Promise((resolve) => setTimeout(resolve, 50))
            }
        }
        JS);

    return $page;
}

/** The page once this expression gives this value, tried for 2 seconds: Alpine redraws, then returns the focus, just after the click or the key. */
function assertBecomes(mixed $page, string $expression, mixed $expected): mixed
{
    for ($tries = 0; $tries < 40 && $page->script($expression) !== $expected; $tries++) {
        usleep(50_000);
    }

    expect($page->script($expression))->toBe($expected);

    return $page;
}

/** Through the sign-in page: the password, then the authenticator's code. Filament accepts no code older than or as old as the last one it accepted: a second code in the same test takes the next `$step`. */
function passSignIn(mixed $page, string $email, string $secret = MFA_SECRET, int $step = 0): mixed
{
    // The last digit submits the form, so the field is waited for first: Pest retries a `fill` that took over a second, and the retry finds the page signed in (#369).
    return signInPassword($page, $email)->assertSee('Enter the 6-digit code from the authenticator app')->fill('[id="multiFactorChallengeForm.app.code"]', totp($secret, $step));
}

/** Signs in a new User holding the Role, or these Permissions under a Role of their own; the panel admits them, as in the local environment. */
function signInWith(string | array $role = 'administrator'): User
{
    if (is_array($role)) {
        config(['kami.roles.custom' => $role]);
        $role = 'custom';
    }

    // Without model events: a fixture, whose own `kami.users.created` row no test reads.
    $user = User::withoutEvents(fn () => User::forceCreate(['name' => 'Ada Lovelace', 'email' => uniqid() . '@example.test', 'password' => 'secret']));
    DB::table('kami_role_user')->insert(['id' => (string) Str::ulid(), 'user_id' => $user->getKey(), 'role' => $role]);
    withMfa($user);
    config(['app.env' => 'local']);
    test()->actingAs($user);

    return $user;
}

/** A page of the type's Entries in the admin, for a User holding the Role, or these Permissions under a Role of their own. */
function entriesPage(string $page, string | array $role = 'administrator', array $parameters = [], ?string $type = 'article'): Testable
{
    signInWith($role);
    Filament::setCurrentPanel('admin');
    Filament::setCurrentResourceConfigurationKey($type);

    return Livewire::test($page, $parameters);
}

/** How many notifications with that title the panel shows once every one sent so far reaches it: the panel keys them by id, so one sent again under the same id replaces the first. */
function shownNotifications(string $title): int
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return collect($mailbox->pull())->where('title', $title)->keyBy('id')->count();
}

/** What `kami:doctor` expects of a site that runs: Kami's tasks declared, a recent Tick and a web request's snapshot of its PHP, in the current `storage/`. */
function withRunningSite(): void
{
    Kami::schedule();
    File::ensureDirectoryExists(storage_path('framework/kami'));
    touch(storage_path('framework/kami/tick-cli'));
    WebEnvironment::capture();
}

/** Livewire's assets in the current `public/` as `kami:install` publishes them: the manifest is all Livewire and `kami:doctor` read. */
function withLivewireAssets(): void
{
    File::ensureDirectoryExists(public_path('vendor/livewire'));
    File::copy(InstalledVersions::getInstallPath('livewire/livewire') . '/dist/manifest.json', public_path('vendor/livewire/manifest.json'));
}

/**
 * Conversions and the Video facade as `kami:install` leaves a site, for a test that expects `kami:doctor` clean: a shared lock store, `public/`
 * and the public disk the test's own, linked, and served with Kami's headers. A test changes the answers through `$this->served` and `$this->facadeServed`.
 */
function withConversionsServed(): void
{
    config(['cache.default' => 'file', 'filesystems.disks.public.root' => temporaryPath()]);
    app()->usePublicPath(temporaryPath());
    File::ensureDirectoryExists(public_path());
    PublicMedia::install();
    VideoFacade::install();
    withLivewireAssets();
    Http::preventStrayRequests();
    // A second Http::fake() would come after this one.
    test()->served = null;
    test()->facadeServed = null;
    Http::fake([
        '*/media/kami-doctor.svg' => fn (Request $request, array $options) => value(test()->served ?? Http::response('<svg/>', 200, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:",
        ]), $request, $options),
        '*/vendor/kami/video.js' => fn (Request $request, array $options) => value(test()->facadeServed ?? Http::response('', 200, ['X-Content-Type-Options' => 'nosniff']), $request, $options),
    ]);
}

/** Both Image drivers failing to write these formats, as a library without their encoder, or a generation out of memory, does; none restores them. */
function failingToEncode(string ...$formats): void
{
    imageDrivers(fn (Driver $driver, string $contents, ImagePipeline $pipeline): string => in_array($pipeline->output->format, $formats, true)
        ? throw new ImageException("No encoder for {$pipeline->output->format}.")
        : $driver->process($contents, $pipeline));
}

/** Both Image drivers writing this format without its transparency, as ImageMagick 6.9.11 does AVIF (#821). */
function losingTransparency(string $format): void
{
    imageDrivers(function (Driver $driver, string $contents, ImagePipeline $pipeline) use ($format): string {
        if ($pipeline->output->format !== $format) {
            return $driver->process($contents, $pipeline);
        }

        $opaque = clone $pipeline;
        $opaque->output->format = 'jpg';

        return $driver->process($driver->process($contents, $opaque), new ImagePipeline($pipeline->output));
    });
}

/**
 * Both Image drivers, what each writes going through this.
 *
 * @param  Closure(Driver, string, ImagePipeline): string  $process
 */
function imageDrivers(Closure $process): void
{
    Image::forgetDrivers();

    foreach (['gd' => GdDriver::class, 'imagick' => ImagickDriver::class] as $name => $class) {
        Image::extend($name, fn (): Driver => new class(new $class, $process) implements Driver
        {
            public function __construct(private readonly Driver $driver, private readonly Closure $process) {}

            public function process(string $contents, ImagePipeline $pipeline): string
            {
                return ($this->process)($this->driver, $contents, $pipeline);
            }

            public function dimensions(string $contents): array
            {
                return $this->driver->dimensions($contents);
            }

            public function dominantColor(string $contents): string
            {
                return $this->driver->dominantColor($contents);
            }

            public function transformUsing(string $transformation, callable $callback): static
            {
                $this->driver->transformUsing($transformation, $callback);

                return $this;
            }
        });
    }
}

/** `kami:install` as a deploy runs it, with the first administrator's inputs. */
function install(): PendingCommand
{
    return test()->artisan('kami:install', ['--no-interaction' => true, '--email' => 'ada@example.test', '--name' => 'Ada']);
}

/**
 * The anchors of a Markdown file's headings, as GitHub and the Boost resources link them.
 *
 * @return Collection<int, string>
 */
function headingAnchors(string $file): Collection
{
    return Str::of(File::get(dirname(__DIR__) . "/{$file}"))
        ->matchAll('/^#+ (.+)$/m')
        ->map(fn (string $heading): string => Str::slug($heading));
}

/**
 * Every class, enum, interface and trait under `src/`.
 *
 * @return Collection<int, ReflectionClass<object>>
 */
function kamiClasses(): Collection
{
    return collect(File::allFiles(__DIR__ . '/../src'))
        ->map(fn (SplFileInfo $file): ReflectionClass => new ReflectionClass('Psyao\\Kami\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname())));
}

/** @param ReflectionClass<object> $class */
function isInternal(ReflectionClass $class): bool
{
    return str_contains($class->getNamespaceName() . '\\', '\\Internal\\');
}

function isMarkedInternal(ReflectionClass | ReflectionClassConstant | ReflectionMethod | ReflectionProperty $element): bool
{
    return (bool) preg_match('/@internal\b/', (string) $element->getDocComment());
}

/**
 * The classes a site may call or name (ADR 0010).
 *
 * @return Collection<int, ReflectionClass<object>>
 */
function publicClasses(): Collection
{
    return kamiClasses()->reject(isInternal(...))->values();
}

/** A file as the browser sends it, named as the editor's own. */
function uploadedFixture(string $fixture, ?string $name = null): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name ?? basename($fixture), (string) file_get_contents(fixture("media/{$fixture}")));
}

/** Does what another request would, once, right after the first query that matches. */
function onceAfterQuery(string $pattern, Closure $meanwhile): void
{
    $done = false;

    DB::listen(function (QueryExecuted $query) use ($pattern, $meanwhile, &$done): void {
        if (! $done && preg_match($pattern, $query->sql) === 1) {
            $done = true;
            $meanwhile();
        }
    });
}

/** The connection of another request, `other`: a test using it runs over `DatabaseMigrations`, as a second connection sees nothing of `RefreshDatabase`'s transaction. */
function openOtherConnection(object $test): void
{
    $test->default = config('database.default');

    // In memory, a SQLite database has one connection only.
    if (DB::getDriverName() === 'sqlite') {
        $test->path = temporaryPath();
        File::put($test->path, '');
        // WAL, where a read alone holds no other request back.
        config(['database.connections.file' => [...config("database.connections.{$test->default}"), 'database' => $test->path, 'journal_mode' => 'wal'], 'database.default' => 'file']);
        $test->artisan('migrate');
    }

    config(['database.connections.other' => [...config('database.connections.' . config('database.default')), 'busy_timeout' => 0]]);
}

function closeOtherConnection(object $test): void
{
    DB::purge('other');

    if (isset($test->path)) {
        DB::purge('file');
        File::delete([$test->path, "{$test->path}-wal", "{$test->path}-shm"]);
    }

    // The migrations roll back on the database they ran on.
    config(['database.default' => $test->default]);
}

/** Whether another request's write goes through now, rather than waiting for its turn. */
function anotherWrites(Closure $write): bool
{
    $other = DB::connection('other');

    match ($other->getDriverName()) {
        'mysql', 'mariadb' => $other->statement('set session innodb_lock_wait_timeout = 1'),
        'pgsql' => $other->statement("set lock_timeout = '200ms'"),
        default => null,
    };

    try {
        DB::usingConnection('other', $write);
    } catch (QueryException) {
        return false;
    }

    return true;
}

/** As MariaDB is by default since 11.6.2: it locks no row changed since the transaction first read. */
function snapshotIsolation(): void
{
    DB::statement('set session innodb_snapshot_isolation = on');
}

/** Alone, each action answers the same on a recent MariaDB. Inside a transaction, only its caller can: see the last tests of `MediaLockTest`. */
function raceBench(bool $nested): void
{
    if ($nested && DB::getDriverName() === 'sqlite') {
        test()->markTestSkipped('SQLite refuses the write of a transaction that read before another wrote.');
    }

    if (! $nested && DB::getDriverName() === 'mariadb') {
        snapshotIsolation();
    }
}

/** A User for an audit test, without the `kami.users.created` row of their own creation, which no such test reads. */
function auditUser(string $name = 'Ada Lovelace'): User
{
    return User::withoutEvents(fn () => User::forceCreate(['name' => $name, 'email' => uniqid() . '@example.test', 'password' => 'secret']));
}

/**
 * The Audit log's rows, oldest first, as a site's own query would read them. Contexts by key: MySQL's JSON keeps no order.
 *
 * @return list<array<string, mixed>>
 */
function auditEvents(): array
{
    return DB::table('kami_audit_events')->orderBy('occurred_at')->orderBy('id')->get()
        ->map(function (object $row): array {
            /** @var array<string, mixed> $context */
            $context = json_decode((string) $row->context, true);
            ksort($context);

            return [...(array) $row, 'context' => $context];
        })
        ->all();
}
