<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Events\NewMessageNotification;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageMention;
use App\Models\Sticker;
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

    public function test_mention_all_migration_is_reversible_and_defaults_to_false(): void
    {
        $this->assertTrue(Schema::hasColumn('messages', 'mention_all'));
        [$group, $creator] = $this->makeGroup();
        $message = Message::create([
            'conversation_id' => $group->id, 'user_id' => $creator->id, 'content' => 'Mensaje antiguo',
        ]);
        $this->assertFalse($message->fresh()->mention_all);

        $migration = require database_path('migrations/2026_12_15_000001_add_mention_all_to_messages.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('messages', 'mention_all'));

        // Restaura el esquema para el resto de la suite; el mensaje existente
        // queda con el valor por defecto false (sin backfill).
        $migration->up();
        $this->assertTrue(Schema::hasColumn('messages', 'mention_all'));
        $this->assertFalse($message->fresh()->mention_all);
    }

    public function test_mention_all_expands_to_all_members_except_author_including_non_creator_author(): void
    {
        [$group, $creator, $member, $otherMember, $outsider] = $this->makeGroup();

        $response = $this->actingAs($member)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Aviso para @todos',
            'mention_all' => true,
        ])->assertCreated()
            ->assertJsonPath('mention_all', true);

        $messageId = $response->json('id');
        $expected = [
            ['id' => $creator->id, 'name' => $creator->name],
            ['id' => $otherMember->id, 'name' => $otherMember->name],
        ];
        $this->assertSame($expected, $response->json('mentions'));
        $this->assertDatabaseHas('messages', ['id' => $messageId, 'mention_all' => true, 'user_id' => $member->id]);
        $this->assertDatabaseCount('message_mentions', 2);
        foreach ([$creator, $otherMember] as $recipient) {
            $this->assertDatabaseHas('message_mentions', ['message_id' => $messageId, 'user_id' => $recipient->id]);
        }
        $this->assertDatabaseMissing('message_mentions', ['message_id' => $messageId, 'user_id' => $member->id]);
        $this->assertDatabaseMissing('message_mentions', ['message_id' => $messageId, 'user_id' => $outsider->id]);
        $this->assertTrue(Message::findOrFail($messageId)->mention_all);
    }

    public function test_mention_all_combines_and_deduplicates_explicit_mentions_in_stable_order(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        $extra = User::factory()->create(['phone' => '3000000004']);
        $group->participants()->attach($extra->id, ['role' => 'member']);

        // Orden recibido intencionalmente distinto del ascendente por user_id;
        // el duplicado se ignora y el miembro no explícito va al final.
        $response = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Hola @miembro @otra @todos',
            'mentions' => [$otherMember->id, $member->id, $otherMember->id],
            'mention_all' => true,
        ])->assertCreated()
            ->assertJsonPath('mention_all', true);

        $expected = [
            ['id' => $otherMember->id, 'name' => $otherMember->name],
            ['id' => $member->id, 'name' => $member->name],
            ['id' => $extra->id, 'name' => $extra->name],
        ];
        $this->assertSame($expected, $response->json('mentions'));
        $messageId = $response->json('id');
        $this->assertDatabaseCount('message_mentions', 3);
        $this->assertDatabaseHas('message_mentions', ['message_id' => $messageId, 'user_id' => $otherMember->id]);
        $this->assertDatabaseHas('message_mentions', ['message_id' => $messageId, 'user_id' => $member->id]);
        $this->assertDatabaseHas('message_mentions', ['message_id' => $messageId, 'user_id' => $extra->id]);
        $this->assertDatabaseMissing('message_mentions', ['message_id' => $messageId, 'user_id' => $creator->id]);
    }

    public function test_mention_all_expands_to_ninety_nine_recipients_in_group_of_one_hundred(): void
    {
        $author = User::factory()->create(['phone' => '3000000010']);
        $members = User::factory()->count(99)->create();
        $group = Conversation::create(['name' => 'Grupo grande', 'is_group' => true, 'created_by' => $author->id]);
        $group->participants()->attach($author->id, ['role' => 'creator']);
        foreach ($members as $member) {
            $group->participants()->attach($member->id, ['role' => 'member']);
        }

        $response = $this->actingAs($author)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Aviso @todos',
            'mention_all' => true,
        ])->assertCreated()->assertJsonPath('mention_all', true);

        $this->assertCount(99, $response->json('mentions'));
        $expectedIds = $members->pluck('id')->sort()->values()->all();
        $this->assertSame($expectedIds, collect($response->json('mentions'))->pluck('id')->all());
        $this->assertSame(99, MessageMention::where('message_id', $response->json('id'))->count());
        $this->assertDatabaseMissing('message_mentions', ['message_id' => $response->json('id'), 'user_id' => $author->id]);

        // Fuerza un grupo con más de 100 destinatarios insertando participantes
        // extra directamente en BD (dentro de la transacción del test): la
        // expansión debe rechazarse con 422 sin crear mensaje ni menciones.
        $extraUsers = User::factory()->count(2)->create();
        $now = now();
        DB::table('conversation_participants')->insert($extraUsers->map(fn (User $extra) => [
            'conversation_id' => $group->id,
            'user_id' => $extra->id,
            'role' => 'member',
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());
        $messagesBefore = Message::where('conversation_id', $group->id)->count();
        $mentionsBefore = MessageMention::count();

        $this->actingAs($author)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Aviso @todos',
            'mention_all' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('mentions')
            ->assertJsonPath('errors.mentions.0', 'No se pueden mencionar más de 100 personas.');

        $this->assertSame($messagesBefore, Message::where('conversation_id', $group->id)->count());
        $this->assertSame($mentionsBefore, MessageMention::count());
    }

    public function test_mention_all_is_rejected_in_direct_conversations_but_false_is_accepted(): void
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $direct = Conversation::create(['is_group' => false, 'created_by' => $creator->id]);
        $direct->participants()->attach([$creator->id, $member->id]);

        $this->actingAs($creator)->postJson('/api/conversations/'.$direct->id.'/messages', [
            'content' => 'Hola @todos',
            'mention_all' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('mention_all');
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);

        $this->actingAs($creator)->postJson('/api/conversations/'.$direct->id.'/messages', [
            'content' => 'Hola @todos',
            'mention_all' => false,
        ])->assertCreated()
            ->assertJsonPath('mention_all', false)
            ->assertJsonPath('mentions', []);
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseCount('message_mentions', 0);
    }

    public function test_mention_all_requires_complete_lowercase_todos_token_and_rejects_sticker(): void
    {
        [$group, $creator, $member, $otherMember, $outsider] = $this->makeGroup();

        $invalidContents = [
            'Hola a todos',
            '@todos2',
            'Hola @todostenis',
            'correo@todos',
            '@Todos',
            '@TODOS',
            '@@todos',
            '@todos_',
        ];
        foreach ($invalidContents as $content) {
            $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
                'content' => $content,
                'mention_all' => true,
            ])->assertUnprocessable()->assertJsonValidationErrors('mention_all');
        }

        // Un sticker no tiene texto y nunca puede llevar mention_all.
        $sticker = Sticker::create([
            'user_id' => $creator->id,
            'storage_key' => 'stickers/mention-all-test.png',
            'mime_type' => 'image/png',
            'size_bytes' => 10,
            'width' => 1,
            'height' => 1,
            'is_favorite' => false,
        ]);
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $sticker->id,
            'mention_all' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('mention_all');

        // Validaciones explícitas previas se conservan junto con mention_all.
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => '@todos',
            'mentions' => [$creator->id],
            'mention_all' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => '@todos',
            'mentions' => [$outsider->id],
            'mention_all' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('mentions');

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
        $this->assertNotNull($member->id);
        $this->assertNotNull($otherMember->id);
    }

    public function test_mention_all_accepts_todos_token_at_valid_boundaries(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        $validContents = ['@todos', 'Hola @todos', 'Aviso @todos, revisen', '(@todos)', "@todos\trevisen"];

        foreach ($validContents as $index => $content) {
            $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
                'content' => $content,
                'mention_all' => true,
            ])->assertCreated()->assertJsonPath('mention_all', true);
        }

        $this->assertDatabaseCount('messages', count($validContents));
        $this->assertDatabaseCount('message_mentions', count($validContents) * 2);
        $this->assertNotNull($member->id);
        $this->assertNotNull($otherMember->id);
    }

    public function test_mention_all_multipart_normalization_attachment_and_view_once(): void
    {
        Storage::fake('local');
        [$group, $creator, $member, $otherMember] = $this->makeGroup();

        // Valores no booleanos/no exactos en multipart → 422 en mention_all sin crear nada.
        foreach (['quizá', 'yes', 'on'] as $invalidValue) {
            $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
                'caption' => 'Adjunto @todos',
                'mention_all' => $invalidValue,
                'attachment' => UploadedFile::fake()->createWithContent('nota.txt', 'texto adjunto'),
            ])->assertUnprocessable()->assertJsonValidationErrors('mention_all');
        }
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);

        // También en JSON valores no válidos responden 422 en mention_all.
        foreach (['quizá', 'yes', 'on'] as $invalidValue) {
            $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
                'content' => '@todos',
                'mention_all' => $invalidValue,
            ])->assertUnprocessable()->assertJsonValidationErrors('mention_all');
        }

        // Multipart con "true" y adjunto/caption que contiene @todos.
        $multipart = $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'caption' => 'Adjunto @todos',
            'mention_all' => 'true',
            'attachment' => UploadedFile::fake()->createWithContent('nota.txt', 'texto adjunto'),
        ])->assertCreated()
            ->assertJsonPath('mention_all', true);
        $multipartId = $multipart->json('id');
        $expected = [
            ['id' => $member->id, 'name' => $member->name],
            ['id' => $otherMember->id, 'name' => $otherMember->name],
        ];
        $this->assertSame($expected, $multipart->json('mentions'));
        $this->assertDatabaseHas('message_attachments', ['message_id' => $multipartId]);

        // Multipart con "1" también se normaliza a true.
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'caption' => 'Uno @todos',
            'mention_all' => '1',
            'attachment' => UploadedFile::fake()->createWithContent('otra.txt', 'otro adjunto'),
        ])->assertCreated()->assertJsonPath('mention_all', true);

        // view_once con texto @todos: acepta, oculta content y conserva mention_all/mentions.
        $viewOnce = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => '@todos secreto',
            'view_once' => true,
            'mention_all' => true,
        ])->assertCreated()
            ->assertJsonPath('content', '')
            ->assertJsonPath('mention_all', true)
            ->assertJsonPath('view_once', true);
        $viewOnceId = $viewOnce->json('id');
        $this->assertSame($expected, $viewOnce->json('mentions'));
        $stored = Message::findOrFail($viewOnceId);
        $this->assertSame('@todos secreto', $stored->content);
        $this->assertTrue($stored->view_once);
        $this->assertTrue($stored->mention_all);

        $history = collect($this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages')
            ->assertOk()
            ->json())->keyBy('id');
        $this->assertSame('', $history[$viewOnceId]['content']);
        $this->assertTrue($history[$viewOnceId]['mention_all']);
        $this->assertSame($expected, $history[$viewOnceId]['mentions']);
    }

    public function test_mention_all_rejects_archived_group_non_member_and_unauthenticated(): void
    {
        [$group, $creator, , , $outsider] = $this->makeGroup();
        $payload = ['content' => '@todos', 'mention_all' => true];

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/conversations/'.$group->id.'/messages', $payload)->assertUnauthorized();

        $this->actingAs($outsider)->postJson('/api/conversations/'.$group->id.'/messages', $payload)->assertForbidden();

        $group->update(['archived_at' => now()]);
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', $payload)->assertForbidden();

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
    }

    public function test_mention_all_is_serialized_in_rest_history_latest_pinned_and_pagination(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        $old = Message::create([
            'conversation_id' => $group->id, 'user_id' => $creator->id, 'content' => 'Antiguo sin mención global',
        ]);

        $sent = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Aviso @todos',
            'mention_all' => true,
        ])->assertCreated()->assertJsonPath('mention_all', true);
        $messageId = $sent->json('id');
        $expected = [
            ['id' => $member->id, 'name' => $member->name],
            ['id' => $otherMember->id, 'name' => $otherMember->name],
        ];
        $this->assertSame($expected, $sent->json('mentions'));
        $this->assertSame(['id', 'name'], array_keys($sent->json('mentions')[0]));

        // Historial completo y página anterior por cursor: ambos incluyen mention_all booleano.
        $history = collect($this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages')
            ->assertOk()
            ->json())->keyBy('id');
        $this->assertTrue($history[$messageId]['mention_all']);
        $this->assertFalse($history[$old->id]['mention_all']);
        $this->assertSame($expected, $history[$messageId]['mentions']);

        $olderPage = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$messageId)
            ->assertOk()
            ->json();
        $older = collect($olderPage)->firstWhere('id', $old->id);
        $this->assertFalse($older['mention_all']);

        // latest_message en el listado de conversaciones.
        $conversations = $this->actingAs($member)->getJson('/api/conversations')->assertOk()->json();
        $conversation = collect($conversations)->firstWhere('id', $group->id);
        $this->assertTrue($conversation['latest_message']['mention_all']);
        $this->assertSame($expected, $conversation['latest_message']['mentions']);
        $this->assertNull($conversation['pinned_message']);

        // pinned_message usa la misma serialización.
        $pinned = $this->actingAs($creator)->putJson('/api/conversations/'.$group->id.'/pin', [
            'message_id' => $messageId,
        ])->assertOk();
        $this->assertTrue($pinned->json('pinned.mention_all'));
        $this->assertSame($expected, $pinned->json('pinned.mentions'));
        $afterPin = $this->actingAs($member)->getJson('/api/conversations')->assertOk()->json();
        $conversationAfterPin = collect($afterPin)->firstWhere('id', $group->id);
        $this->assertTrue($conversationAfterPin['pinned_message']['mention_all']);
        $this->assertSame($expected, $conversationAfterPin['pinned_message']['mentions']);

        // Sin PII en menciones ni en el payload.
        $encoded = json_encode([$sent->json(), $history, $conversations, $afterPin]);
        foreach ([$member->email, (string) $member->phone, $otherMember->email, (string) $otherMember->phone] as $forbidden) {
            if ($forbidden === '') {
                continue;
            }
            $this->assertStringNotContainsString($forbidden, $encoded);
        }
    }

    public function test_mention_all_events_include_expanded_mentions_and_skip_author(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        Event::fake([MessageSent::class, NewMessageNotification::class]);

        // Autor no creador: la expansión incluye al creador y al otro miembro.
        $response = $this->actingAs($member)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => '@todos aviso',
            'mention_all' => true,
        ])->assertCreated();
        $messageId = $response->json('id');
        $expected = [
            ['id' => $creator->id, 'name' => $creator->name],
            ['id' => $otherMember->id, 'name' => $otherMember->name],
        ];

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($messageId, $expected) {
            $payload = $event->broadcastWith()['message'];

            return $event->broadcastAs() === 'message.sent'
                && $payload['id'] === $messageId
                && $payload['mention_all'] === true
                && $payload['mentions'] === $expected;
        });

        foreach ([$creator, $otherMember] as $recipient) {
            Event::assertDispatched(NewMessageNotification::class, function (NewMessageNotification $event) use ($messageId, $recipient, $expected) {
                $payload = $event->broadcastWith()['message'];

                return $event->recipientId === $recipient->id
                    && $event->broadcastAs() === 'message.new'
                    && $payload['id'] === $messageId
                    && $payload['mention_all'] === true
                    && $payload['mentions'] === $expected;
            });
        }
        Event::assertNotDispatched(NewMessageNotification::class, fn (NewMessageNotification $event) => $event->recipientId === $member->id);
        Event::assertDispatchedTimes(NewMessageNotification::class, 2);
    }

    public function test_failure_while_saving_expanded_mentions_rolls_back_mention_all_message(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('El trigger de prueba usa sintaxis SQLite.');
        }

        [$group, $creator] = $this->makeGroup();
        DB::statement("CREATE TRIGGER message_mentions_fail BEFORE INSERT ON message_mentions BEGIN SELECT RAISE(ABORT, 'forced'); END");

        try {
            $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
                'content' => '@todos',
                'mention_all' => true,
            ])->assertStatus(500)->assertJson(['message' => 'No se pudo guardar el mensaje.']);
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS message_mentions_fail');
        }

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_mentions', 0);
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
