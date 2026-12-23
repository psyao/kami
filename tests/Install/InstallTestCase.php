<?php

declare(strict_types=1);

namespace Psyao\Kami\Tests\Install;

use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase as Orchestra;
use Psyao\Kami\Content\Blocks\Image;
use Psyao\Kami\Content\Blocks\Video;
use Psyao\Kami\Content\ContentType;
use Workbench\App\Content\Blocks\Callout;
use Workbench\App\Content\Blocks\Slideshow;
use Workbench\App\Models\User;
use Workbench\App\Providers\AdminPanelProvider;

use function Orchestra\Testbench\default_migration_path;
use function Orchestra\Testbench\workbench_path;

/**
 * Testbench's bare skeleton, with no panel: an application Kami has not been added to yet.
 * The suite runs serially, as `kami:install` publishes assets into the skeleton's shared `public/`.
 */
abstract class InstallTestCase extends Orchestra
{
    /** Load Filament and Kami the way a real Site does: through package discovery. */
    protected $enablesPackageDiscoveries = true;

    /** @var list<class-string> */
    private array $panelProviders = [];

    /** Boots again with the Workbench's panel provider and User model, so Kami reaches a panel the way it does in a site. */
    public function bootWithKamiOnAPanel(): void
    {
        $this->panelProviders = [AdminPanelProvider::class];
        $this->refreshApplication();
        config(['auth.providers.users.model' => User::class]);
        // A site has its users table: Laravel's migrations run with Kami's when kami:install migrates.
        $this->app->make('migrator')->path(default_migration_path());
    }

    /**
     * A site on a panel declaring these types, whose Workbench migrations run with `kami:install`.
     *
     * @param  list<class-string<ContentType>>  $types
     */
    public function bootWithTypes(array $types): void
    {
        $this->bootWithKamiOnAPanel();
        // The Workbench's Blocks, which its Article offers.
        config(['kami.types' => $types, 'kami.blocks' => [Callout::class, Slideshow::class, Image::class, Video::class]]);

        foreach ($types as $type) {
            foreach (File::glob(workbench_path("database/migrations/*_create_kami_type_{$this->app->make($type)->handle()}_table.php")) as $migration) {
                $this->app->make('migrator')->path($migration);
            }
        }
    }

    protected function getPackageProviders($app): array
    {
        return $this->panelProviders;
    }

    /** A fresh Tick, as in `TestCase`: the first visit over a new `storage/` would start one, whose query a test counts. */
    protected function defineEnvironment($app): void
    {
        @mkdir($app->storagePath('framework/kami'), 0755, true);
        touch($app->storagePath('framework/kami/tick-cli'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The skeleton ships `public/` without a directory: anything there was published by an earlier run.
        $this->deletePublicFiles();
        // What a deploy script exports for the first administrator; a test about its absence unsets it.
        $_SERVER['KAMI_ADMIN_PASSWORD'] = 'correct horse battery';
    }

    /** The `public/media` link first: deleting it as a directory would empty its target and keep the link. Then what `kami:install` writes at the root. */
    private function deletePublicFiles(): void
    {
        if (is_link($media = public_path('media'))) {
            unlink($media);
        }

        File::deleteDirectories(public_path());
        File::delete([public_path('robots.txt'), public_path('sitemap.xml')]);
    }

    protected function tearDown(): void
    {
        $this->deletePublicFiles();
        unset($_SERVER['KAMI_ADMIN_PASSWORD']);

        parent::tearDown();
    }
}
