<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Media\Actions\DeleteMedia;
use Psyao\Kami\Media\Actions\DeleteMediaFolder;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\Internal\MoveMedia;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Media\MediaFolder;

// Not RefreshDatabase: a second connection sees nothing of its transaction.
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    $this->default = config('database.default');

    // In memory, a SQLite database has one connection only.
    if (DB::getDriverName() === 'sqlite') {
        $this->path = temporaryPath();
        File::put($this->path, '');
        // WAL, where a read alone holds no other request back.
        config(['database.connections.file' => [...config("database.connections.{$this->default}"), 'database' => $this->path, 'journal_mode' => 'wal'], 'database.default' => 'file']);
        $this->artisan('migrate');
    }

    config(['database.connections.other' => [...config('database.connections.' . config('database.default')), 'busy_timeout' => 0]]);
});

afterEach(function (): void {
    DB::purge('other');

    if (isset($this->path)) {
        DB::purge('file');
        File::delete([$this->path, "{$this->path}-wal", "{$this->path}-shm"]);
    }

    // The migrations roll back on the database they ran on.
    config(['database.default' => $this->default]);
});

/** Whether another request can write the Media item now, without waiting for its turn. */
function anotherCanWrite(Media $media): bool
{
    $other = DB::connection('other');

    try {
        $other->getDriverName() === 'sqlite'
            ? $other->table('kami_media')->where('id', $media->id)->update(['credit' => 'Another'])
            : $other->select('select id from kami_media where id = ? for update nowait', [$media->id]);
    } catch (QueryException) {
        return false;
    }

    return true;
}

it('locks the row before it reads which file to delete, and reads what another request committed', function (Closure $write, int $left): void {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    $reads = [];

    expect(anotherCanWrite($media))->toBeTrue();

    DB::listen(function (QueryExecuted $query) use ($media, &$reads): void {
        if ($query->connectionName !== 'other' && DB::transactionLevel() === 1 && preg_match('/^select \* from .kami_media. where/', $query->sql) === 1) {
            $reads[] = anotherCanWrite($media);
        }
    });

    // The replacement of another request, committed since this one read the Media item.
    Storage::disk('local')->put('media/another.png', 'another');
    Storage::disk('local')->delete($media->file);
    DB::connection('other')->table('kami_media')->where('id', $media->id)->update(['file' => 'media/another.png', 'checksum' => str_repeat('0', 64)]);

    $write($media);

    expect($reads)->not->toBeEmpty()->not->toContain(true)
        ->and(Storage::disk('local')->allFiles())->toHaveCount($left)->not->toContain('media/another.png')
        ->and(Storage::disk('local')->allFiles())->toBe(Media::query()->pluck('file')->all());
})->with([
    'a replacement' => [fn (Media $media) => resolve(SaveMedia::class)->handle(fixture('media/rotated-gps.jpg'), media: $media), 1],
    'a deletion' => [fn (Media $media) => resolve(DeleteMedia::class)->handle($media), 0],
]);

it('returns the Media item another request changed after the transaction around it began', function (): void {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));

    $saved = DB::transaction(function () use ($media): Media {
        Media::query()->count();
        DB::connection('other')->table('kami_media')->where('id', $media->id)->update(['file' => 'media/another.png', 'checksum' => str_repeat('0', 64)]);

        return resolve(SaveMedia::class)->handle(null, ['alt' => 'A pixel'], $media);
    });

    expect($saved)->file->toBe('media/another.png')->alt()->toBe('A pixel');
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite refuses the write of a transaction that read before another wrote.');

it('reads the file another request committed after the transaction around it began', function (): void {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    Storage::disk('local')->put('media/another.png', 'another');

    DB::transaction(function () use ($media): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Media::query()->count();
        Storage::disk('local')->delete($media->file);
        DB::connection('other')->table('kami_media')->where('id', $media->id)->update(['file' => 'media/another.png', 'checksum' => str_repeat('0', 64)]);

        resolve(SaveMedia::class)->handle(fixture('media/rotated-gps.jpg'), media: $media);
    });

    expect(Storage::disk('local')->allFiles())->toBe([Media::query()->sole()->file]);
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite refuses the write of a transaction that read before another wrote.');

it('refuses what another request made impossible since the action read the folders, in a transaction around it too', function (Closure $meanwhile, Closure $write, string $refusal, bool $nested): void {
    $folder = resolve(SaveMediaFolder::class)->handle(['name' => 'Spring']);
    $moved = resolve(SaveMediaFolder::class)->handle(['name' => 'Moved']);
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    $done = false;

    DB::listen(function (QueryExecuted $query) use ($meanwhile, $folder, $media, &$done): void {
        // Its last read before the write: the folder's id alone, or, for a deletion, the folders inside it.
        if (! $done && preg_match('/^select (.id. from .kami_media_folders.|exists.*kami_media_folders)/', $query->sql) === 1) {
            $done = true;
            $meanwhile(DB::connection('other'), $folder, $media);
        }
    });

    $refused = fn () => expect(fn () => $write($folder, $media, $moved))->toThrow(ValidationException::class, __("kami::admin.media.folders.{$refusal}"));

    $nested ? DB::transaction(function () use ($refused): void {
        // Its first read: InnoDB answers every later plain one as of now.
        Media::query()->count();
        $refused();
    }) : $refused();

    expect($done)->toBeTrue()
        ->and($moved->fresh()?->parent_id)->toBeNull()
        ->and(MediaFolder::query()->whereKey($folder->id)->exists())->toBe($refusal === 'not_empty');
})->with([
    'a move of Media' => [fn (Connection $other, MediaFolder $folder) => $other->table('kami_media_folders')->delete($folder->id), fn (MediaFolder $folder, Media $media) => resolve(MoveMedia::class)->handle([$media->id], $folder->id), 'elsewhere'],
    'a save of Media' => [fn (Connection $other, MediaFolder $folder) => $other->table('kami_media_folders')->delete($folder->id), fn (MediaFolder $folder, Media $media) => resolve(SaveMedia::class)->handle(null, ['folder' => $folder->id], $media), 'elsewhere'],
    'a new folder' => [fn (Connection $other, MediaFolder $folder) => $other->table('kami_media_folders')->delete($folder->id), fn (MediaFolder $folder) => resolve(SaveMediaFolder::class)->handle(['name' => 'Inside', 'parent' => $folder->id]), 'elsewhere'],
    'a move of a folder' => [fn (Connection $other, MediaFolder $folder) => $other->table('kami_media_folders')->delete($folder->id), fn (MediaFolder $folder, Media $media, MediaFolder $moved) => resolve(SaveMediaFolder::class)->handle(['parent' => $folder->id], $moved), 'elsewhere'],
    'a deletion' => [fn (Connection $other, MediaFolder $folder, Media $media) => $other->table('kami_media')->where('id', $media->id)->update(['folder_id' => $folder->id]), fn (MediaFolder $folder) => resolve(DeleteMediaFolder::class)->handle($folder), 'not_empty'],
])->with(['alone' => [false], 'nested' => [true]])->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite refuses the write of a transaction that read before another wrote.');
