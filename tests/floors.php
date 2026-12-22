<?php

declare(strict_types=1);

// ADR 0041: after `composer update --prefer-lowest`, each runtime requirement must sit on its Dependency floor. Composer
// skips a version under a security advisory, so a floor it skipped is tested by nobody and installed by nobody.

use Composer\Semver\VersionParser;

error_reporting(E_ALL & ~E_DEPRECATED); // the lowest dependencies' own deprecations, not this script's
require __DIR__ . '/../vendor/autoload.php';

$parser = new VersionParser;
$require = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, flags: JSON_THROW_ON_ERROR)['require'];
$installed = array_column(
    json_decode((string) file_get_contents(__DIR__ . '/../vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR)['packages'],
    'version_normalized',
    'name',
);

$failed = false;

foreach ($require as $name => $constraint) {
    if ($name === 'php' || str_starts_with($name, 'ext-')) {
        continue;
    }

    $floor = str_replace('-dev', '', $parser->parseConstraints($constraint)->getLowerBound()->getVersion());
    $resolved = $installed[$name] ?? 'nothing';

    if ($resolved !== $floor) {
        fwrite(STDERR, "{$name}: the Dependency floor {$constraint} resolved to {$resolved}, not {$floor}. Composer skips a version under an advisory: raise the floor in composer.json (ADR 0041).\n");
        $failed = true;
    }
}

exit($failed ? 1 : 0);
