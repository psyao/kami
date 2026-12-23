<?php

declare(strict_types=1);

namespace Psyao\Kami\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;
use PragmaRX\Google2FAQRCode\Google2FA;
use Psyao\Kami\KamiServiceProvider;

abstract class TestCase extends Orchestra
{
    use WithWorkbench;

    /** Load Filament and Kami the way a real Site does: through package discovery. */
    protected $enablesPackageDiscoveries = true;

    /** @var array<string, mixed> Config set before the application boots, for a test of boot itself. */
    public array $bootConfig = [];

    /** @var list<string> The databases this process created, once each. */
    private static array $databases = [];

    /**
     * Larastan or Composer can leave Testbench's package manifest without Kami, and every test then fails (#543). Named here too, Kami is
     * registered once either way. The Install suite stays on discovery alone, so a broken discovery still shows.
     */
    protected function getPackageProviders($app): array
    {
        return [KamiServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineEnvironment($app): void
    {
        // A lazy load, a discarded or a missing Eloquent attribute throws.
        Model::shouldBeStrict();
        // The process's tests share its `storage/`, where a page stored by one would answer another: a test of the page cache turns it on over an empty `storage/`.
        $app->make('config')->set(['kami.page_cache.enabled' => false, ...$this->bootConfig]);

        // Google2FA reads `time()`, which `freezeTime()` does not reach: on Carbon's clock, a code `totp()` takes and Filament checks belong to
        // the same 30 seconds (#544). The QR code variant is the class Filament's `AppAuthentication` injects: binding the base class changes nothing.
        $app->bind(Google2FA::class, fn (): Google2FA => new class extends Google2FA
        {
            public function getTimestamp(): int
            {
                return intdiv(now()->getTimestamp(), $this->getKeyRegeneration());
            }
        });

        $this->useOwnDatabaseInParallel($app);
        // A fresh Tick keeps visits from starting one, so no test depends on another's: a test of the visit Tick or of the page cache reader
        // runs over an empty `storage/`.
        @mkdir($app->storagePath('framework/kami'), 0755, true);
        touch($app->storagePath('framework/kami/tick-cli'));
    }

    /**
     * Paratest's processes would share one MySQL or PostgreSQL database: each gets its own, as Laravel's parallel testing gives an
     * application's. Laravel's own switch (`LARAVEL_PARALLEL_TESTING`) also makes Testbench look for a package manifest per process.
     */
    private function useOwnDatabaseInParallel(Application $app): void
    {
        $token = $_SERVER['TEST_TOKEN'] ?? null;
        $config = $app->make('config');
        $connection = $config->string('database.default');

        if (! is_string($token) || $config->get("database.connections.{$connection}.driver") === 'sqlite') {
            return;
        }

        $database = $config->string("database.connections.{$connection}.database") . "_test_{$token}";

        if (! in_array($database, self::$databases, true)) {
            $schema = $app->make('db')->connection($connection)->getSchemaBuilder();
            $schema->dropDatabaseIfExists($database);
            $schema->createDatabase($database);
            $app->make('db')->purge($connection);
            self::$databases[] = $database;
        }

        $config->set("database.connections.{$connection}.database", $database);
    }

    /** The host runs in a Swiss time zone, as Infomaniak and Kami's sites do, set before any provider registers: Kami must still compute in UTC. */
    protected function resolveApplicationConfiguration($app): void
    {
        ini_set('date.timezone', 'Europe/Zurich');
        parent::resolveApplicationConfiguration($app);
        $app['config']->set('app.timezone', 'Europe/Zurich');
        date_default_timezone_set('Europe/Zurich');
    }
}
