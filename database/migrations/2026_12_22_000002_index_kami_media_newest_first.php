<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The library lists newest first, as a whole and in a Media Folder: both sorted all their rows. With `id`, which settles the order of files uploaded in the same second.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kami_media', function (Blueprint $table): void {
            $table->index(['created_at', 'id']);
            $table->index(['folder_id', 'created_at', 'id']);
        });

        // The second leads with `folder_id`, so it serves the foreign key and `kami:media:warm --folder` too. MySQL and MariaDB have dropped the key's implicit index themselves by now, but not the one `down()` leaves.
        if (Schema::hasIndex('kami_media', ['folder_id'])) {
            Schema::table('kami_media', fn (Blueprint $table) => $table->dropIndex(['folder_id']));
        }
    }

    public function down(): void
    {
        // First: MySQL and MariaDB refuse to leave the foreign key without an index.
        Schema::table('kami_media', fn (Blueprint $table) => $table->index('folder_id'));

        Schema::table('kami_media', function (Blueprint $table): void {
            $table->dropIndex(['folder_id', 'created_at', 'id']);
            $table->dropIndex(['created_at', 'id']);
        });
    }
};
