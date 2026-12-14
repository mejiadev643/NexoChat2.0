<?php

namespace Tests\Feature;

use App\Events\MessageReactionsUpdated;
use App\Events\MessageSent;
use App\Events\NewMessageNotification;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessageReactionsAndAudioTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_reactions_migration_is_reversible(): void
    {
        Schema::dropIfExists('message_reactions');
        $migration = require database_path('migrations/2026_12_11_000001_create_message_reactions_table.php');
        $migration->up();

        foreach (['id', 'message_id', 'user_id', 'emoji', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('message_reactions', $column), $column);
        }

        $migration->down();
        $this->assertFalse(Schema::hasTable('message_reactions'));

        // Restaura el esquema para el resto de la suite.
        $migration->up();
        $this->assertTrue(Schema::hasTable('message_reactions'));
    }

    public function test_message_reactions_unique_pair_and_cascade_deletes(): void
    {
        // El dueño de la conversación no puede eliminarse por la FK de conversations;
        // el usuario que reacciona es independiente para comprobar el cascade de la reacción.
        $owner = User::factory()->create();
        $reactor = User::factory()->create();
        $conversation = Conversation::create(['created_by' => $owner->id]);
        $conversation->participants()->attach([$owner->id, $reactor->id]);
        $message = Message::create(['conversation_id' => $conversation->id, 'user_id' => $owner->id, 'content' => 'Hola']);

        MessageReaction::create(['message_id' => $message->id, 'user_id' => $reactor->id, 'emoji' => '👍']);
        // reactionFor expone la reacción propia sin serializar identidades.
        $this->assertSame('👍', $message->reactionFor($reactor->id)?->emoji);
        $this->assertNull($message->reactionFor($owner->id));
        try {
            DB::table('message_reactions')->insert([
                'message_id' => $message->id, 'user_id' => $reactor->id, 'emoji' => '❤️', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->fail('El índice único message_id/user_id debía impedir el duplicado.');
        } catch (QueryException) {
            $this->assertSame(1, MessageReaction::count());
        }

        $message->delete();
        $this->assertSame(0, MessageReaction::count());

        $otherMessage = Message::create(['conversation_id' => $conversation->id, 'user_id' => $owner->id, 'content' => 'Otra']);
        MessageReaction::create(['message_id' => $otherMessage->id, 'user_id' => $reactor->id, 'emoji' => '😂']);
        $reactor->delete();
        $this->assertSame(0, MessageReaction::count());
    }

    public function test_reaction_can_be_created_replaced_kept_and_removed_idempotently(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);

        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '👍'])
            ->assertOk()
            ->assertExactJson([
                'message_id' => $message->id,
                'reactions' => [['emoji' => '👍', 'count' => 1, 'reacted_by_me' => true]],
            ]);
        $this->assertDatabaseHas('message_reactions', ['message_id' => $message->id, 'user_id' => $member->id, 'emoji' => '👍']);

        // Reemplazo: sigue habiendo una sola fila para el mismo usuario.
        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '❤️'])
            ->assertOk()
            ->assertExactJson([
                'message_id' => $message->id,
                'reactions' => [['emoji' => '❤️', 'count' => 1, 'reacted_by_me' => true]],
            ]);
        $this->assertSame(1, MessageReaction::where('message_id', $message->id)->where('user_id', $member->id)->count());

        // Repetir el mismo emoji es idempotente.
        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '❤️'])
            ->assertOk()->assertJsonCount(1, 'reactions');

        $this->actingAs($member)->deleteJson('/api/messages/'.$message->id.'/reaction')
            ->assertOk()
            ->assertExactJson(['message_id' => $message->id, 'reactions' => []]);
        $this->assertSame(0, MessageReaction::count());

        // DELETE repetido también responde 200 y no falla por falta de emoji.
        $this->actingAs($member)->deleteJson('/api/messages/'.$message->id.'/reaction')
            ->assertOk()
            ->assertExactJson(['message_id' => $message->id, 'reactions' => []]);
    }

    public function test_reaction_rate_limit_accepts_sixty_requests_and_rejects_the_sixty_first(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);
        $url = '/api/messages/'.$message->id.'/reaction';

        // El limitador nombrado usa el cache array de la suite; se vacía para aislar.
        Cache::flush();
        Event::fake([MessageReactionsUpdated::class]);

        // 59 peticiones alternando PUT y DELETE consumen el contador compartido;
        // la 60 es un PUT que deja el estado persistido. Todas deben aceptarse.
        for ($i = 1; $i <= 59; $i++) {
            $i % 2 === 1
                ? $this->actingAs($member)->putJson($url, ['emoji' => '👍'])->assertOk()
                : $this->actingAs($member)->deleteJson($url)->assertOk();
        }
        $this->actingAs($member)->putJson($url, ['emoji' => '👍'])->assertOk();

        // La petición 61 responde 429 con { message } y no crea ni modifica filas.
        $this->actingAs($member)->putJson($url, ['emoji' => '❤️'])
            ->assertStatus(429)
            ->assertJsonStructure(['message']);

        $this->assertDatabaseCount('message_reactions', 1);
        $this->assertDatabaseHas('message_reactions', [
            'message_id' => $message->id, 'user_id' => $member->id, 'emoji' => '👍',
        ]);
    }

    public function test_reaction_rate_limit_is_counted_per_user(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        $message = $this->message($group, $creator);
        $url = '/api/messages/'.$message->id.'/reaction';

        Cache::flush();
        Event::fake([MessageReactionsUpdated::class]);

        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($member)->putJson($url, ['emoji' => '👍'])->assertOk();
        }
        $this->actingAs($member)->putJson($url, ['emoji' => '❤️'])->assertStatus(429);

        // Otro usuario, desde la misma IP, conserva su propio contador desde cero.
        $this->actingAs($otherMember)->putJson($url, ['emoji' => '😂'])->assertOk();

        $this->assertDatabaseHas('message_reactions', ['user_id' => $member->id, 'emoji' => '👍']);
        $this->assertDatabaseHas('message_reactions', ['user_id' => $otherMember->id, 'emoji' => '😂']);
        $this->assertDatabaseCount('message_reactions', 2);
    }

    public function test_two_simultaneous_upserts_keep_a_single_row_and_both_succeed(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);

        // Simulación de dos upserts concurrentes sobre el mismo par: cada uno
        // corre en su transacción y ambos deben confirmar sin violar el índice.
        $upsert = function (string $emoji) use ($message, $member): bool {
            return DB::transaction(function () use ($message, $member, $emoji) {
                $now = now();
                MessageReaction::upsert([[
                    'message_id' => $message->id,
                    'user_id' => $member->id,
                    'emoji' => $emoji,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]], ['message_id', 'user_id'], ['emoji', 'updated_at']);

                return true;
            });
        };

        $this->assertTrue($upsert('😮'));
        $this->assertTrue($upsert('🙏'));
        $this->assertSame(1, MessageReaction::where('message_id', $message->id)->where('user_id', $member->id)->count());
        $this->assertDatabaseHas('message_reactions', ['message_id' => $message->id, 'user_id' => $member->id, 'emoji' => '🙏']);

        // Dos PUT de la API sobre el mismo par también responden 200 sin duplicar.
        Event::fake([MessageReactionsUpdated::class]);
        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '😂'])->assertOk();
        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '❤️'])->assertOk();
        $this->assertSame(1, MessageReaction::where('message_id', $message->id)->where('user_id', $member->id)->count());
    }

    public function test_quick_emojis_keep_working_and_free_emoji_is_accepted(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);

        // Los seis rápidos siguen siendo válidos y mantienen su orden.
        foreach (['👍', '❤️', '😂', '😮', '😢', '🙏'] as $emoji) {
            $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => $emoji])
                ->assertOk()->assertJsonPath('reactions.0.emoji', $emoji);
        }

        // Emojis fuera del set fijo: simple, con ZWJ, con tono y símbolo.
        foreach (['😀', '👨‍👩‍👧', '👍🏽', '🔥', '❤', '🚀'] as $free) {
            $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => $free])
                ->assertOk()
                ->assertExactJson([
                    'message_id' => $message->id,
                    'reactions' => [['emoji' => $free, 'count' => 1, 'reacted_by_me' => true]],
                ]);
            $this->assertDatabaseHas('message_reactions', [
                'message_id' => $message->id, 'user_id' => $member->id, 'emoji' => $free,
            ]);
        }
        $this->assertSame(1, MessageReaction::count());
    }

    public function test_free_emoji_with_zwj_and_skin_tone_is_serialized_in_rest_and_event(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        $message = $this->message($group, $creator);
        Event::fake([MessageReactionsUpdated::class]);

        // ZWJ (👨‍👩‍👧) y tono de piel (👍🏽) se guardan sin normalizar.
        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '👨‍👩‍👧'])->assertOk();
        $this->assertDatabaseHas('message_reactions', [
            'message_id' => $message->id, 'user_id' => $member->id, 'emoji' => '👨‍👩‍👧',
        ]);

        Event::assertDispatched(MessageReactionsUpdated::class, function (MessageReactionsUpdated $event) use ($group, $message, $member) {
            return $event->broadcastAs() === 'message.reaction'
                && $event->broadcastOn()->name === 'private-conversation.'.$group->id
                && $event->broadcastWith() === [
                    'conversation_id' => $group->id,
                    'message_id' => $message->id,
                    'user_id' => $member->id,
                    'emoji' => '👨‍👩‍👧',
                    'reactions' => [['emoji' => '👨‍👩‍👧', 'count' => 1]],
                ]
                && !str_contains(json_encode($event->broadcastWith()), 'reacted_by_me');
        });

        $this->actingAs($otherMember)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '👍🏽'])
            ->assertOk()
            // Fuera del set rápido: desempate por punto de código (👍🏽 U+1F44D < 👨 U+1F468).
            ->assertJsonPath('reactions.0.emoji', '👍🏽')
            ->assertJsonPath('reactions.0.reacted_by_me', true)
            ->assertJsonPath('reactions.1.emoji', '👨‍👩‍👧');

        // El listado REST expone el emoji libre con la misma forma {emoji,count,reacted_by_me}.
        $list = $this->actingAs($member)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk()->json();
        $payload = collect($list)->firstWhere('id', $message->id);
        $this->assertSame([
            ['emoji' => '👍🏽', 'count' => 1, 'reacted_by_me' => false],
            ['emoji' => '👨‍👩‍👧', 'count' => 1, 'reacted_by_me' => true],
        ], $payload['reactions']);
        foreach ($payload['reactions'] as $reaction) {
            $this->assertSame(['emoji', 'count', 'reacted_by_me'], array_keys($reaction));
        }
    }

    public function test_free_emoji_and_quick_emoji_replace_each_other_on_the_same_row(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);
        $url = '/api/messages/'.$message->id.'/reaction';

        // Libre → rápido.
        $this->actingAs($member)->putJson($url, ['emoji' => '🚀'])->assertOk()
            ->assertJsonPath('reactions.0.emoji', '🚀');
        $this->actingAs($member)->putJson($url, ['emoji' => '❤️'])->assertOk()
            ->assertExactJson([
                'message_id' => $message->id,
                'reactions' => [['emoji' => '❤️', 'count' => 1, 'reacted_by_me' => true]],
            ]);
        $this->assertSame(1, MessageReaction::count());

        // Rápido → libre (con tono) y repetir es idempotente.
        $this->actingAs($member)->putJson($url, ['emoji' => '🎉'])->assertOk()
            ->assertJsonPath('reactions.0.emoji', '🎉');
        $this->actingAs($member)->putJson($url, ['emoji' => '🎉'])->assertOk()
            ->assertJsonCount(1, 'reactions');
        $this->assertSame(1, MessageReaction::count());
        $this->assertDatabaseHas('message_reactions', [
            'message_id' => $message->id, 'user_id' => $member->id, 'emoji' => '🎉',
        ]);

        // Quitar sigue siendo idempotente con emojis libres.
        $this->actingAs($member)->deleteJson($url)->assertOk()
            ->assertExactJson(['message_id' => $message->id, 'reactions' => []]);
        $this->actingAs($member)->deleteJson($url)->assertOk();
        $this->assertSame(0, MessageReaction::count());
    }

    public function test_invalid_reactions_return_422_without_mutating_the_previous_one(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);
        $url = '/api/messages/'.$message->id.'/reaction';

        $this->actingAs($member)->putJson($url, ['emoji' => '😀'])->assertOk();

        // Texto, letras, espacios, marcado, dígitos, exceso de bytes/puntos de
        // código y selectores sueltos: todos 422 con errors.emoji.
        $invalid = ['', 'ok', 'a', ' ', '><', '<b>', '1', str_repeat('😀', 10), "\u{FE0F}", "\u{200D}"];
        foreach ($invalid as $emoji) {
            $this->actingAs($member)->putJson($url, ['emoji' => $emoji])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('emoji')
                ->assertJsonStructure(['message', 'errors' => ['emoji']]);
        }

        // Sin campo, como array o con otro tipo: también 422.
        $this->actingAs($member)->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('emoji');
        $this->actingAs($member)->putJson($url, ['emoji' => ['😀']])->assertUnprocessable()->assertJsonValidationErrors('emoji');
        $this->actingAs($member)->putJson($url, ['emoji' => null])->assertUnprocessable()->assertJsonValidationErrors('emoji');

        // Sin mutación parcial: la última reacción válida sigue siendo 😀.
        $this->assertDatabaseHas('message_reactions', [
            'message_id' => $message->id, 'user_id' => $member->id, 'emoji' => '😀',
        ]);
        $this->assertSame(1, MessageReaction::count());
    }

    public function test_reaction_order_puts_quick_set_first_then_count_desc_and_code_point(): void
    {
        [$group, $creator] = $this->makeGroup();
        $message = $this->message($group, $creator);

        $reactors = User::factory()->count(9)->create();
        foreach ($reactors as $reactor) {
            $group->participants()->attach($reactor->id, ['role' => 'member']);
        }

        // 🚀×3, 🎉×2, 🔥×2, 👍×1 y 🙏×1. Se espera: rápidos primero y luego
        // count descendente con desempate por punto de código
        // (🎉 U+1F389 < 🔥 U+1F525).
        $assignment = ['🚀', '🚀', '🚀', '🎉', '🎉', '🔥', '🔥', '👍', '🙏'];
        foreach ($assignment as $index => $emoji) {
            MessageReaction::create([
                'message_id' => $message->id,
                'user_id' => $reactors[$index]->id,
                'emoji' => $emoji,
            ]);
        }

        $list = $this->actingAs($reactors[7])->getJson('/api/conversations/'.$group->id.'/messages')->assertOk()->json();
        $payload = collect($list)->firstWhere('id', $message->id);

        $this->assertSame(['👍', '🙏', '🚀', '🎉', '🔥'], array_column($payload['reactions'], 'emoji'));
        $this->assertSame([1, 1, 3, 2, 2], array_column($payload['reactions'], 'count'));
        // reacted_by_me sólo en la reacción propia: 👍 del reactor 7.
        $this->assertSame([true, false, false, false, false], array_column($payload['reactions'], 'reacted_by_me'));

        // El orden es estable entre peticiones consecutivas.
        $again = $this->actingAs($reactors[8])->getJson('/api/conversations/'.$group->id.'/messages')->assertOk()->json();
        $this->assertSame(['👍', '🙏', '🚀', '🎉', '🔥'], array_column(collect($again)->firstWhere('id', $message->id)['reactions'], 'emoji'));
    }

    public function test_reaction_authorization_is_checked_in_the_specified_order(): void
    {
        [$group, $creator, $member, $otherMember, $outsider] = $this->makeGroup();
        $message = $this->message($group, $creator);
        $url = '/api/messages/'.$message->id.'/reaction';

        $this->app['auth']->forgetGuards();
        $this->putJson($url, ['emoji' => '👍'])->assertUnauthorized();
        $this->deleteJson($url)->assertUnauthorized();

        $this->actingAs($outsider)->putJson($url, ['emoji' => '👍'])->assertForbidden();
        $this->actingAs($outsider)->deleteJson($url)->assertForbidden();
        $this->assertDatabaseCount('message_reactions', 0);

        $missing = $this->actingAs($member)->putJson('/api/messages/99999999/reaction', ['emoji' => '👍']);
        $missing->assertNotFound()->assertExactJson(['message' => 'Mensaje no encontrado.']);

        // Mensaje oculto para el solicitante: 404 indistinguible del inexistente.
        $message->deletedByUsers()->attach($member->id);
        $hidden = $this->actingAs($member)->putJson($url, ['emoji' => '👍']);
        $hidden->assertNotFound()->assertExactJson(['message' => 'Mensaje no encontrado.']);
        $this->assertSame($missing->json(), $hidden->json());
        $this->assertDatabaseCount('message_reactions', 0);

        // El creador sí lo ve y puede reaccionar.
        $this->actingAs($creator)->putJson($url, ['emoji' => '👍'])->assertOk();
        $this->assertDatabaseCount('message_reactions', 1);
    }

    public function test_archived_group_blocks_reactions_but_keeps_existing_ones(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);
        $this->actingAs($creator)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '❤️'])->assertOk();

        $group->update(['archived_at' => now()]);

        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '👍'])->assertForbidden();
        $this->actingAs($creator)->deleteJson('/api/messages/'.$message->id.'/reaction')->assertForbidden();

        $this->assertDatabaseHas('message_reactions', [
            'message_id' => $message->id, 'user_id' => $creator->id, 'emoji' => '❤️',
        ]);
        $this->assertSame(1, MessageReaction::count());
    }

    public function test_reaction_event_is_private_and_has_exact_payload_after_commit(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        $message = $this->message($group, $creator);
        Event::fake([MessageReactionsUpdated::class]);

        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '👍'])->assertOk();
        Event::assertDispatched(MessageReactionsUpdated::class, function (MessageReactionsUpdated $event) use ($group, $message, $member) {
            return $event->broadcastOn()->name === 'private-conversation.'.$group->id
                && $event->broadcastAs() === 'message.reaction'
                && $event->broadcastWith() === [
                    'conversation_id' => $group->id,
                    'message_id' => $message->id,
                    'user_id' => $member->id,
                    'emoji' => '👍',
                    'reactions' => [['emoji' => '👍', 'count' => 1]],
                ]
                && !str_contains(json_encode($event->broadcastWith()), 'reacted_by_me');
        });

        $this->actingAs($otherMember)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '❤️'])->assertOk();
        Event::assertDispatched(MessageReactionsUpdated::class, function (MessageReactionsUpdated $event) use ($group, $message, $otherMember) {
            return $event->broadcastWith() === [
                'conversation_id' => $group->id,
                'message_id' => $message->id,
                'user_id' => $otherMember->id,
                'emoji' => '❤️',
                'reactions' => [['emoji' => '👍', 'count' => 1], ['emoji' => '❤️', 'count' => 1]],
            ];
        });

        $this->actingAs($member)->deleteJson('/api/messages/'.$message->id.'/reaction')->assertOk();
        Event::assertDispatched(MessageReactionsUpdated::class, function (MessageReactionsUpdated $event) use ($group, $message, $member) {
            return $event->broadcastWith() === [
                'conversation_id' => $group->id,
                'message_id' => $message->id,
                'user_id' => $member->id,
                'emoji' => null,
                'reactions' => [['emoji' => '❤️', 'count' => 1]],
            ];
        });

        // Reaccionar no genera notificación de mensaje nuevo ni toca la lectura.
        Event::assertNotDispatched(NewMessageNotification::class);
    }

    public function test_reaction_event_is_not_dispatched_when_the_transaction_rolls_back(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);
        DB::statement("CREATE TRIGGER message_reactions_fail BEFORE INSERT ON message_reactions BEGIN SELECT RAISE(ABORT, 'forced'); END");
        Event::fake([MessageReactionsUpdated::class]);

        try {
            $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '👍'])
                ->assertStatus(500)
                ->assertJson(['message' => 'No se pudo guardar la reacción.']);
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS message_reactions_fail');
        }

        $this->assertDatabaseCount('message_reactions', 0);
        Event::assertNotDispatched(MessageReactionsUpdated::class);
    }

    public function test_broadcast_failure_keeps_the_persisted_state_and_responds_200(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);

        // Driver nulo para no abrir conexiones reales y listener que simula el
        // fallo del broadcast: el estado ya está persistido y la API no debe romper.
        config(['broadcasting.default' => 'null']);
        Log::spy();
        Event::listen(MessageReactionsUpdated::class, function (): void {
            throw new \RuntimeException('fallo simulado de broadcasting');
        });

        $this->actingAs($member)->putJson('/api/messages/'.$message->id.'/reaction', ['emoji' => '👍'])
            ->assertOk()
            ->assertExactJson([
                'message_id' => $message->id,
                'reactions' => [['emoji' => '👍', 'count' => 1, 'reacted_by_me' => true]],
            ]);

        $this->assertDatabaseHas('message_reactions', [
            'message_id' => $message->id, 'user_id' => $member->id, 'emoji' => '👍',
        ]);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_messages_and_latest_message_expose_ordered_reactions_without_identities(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator);
        MessageReaction::create(['message_id' => $message->id, 'user_id' => $creator->id, 'emoji' => '😢']);
        MessageReaction::create(['message_id' => $message->id, 'user_id' => $member->id, 'emoji' => '👍']);

        $list = $this->actingAs($member)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk()->json();
        $payload = collect($list)->firstWhere('id', $message->id);
        $this->assertSame([
            ['emoji' => '👍', 'count' => 1, 'reacted_by_me' => true],
            ['emoji' => '😢', 'count' => 1, 'reacted_by_me' => false],
        ], $payload['reactions']);

        $latest = $this->actingAs($creator)->getJson('/api/conversations')->assertOk()->json();
        $conversation = collect($latest)->firstWhere('id', $group->id);
        $this->assertSame([
            ['emoji' => '👍', 'count' => 1, 'reacted_by_me' => false],
            ['emoji' => '😢', 'count' => 1, 'reacted_by_me' => true],
        ], $conversation['latest_message']['reactions']);

        foreach ($payload['reactions'] as $reaction) {
            $this->assertSame(['emoji', 'count', 'reacted_by_me'], array_keys($reaction));
        }
        $encoded = json_encode([$payload, $latest]);
        foreach (['email', 'phone', 'storage_key', 'file_path', $creator->email, $creator->phone ?? ''] as $forbidden) {
            $this->assertStringNotContainsString((string) $forbidden, $encoded);
        }
        $this->assertStringNotContainsString('user_id', json_encode($payload['reactions']));
    }

    public function test_send_response_and_message_sent_event_include_empty_reactions(): void
    {
        [$group, $creator] = $this->makeGroup();
        Event::fake([MessageSent::class]);

        $response = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', ['content' => 'Hola'])
            ->assertCreated()
            ->assertJsonPath('reactions', []);
        $messageId = $response->json('id');

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($messageId) {
            return $event->broadcastWith()['message']['id'] === $messageId
                && $event->broadcastWith()['message']['reactions'] === [];
        });
        $this->assertDatabaseCount('message_reactions', 0);
    }

    public function test_new_message_notification_includes_empty_reactions_and_skips_the_sender(): void
    {
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        Event::fake([MessageSent::class, NewMessageNotification::class]);

        $response = $this->actingAs($creator)
            ->postJson('/api/conversations/'.$group->id.'/messages', ['content' => 'Mensaje nuevo'])
            ->assertCreated();
        $messageId = $response->json('id');

        // Cada destinatario recibe message.new en su canal privado con reactions vacío.
        foreach ([$member, $otherMember] as $recipient) {
            Event::assertDispatched(NewMessageNotification::class, function (NewMessageNotification $event) use ($messageId, $recipient) {
                $payload = $event->broadcastWith();

                return $event->recipientId === $recipient->id
                    && $event->broadcastOn()->name === 'private-user.'.$recipient->id
                    && $event->broadcastAs() === 'message.new'
                    && $payload['message']['id'] === $messageId
                    && $payload['message']['reactions'] === [];
            });
        }

        // Sólo los otros dos miembros: el emisor no recibe message.new.
        Event::assertDispatchedTimes(NewMessageNotification::class, 2);
        Event::assertNotDispatched(NewMessageNotification::class, fn (NewMessageNotification $event) => $event->recipientId === $creator->id);
    }

    public function test_reaction_loading_does_not_grow_queries_with_the_page(): void
    {
        [$group, $creator] = $this->makeGroup();
        foreach (range(1, 5) as $index) {
            $message = $this->message($group, $creator, 'Mensaje '.$index);
            MessageReaction::create(['message_id' => $message->id, 'user_id' => $creator->id, 'emoji' => '👍']);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($creator)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk()->assertJsonCount(5);
        $small = count(DB::getQueryLog());

        foreach (range(6, 30) as $index) {
            $message = $this->message($group, $creator, 'Mensaje '.$index);
            MessageReaction::create(['message_id' => $message->id, 'user_id' => $creator->id, 'emoji' => '❤️']);
        }
        DB::flushQueryLog();
        $this->actingAs($creator)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk()->assertJsonCount(30);
        $large = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Si hubiera una consulta por mensaje, la diferencia sería de 25.
        $this->assertLessThanOrEqual($small + 2, $large, "Consultas con 5 mensajes: {$small}; con 30: {$large}");
    }

    public function test_webm_audio_is_detected_as_audio_and_downloads_with_private_headers(): void
    {
        Storage::fake('local');
        [$group, $creator, $member, $otherMember, $outsider] = $this->makeGroup();

        $response = $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'caption' => 'Nota de voz',
            'attachment' => UploadedFile::fake()->createWithContent('nota-de-voz.webm', $this->webmWithTrackType(2)),
        ])->assertCreated()
            ->assertJsonPath('type', 'audio')
            ->assertJsonPath('attachment.mime_type', 'audio/webm')
            ->assertJsonMissingPath('attachment.storage_key');
        $messageId = $response->json('id');
        $this->assertDatabaseHas('message_attachments', ['message_id' => $messageId, 'mime_type' => 'audio/webm']);

        $this->actingAs($member)->get('/api/messages/'.$messageId.'/attachment')
            ->assertOk()
            ->assertHeader('content-type', 'audio/webm')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertHeader('cache-control', 'no-store, private');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/messages/'.$messageId.'/attachment')->assertUnauthorized();
        $this->actingAs($outsider)->getJson('/api/messages/'.$messageId.'/attachment')->assertForbidden();

        // Un grupo archivado sigue permitiendo la descarga a sus miembros.
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/archive')->assertOk();
        $this->actingAs($member)->get('/api/messages/'.$messageId.'/attachment')->assertOk();
    }

    public function test_webm_video_stays_video_even_if_the_client_declares_audio(): void
    {
        Storage::fake('local');
        [$group, $creator] = $this->makeGroup();

        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'caption' => 'Vídeo',
            'type' => 'audio',
            'attachment' => UploadedFile::fake()->createWithContent('clip.webm', $this->webmWithTrackType(1)),
        ])->assertCreated()
            ->assertJsonPath('type', 'video')
            ->assertJsonPath('attachment.mime_type', 'video/webm');
    }

    public function test_audio_allowlist_accepts_canonical_mp3_wav_and_rejects_inconsistent_content(): void
    {
        Storage::fake('local');
        [$group, $creator] = $this->makeGroup();

        $wav = $this->wavAudio();

        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'attachment' => UploadedFile::fake()->createWithContent('tono.wav', $wav),
        ])->assertCreated()
            ->assertJsonPath('type', 'audio')
            // finfo suele detectar audio/x-wav; el servidor guarda el canónico audio/wav.
            ->assertJsonPath('attachment.mime_type', 'audio/wav');

        // MP3: cabecera ID3v2.3 seguida de un frame MPEG válido, que finfo
        // reconoce como audio/mpeg (un ID3 sin frame queda como octet-stream).
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'attachment' => UploadedFile::fake()->createWithContent('tema.mp3', $this->mp3Audio()),
        ])->assertCreated()
            ->assertJsonPath('type', 'audio')
            ->assertJsonPath('attachment.mime_type', 'audio/mpeg');

        // MP4 renombrado a .webm: extensión y contenido no coinciden.
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'attachment' => UploadedFile::fake()->createWithContent('falso.webm', "\x00\x00\x00\x18ftypmp42".str_repeat("\x00", 64)),
        ])->assertUnprocessable()->assertJsonValidationErrors('attachment');
        // Texto declarado como .mp3.
        $this->post('/api/conversations/'.$group->id.'/messages', [
            'attachment' => UploadedFile::fake()->createWithContent('falso.mp3', 'esto no es audio'),
        ])->assertUnprocessable()->assertJsonValidationErrors('attachment');

        $this->assertDatabaseCount('messages', 2);
        $this->assertDatabaseCount('message_attachments', 2);
    }

    public function test_ogg_audio_is_accepted_and_stored_as_audio_ogg(): void
    {
        config(['broadcasting.default' => 'null']);
        Storage::fake('local');
        [$group, $creator] = $this->makeGroup();

        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'caption' => 'Nota en Ogg',
            'attachment' => UploadedFile::fake()->createWithContent('nota.ogg', $this->oggVorbisAudio()),
        ])->assertCreated()
            ->assertJsonPath('type', 'audio')
            ->assertJsonPath('attachment.mime_type', 'audio/ogg');

        $this->assertDatabaseHas('message_attachments', ['mime_type' => 'audio/ogg']);
    }

    public function test_audio_size_boundary_accepts_26214400_bytes_and_rejects_26214401_without_orphans(): void
    {
        config(['broadcasting.default' => 'null']);
        Storage::fake('local');
        [$group, $creator] = $this->makeGroup();
        $mp3 = $this->mp3Audio();

        // 25 MiB exactos (26,214,400 bytes): se acepta y conserva el tamaño reportado.
        $exact = UploadedFile::fake()->createWithContent('limite.mp3', $mp3);
        $exact->sizeToReport = 26214400;
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'attachment' => $exact,
        ])->assertCreated()
            ->assertJsonPath('type', 'audio')
            ->assertJsonPath('attachment.mime_type', 'audio/mpeg')
            ->assertJsonPath('attachment.size_bytes', 26214400);

        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseCount('message_attachments', 1);
        $filesAfterSuccess = count(Storage::disk('local')->allFiles());

        // Un byte por encima (26,214,401): 422 de validación, sin huérfanos.
        $tooBig = UploadedFile::fake()->createWithContent('limite.mp3', $mp3);
        $tooBig->sizeToReport = 26214401;
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'attachment' => $tooBig,
        ])->assertUnprocessable()->assertJsonValidationErrors('attachment');

        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseCount('message_attachments', 1);
        $this->assertSame($filesAfterSuccess, count(Storage::disk('local')->allFiles()));
    }

    public function test_json_audio_type_without_attachment_is_rejected_but_ignored_with_attachment(): void
    {
        config(['broadcasting.default' => 'null']);
        Storage::fake('local');
        [$group, $creator] = $this->makeGroup();

        // JSON con type audio y sin archivo: 422 y ninguna fila.
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Audio sin archivo',
            'type' => 'audio',
        ])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->assertDatabaseCount('messages', 0);

        // Con adjunto, el type del cliente se ignora y se deriva del MIME detectado.
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'caption' => 'Audio real',
            'type' => 'text',
            'attachment' => UploadedFile::fake()->createWithContent('tono.wav', $this->wavAudio()),
        ])->assertCreated()
            ->assertJsonPath('type', 'audio')
            ->assertJsonPath('attachment.mime_type', 'audio/wav');
    }

    public function test_text_without_attachment_keeps_text_type(): void
    {
        [$group, $creator] = $this->makeGroup();
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', ['content' => 'Solo texto'])
            ->assertCreated()->assertJsonPath('type', 'text');
    }

    private function makeGroup(): array
    {
        $creator = User::factory()->create(['phone' => '3000000000']);
        $member = User::factory()->create(['phone' => '3000000001']);
        $otherMember = User::factory()->create();
        $outsider = User::factory()->create();
        $group = Conversation::create(['name' => 'Reacciones', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        $group->participants()->attach($member->id, ['role' => 'member']);
        $group->participants()->attach($otherMember->id, ['role' => 'member']);

        return [$group, $creator, $member, $otherMember, $outsider];
    }

    private function message(Conversation $conversation, User $sender, string $content = 'Mensaje'): Message
    {
        return Message::create(['conversation_id' => $conversation->id, 'user_id' => $sender->id, 'content' => $content]);
    }

    /**
     * WAV mínimo válido: RIFF/WAVE con bloque fmt y data vacío.
     */
    private function wavAudio(): string
    {
        return 'RIFF'.pack('V', 36).'WAVE'.'fmt '.pack('V', 16).pack('v', 1).pack('v', 1)
            .pack('V', 8000).pack('V', 16000).pack('v', 2).pack('v', 16).'data'.pack('V', 0);
    }

    /**
     * MP3 mínimo reconocible: cabecera ID3v2.3 y un frame MPEG válido.
     * Un ID3 sin frame se detectaría como application/octet-stream.
     */
    private function mp3Audio(): string
    {
        return "ID3\x03\x00\x00\x00\x00\x00\x00"."\xff\xfb\x90\x64".str_repeat("\x00", 400);
    }

    /**
     * Ogg con paquete de identificación Vorbis en el offset 28, que es lo que
     * usa finfo para distinguir audio/ogg de otros contenedores Ogg.
     */
    private function oggVorbisAudio(): string
    {
        $vorbisHeader = "\x01vorbis".pack('V', 0).chr(2).pack('V', 44100)
            .str_repeat("\x00", 12)."\xb8\x00\x01";

        // 27 bytes de cabecera de página + tabla de segmentos + paquete en el offset 28.
        return 'OggS'."\x00\x02".str_repeat("\x00", 20)."\x01".chr(strlen($vorbisHeader)).$vorbisHeader;
    }

    /**
     * Construye un WebM EBML mínimo con una única pista de audio (2) o vídeo (1).
     */
    private function webmWithTrackType(int $trackType): string
    {
        $docType = $this->ebmlElement(0x4282, 'webm');
        $header = $this->ebmlElement(0x1A45DFA3, $docType);
        $trackEntry = $this->ebmlElement(0xAE, $this->ebmlElement(0x83, chr($trackType)));
        $tracks = $this->ebmlElement(0x1654AE6B, $trackEntry);
        $segment = $this->ebmlElement(0x18538067, $tracks);

        return $header.$segment;
    }

    private function ebmlElement(int $id, string $payload): string
    {
        $idBytes = '';
        while ($id > 0) {
            $idBytes = chr($id & 0xFF).$idBytes;
            $id >>= 8;
        }

        $size = strlen($payload);
        $length = 1;
        while ($length <= 8 && $size >= (1 << (7 * $length)) - 1) {
            $length++;
        }
        $value = $size | (1 << (7 * $length));
        $sizeBytes = '';
        for ($i = $length - 1; $i >= 0; $i--) {
            $sizeBytes .= chr(($value >> (8 * $i)) & 0xFF);
        }

        return $idBytes.$sizeBytes.$payload;
    }
}
