<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Edición de mensajes y mensajes de una sola vez (spec 017).
     * Sin backfill: los mensajes existentes quedan sin editar y con view_once=false.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->timestamp('edited_at')->nullable();
            $table->boolean('view_once')->default(false);
        });

        Schema::create('message_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at');
            $table->timestamps();

            // Cada usuario puede registrar una única vista por mensaje.
            $table->unique(['message_id', 'user_id']);
            // Apoyo para los borrados en cascada desde users.
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_views');

        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['edited_at', 'view_once']);
        });
    }
};
