<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kami_media', function (Blueprint $table): void {
            // Between 0 and 1, both null for the centre. Exact, so a Conversion's URL is the same on every engine.
            $table->decimal('focal_x', 4, 3)->nullable();
            $table->decimal('focal_y', 4, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kami_media', fn (Blueprint $table) => $table->dropColumn(['focal_x', 'focal_y']));
    }
};
