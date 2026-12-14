<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Borrado lógico por participante: sólo oculta la conversación a quien la
     * elimina, sin borrar mensajes ni afectar a los demás miembros.
     */
    public function up(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable();
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
            $table->dropColumn('deleted_at');
        });
    }
};
