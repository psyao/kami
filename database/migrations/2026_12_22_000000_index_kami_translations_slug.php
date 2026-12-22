<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// `whereSlug()` finds an Entry by its slug (#711). MySQL's and MariaDB's default collations ignore accents, so `mur` would find `mûr`: slugs are compared by bytes, as `kami_paths.path` is (ADR 0008).
return new class extends Migration
{
    public function up(): void
    {
        $this->collate('utf8mb4_bin');
        Schema::table('kami_translations', fn (Blueprint $table) => $table->index('slug'));
    }

    public function down(): void
    {
        $collation = Schema::getConnection()->getConfig('collation');

        Schema::table('kami_translations', fn (Blueprint $table) => $table->dropIndex(['slug']));
        $this->collate(is_string($collation) ? $collation : 'utf8mb4_unicode_ci');
    }

    private function collate(string $collation): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table('kami_translations', function (Blueprint $table) use ($collation): void {
            $table->string('slug')->nullable()->collation($collation)->change();
        });
    }
};
