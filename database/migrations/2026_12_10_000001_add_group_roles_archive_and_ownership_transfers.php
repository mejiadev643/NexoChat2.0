<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->string('role', 16)->nullable();
        });

        // Validar el legado antes de escribir roles: nunca se elige un propietario arbitrariamente.
        $inconsistent = DB::table('conversations as c')
            ->where('c.is_group', true)
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('conversation_participants as cp')
                    ->whereColumn('cp.conversation_id', 'c.id')
                    ->whereColumn('cp.user_id', 'c.created_by');
            })
            ->exists();

        if ($inconsistent) {
            Schema::table('conversation_participants', function (Blueprint $table) {
                $table->dropColumn('role');
            });
            throw new RuntimeException('No se puede migrar roles: existe un grupo sin participación de su created_by.');
        }

        $legacyGroups = DB::table('conversations')->where('is_group', true)->get(['id', 'created_by']);
        foreach ($legacyGroups as $group) {
            DB::table('conversation_participants')->where('conversation_id', $group->id)->get(['id', 'user_id'])->each(function ($participant) use ($group) {
                DB::table('conversation_participants')->where('id', $participant->id)->update([
                    'role' => (int) $participant->user_id === (int) $group->created_by ? 'creator' : 'member',
                ]);
            });
        }
        DB::statement("CREATE UNIQUE INDEX conversation_participants_one_creator_per_group ON conversation_participants (conversation_id) WHERE role = 'creator'");

        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
        });

        Schema::create('conversation_ownership_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'status']);
        });
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS conversation_participants_one_creator_per_group');
        Schema::dropIfExists('conversation_ownership_transfers');
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
