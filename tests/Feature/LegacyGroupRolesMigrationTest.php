<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class LegacyGroupRolesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_backfill_uses_created_by_and_migration_rolls_back(): void
    {
        $this->restoreLegacySchema();
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $group = Conversation::create(['name' => 'Legado', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach([$creator->id, $member->id]);

        $migration = require database_path('migrations/2026_12_10_000001_add_group_roles_archive_and_ownership_transfers.php');
        $migration->up();
        $this->assertSame('creator', DB::table('conversation_participants')->where('conversation_id', $group->id)->where('user_id', $creator->id)->value('role'));
        $this->assertSame('member', DB::table('conversation_participants')->where('conversation_id', $group->id)->where('user_id', $member->id)->value('role'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('conversation_participants', 'role'));
        $this->assertFalse(Schema::hasColumn('conversations', 'archived_at'));
        $this->assertFalse(Schema::hasTable('conversation_ownership_transfers'));
    }

    public function test_legacy_group_without_creator_participant_fails_without_partial_backfill(): void
    {
        $this->restoreLegacySchema();
        $creator = User::factory()->create();
        $other = User::factory()->create();
        $group = Conversation::create(['name' => 'Inconsistente', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($other->id);

        $migration = require database_path('migrations/2026_12_10_000001_add_group_roles_archive_and_ownership_transfers.php');
        try {
            $migration->up();
            $this->fail('Se esperaba que el backfill abortara ante un grupo sin participación de created_by.');
        } catch (RuntimeException) {
            $this->assertFalse(Schema::hasColumn('conversation_participants', 'role'));
            $this->assertDatabaseHas('conversation_participants', ['conversation_id' => $group->id, 'user_id' => $other->id]);
        }
    }

    private function restoreLegacySchema(): void
    {
        DB::statement('DROP INDEX IF EXISTS conversation_participants_one_creator_per_group');
        Schema::dropIfExists('conversation_ownership_transfers');
        if (Schema::hasColumn('conversations', 'archived_at')) {
            Schema::table('conversations', fn ($table) => $table->dropColumn('archived_at'));
        }
        if (Schema::hasColumn('conversation_participants', 'role')) {
            Schema::table('conversation_participants', fn ($table) => $table->dropColumn('role'));
        }
    }
}
