<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            // Una sola mención por persona y mensaje, incluso con peticiones concurrentes.
            $table->unique(['message_id', 'user_id']);
            // Apoyo para los borrados en cascada desde users.
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_mentions');
    }
};
