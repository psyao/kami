<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->site = temporaryPath();
    File::ensureDirectoryExists("{$this->site}/src");
});

afterEach(fn () => File::deleteDirectory($this->site));

// #764: Filament and Livewire read these by name, without declaring them. Once private, they fail or are removed as unused.
it('leaves alone what a parent class reads without declaring it', function () {
    $config = var_export(dirname(__DIR__, 2) . '/rector-set.php', true);
    File::put("{$this->site}/rector.php", <<<PHP
        <?php

        return Rector\Config\RectorConfig::configure()
            ->withPaths([__DIR__ . '/src'])
            ->withCache(__DIR__ . '/cache')
            ->withoutParallel()
            ->withSets([{$config}]);
        PHP);
    File::put("{$this->site}/src/EditPost.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Site;

        use Filament\Resources\Pages\EditRecord;

        final class EditPost extends EditRecord
        {
            protected function afterSave(): void
            {
                logger('saved');
            }
        }
        PHP);
    File::put("{$this->site}/src/Contact.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Site;

        use Livewire\Component;

        final class Contact extends Component
        {
            public string $name = '';

            protected array $rules = ['name' => 'required'];

            public function save(): void
            {
                $unused = 1;
                $this->validate();
            }
        }
        PHP);

    $run = Process::path(dirname(__DIR__, 2))->run([PHP_BINARY, 'vendor/bin/rector', 'process', '--no-progress-bar', "--config={$this->site}/rector.php"]);

    expect($run->successful())->toBeTrue($run->output() . $run->errorOutput())
        ->and(File::get("{$this->site}/src/EditPost.php"))->toContain('protected function afterSave()')
        ->and(File::get("{$this->site}/src/Contact.php"))->toContain('protected array $rules')
        ->not->toContain('$unused'); // the set did run
})->skip(! function_exists('proc_open'), 'proc_open is disabled (tests/infomaniak.ini).');
