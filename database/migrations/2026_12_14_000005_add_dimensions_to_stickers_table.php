<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dimensiones reales de la imagen para conocer la proporción (4:4 o 9:16).
     * Los stickers existentes quedan en null y se tratan como 4:4.
     */
    public function up(): void
    {
        Schema::table('stickers', function (Blueprint $table) {
            $table->unsignedInteger('width')->nullable()->after('size_bytes');
            $table->unsignedInteger('height')->nullable()->after('width');
        });
    }

    public function down(): void
    {
        Schema::table('stickers', function (Blueprint $table) {
            $table->dropColumn(['width', 'height']);
        });
    }
};
