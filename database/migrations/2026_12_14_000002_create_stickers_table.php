<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stickers privados de cada usuario. La imagen vive en disco local privado.
     */
    public function up(): void
    {
        Schema::create('stickers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Si se borra la colección, el sticker se conserva sin colección.
            $table->foreignId('sticker_collection_id')->nullable()
                ->constrained('sticker_collections')->nullOnDelete();
            $table->string('storage_key', 512)->unique();
            $table->string('mime_type', 127);
            $table->unsignedBigInteger('size_bytes');
            $table->boolean('is_favorite')->default(false);
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stickers');
    }
};
