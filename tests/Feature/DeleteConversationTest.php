<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeleteConversationTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_conversation_hides_it_only_for_the_user_and_requires_session_and_membership(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $outsider = User::factory()->create();
        $conversation = $this->directConversation([$alice, $bob], $bob, 'Mensaje de Bob');

        // Sin sesión, 401; con sesión pero sin membresía, 403; inexistente, 404.
        $this->deleteJson('/api/conversations/'.$conversation->id)->assertUnauthorized();
        $this->actingAs($outsider)->deleteJson('/api/conversations/'.$conversation->id)->assertForbidden();
        $this->actingAs($alice)->deleteJson('/api/conversations/99999999')->assertNotFound();

        $this->actingAs($alice)->deleteJson('/api/conversations/'.$conversation->id)->assertNoContent();

        // Sólo la fila de Alice queda marcada; Bob y los mensajes no cambian.
        $this->assertNotNull($this->participantRow($conversation, $alice)['deleted_at']);
        $this->assertNull($this->participantRow($conversation, $bob)['deleted_at']);
        $this->assertDatabaseCount('messages', 1);
        $this->assertSame([], $this->listedIds($alice));
        $this->assertSame([$conversation->id], $this->listedIds($bob));
    }

    public function test_delete_is_idempotent_and_keeps_other_participants_counters(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversation = $this->directConversation([$alice, $bob], $alice, 'Mensaje sin leer');
        $this->setLastRead($conversation, $bob, now()->subMinute());

        // Bob tiene un mensaje sin leer de Alice antes del borrado.
        $this->actingAs($bob)->getJson('/api/conversations')
            ->assertOk()->assertJsonPath('0.unread_count', 1);

        $aliceReadAt = $this->participantRow($conversation, $alice)['last_read_at'];
        $this->actingAs($alice)->deleteJson('/api/conversations/'.$conversation->id)->assertNoContent();
        $firstDeletedAt = $this->participantRow($conversation, $alice)['deleted_at'];

        // Repetir la acción responde 204 y conserva la marca original.
        $this->actingAs($alice)->deleteJson('/api/conversations/'.$conversation->id)->assertNoContent();
        $this->assertSame($firstDeletedAt, $this->participantRow($conversation, $alice)['deleted_at']);
        $this->assertSame($aliceReadAt, $this->participantRow($conversation, $alice)['last_read_at']);
        $this->assertSame([], $this->listedIds($alice));

        // La lista y los contadores de Bob quedan intactos.
        $this->actingAs($bob)->getJson('/api/conversations')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.unread_count', 1);
        $this->assertNull($this->participantRow($conversation, $bob)['deleted_at']);
    }

    public function test_conversation_reappears_for_deleter_when_new_json_message_arrives(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversation = $this->directConversation([$alice, $bob], $bob, 'Original');

        $this->actingAs($alice)->deleteJson('/api/conversations/'.$conversation->id)->assertNoContent();
        $this->assertSame([], $this->listedIds($alice));

        $this->actingAs($bob)->postJson('/api/conversations/'.$conversation->id.'/messages', [
            'content' => 'Mensaje nuevo',
        ])->assertCreated();

        $this->assertNull($this->participantRow($conversation, $alice)['deleted_at']);
        $this->assertSame([$conversation->id], $this->listedIds($alice));
        $this->assertSame('Mensaje nuevo', $this->actingAs($alice)->getJson('/api/conversations')
            ->assertOk()->json('0.latest_message.content'));
    }

    public function test_conversation_reappears_for_deleter_when_multipart_message_arrives(): void
    {
        Storage::fake('local');
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversation = $this->directConversation([$alice, $bob], $bob, 'Original');

        $this->actingAs($alice)->deleteJson('/api/conversations/'.$conversation->id)->assertNoContent();
        $this->assertSame([], $this->listedIds($alice));

        $this->actingAs($bob)->post('/api/conversations/'.$conversation->id.'/messages', [
            'attachment' => UploadedFile::fake()->createWithContent('nota.txt', 'contenido adjunto'),
            'caption' => 'Adjunto nuevo',
        ])->assertCreated();

        $this->assertNull($this->participantRow($conversation, $alice)['deleted_at']);
        $this->assertSame([$conversation->id], $this->listedIds($alice));
    }

    public function test_list_hides_direct_conversations_without_visible_messages_for_the_user(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $carol = User::factory()->create();

        // Conversación vacía: no aparece para nadie.
        $empty = $this->directConversation([$alice, $carol]);
        // Conversación con un único mensaje de Alice: visible para ambos.
        $conversation = $this->directConversation([$alice, $bob], $alice, 'Único mensaje');
        $messageId = $conversation->messages()->firstOrFail()->id;

        $this->assertSame([$conversation->id], $this->listedIds($alice));
        $this->assertSame([$conversation->id], $this->listedIds($bob));
        $this->assertNotContains($empty->id, $this->listedIds($bob));

        // Alice oculta el único mensaje que le queda: el chat desaparece de su
        // lista, pero Bob lo sigue viendo.
        $this->actingAs($alice)->deleteJson('/api/messages/'.$messageId)->assertOk();
        $this->assertSame([], $this->listedIds($alice));
        $this->assertSame([$conversation->id], $this->listedIds($bob));
    }

    public function test_list_hides_group_without_visible_messages_for_member_but_not_for_creator(): void
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $group = $this->groupConversation($creator, [$member]);
        $message = Message::create([
            'conversation_id' => $group->id, 'user_id' => $member->id,
            'content' => 'Mensaje del miembro', 'type' => 'text',
        ]);

        $this->assertSame([$group->id], $this->listedIds($member));
        $this->assertSame([$group->id], $this->listedIds($creator));

        $this->actingAs($member)->deleteJson('/api/messages/'.$message->id)->assertOk();
        $this->assertSame([], $this->listedIds($member));
        $this->assertSame([$group->id], $this->listedIds($creator));

        // Un grupo recién creado y vacío tampoco aparece.
        $emptyGroup = $this->groupConversation($creator, [$member]);
        $this->assertNotContains($emptyGroup->id, $this->listedIds($member));
        $this->assertNotContains($emptyGroup->id, $this->listedIds($creator));
    }

    public function test_archived_group_can_be_deleted_from_members_list(): void
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $group = $this->groupConversation($creator, [$member]);
        Message::create([
            'conversation_id' => $group->id, 'user_id' => $creator->id,
            'content' => 'Historial del grupo', 'type' => 'text',
        ]);

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/archive')->assertOk();
        $this->assertNotNull($group->fresh()->archived_at);

        // El miembro conserva la membresía y puede ocultar el chat archivado.
        $this->actingAs($member)->deleteJson('/api/conversations/'.$group->id)->assertNoContent();
        $this->assertTrue($group->fresh()->isMember($member->id));
        $this->assertSame([], $this->listedIds($member));
        $this->assertSame([$group->id], $this->listedIds($creator));
    }

    /**
     * @param  User[]  $users
     */
    private function directConversation(array $users, ?User $author = null, string $content = 'Hola'): Conversation
    {
        $conversation = Conversation::create(['is_group' => false, 'created_by' => $users[0]->id]);
        $conversation->participants()->attach(array_map(fn (User $user) => $user->id, $users));
        if ($author) {
            Message::create([
                'conversation_id' => $conversation->id, 'user_id' => $author->id,
                'content' => $content, 'type' => 'text',
            ]);
        }

        return $conversation;
    }

    /**
     * @param  User[]  $members
     */
    private function groupConversation(User $creator, array $members): Conversation
    {
        $group = Conversation::create(['name' => 'Grupo de prueba', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        foreach ($members as $member) {
            $group->participants()->attach($member->id, ['role' => 'member']);
        }

        return $group;
    }

    private function participantRow(Conversation $conversation, User $user): array
    {
        return (array) DB::table('conversation_participants')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->first();
    }

    private function setLastRead(Conversation $conversation, User $user, \DateTimeInterface $at): void
    {
        DB::table('conversation_participants')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->update(['last_read_at' => $at]);
    }

    /**
     * @return int[]
     */
    private function listedIds(User $user): array
    {
        return array_map('intval', array_column(
            $this->actingAs($user)->getJson('/api/conversations')->assertOk()->json(),
            'id'
        ));
    }
}
