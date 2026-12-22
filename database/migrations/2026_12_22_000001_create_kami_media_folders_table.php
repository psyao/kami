<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Media Folders (ADR 0017): one tree per Site, a Media item in at most one of them. `RESTRICT`: only an empty folder can be deleted.
return new class extends Migration
{
    public function up(): void
    {
        // They index every foreign key already, and their default collations ignore case and accents: a name is compared by its bytes on every engine.
        $mysql = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        Schema::create('kami_media_folders', function (Blueprint $table) use ($mysql): void {
            $table->ulid('id')->primary();
            $table->string('site', 40);
            $table->ulid('parent_id')->nullable();
            $name = $table->string('name');

            if ($mysql) {
                $name->collation('utf8mb4_bin');
            }

            // 1 at the top level, null elsewhere: a unique index lets rows with a null through, so `parent_id` alone would allow the same name twice there.
            // `rtrim()` changes nothing in a ULID: MariaDB refuses a bare `char` column in a stored expression, as its padding depends on `sql_mode`.
            $table->unsignedTinyInteger('top')->nullable()->storedAs('case when rtrim(parent_id) is null then 1 end');
            $table->datetimes();

            $table->unique(['parent_id', 'name']);
            $table->unique(['site', 'top', 'name']);
        });

        // Once the table and its primary key exist: PostgreSQL refuses a key to itself in the same statement.
        Schema::table('kami_media_folders', function (Blueprint $table): void {
            $table->foreign('parent_id')->references('id')->on('kami_media_folders')->restrictOnDelete();
        });

        // On SQLite, Laravel builds `kami_media` again with foreign keys off, which keeps the Translations and References pointing at it.
        Schema::table('kami_media', function (Blueprint $table) use ($mysql): void {
            $table->foreignUlid('folder_id')->nullable()->constrained('kami_media_folders')->restrictOnDelete();

            if (! $mysql) {
                $table->index('folder_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('kami_media', fn (Blueprint $table) => $table->dropForeign(['folder_id']));

        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('kami_media', fn (Blueprint $table) => $table->dropIndex(['folder_id']));
        }

        Schema::table('kami_media', fn (Blueprint $table) => $table->dropColumn('folder_id'));
        // SQLite empties a table before it drops it, which nested folders would refuse.
        Schema::withoutForeignKeyConstraints(fn () => Schema::dropIfExists('kami_media_folders'));
    }
};
