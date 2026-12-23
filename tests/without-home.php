<?php

declare(strict_types=1);

// Loaded by tests/infomaniak.sh before Pest (psyao/kami#743). Pest names a cache directory under HOME after the Git remote
// on every run. Since 5.4.0 it starts a `git` process for that, and Infomaniak's ini disables proc_open. Without HOME, it
// asks Git nothing. Removed here and not in the shell: Flock's `php` shim needs HOME.
// To remove, with its option in tests/infomaniak.sh and its sentence in docs/development.md, once
// `composer test:infomaniak` boots without it.
putenv('HOME');
