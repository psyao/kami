<?php

declare(strict_types=1);

// Every translation group Filament ships has each of its lines in French, or a French admin shows them in English
// (#589, #633). Nightly in CI, never on a push or a pull request: a gap upstream blocks no unrelated work (#706).

use Illuminate\Support\Arr;
use Symfony\Component\Finder\Finder;

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * What the Filament packages under `$filament` lack in French, a line per group.
 *
 * @return list<string>
 */
function missingFrenchLines(string $filament): array
{
    $groups = Finder::create()->files()->in($filament)->path('#^[^/]+/resources/lang/en/#')->name('*.php')->sortByName();

    if (! $groups->hasResults()) {
        return ["No English translation group under {$filament}: Filament has moved its files, so this check must follow."];
    }

    $missing = [];

    foreach ($groups as $english) {
        $french = str_replace('/resources/lang/en/', '/resources/lang/fr/', $english->getRelativePathname());
        $exists = is_file("{$filament}/{$french}");
        $keys = array_keys(array_diff_key(
            Arr::dot(require $english->getPathname()),
            Arr::dot($exists ? require "{$filament}/{$french}" : []),
        ));

        if ($keys !== []) {
            $missing[] = $french . ($exists ? ': ' : ' (no such file): ') . implode(', ', $keys);
        }
    }

    return $missing;
}

// `composer test:french`. Another directory can be given, such as a copy of `vendor/filament`.
if (realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    $missing = missingFrenchLines($_SERVER['argv'][1] ?? dirname(__DIR__) . '/vendor/filament');

    foreach ($missing as $line) {
        echo getenv('GITHUB_ACTIONS') === 'true' ? '::error::' : '', $line, "\n";
    }

    exit($missing === [] ? 0 : 1);
}
