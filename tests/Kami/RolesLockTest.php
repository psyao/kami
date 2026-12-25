<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Psyao\Kami\Users\Actions\AssignRoles;
use Psyao\Kami\Users\Events\RolesAssigned;
use Workbench\App\Models\User;

// Not RefreshDatabase: a second connection sees nothing of its transaction.
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    openOtherConnection($this);
    config(['kami.roles' => [...config('kami.roles'), ...array_fill_keys(['author', 'translator', 'reviewer'], ['kami.entries.*.view'])]]);
});

afterEach(fn () => closeOtherConnection($this));

function userHolding(string ...$roles): User
{
    $user = auditUser();
    resolve(AssignRoles::class)->handle($user, $roles);
    DB::table('kami_audit_events')->delete();

    return $user;
}

/** Whether another request's write goes through now, rather than waiting for its turn. */
function anotherWrites(Closure $write): bool
{
    $other = DB::connection('other');

    match ($other->getDriverName()) {
        'mysql', 'mariadb' => $other->statement('set session innodb_lock_wait_timeout = 1'),
        'pgsql' => $other->statement("set lock_timeout = '200ms'"),
        default => null,
    };

    try {
        DB::usingConnection('other', $write);
    } catch (QueryException) {
        return false;
    }

    return true;
}

/** Another request's save of the User's Roles: as soon as this one has read those held, or once it is over where its lock holds the other back. Returns whether this save came last. */
function savesAtOnce(User $user, array $roles, array $others): bool
{
    $save = fn (array $roles): Closure => fn () => resolve(AssignRoles::class)->handle(User::query()->findOrFail($user->id), $roles);
    $wentThrough = false;
    onceAfterQuery('/^select .role. from .kami_role_user. where .user_id. = /', function () use ($save, $others, &$wentThrough): void {
        $wentThrough = anotherWrites($save($others));
    });

    $save($roles)();

    if (! $wentThrough) {
        $save($others)();
    }

    return $wentThrough;
}

/** @return list<string> Each Role granted or revoked, such as `granted author`, sorted. */
function roleChanges(): array
{
    return collect(auditEvents())->map(fn (array $row): string => str_replace('kami.roles.', '', $row['event']) . " {$row['context']['role']}")->sort()->values()->all();
}

it('gives a Role once when two saves give it at once', function (): void {
    raceBench(nested: false);
    $user = userHolding('author');

    savesAtOnce($user, ['author', 'translator'], ['author', 'translator']);

    expect($user->fresh()?->kamiRoles())->toEqualCanonicalizing(['author', 'translator'])
        ->and(roleChanges())->toBe(['granted translator']);
});

it('leaves a User the Roles of the last of two saves at once', function (): void {
    raceBench(nested: false);
    $user = userHolding('author');

    [$last, $overtaken] = savesAtOnce($user, ['translator'], ['reviewer']) ? ['translator', 'reviewer'] : ['reviewer', 'translator'];

    expect($user->fresh()?->kamiRoles())->toBe([$last])
        ->and(roleChanges())->toBe(['granted reviewer', 'granted translator', 'revoked author', "revoked {$overtaken}"]);
});

it('locks the managers\' Roles first, even in a save that takes nothing from them, so two saves of different Users never deadlock', function (): void {
    $manager = userHolding('administrator');
    $another = userHolding('administrator');
    $wentThrough = null;
    onceAfterQuery('/for update$/', function () use ($another, &$wentThrough): void {
        $wentThrough = anotherWrites(fn () => DB::table('kami_role_user')->where('user_id', $another->id)->lockForUpdate()->get());
    });

    resolve(AssignRoles::class)->handle($manager, ['administrator', 'author']);

    expect($wentThrough)->toBeFalse()
        ->and($manager->kamiRoles())->toEqualCanonicalizing(['administrator', 'author']);
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no row locks.');

it('answers that a User deleted meanwhile is gone, recording nothing', function (bool $nested): void {
    raceBench($nested);
    $user = userHolding('author', 'translator');
    Event::fake([RolesAssigned::class]);
    $delete = fn () => DB::connection('other')->table('users')->where('id', $user->id)->delete();
    $save = fn () => expect(fn () => resolve(AssignRoles::class)->handle($user, ['author']))->toThrow(ModelNotFoundException::class);

    if ($nested) {
        DB::transaction(function () use ($user, $delete, $save): void {
            // Its first read: InnoDB answers every later plain one as of now.
            $user->kamiRoles();
            $delete();
            $save();
        });
    } else {
        $delete();
        $save();
    }

    expect(auditEvents())->toBe([]);
    Event::assertNotDispatched(RolesAssigned::class);
})->with(['alone' => [false], 'nested' => [true]]);

it('never records a Role taken from a User another request deletes at the same moment', function (): void {
    raceBench(nested: false);
    $user = userHolding('author', 'translator');
    $deleted = false;
    onceAfterQuery('/^select .role. from .kami_role_user. where .user_id. = /', function () use ($user, &$deleted): void {
        $deleted = anotherWrites(fn () => DB::table('users')->where('id', $user->id)->delete());
    });

    try {
        resolve(AssignRoles::class)->handle($user, ['author']);
        $saved = true;
    } catch (ModelNotFoundException) {
        $saved = false;
    }

    // Where this save's lock held the deletion back, the User was still there.
    expect($saved)->toBe(! $deleted)
        ->and(roleChanges())->toBe($deleted ? [] : ['revoked translator']);
});

it('has nothing to revoke from a User who is gone', function (): void {
    $user = userHolding('author');
    Event::fake([RolesAssigned::class]);
    DB::connection('other')->table('users')->where('id', $user->id)->delete();

    resolve(AssignRoles::class)->handle($user, []);

    expect(auditEvents())->toBe([]);
    Event::assertNotDispatched(RolesAssigned::class);
});
