<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The moment of a Scheduled Translation that nothing has announced yet, null once announced (ADR 0019, #526, #527).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kami_translations', function (Blueprint $table): void {
            $table->dateTime('announces_at')->nullable()->index();
        });

        // What the former rule still had to announce: saved while Scheduled, for a moment after the command's last run or after its Entry went to the Trash.
        $lastRun = @filemtime(storage_path('framework/kami/announced-at'));
        DB::table('kami_translations')
            ->where('status', 'published')
            ->whereColumn('updated_at', '<', 'published_at')
            ->where(fn (Builder $query) => $query
                ->where('published_at', '>', $lastRun === false ? now() : now()->setTimestamp($lastRun))
                ->orWhereExists(fn (Builder $entries) => $entries->select(DB::raw(1))->from('kami_entries')
                    ->whereColumn('kami_entries.id', 'kami_translations.entry_id')
                    ->whereColumn('kami_entries.deleted_at', '<', 'kami_translations.published_at')))
            ->update(['announces_at' => DB::raw('published_at')]);
    }

    public function down(): void
    {
        Schema::table('kami_translations', function (Blueprint $table): void {
            $table->dropIndex(['announces_at']);
            $table->dropColumn('announces_at');
        });
    }
};
