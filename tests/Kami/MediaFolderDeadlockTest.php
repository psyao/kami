<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Media\Actions\SaveMediaFolder;

// Not RefreshDatabase: its transaction would make the action's a nested one, which Laravel never retries.
uses(DatabaseMigrations::class);

it('refuses a move that crosses a concurrent one, rather than deadlocking', function (): void {
    $events = resolve(SaveMediaFolder::class)->handle(['name' => 'Events']);
    $spring = resolve(SaveMediaFolder::class)->handle(['name' => 'Spring']);
    $config = config('database.connections.' . config('database.default'));
    $other = new mysqli($config['host'], $config['username'], $config['password'], $config['database'], (int) $config['port']);
    $lookups = 0;

    DB::beforeExecuting(function (string $query) use ($other, $events, $spring, &$lookups): void {
        if (str_contains($query, 'for update') && ++$lookups === 2) {
            // The retry's lookup: the concurrent move, let through once the deadlock rolled this one back, commits.
            $other->reap_async_query();
            $other->commit();
        }

        if (! str_starts_with($query, 'update `kami_media_folders`') || $lookups !== 1) {
            return;
        }

        // The concurrent move holds its own folder and waits for this one's, by its foreign key; this move's then closes the cycle.
        // Its rows elsewhere make it the heavier transaction, so InnoDB rolls this one back.
        $other->begin_transaction();
        $other->query(sprintf("insert into kami_task_runs (id, task, description, last_run_at) values ('%s', 'a', '', now()), ('%s', 'b', '', now()), ('%s', 'c', '', now())", Str::ulid(), Str::ulid(), Str::ulid()));
        $other->query("update kami_media_folders set parent_id = '{$events->id}' where id = '{$spring->id}'", MYSQLI_ASYNC);

        foreach (range(1, 100) as $_) {
            if (DB::selectOne("select count(*) as waiting from information_schema.innodb_trx where trx_state = 'LOCK WAIT' and trx_mysql_thread_id = ?", [$other->thread_id])->waiting > 0) {
                return;
            }

            Sleep::usleep(20_000);
        }
    });

    try {
        expect(fn () => resolve(SaveMediaFolder::class)->handle(['parent' => $spring->id], $events))
            ->toThrow(ValidationException::class, __('kami::admin.media.folders.inside'));
    } finally {
        // A failure leaves the concurrent move open, holding locks the closing rollback of migrations would wait on.
        DB::statement("kill {$other->thread_id}");
    }

    expect($lookups)->toBe(2)
        ->and([$events->fresh()?->parent_id, $spring->fresh()?->parent_id])->toBe([null, $events->id]);
})->skip(fn (): bool => ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || ! extension_loaded('mysqli'), 'The deadlock is staged on InnoDB; the concurrent move needs mysqli.');
