<?php

declare(strict_types=1);

namespace Psyao\Kami\Support\Internal\Doctor;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Psyao\Kami\Media\Internal\ImageFormats;
use Psyao\Kami\Routing\Internal\BenchCommand;
use Psyao\Kami\Scheduling\Internal\Tick;
use Psyao\Kami\Support\Internal\WebEnvironment;
use Throwable;

/** @internal */
#[Description('Check that this environment can run Kami')]
#[Signature('kami:doctor {--strict : Fail on warnings too}')]
final class DoctorCommand extends Command
{
    use PrintsProblems;

    public function handle(Doctor $doctor, ImageFormats $formats): int
    {
        $this->printFormats($formats);
        $this->printWeb();
        $this->printScheduler();
        $this->printBench();
        $problems = $doctor->problems();

        $this->printProblems($problems);

        if ($problems === []) {
            $this->components->info('No problem found.');
        }

        // Read by the admin's "Needs attention" widget. An unwritable storage is already an error above: never create it, never throw.
        if (is_writable(storage_path())) {
            try {
                File::ensureDirectoryExists(storage_path('framework/kami'));
                // The report describes this machine: keep it out of git, as Laravel does cache/, sessions/ and views/.
                File::put(storage_path('framework/kami/.gitignore'), "*\n!.gitignore\n");
                // Replaced whole, so the widget never reads half a file.
                File::replace(self::resultPath(), json_encode([
                    'checked_at' => now()->toIso8601String(),
                    'problems' => $problems,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            } catch (Throwable) {
                $this->components->warn('The result could not be written to ' . self::resultPath() . '.');
            }
        }

        $failing = array_filter($problems, fn (Problem $problem): bool => $problem->severity === Severity::Error || ($problem->severity === Severity::Warning && $this->option('strict')));

        return $failing === [] ? self::SUCCESS : self::FAILURE;
    }

    /** What visitors are offered, not a Problem: a host without AVIF or WebP still serves every image (ADR 0017). */
    private function printFormats(ImageFormats $formats): void
    {
        // The command line may load other extensions than the web: tested afresh, never read from the web's cache.
        $tested = $formats->describe($formats->probe());
        $this->components->twoColumnDetail('<options=bold>Image formats</>', 'on the command line');

        $this->printFormatDrivers($tested);
        $this->components->twoColumnDetail('JPEG, PNG', Config::string('images.default', 'gd') . ', the fallback');
        $this->newLine();
    }

    /** @param array<string> $tested What `ImageFormats::describe()` says per format. */
    private function printFormatDrivers(array $tested): void
    {
        foreach (ImageFormats::FORMATS as $format => $name) {
            $this->components->twoColumnDetail($name, match (true) {
                $format === 'avif' && ! Config::boolean('kami.media.avif') => 'off (kami.media.avif)',
                isset($tested[$format]) => $tested[$format],
                default => 'not available',
            });
        }
    }

    /** The web's PHP as the last web or visit Tick saw it, not a Problem: the command line may read other settings and load other extensions. */
    private function printWeb(): void
    {
        if (($last = WebEnvironment::last()) === null) {
            $this->components->twoColumnDetail('<options=bold>Web PHP</>', 'no web request seen yet');
            $this->newLine();

            return;
        }

        $web = $last['snapshot'];
        $cli = array_map(strtolower(...), get_loaded_extensions());
        $differences = array_filter([
            ($without = array_diff($cli, $web['extensions'])) === [] ? null : 'without ' . implode(', ', $without),
            ($with = array_diff($web['extensions'], $cli)) === [] ? null : 'with ' . implode(', ', $with),
        ]);

        $this->components->twoColumnDetail('<options=bold>Web PHP</>', sprintf('%s, seen %s', $web['sapi'], Date::createFromTimestamp($last['seen_at'])->diffForHumans()));
        $this->components->twoColumnDetail('PHP', $web['php']);
        $this->components->twoColumnDetail('memory_limit', $web['memory_limit']);
        $this->components->twoColumnDetail('max_execution_time', $web['max_execution_time'] === 0 ? 'none' : "{$web['max_execution_time']} s");
        $this->components->twoColumnDetail('disable_functions', $web['disable_functions'] === [] ? 'none' : implode(', ', $web['disable_functions']));
        $this->components->twoColumnDetail('Extensions', $differences === [] ? 'as on the command line' : 'as on the command line, ' . implode('; ', $differences));
        $this->printFormatDrivers($web['image_formats']);
        $this->newLine();
    }

    /** Each trigger's last Tick and the queue's size, not Problems: what a stalled scheduler looks like from SSH. */
    private function printScheduler(): void
    {
        $this->components->twoColumnDetail('<options=bold>Ticks</>', 'the last of each trigger');

        foreach (Tick::TRIGGERS as $trigger) {
            $tick = Tick::last($trigger);
            $this->components->twoColumnDetail($trigger, $tick === null ? 'never' : sprintf(
                '%s%s%s',
                Date::createFromTimestamp($tick['at'])->diffForHumans(),
                $tick['result'] === null ? '' : ", {$tick['result']}",
                $tick['duration_ms'] === null ? '' : sprintf(' in %.1f s', $tick['duration_ms'] / 1000),
            ));
        }

        $jobs = rescue(fn (): int | false => Doctor::queuedJobs()?->count() ?? false, null, report: false);
        $this->components->twoColumnDetail('Queue', match ($jobs) {
            null => 'not readable',
            false => Config::string('queue.default') . ', not a database queue: its own worker runs it',
            1 => '1 job',
            default => "{$jobs} jobs",
        });
        $this->newLine();
    }

    /** The last `kami:bench`, not a Problem: it measures the web, which the doctor cannot. */
    private function printBench(): void
    {
        $bench = BenchCommand::lastResult();

        if ($bench === null) {
            $this->components->twoColumnDetail('<options=bold>Page speed</>', 'never measured, run kami:bench');
            $this->newLine();

            return;
        }

        $this->components->twoColumnDetail('<options=bold>Page speed</>', sprintf('%s, %s', $bench['url'], $bench['measured_at']->utc()->format('Y-m-d H:i \U\T\C')));
        $this->components->twoColumnDetail('Cached', $bench['cached_ms'] === null ? 'not served from the page cache' : sprintf('%.1f ms', $bench['cached_ms']));
        $this->components->twoColumnDetail('Uncached', sprintf('%.1f ms', $bench['uncached_ms']));
        $this->newLine();
    }

    /** Where the last result lies, for the admin's "Needs attention" widget. */
    public static function resultPath(): string
    {
        return storage_path('framework/kami/doctor.json');
    }
}
