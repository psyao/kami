<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

require_once dirname(__DIR__) . '/filament-french.php';

// Fixtures only: the installed Filament is checked nightly, so a line missing upstream blocks no push (#706).
beforeEach(function () {
    $this->filament = temporaryPath();
    File::ensureDirectoryExists($this->filament);

    $this->ship = function (string $path, array $lines): void {
        File::ensureDirectoryExists(dirname("{$this->filament}/{$path}"));
        File::put("{$this->filament}/{$path}", '<?php return ' . var_export($lines, true) . ';');
    };
});

afterEach(fn () => File::deleteDirectory($this->filament));

it('accepts groups whose every line has its French', function () {
    ($this->ship)('tables/resources/lang/en/table.php', ['label' => 'Table', 'actions' => ['reorder' => 'Reorder']]);
    ($this->ship)('tables/resources/lang/fr/table.php', ['actions' => ['reorder' => 'Réorganiser'], 'label' => 'Tableau', 'extra' => 'En plus']);

    expect(missingFrenchLines($this->filament))->toBe([]);
});

it('names the group and the keys that lack French', function () {
    ($this->ship)('tables/resources/lang/en/table.php', ['label' => 'Table', 'actions' => ['reorder' => 'Reorder', 'filter' => 'Filter']]);
    ($this->ship)('tables/resources/lang/fr/table.php', ['actions' => ['filter' => 'Filtrer']]);
    ($this->ship)('widgets/resources/lang/en/chart.php', ['label' => 'Chart']);
    ($this->ship)('widgets/resources/lang/fr/chart.php', ['label' => 'Graphique']);

    expect(missingFrenchLines($this->filament))->toBe(['tables/resources/lang/fr/table.php: label, actions.reorder']);
});

it('names a group with no French file', function () {
    ($this->ship)('filament/resources/lang/en/auth/pages/login.php', ['title' => 'Login', 'form' => ['email' => 'Email']]);

    expect(missingFrenchLines($this->filament))->toBe(['filament/resources/lang/fr/auth/pages/login.php (no such file): title, form.email']);
});

it('refuses to pass when it finds no group', function () {
    ($this->ship)('tables/lang/en/table.php', ['label' => 'Table']); // moved out of `resources/`

    expect(missingFrenchLines($this->filament))->toBe(["No English translation group under {$this->filament}: Filament has moved its files, so this check must follow."]);
});
