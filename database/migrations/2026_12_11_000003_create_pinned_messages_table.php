<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pinned_messages', function (Blueprint $table) {
            $table->id();
            // Un solo mensaje fijado por conversación: la clave única permite
            // reemplazarlo con updateOrCreate sin duplicados concurrentes.
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            // Quién fijó el mensaje; se elimina el fijado si la cuenta desaparece.
            $table->foreignId('pinned_by')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique('conversation_id');
            // Apoyo para los borrados en cascada desde messages y users.
            $table->index('message_id');
            $table->index('pinned_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pinned_messages');
    }
};
