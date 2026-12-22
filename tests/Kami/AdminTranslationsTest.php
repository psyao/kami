<?php

declare(strict_types=1);

use Illuminate\Support\Arr;

/** Every key of a translation group, dotted, its values aside. */
function translationKeys(array $lines): array
{
    return array_keys(Arr::dot($lines));
}

// A Filament release adding a table line without French turns this red: the admin would show it in English (#589, #633).
it('reads every Filament table line in French', function () {
    $english = translationKeys(trans('filament-tables::table', [], 'en'));

    expect(array_diff($english, translationKeys(trans('filament-tables::table', [], 'fr'))))->toBe([]);
});
