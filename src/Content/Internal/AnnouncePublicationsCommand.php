<?php

declare(strict_types=1);

namespace Psyao\Kami\Content\Internal;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Events\EntryPublished;
use Psyao\Kami\Seo\Internal\Sitemap;
use RuntimeException;

/**
 * Fires, every minute in `Kami::schedule()`, what an immediate publication fires for the Scheduled Translations whose moment came and that nothing announced yet:
 * `EntryPublished` with `scheduled: true`, and a stale sitemap (ADR 0019). Visibility never waited for it, and the page cache turned stale at the
 * moment on its own (ADR 0021): it starts no new Content version.
 *
 * What is left to announce is stored, in `kami_translations.announces_at`, and `claim()` empties it: the command, a save and a restore each announce only what
 * they claimed, so each Translation is announced once, whoever comes first. It is claimed before its event is dispatched: a failing listener is reported once, never
 * replayed to the others at every run.
 *
 * The `mtime` of `storage/framework/kami/announced-at` is its last run: `kami_task_runs` already holds this run's start when the command begins, and a run by hand
 * moves the file too. With no file, the first run drops what is already due, so a site that starts its scheduler late announces no old publication.
 *
 * ponytail: one query for all that is due; days of it after a stalled scheduler load at once, V1 chunks it if that ever weighs.
 *
 * @internal
 */
#[Description('Announce the Scheduled publications whose moment has come')]
#[Signature('kami:announce-publications')]
final class AnnouncePublicationsCommand extends Command
{
    /** When it last ran, as a Unix timestamp; null before its first run. */
    public static function lastRun(): ?int
    {
        clearstatcache(true, $cursor = self::cursor());

        return ($at = @filemtime($cursor)) === false ? null : $at;
    }

    /** Whether the caller is the one to announce it, its moment having come: one conditional update, which a single request wins on every engine. */
    public static function claim(Translation $translation): bool
    {
        return DB::table('kami_translations')->where('id', $translation->id)->where('announces_at', '<=', Date::now())->update(['announces_at' => null]) === 1;
    }

    public function handle(): int
    {
        $now = Date::now()->startOfSecond();

        if (self::lastRun() === null) {
            DB::table('kami_translations')->where('announces_at', '<=', $now)->update(['announces_at' => null]);
        }

        $translations = Translation::query()
            ->where('announces_at', '<=', $now)
            ->whereExists(Visibility::outOfTrash(...))
            ->oldest('announces_at')
            ->get(['id', 'entry_id', 'locale']);

        $entries = Entry::query()->withUnpublished()->findMany($translations->pluck('entry_id')->unique())->keyBy('id');
        $this->touchCursor($now->getTimestamp());
        $announced = $failed = 0;

        foreach ($translations as $translation) {
            if (($entry = $entries->get($translation->entry_id)) instanceof Entry && self::claim($translation)) {
                $announced++;
                rescue(fn () => event(new EntryPublished($entry, $translation->locale, true, null)), function () use (&$failed): void {
                    $failed++;
                });
            }
        }

        if ($announced > 0) {
            Sitemap::markStale();
        }

        $this->components->info("Announced {$announced} " . Str::plural('publication', $announced) . '.');

        if ($failed > 0) {
            $this->components->error("{$failed} " . Str::plural('announcement', $failed) . ' failed in a listener, reported to the exception handler.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private static function cursor(): string
    {
        return storage_path('framework/kami/announced-at');
    }

    private function touchCursor(int $at): void
    {
        File::ensureDirectoryExists(dirname($cursor = self::cursor()));

        if (! touch($cursor, $at)) {
            throw new RuntimeException("[{$cursor}] could not be written.");
        }
    }
}
