<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Referencia opcional al sticker enviado en un mensaje.
     * Sin backfill: los mensajes existentes conservan sticker_id en null.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('sticker_id')->nullable()->after('reply_to_message_id')
                ->constrained('stickers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sticker_id');
        });
    }
};
