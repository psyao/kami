<?php

declare(strict_types=1);

namespace Psyao\Kami\Scheduling\Internal;

/**
 * What the Tick calls in the tests in place of PHP's own, as an unqualified call reads its namespace first: the real one lowers the limit of the
 * test process and its children for good, so no later test could tell who did. The container, new at each test, keeps what was asked.
 */
function posix_setrlimit(int $resource, int $soft, int $hard): bool
{
    app()->instance('test.limit', [$resource, $soft, $hard]);

    return true;
}
