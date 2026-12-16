<?php

namespace Tests\Feature;

use App\Events\MessageRead;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageMention;
use App\Models\MessageReaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Paginación del historial de mensajes con cursores `before_id`/`after_id`,
 * modo `from_unread` y `limit`.
 */
class MessageHistoryPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_without_before_id_returns_latest_page_ascending_and_updates_last_read_at(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $ids = $this->createMessages($group, $creator, 55);
        $mark = now()->subDay()->startOfSecond();
        $group->participants()->updateExistingPivot($member->id, ['last_read_at' => $mark]);

        $page = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages')
            ->assertOk()
            ->assertJsonCount(50)
            ->json();

        $pageIds = array_column($page, 'id');
        $this->assertSame(array_slice($ids, -50), $pageIds);
        $this->assertSame($pageIds, $this->sorted($pageIds));

        $readAt = DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at');
        $this->assertNotNull($readAt);
        $this->assertNotSame($mark->toDateTimeString(), (string) $readAt);
    }

    public function test_before_id_paginates_without_overlaps_or_gaps_in_ascending_order(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $ids = $this->createMessages($group, $creator, 120);

        $first = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages')
            ->assertOk()
            ->assertJsonCount(50)
            ->json();
        $firstIds = array_column($first, 'id');
        $this->assertSame(array_slice($ids, -50), $firstIds);

        $second = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$firstIds[0].'&limit=50')
            ->assertOk()
            ->assertJsonCount(50)
            ->json();
        $secondIds = array_column($second, 'id');
        $this->assertSame(array_slice($ids, -100, 50), $secondIds);
        $this->assertSame($secondIds, $this->sorted($secondIds));
        $this->assertSame([], array_values(array_intersect($firstIds, $secondIds)));

        $third = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$secondIds[0].'&limit=50')
            ->assertOk()
            ->assertJsonCount(20)
            ->json();
        $thirdIds = array_column($third, 'id');
        $this->assertSame(array_slice($ids, 0, 20), $thirdIds);
        $this->assertSame($ids, array_merge($thirdIds, $secondIds, $firstIds));
    }

    public function test_first_page_uses_id_order_so_before_id_history_ignores_retroactive_created_at(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $first = $this->message($group, $creator, 'Mensaje uno');
        $second = $this->message($group, $creator, 'Mensaje dos');
        // Simula metadatos retrógrados: el ID mayor tiene created_at anterior.
        $second->forceFill(['created_at' => now()->subHour()])->save();
        $third = $this->message($group, $creator, 'Mensaje tres');

        $firstPage = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?limit=2')
            ->assertOk()
            ->assertJsonCount(2)
            ->json();
        $this->assertSame([$second->id, $third->id], array_column($firstPage, 'id'));

        // El cursor por ID permite recuperar el mensaje que quedó fuera de la
        // primera página sin omitirlo por su created_at antiguo.
        $older = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$second->id.'&limit=50')
            ->assertOk()
            ->json();
        $this->assertSame([$first->id], array_column($older, 'id'));
    }

    public function test_limit_accepts_exact_50_and_rejects_out_of_range_or_non_integer_values(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $this->createMessages($group, $creator, 55);

        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?limit=50')
            ->assertOk()
            ->assertJsonCount(50);

        foreach (['limit=51', 'limit=0', 'limit=-1', 'limit=abc', 'before_id=abc', 'before_id=0'] as $query) {
            $this->actingAs($member)
                ->getJson('/api/conversations/'.$group->id.'/messages?'.$query)
                ->assertUnprocessable()
                ->assertJsonStructure(['message', 'errors']);
        }
    }

    public function test_before_id_from_another_conversation_missing_or_hidden_returns_not_found(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $visible = $this->createMessages($group, $creator, 3);
        $hidden = $this->message($group, $creator, 'Oculto para el miembro');
        $hidden->deletedByUsers()->attach($member->id);

        $other = Conversation::create(['is_group' => false, 'created_by' => $creator->id]);
        $other->participants()->attach([$creator->id, $member->id]);
        $foreign = $this->message($other, $creator, 'Otra conversación');

        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$foreign->id)
            ->assertNotFound();
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id=99999999')
            ->assertNotFound();
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$hidden->id)
            ->assertNotFound();

        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$visible[2])
            ->assertOk()
            ->assertJsonCount(2);
    }

    public function test_before_id_does_not_update_last_read_at_and_excludes_hidden_messages(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $ids = $this->createMessages($group, $creator, 5);
        $hiddenId = $ids[2];
        Message::findOrFail($hiddenId)->deletedByUsers()->attach($member->id);

        $mark = now()->subDay()->startOfSecond();
        $group->participants()->updateExistingPivot($member->id, ['last_read_at' => $mark]);

        $page = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$ids[4].'&limit=50')
            ->assertOk()
            ->json();

        $this->assertSame([$ids[0], $ids[1], $ids[3]], array_column($page, 'id'));
        $this->assertNotContains($hiddenId, array_column($page, 'id'));

        $readAt = DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at');
        $this->assertSame($mark->toDateTimeString(), (string) $readAt);
    }

    public function test_older_pages_keep_reactions_and_mentions(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $oldest = $this->message($group, $creator, 'Mensaje antiguo');
        MessageReaction::create(['message_id' => $oldest->id, 'user_id' => $member->id, 'emoji' => '👍']);
        MessageMention::create(['message_id' => $oldest->id, 'user_id' => $member->id]);
        $newest = $this->message($group, $creator, 'Mensaje reciente');

        $page = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$newest->id)
            ->assertOk()
            ->json();

        $payload = collect($page)->firstWhere('id', $oldest->id);
        $this->assertNotNull($payload);
        $this->assertSame([
            ['emoji' => '👍', 'count' => 1, 'reacted_by_me' => true],
        ], $payload['reactions']);
        $this->assertSame([
            ['id' => $member->id, 'name' => $member->name],
        ], $payload['mentions']);
        $this->assertArrayHasKey('reply_to', $payload);
        $this->assertArrayHasKey('attachment', $payload);
    }

    public function test_from_unread_returns_from_first_unread_ignoring_own_and_hidden_without_updating_read(): void
    {
        Event::fake([MessageRead::class]);
        [$group, $creator, $admin, $member] = $this->makeGroup();

        $read = $this->message($group, $creator, 'Leído');
        $read->forceFill(['created_at' => now()->subMinutes(30)])->save();
        $mark = now()->subMinutes(10)->startOfSecond();
        $group->participants()->updateExistingPivot($member->id, ['last_read_at' => $mark]);

        // Oculto para el miembro: no cuenta como primer no leído ni se devuelve.
        $hidden = $this->message($group, $creator, 'Oculto para el miembro');
        $hidden->deletedByUsers()->attach($member->id);
        // Propio anterior al primer ajeno: se ignora al localizar el primero y
        // queda fuera de la página por tener id menor.
        $ownBefore = $this->message($group, $member, 'Propio anterior');
        $firstUnread = $this->message($group, $creator, 'Primer no leído');
        $ownAfter = $this->message($group, $member, 'Propio posterior');
        $secret = $this->message($group, $creator, 'Secreto de una sola vez');
        $secret->forceFill(['view_once' => true])->save();
        $last = $this->message($group, $admin, 'Último');

        $page = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?from_unread=1&limit=50')
            ->assertOk()
            ->json();

        $this->assertSame(
            [$firstUnread->id, $ownAfter->id, $secret->id, $last->id],
            array_column($page, 'id')
        );
        $this->assertNotContains($hidden->id, array_column($page, 'id'));
        $this->assertNotContains($ownBefore->id, array_column($page, 'id'));
        $this->assertNotContains($read->id, array_column($page, 'id'));

        // view_once conserva la misma serialización oculta que el resto de REST.
        $secretPayload = collect($page)->firstWhere('id', $secret->id);
        $this->assertTrue($secretPayload['view_once']);
        $this->assertSame('', $secretPayload['content']);
        $this->assertNull($secretPayload['attachment']);
        $this->assertNull($secretPayload['sticker']);
        $this->assertNull($secretPayload['link_preview']);

        // Respeta limit desde el primer no leído.
        $limited = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?from_unread=1&limit=2')
            ->assertOk()
            ->json();
        $this->assertSame([$firstUnread->id, $ownAfter->id], array_column($limited, 'id'));

        $readAt = DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at');
        $this->assertSame($mark->toDateTimeString(), (string) $readAt);
        Event::assertNotDispatched(MessageRead::class);
    }

    public function test_from_unread_returns_empty_when_last_read_at_is_null_or_there_are_no_unread_messages(): void
    {
        Event::fake([MessageRead::class]);
        [$group, $creator, , $member] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Mensaje sin leer');

        // Participante sin last_read_at (null).
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?from_unread=1')
            ->assertOk()
            ->assertExactJson([]);
        $this->assertNull(DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at'));

        // Marca de lectura posterior a todos los mensajes: no hay no leídos.
        $future = now()->addMinutes(5)->startOfSecond();
        $group->participants()->updateExistingPivot($member->id, ['last_read_at' => $future]);
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?from_unread=true')
            ->assertOk()
            ->assertExactJson([]);
        $this->assertSame($future->toDateTimeString(), (string) DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at'));

        // Todos los mensajes no leídos ocultos para el usuario: tampoco hay primero.
        $mark = now()->subMinutes(10)->startOfSecond();
        $group->participants()->updateExistingPivot($member->id, ['last_read_at' => $mark]);
        $message->deletedByUsers()->attach($member->id);
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?from_unread=1')
            ->assertOk()
            ->assertExactJson([]);
        $this->assertSame($mark->toDateTimeString(), (string) DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at'));

        Event::assertNotDispatched(MessageRead::class);
    }

    public function test_after_id_paginates_forward_in_ascending_order_without_updating_read(): void
    {
        Event::fake([MessageRead::class]);
        [$group, $creator, $admin, $member] = $this->makeGroup();
        $first = $this->message($group, $creator, 'Mensaje uno');
        $second = $this->message($group, $member, 'Propio dos');
        $hidden = $this->message($group, $creator, 'Oculto tres');
        $hidden->deletedByUsers()->attach($member->id);
        $fourth = $this->message($group, $admin, 'Mensaje cuatro');
        $fifth = $this->message($group, $member, 'Propio cinco');
        $mark = now()->subDay()->startOfSecond();
        $group->participants()->updateExistingPivot($member->id, ['last_read_at' => $mark]);

        $page = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$first->id.'&limit=2')
            ->assertOk()
            ->json();
        // Incluye propios y ajenos visibles, excluye ocultos y respeta limit.
        $this->assertSame([$second->id, $fourth->id], array_column($page, 'id'));

        $rest = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$fourth->id.'&limit=50')
            ->assertOk()
            ->json();
        $this->assertSame([$fifth->id], array_column($rest, 'id'));

        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$fifth->id)
            ->assertOk()
            ->assertExactJson([]);

        $readAt = DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at');
        $this->assertSame($mark->toDateTimeString(), (string) $readAt);
        Event::assertNotDispatched(MessageRead::class);
    }

    public function test_after_id_from_another_conversation_missing_or_hidden_returns_not_found(): void
    {
        [$group, $creator, , $member] = $this->makeGroup();
        $visible = $this->createMessages($group, $creator, 3);
        $hidden = $this->message($group, $creator, 'Oculto para el miembro');
        $hidden->deletedByUsers()->attach($member->id);

        $other = Conversation::create(['is_group' => false, 'created_by' => $creator->id]);
        $other->participants()->attach([$creator->id, $member->id]);
        $foreign = $this->message($other, $creator, 'Otra conversación');

        foreach ([$foreign->id, 99999999, $hidden->id] as $invalidCursor) {
            $this->actingAs($member)
                ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$invalidCursor)
                ->assertNotFound()
                ->assertJsonPath('message', 'Mensaje de referencia no encontrado.');
        }

        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$visible[0])
            ->assertOk()
            ->assertJsonCount(2);
    }

    public function test_from_unread_then_after_id_chain_pages_without_duplicates_or_gaps(): void
    {
        Event::fake([MessageRead::class]);
        [$group, $creator, , $member] = $this->makeGroup();
        $old = $this->message($group, $creator, 'Anterior');
        $old->forceFill(['created_at' => now()->subMinutes(30)])->save();
        $mark = now()->subMinutes(10)->startOfSecond();
        $group->participants()->updateExistingPivot($member->id, ['last_read_at' => $mark]);

        $ids = [];
        foreach (range(1, 5) as $index) {
            $author = $index % 2 === 0 ? $member : $creator;
            $ids[] = $this->message($group, $author, 'Nuevo '.$index)->id;
        }

        $firstPage = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?from_unread=true&limit=2')
            ->assertOk()
            ->json();
        $firstIds = array_column($firstPage, 'id');
        $this->assertSame([$ids[0], $ids[1]], $firstIds);

        $secondPage = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$firstIds[1].'&limit=2')
            ->assertOk()
            ->json();
        $secondIds = array_column($secondPage, 'id');
        $this->assertSame([$ids[2], $ids[3]], $secondIds);

        $thirdPage = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$secondIds[1].'&limit=2')
            ->assertOk()
            ->json();
        $thirdIds = array_column($thirdPage, 'id');
        $this->assertSame([$ids[4]], $thirdIds);

        $emptyPage = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$thirdIds[0].'&limit=2')
            ->assertOk()
            ->assertExactJson([]);

        $allIds = array_merge($firstIds, $secondIds, $thirdIds);
        $this->assertSame($ids, $allIds);
        $this->assertSame(count($allIds), count(array_unique($allIds)));
        $this->assertSame($mark->toDateTimeString(), (string) DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at'));
        Event::assertNotDispatched(MessageRead::class);
    }

    public function test_only_one_query_mode_is_allowed_and_from_unread_false_is_not_a_mode(): void
    {
        Event::fake([MessageRead::class]);
        [$group, $creator, , $member] = $this->makeGroup();
        $ids = $this->createMessages($group, $creator, 3);
        $mark = now()->subDay()->startOfSecond();
        $group->participants()->updateExistingPivot($member->id, ['last_read_at' => $mark]);

        $combinations = [
            'before_id='.$ids[1].'&after_id='.$ids[0],
            'before_id='.$ids[1].'&from_unread=1',
            'after_id='.$ids[0].'&from_unread=true',
            'before_id='.$ids[1].'&after_id='.$ids[0].'&from_unread=1',
        ];
        foreach ($combinations as $query) {
            $this->actingAs($member)
                ->getJson('/api/conversations/'.$group->id.'/messages?'.$query)
                ->assertUnprocessable()
                ->assertJsonStructure(['message', 'errors'])
                ->assertJsonValidationErrors('mode');
        }

        // from_unread=0/false no activa modo: puede combinarse con un cursor.
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$ids[2].'&from_unread=0')
            ->assertOk()
            ->assertJsonCount(2);
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$ids[0].'&from_unread=false')
            ->assertOk()
            ->assertJsonCount(2);

        // from_unread=0 solo equivale al modo ausente (comportamiento legado).
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages?from_unread=0&limit=2')
            ->assertOk()
            ->assertJsonCount(2);
        $readAt = DB::table('conversation_participants')
            ->where('conversation_id', $group->id)
            ->where('user_id', $member->id)
            ->value('last_read_at');
        $this->assertNotSame($mark->toDateTimeString(), (string) $readAt);
        Event::assertDispatched(MessageRead::class);
    }

    public function test_after_id_and_from_unread_validation_rejects_invalid_values(): void
    {
        [$group, $creator, , $member] = $this->makeGroup();
        $this->createMessages($group, $creator, 3);

        $invalidQueries = [
            'after_id=abc', 'after_id=0', 'after_id=-1', 'after_id=1.5',
            'from_unread=abc', 'from_unread=maybe', 'from_unread=2', 'from_unread=',
            'limit=0', 'limit=51', 'limit=abc',
        ];
        foreach ($invalidQueries as $query) {
            $this->actingAs($member)
                ->getJson('/api/conversations/'.$group->id.'/messages?'.$query)
                ->assertUnprocessable()
                ->assertJsonStructure(['message', 'errors']);
        }
    }

    public function test_history_endpoint_requires_authentication_and_membership(): void
    {
        [$group, $creator, , $member, $outsider] = $this->makeGroup();
        $ids = $this->createMessages($group, $creator, 3);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/conversations/'.$group->id.'/messages')->assertUnauthorized();
        $this->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$ids[2])->assertUnauthorized();
        $this->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$ids[1])->assertUnauthorized();
        $this->getJson('/api/conversations/'.$group->id.'/messages?from_unread=1')->assertUnauthorized();

        $this->actingAs($outsider)->getJson('/api/conversations/'.$group->id.'/messages')->assertForbidden();
        $this->actingAs($outsider)
            ->getJson('/api/conversations/'.$group->id.'/messages?before_id='.$ids[2])
            ->assertForbidden();
        $this->actingAs($outsider)
            ->getJson('/api/conversations/'.$group->id.'/messages?after_id='.$ids[1])
            ->assertForbidden();
        $this->actingAs($outsider)
            ->getJson('/api/conversations/'.$group->id.'/messages?from_unread=1')
            ->assertForbidden();
        $this->actingAs($member)->getJson('/api/conversations/99999999/messages?from_unread=1')->assertNotFound();
        $this->actingAs($member)->getJson('/api/conversations/99999999/messages?after_id='.$ids[1])->assertNotFound();
        $this->actingAs($member)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk();
    }

    /**
     * Crea usuarios y un grupo con creador, miembro y tercero ajeno.
     *
     * @return array{0: Conversation, 1: User, 2: User, 3: User, 4: User}
     */
    private function makeGroup(): array
    {
        $creator = User::factory()->create();
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $group = Conversation::create(['name' => 'Historial', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        $group->participants()->attach($admin->id, ['role' => 'member']);
        $group->participants()->attach($member->id, ['role' => 'member']);

        return [$group, $creator, $admin, $member, $outsider];
    }

    /**
     * @return array<int, int> IDs en orden de creación.
     */
    private function createMessages(Conversation $conversation, User $author, int $count): array
    {
        $ids = [];
        foreach (range(1, $count) as $index) {
            $ids[] = $this->message($conversation, $author, 'Mensaje '.$index)->id;
        }

        return $ids;
    }

    private function message(Conversation $conversation, User $author, string $content): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $author->id,
            'content' => $content,
            'type' => 'text',
        ]);
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
