<?php

declare(strict_types=1);

// `tests/Pest.php` gives each test process its own `storage/` (#763): back on the skeleton's, two runs at once would delete each other's files without a word.
it('runs over a storage/ of the process\'s own, outside the skeleton', function (): void {
    expect(storage_path())->toBeWritableDirectory()
        ->not->toStartWith(base_path())
        ->toBe(dirname(temporaryPath()) . '/storage')
        ->and(config('view.compiled'))->toBe(realpath(storage_path('framework/views')));
});
