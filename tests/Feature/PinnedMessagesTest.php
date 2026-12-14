<?php

namespace Tests\Feature;

use App\Events\MessagePinned;
use App\Events\MessageUnpinned;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PinnedMessage;
use App\Models\User;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PinnedMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_pinned_messages_migration_is_reversible(): void
    {
        Schema::dropIfExists('pinned_messages');
        $migration = require database_path('migrations/2026_12_11_000003_create_pinned_messages_table.php');
        $migration->up();

        foreach (['id', 'conversation_id', 'message_id', 'pinned_by', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('pinned_messages', $column), $column);
        }

        $migration->down();
        $this->assertFalse(Schema::hasTable('pinned_messages'));

        // Restaura el esquema para el resto de la suite.
        $migration->up();
        $this->assertTrue(Schema::hasTable('pinned_messages'));
    }

    public function test_only_one_pin_per_conversation_is_enforced_by_the_database(): void
    {
        [$group, $creator] = $this->makeGroup();
        $first = $this->message($group, $creator, 'Primero');
        $second = $this->message($group, $creator, 'Segundo');

        PinnedMessage::create(['conversation_id' => $group->id, 'message_id' => $first->id, 'pinned_by' => $creator->id]);

        try {
            DB::table('pinned_messages')->insert([
                'conversation_id' => $group->id,
                'message_id' => $second->id,
                'pinned_by' => $creator->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('La clave única conversation_id debía impedir un segundo fijado.');
        } catch (QueryException) {
            $this->assertSame(1, PinnedMessage::count());
        }
    }

    public function test_creator_pins_replaces_and_unpins_idempotently(): void
    {
        [$group, $creator, , $member] = $this->makeGroup();
        $first = $this->message($group, $member, 'Primer mensaje');
        $second = $this->message($group, $creator, 'Segundo mensaje');

        $response = $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', [
            'message_id' => $first->id,
        ])->assertOk();

        $this->assertSame($first->id, $response->json('pinned.id'));
        $this->assertSame($group->id, $response->json('pinned.conversation_id'));
        $this->assertSame($member->id, $response->json('pinned.user_id'));
        $this->assertSame($member->name, $response->json('pinned.user.name'));
        $this->assertSame([], $response->json('pinned.reactions'));
        $this->assertSame([], $response->json('pinned.mentions'));
        $this->assertNull($response->json('pinned.attachment'));
        $this->assertArrayNotHasKey('pinned_by', $response->json('pinned'));
        $this->assertDatabaseHas('pinned_messages', [
            'conversation_id' => $group->id,
            'message_id' => $first->id,
            'pinned_by' => $creator->id,
        ]);

        // Fijar otro reemplaza el anterior: sigue habiendo una sola fila.
        $replaced = $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', [
            'message_id' => $second->id,
        ])->assertOk();
        $this->assertSame($second->id, $replaced->json('pinned.id'));
        $this->assertSame(1, PinnedMessage::count());
        $this->assertDatabaseHas('pinned_messages', ['conversation_id' => $group->id, 'message_id' => $second->id]);

        $this->actingAs($creator)->deleteJson('/api/conversations/'.$group->id.'/pin')
            ->assertOk()
            ->assertExactJson(['pinned' => null]);
        $this->assertSame(0, PinnedMessage::count());

        // DELETE repetido es idempotente.
        $this->actingAs($creator)->deleteJson('/api/conversations/'.$group->id.'/pin')
            ->assertOk()
            ->assertExactJson(['pinned' => null]);
        $this->assertSame(0, PinnedMessage::count());
    }

    public function test_group_permissions_allow_only_creator_and_admin(): void
    {
        [$group, $creator, $admin, $member] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Hola');

        $this->actingAs($member)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $message->id])
            ->assertForbidden();
        $this->assertSame(0, PinnedMessage::count());

        $this->actingAs($admin)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $message->id])
            ->assertOk();
        $this->assertDatabaseHas('pinned_messages', ['conversation_id' => $group->id, 'pinned_by' => $admin->id]);

        // Un miembro tampoco puede quitar el fijado.
        $this->actingAs($member)->deleteJson('/api/conversations/'.$group->id.'/pin')->assertForbidden();
        $this->assertSame(1, PinnedMessage::count());

        $this->actingAs($admin)->deleteJson('/api/conversations/'.$group->id.'/pin')->assertOk();
        $this->assertSame(0, PinnedMessage::count());
    }

    public function test_direct_conversation_allows_both_participants_to_pin(): void
    {
        $creator = User::factory()->create();
        $other = User::factory()->create();
        $direct = Conversation::create(['is_group' => false, 'created_by' => $creator->id]);
        $direct->participants()->attach([$creator->id, $other->id]);
        $message = $this->message($direct, $creator, 'Hola');

        $this->actingAs($other)->putJson('/api/conversations/'.$direct->id.'/pin', ['message_id' => $message->id])
            ->assertOk()
            ->assertJsonPath('pinned.id', $message->id);
        $this->assertDatabaseHas('pinned_messages', ['conversation_id' => $direct->id, 'pinned_by' => $other->id]);

        $this->actingAs($creator)->deleteJson('/api/conversations/'.$direct->id.'/pin')->assertOk();
        $this->assertSame(0, PinnedMessage::count());
    }

    public function test_non_member_cannot_pin_or_unpin(): void
    {
        [$group, $creator, , , $outsider] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Hola');

        $this->actingAs($outsider)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $message->id])
            ->assertForbidden();
        $this->actingAs($outsider)->deleteJson('/api/conversations/'.$group->id.'/pin')->assertForbidden();
        $this->assertSame(0, PinnedMessage::count());
    }

    public function test_archived_group_is_read_only_for_pinning(): void
    {
        [$group, $creator] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Hola');
        PinnedMessage::create(['conversation_id' => $group->id, 'message_id' => $message->id, 'pinned_by' => $creator->id]);
        $group->update(['archived_at' => now()]);

        $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $message->id])
            ->assertForbidden();
        $this->actingAs($creator)->deleteJson('/api/conversations/'.$group->id.'/pin')->assertForbidden();
        $this->assertSame(1, PinnedMessage::count());
    }

    public function test_message_errors_follow_the_spec_order(): void
    {
        [$group, $creator, , $member] = $this->makeGroup();
        $otherGroup = Conversation::create(['name' => 'Otro grupo', 'is_group' => true, 'created_by' => $creator->id]);
        $otherGroup->participants()->attach($creator->id, ['role' => 'creator']);
        $foreign = $this->message($otherGroup, $creator, 'De otro grupo');

        // Mensaje inexistente y message_id ausente/inválido.
        $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => 99999999])
            ->assertNotFound();
        $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', [])
            ->assertUnprocessable()->assertJsonValidationErrors('message_id');
        $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => 'abc'])
            ->assertUnprocessable()->assertJsonValidationErrors('message_id');

        // Conversación inexistente.
        $this->actingAs($creator)->putJson('/api/conversations/99999999/pin', ['message_id' => $foreign->id])
            ->assertNotFound();

        // Mensaje de otra conversación: 422.
        $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $foreign->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('message_id');

        // Mensaje oculto para quien fija: 404, sin distinguirlo de inexistente.
        $hidden = $this->message($group, $member, 'Oculto');
        $hidden->deletedByUsers()->attach($creator->id);
        $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $hidden->id])
            ->assertNotFound();

        $this->assertSame(0, PinnedMessage::count());
    }

    public function test_pin_endpoints_require_authentication(): void
    {
        [$group, $creator] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Hola');

        $this->app['auth']->forgetGuards();
        $this->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $message->id])->assertUnauthorized();
        $this->deleteJson('/api/conversations/'.$group->id.'/pin')->assertUnauthorized();
        $this->assertSame(0, PinnedMessage::count());
    }

    public function test_pin_and_unpin_events_use_the_private_channel_and_exact_payload(): void
    {
        [$group, $creator, $admin] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Hola');
        Event::fake([MessagePinned::class, MessageUnpinned::class]);

        $this->actingAs($admin)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $message->id])
            ->assertOk();

        Event::assertDispatched(MessagePinned::class, function (MessagePinned $event) use ($group, $message, $admin) {
            return $event instanceof ShouldBroadcastNow
                && $event->broadcastAs() === 'message.pinned'
                && $event->broadcastOn()->name === 'private-conversation.'.$group->id
                && $event->broadcastWith() === [
                    'conversation_id' => $group->id,
                    'message_id' => $message->id,
                    'pinned_by' => $admin->id,
                ];
        });
        $this->assertSame(['conversation_id', 'message_id', 'pinned_by'], array_keys(
            (new MessagePinned($group->id, $message->id, $admin->id))->broadcastWith()
        ));

        $this->actingAs($admin)->deleteJson('/api/conversations/'.$group->id.'/pin')->assertOk();

        Event::assertDispatched(MessageUnpinned::class, function (MessageUnpinned $event) use ($group, $message, $admin) {
            return $event instanceof ShouldBroadcastNow
                && $event->broadcastAs() === 'message.unpinned'
                && $event->broadcastOn()->name === 'private-conversation.'.$group->id
                && $event->broadcastWith() === [
                    'conversation_id' => $group->id,
                    'message_id' => $message->id,
                    'pinned_by' => $admin->id,
                ];
        });

        // DELETE idempotente sin fijado previo no emite un segundo evento.
        $this->actingAs($admin)->deleteJson('/api/conversations/'.$group->id.'/pin')->assertOk();
        Event::assertDispatchedTimes(MessageUnpinned::class, 1);
    }

    public function test_conversation_list_includes_pinned_message_serialized_without_pii(): void
    {
        [$group, $creator, , $member] = $this->makeGroup();
        $message = $this->message($group, $member, 'Mensaje fijado');
        $message->mentions()->create(['user_id' => $creator->id]);
        $message->reactions()->create(['user_id' => $creator->id, 'emoji' => '👍']);

        $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $message->id])
            ->assertOk();

        $list = $this->actingAs($creator)->getJson('/api/conversations')->assertOk()->json();
        $conversation = collect($list)->firstWhere('id', $group->id);

        $this->assertSame($message->id, $conversation['pinned_message']['id']);
        $this->assertSame($group->id, $conversation['pinned_message']['conversation_id']);
        $this->assertSame([['id' => $creator->id, 'name' => $creator->name]], $conversation['pinned_message']['mentions']);
        $this->assertSame([['emoji' => '👍', 'count' => 1, 'reacted_by_me' => true]], $conversation['pinned_message']['reactions']);
        $this->assertSame($member->name, $conversation['pinned_message']['user']['name']);

        // Conversación sin fijado pero con mensaje visible: pinned_message null.
        $other = Conversation::create(['name' => 'Sin fijado', 'is_group' => true, 'created_by' => $creator->id]);
        $other->participants()->attach($creator->id, ['role' => 'creator']);
        $this->message($other, $creator, 'Mensaje sin fijar');
        $otherList = $this->actingAs($creator)->getJson('/api/conversations')->assertOk()->json();
        $this->assertNull(collect($otherList)->firstWhere('id', $other->id)['pinned_message']);

        // Sin PII en la respuesta del fijado ni en la lista.
        $encoded = json_encode([$list, $otherList]);
        foreach ([$member->email, (string) $member->phone] as $forbidden) {
            if ($forbidden !== '') {
                $this->assertStringNotContainsString($forbidden, $encoded);
            }
        }
    }

    public function test_conversation_list_does_not_add_queries_per_pinned_message(): void
    {
        [$group, $creator] = $this->makeGroup();
        $this->pinDirectly($group, $creator, $this->message($group, $creator, 'Uno'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($creator)->getJson('/api/conversations')->assertOk();
        $small = count(DB::getQueryLog());

        foreach (range(2, 5) as $index) {
            $conversation = Conversation::create(['name' => 'Grupo '.$index, 'is_group' => true, 'created_by' => $creator->id]);
            $conversation->participants()->attach($creator->id, ['role' => 'creator']);
            $this->pinDirectly($conversation, $creator, $this->message($conversation, $creator, 'Mensaje '.$index));
        }

        DB::flushQueryLog();
        $this->actingAs($creator)->getJson('/api/conversations')->assertOk()->assertJsonCount(5);
        $large = count(DB::getQueryLog());
        DB::disableQueryLog();

        // El fijado se precarga en bloque; no debe crecer con cada conversación.
        $this->assertLessThanOrEqual($small + 2, $large, "Consultas con 1 conversación: {$small}; con 5: {$large}");
    }

    public function test_pinned_message_hidden_for_the_viewer_is_serialized_as_null(): void
    {
        [$group, $creator, , $member] = $this->makeGroup();
        // Mensaje visible para el miembro: sin él la conversación no aparece en su lista (spec 009).
        $this->message($group, $creator, 'Visible para el miembro');
        $message = $this->message($group, $member, 'Se ocultará');
        $this->pinDirectly($group, $creator, $message);
        // El autor oculta su propio mensaje sólo para sí mismo.
        $message->deletedByUsers()->attach($member->id);

        $creatorList = $this->actingAs($creator)->getJson('/api/conversations')->assertOk()->json();
        $this->assertSame($message->id, collect($creatorList)->firstWhere('id', $group->id)['pinned_message']['id']);

        $memberList = $this->actingAs($member)->getJson('/api/conversations')->assertOk()->json();
        $this->assertNull(collect($memberList)->firstWhere('id', $group->id)['pinned_message']);
    }

    public function test_deleting_message_conversation_or_pinner_cascades_the_pin(): void
    {
        [$group, , $admin] = $this->makeGroup();
        $message = $this->message($group, $admin, 'Hola');
        PinnedMessage::create(['conversation_id' => $group->id, 'message_id' => $message->id, 'pinned_by' => $admin->id]);

        $message->delete();
        $this->assertSame(0, PinnedMessage::count());

        $second = $this->message($group, $admin, 'Segundo');
        PinnedMessage::create(['conversation_id' => $group->id, 'message_id' => $second->id, 'pinned_by' => $admin->id]);
        $group->delete();
        $this->assertSame(0, PinnedMessage::count());

        [$otherGroup, $creator, $otherAdmin] = $this->makeGroup();
        $third = $this->message($otherGroup, $creator, 'Tercero');
        PinnedMessage::create(['conversation_id' => $otherGroup->id, 'message_id' => $third->id, 'pinned_by' => $otherAdmin->id]);
        $otherAdmin->delete();
        $this->assertSame(0, PinnedMessage::count());
        $this->assertDatabaseHas('messages', ['id' => $third->id]);
    }

    public function test_pinning_does_not_change_last_read_at_or_unread_count(): void
    {
        [$group, $creator, , $member] = $this->makeGroup();
        $this->message($group, $member, 'Sin leer uno');
        $message = $this->message($group, $member, 'Sin leer dos');

        $readAt = now()->subDay()->startOfSecond();
        DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $creator->id)
            ->update(['last_read_at' => $readAt]);

        $before = collect($this->actingAs($creator)->getJson('/api/conversations')->assertOk()->json())
            ->firstWhere('id', $group->id);
        $this->assertSame(2, $before['unread_count']);

        $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', ['message_id' => $message->id])
            ->assertOk();

        $after = collect($this->actingAs($creator)->getJson('/api/conversations')->assertOk()->json())
            ->firstWhere('id', $group->id);
        $this->assertSame(2, $after['unread_count']);
        $this->assertSame(
            $readAt->toDateTimeString(),
            DB::table('conversation_participants')
                ->where('conversation_id', $group->id)
                ->where('user_id', $creator->id)
                ->value('last_read_at')
        );
    }

    /**
     * @return array{0: Conversation, 1: User, 2: User, 3: User, 4: User}
     */
    private function makeGroup(): array
    {
        $creator = User::factory()->create(['phone' => '3000000100']);
        $admin = User::factory()->create(['phone' => '3000000101']);
        $member = User::factory()->create(['phone' => '3000000102']);
        $outsider = User::factory()->create(['phone' => '3000000103']);
        $group = Conversation::create(['name' => 'Fijados', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        $group->participants()->attach($admin->id, ['role' => 'admin']);
        $group->participants()->attach($member->id, ['role' => 'member']);

        return [$group, $creator, $admin, $member, $outsider];
    }

    private function message(Conversation $conversation, User $author, string $content, ?string $type = 'text'): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $author->id,
            'content' => $content,
            'type' => $type,
        ]);
    }

    private function pinDirectly(Conversation $conversation, User $pinner, Message $message): PinnedMessage
    {
        return PinnedMessage::create([
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'pinned_by' => $pinner->id,
        ]);
    }
}
