<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Events\NewMessageNotification;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageMention;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessageMentionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_mentions_migration_is_reversible_and_enforces_uniqueness(): void
    {
        Schema::dropIfExists('message_mentions');
        $migration = require database_path('migrations/2026_12_11_000002_create_message_mentions_table.php');
        $migration->up();

        foreach (['id', 'message_id', 'user_id', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('message_mentions', $column), $column);
        }

        [$group, $creator, $member] = $this->makeGroup();
        $message = Message::create(['conversation_id' => $group->id, 'user_id' => $creator->id, 'content' => 'Hola']);
        MessageMention::create(['message_id' => $message->id, 'user_id' => $member->id]);

        try {
            DB::table('message_mentions')->insert([
                'message_id' => $message->id, 'user_id' => $member->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->fail('El índice único message_id/user_id debía impedir el duplicado.');
        } catch (QueryException) {
            $this->assertSame(1, MessageMention::count());
        }

        $migration->down();
        $this->assertFalse(Schema::hasTable('message_mentions'));

        // Restaura el esquema para el resto de la suite.
        $migration->up();
        $this->assertTrue(Schema::hasTable('message_mentions'));
    }

    public function test_valid_mention_is_stored_and_duplicates_are_removed_for_json(): void
    {
        [$group, $creator, $member] = $this->makeGroup();

        $response = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @miembro',
            'mentions' => [$member->id, $member->id],
        ])->assertCreated();

        $messageId = $response->json('id');
        $this->assertSame([['id' => $member->id, 'name' => $member->name]], $response->json('mentions'));
        $this->assertDatabaseHas('message_mentions', ['message_id' => $messageId, 'user_id' => $member->id]);
        $this->assertDatabaseCount('message_mentions', 1);
    }

    public function test_non_member_mention_is_rejected_without_creating_a_message(): void
    {
        [$group, $creator, , , $outsider] = $this->makeGroup();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @externo',
            'mentions' => [$outsider->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');

        // Un ID inexistente también se rechaza sin crear el mensaje.
        $this->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @inexistente',
            'mentions' => [99999999],
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
    }

    public function test_self_mention_is_rejected_without_creating_a_message(): void
    {
        [$group, $creator] = $this->makeGroup();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @yo',
            'mentions' => [$creator->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
    }

    public function test_mentions_are_rejected_in_direct_conversations(): void
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $direct = Conversation::create(['is_group' => false, 'created_by' => $creator->id]);
        $direct->participants()->attach([$creator->id, $member->id]);

        $this->actingAs($creator)->postJson('/api/conversations/'.$direct->id.'/messages', [
            'content' => 'Hola',
            'mentions' => [$member->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
    }

    public function test_more_than_one_hundred_mentions_are_rejected(): void
    {
        [$group, $creator] = $this->makeGroup();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Demasiadas menciones',
            'mentions' => range(1, 101),
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
    }

    public function test_multipart_message_persists_mentions_alongside_the_attachment(): void
    {
        Storage::fake('local');
        [$group, $creator, $member] = $this->makeGroup();

        $response = $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'caption' => 'Adjunto con mención',
            'mentions' => [$member->id],
            'attachment' => UploadedFile::fake()->createWithContent('nota.txt', 'texto adjunto'),
        ])->assertCreated();

        $messageId = $response->json('id');
        $this->assertSame([['id' => $member->id, 'name' => $member->name]], $response->json('mentions'));
        $this->assertDatabaseHas('message_mentions', ['message_id' => $messageId, 'user_id' => $member->id]);
        $this->assertDatabaseHas('message_attachments', ['message_id' => $messageId]);
    }

    public function test_mentions_are_serialized_in_list_send_and_latest_message_without_pii(): void
    {
        [$group, $creator, $member] = $this->makeGroup();

        $sent = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @miembro',
            'mentions' => [$member->id],
        ])->assertCreated();
        $messageId = $sent->json('id');
        $this->assertSame(['id', 'name'], array_keys($sent->json('mentions')[0]));

        // GET de mensajes: mismas menciones y sin datos privados.
        $list = $this->actingAs($member)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk();
        $payload = collect($list->json())->firstWhere('id', $messageId);
        $this->assertSame([['id' => $member->id, 'name' => $member->name]], $payload['mentions']);

        // latest_message dentro del listado de conversaciones.
        $latest = $this->actingAs($creator)->getJson('/api/conversations')->assertOk()->json();
        $conversation = collect($latest)->firstWhere('id', $group->id);
        $this->assertSame([['id' => $member->id, 'name' => $member->name]], $conversation['latest_message']['mentions']);

        $encoded = json_encode([$sent->json(), $list->json(), $latest]);
        $this->assertSame(['id', 'name'], array_keys($payload['mentions'][0]));
        foreach (['email', 'phone', $member->email, (string) $member->phone] as $forbidden) {
            if ($forbidden === '') {
                continue;
            }
            $this->assertStringNotContainsString($forbidden, $encoded);
        }
    }

    public function test_message_events_include_mentions_and_skip_the_author(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        Event::fake([MessageSent::class, NewMessageNotification::class]);

        $response = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @miembro',
            'mentions' => [$member->id],
        ])->assertCreated();
        $messageId = $response->json('id');

        $expected = [['id' => $member->id, 'name' => $member->name]];

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($messageId, $expected) {
            return $event->broadcastAs() === 'message.sent'
                && $event->broadcastOn()->name === 'private-conversation.'.$event->message->conversation_id
                && $event->broadcastWith()['message']['id'] === $messageId
                && $event->broadcastWith()['message']['mentions'] === $expected;
        });

        foreach ([$member, $otherMember] as $recipient) {
            Event::assertDispatched(NewMessageNotification::class, function (NewMessageNotification $event) use ($messageId, $recipient, $expected) {
                $payload = $event->broadcastWith();

                return $event->recipientId === $recipient->id
                    && $event->broadcastAs() === 'message.new'
                    && $payload['message']['id'] === $messageId
                    && $payload['message']['mentions'] === $expected;
            });
        }
        Event::assertNotDispatched(NewMessageNotification::class, fn (NewMessageNotification $event) => $event->recipientId === $creator->id);
        Event::assertDispatchedTimes(NewMessageNotification::class, 2);

        foreach ([[$member->email, (string) $member->phone]] as [$email, $phone]) {
            $encoded = json_encode($response->json());
            $this->assertStringNotContainsString($email, $encoded);
            if ($phone !== '') {
                $this->assertStringNotContainsString($phone, $encoded);
            }
        }
    }

    public function test_mentions_loading_does_not_grow_queries_with_the_page(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        foreach (range(1, 5) as $index) {
            $message = Message::create(['conversation_id' => $group->id, 'user_id' => $creator->id, 'content' => 'Mensaje '.$index]);
            MessageMention::create(['message_id' => $message->id, 'user_id' => $member->id]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($creator)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk()->assertJsonCount(5);
        $small = count(DB::getQueryLog());

        foreach (range(6, 30) as $index) {
            $message = Message::create(['conversation_id' => $group->id, 'user_id' => $creator->id, 'content' => 'Mensaje '.$index]);
            MessageMention::create(['message_id' => $message->id, 'user_id' => $member->id]);
        }
        DB::flushQueryLog();
        $this->actingAs($creator)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk()->assertJsonCount(30);
        $large = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Una consulta por mensaje haría crecer la diferencia en 25.
        $this->assertLessThanOrEqual($small + 2, $large, "Consultas con 5 mensajes: {$small}; con 30: {$large}");
    }

    public function test_deleting_message_and_user_cascades_mentions(): void
    {
        [$group, $creator, $member] = $this->makeGroup();

        $message = Message::create(['conversation_id' => $group->id, 'user_id' => $creator->id, 'content' => 'Uno']);
        MessageMention::create(['message_id' => $message->id, 'user_id' => $member->id]);
        $this->assertSame(1, MessageMention::count());

        $message->delete();
        $this->assertSame(0, MessageMention::count());

        $survivor = Message::create(['conversation_id' => $group->id, 'user_id' => $creator->id, 'content' => 'Dos']);
        MessageMention::create(['message_id' => $survivor->id, 'user_id' => $member->id]);
        $member->delete();

        $this->assertSame(0, MessageMention::count());
        $this->assertDatabaseHas('messages', ['id' => $survivor->id]);
    }

    public function test_failure_while_saving_mentions_rolls_back_the_message(): void
    {
        // La sintaxis de CREATE TRIGGER es específica de SQLite; en PostgreSQL
        // esta prueba no aplica y se omite para no romper la suite.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('El trigger de prueba usa sintaxis SQLite.');
        }

        [$group, $creator, $member] = $this->makeGroup();
        DB::statement("CREATE TRIGGER message_mentions_fail BEFORE INSERT ON message_mentions BEGIN SELECT RAISE(ABORT, 'forced'); END");

        try {
            $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
                'content' => 'Hola @miembro',
                'mentions' => [$member->id],
            ])->assertStatus(500)->assertJson(['message' => 'No se pudo guardar el mensaje.']);
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS message_mentions_fail');
        }

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
    }

    public function test_mentions_require_authentication_and_group_membership(): void
    {
        [$group, $creator, , , $outsider] = $this->makeGroup();
        $payload = ['content' => 'Hola', 'mentions' => [$creator->id]];

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/conversations/'.$group->id.'/messages', $payload)->assertUnauthorized();

        $this->actingAs($outsider)->postJson('/api/conversations/'.$group->id.'/messages', $payload)->assertForbidden();
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_membership_is_revalidated_inside_the_transaction_before_inserting(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $hookFired = false;

        // Retira al miembro justo después de la validación inicial, simulando
        // una salida concurrente antes de abrir la transacción del mensaje.
        DB::listen(function ($query) use (&$hookFired, $group, $member) {
            $sql = strtolower($query->sql);
            if ($hookFired || ! str_contains($sql, 'conversation_participants') || ! str_contains($sql, 'user_id') || str_contains($sql, 'exists')) {
                return;
            }
            $hookFired = true;
            DB::table('conversation_participants')
                ->where('conversation_id', $group->id)
                ->where('user_id', $member->id)
                ->delete();
        });

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @miembro',
            'mentions' => [$member->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');

        $this->assertTrue($hookFired, 'La prueba debía retirar al miembro entre la validación inicial y la transacción.');
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
    }

    public function test_deleted_mentioned_user_between_checks_returns_422_not_500(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $hookFired = false;

        // Borrar el usuario elimina su membresía por cascada; la revalidación
        // transaccional debe responder 422 y no un 500 por la FK de menciones.
        DB::listen(function ($query) use (&$hookFired, $member) {
            $sql = strtolower($query->sql);
            if ($hookFired || ! str_contains($sql, 'conversation_participants') || ! str_contains($sql, 'user_id') || str_contains($sql, 'exists')) {
                return;
            }
            $hookFired = true;
            User::whereKey($member->id)->delete();
        });

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @miembro',
            'mentions' => [$member->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');

        $this->assertTrue($hookFired, 'La prueba debía borrar al usuario entre la validación inicial y la transacción.');
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
        $this->assertNull(User::find($member->id));
    }

    private function makeGroup(): array
    {
        $creator = User::factory()->create(['phone' => '3000000000']);
        $member = User::factory()->create(['phone' => '3000000001']);
        $otherMember = User::factory()->create(['phone' => '3000000002']);
        $outsider = User::factory()->create(['phone' => '3000000003']);
        $group = Conversation::create(['name' => 'Menciones', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        $group->participants()->attach($member->id, ['role' => 'member']);
        $group->participants()->attach($otherMember->id, ['role' => 'member']);

        return [$group, $creator, $member, $otherMember, $outsider];
    }
}
