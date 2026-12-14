<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Metadatos de vista previa y clave privada de la imagen descargada.
     * Sin backfill: los mensajes existentes conservan ambos campos en null.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->json('link_preview')->nullable();
            $table->string('link_preview_image')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['link_preview', 'link_preview_image']);
        });
    }
};
