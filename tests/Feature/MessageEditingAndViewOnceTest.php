<?php

namespace Tests\Feature;

use App\Events\MessageEdited;
use App\Events\MessageSent;
use App\Events\MessageViewed;
use App\Events\NewMessageNotification;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessageEditingAndViewOnceTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rQAAAABJRU5ErkJggg==';

    public function test_migration_is_reversible(): void
    {
        $this->assertTrue(Schema::hasColumn('messages', 'edited_at'));
        $this->assertTrue(Schema::hasColumn('messages', 'view_once'));
        $this->assertTrue(Schema::hasTable('message_views'));
        foreach (['id', 'message_id', 'user_id', 'viewed_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('message_views', $column), $column);
        }

        $migration = require database_path('migrations/2026_12_14_000004_add_editing_and_view_once_to_messages.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('messages', 'edited_at'));
        $this->assertFalse(Schema::hasColumn('messages', 'view_once'));
        $this->assertFalse(Schema::hasTable('message_views'));

        // Restaura el esquema para el resto de la suite.
        $migration->up();
        $this->assertTrue(Schema::hasColumn('messages', 'edited_at'));
        $this->assertTrue(Schema::hasColumn('messages', 'view_once'));
        $this->assertTrue(Schema::hasTable('message_views'));
    }

    public function test_author_edits_text_message_within_five_minutes_and_event_is_emitted(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Texto original');
        Event::fake([MessageEdited::class]);

        $response = $this->actingAs($creator)
            ->patchJson('/api/messages/'.$message->id, ['content' => 'Texto corregido'])
            ->assertOk()
            ->assertJsonPath('id', $message->id)
            ->assertJsonPath('content', 'Texto corregido');

        $editedAt = $response->json('edited_at');
        $this->assertIsString($editedAt);
        $this->assertNotSame('', $editedAt);
        $this->assertNotNull(Message::find($message->id)->edited_at);
        $raw = DB::table('messages')->where('id', $message->id)->value('content');
        $this->assertNotSame('Texto corregido', $raw);
        $this->assertSame('Texto corregido', Crypt::decryptString($raw));

        Event::assertDispatched(MessageEdited::class, function (MessageEdited $event) use ($group, $message, $editedAt) {
            return $event->broadcastAs() === 'message.edited'
                && $event->broadcastOn()->name === 'private-conversation.'.$group->id
                && $event->broadcastWith() === [
                    'conversation_id' => $group->id,
                    'message_id' => $message->id,
                    'content' => 'Texto corregido',
                    'edited_at' => $editedAt,
                ];
        });
        $this->assertNotNull($member->id);
    }

    public function test_edit_requires_authentication_and_returns_404_for_missing_or_hidden_message(): void
    {
        [$group, $creator] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Original');

        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/messages/'.$message->id, ['content' => 'Nuevo'])->assertUnauthorized();

        $this->actingAs($creator)->patchJson('/api/messages/99999999', ['content' => 'Nuevo'])
            ->assertNotFound();

        $message->deletedByUsers()->attach($creator->id);
        $this->actingAs($creator)->patchJson('/api/messages/'.$message->id, ['content' => 'Nuevo'])
            ->assertNotFound();
        $this->assertSame('Original', Message::find($message->id)->content);
    }

    public function test_edit_rejects_non_author_non_member_archived_view_once_non_text_and_invalid_content(): void
    {
        [$group, $creator, $member, $otherMember, $outsider] = $this->makeGroup();
        $message = $this->message($group, $creator, 'Original');

        $this->actingAs($member)->patchJson('/api/messages/'.$message->id, ['content' => 'Ajena'])
            ->assertForbidden();
        $this->actingAs($outsider)->patchJson('/api/messages/'.$message->id, ['content' => 'Ajena'])
            ->assertForbidden();

        // Contenido vacío, ausente o en blanco.
        $this->actingAs($creator)->patchJson('/api/messages/'.$message->id, [])->assertUnprocessable();
        $this->actingAs($creator)->patchJson('/api/messages/'.$message->id, ['content' => ''])->assertUnprocessable();
        $this->actingAs($creator)->patchJson('/api/messages/'.$message->id, ['content' => '   '])->assertUnprocessable();
        $this->actingAs($creator)->patchJson('/api/messages/'.$message->id, ['content' => str_repeat('a', 1001)])->assertUnprocessable();

        // Mensaje no de texto.
        $imageMessage = Message::create([
            'conversation_id' => $group->id, 'user_id' => $creator->id,
            'content' => 'Pie', 'type' => 'image',
        ]);
        $this->actingAs($creator)->patchJson('/api/messages/'.$imageMessage->id, ['content' => 'Nuevo'])
            ->assertUnprocessable();

        // Mensaje view_once no se edita.
        $viewOnce = Message::create([
            'conversation_id' => $group->id, 'user_id' => $creator->id,
            'content' => 'Secreto', 'type' => 'text', 'view_once' => true,
        ]);
        $this->actingAs($creator)->patchJson('/api/messages/'.$viewOnce->id, ['content' => 'Nuevo'])
            ->assertUnprocessable();

        // Más de 5 minutos desde created_at.
        $old = $this->message($group, $creator, 'Antiguo');
        $old->forceFill(['created_at' => now()->subMinutes(6)])->save();
        $this->actingAs($creator)->patchJson('/api/messages/'.$old->id, ['content' => 'Tarde'])
            ->assertUnprocessable();
        $this->assertSame('Antiguo', Message::find($old->id)->content);

        // Grupo archivado: sólo lectura.
        $group->update(['archived_at' => now()]);
        $this->actingAs($creator)->patchJson('/api/messages/'.$message->id, ['content' => 'Archivado'])
            ->assertForbidden();
        $this->assertSame('Original', Message::find($message->id)->content);
        $this->assertNotNull($otherMember->id);
    }

    public function test_view_once_send_text_image_and_both_hide_content_in_rest_and_events(): void
    {
        Storage::fake('local');
        [$group, $creator, $member] = $this->makeGroup();
        Event::fake([MessageSent::class, NewMessageNotification::class]);

        $textResponse = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Secreto solo texto',
            'view_once' => true,
        ])->assertCreated()
            ->assertJsonPath('content', '')
            ->assertJsonPath('attachment', null)
            ->assertJsonPath('sticker', null)
            ->assertJsonPath('view_once', true)
            ->assertJsonPath('viewed', false)
            ->assertJsonPath('type', 'text');
        $this->assertStringNotContainsString('Secreto solo texto', (string) $textResponse->getContent());
        $textId = $textResponse->json('id');
        $this->assertDatabaseHas('messages', ['id' => $textId, 'view_once' => true, 'type' => 'text']);
        $this->assertSame('Secreto solo texto', Message::find($textId)->content);

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($textId) {
            $payload = $event->broadcastWith();
            return $payload['message']['id'] === $textId
                && $payload['message']['content'] === ''
                && $payload['message']['attachment'] === null
                && $payload['message']['sticker'] === null
                && $payload['message']['view_once'] === true
                && $payload['message']['viewed'] === false
                && !str_contains(json_encode($payload), 'Secreto solo texto');
        });
        Event::assertDispatched(NewMessageNotification::class, function (NewMessageNotification $event) use ($textId, $member) {
            $payload = $event->broadcastWith();
            return $event->recipientId === $member->id
                && $payload['message']['id'] === $textId
                && $payload['message']['content'] === ''
                && $payload['message']['attachment'] === null
                && !str_contains(json_encode($payload), 'Secreto solo texto');
        });

        // Imagen sola en multipart.
        $imageResponse = $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'view_once' => 'true',
            'attachment' => UploadedFile::fake()->createWithContent('secreto.png', $this->pngBytes()),
        ])->assertCreated()
            ->assertJsonPath('content', '')
            ->assertJsonPath('attachment', null)
            ->assertJsonPath('view_once', true)
            ->assertJsonPath('type', 'image');
        $imageId = $imageResponse->json('id');
        $this->assertDatabaseHas('messages', ['id' => $imageId, 'view_once' => true, 'type' => 'image']);
        $this->assertDatabaseHas('message_attachments', ['message_id' => $imageId, 'mime_type' => 'image/png']);

        // Texto + imagen en multipart.
        $bothResponse = $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'view_once' => true,
            'caption' => 'Secreto con imagen',
            'attachment' => UploadedFile::fake()->createWithContent('oculta.png', $this->pngBytes()),
        ])->assertCreated()
            ->assertJsonPath('content', '')
            ->assertJsonPath('attachment', null)
            ->assertJsonPath('view_once', true)
            ->assertJsonPath('type', 'image');
        $bothId = $bothResponse->json('id');
        $this->assertSame('Secreto con imagen', Message::find($bothId)->content);
        $this->assertStringNotContainsString('Secreto con imagen', (string) $bothResponse->getContent());
        $this->assertStringNotContainsString('oculta.png', (string) $bothResponse->getContent());
    }

    public function test_view_once_send_rejects_empty_sticker_non_image_and_archived_group(): void
    {
        Storage::fake('local');
        [$group, $creator, $member] = $this->makeGroup();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => '',
            'view_once' => true,
        ])->assertUnprocessable();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'view_once' => true,
        ])->assertUnprocessable();

        // Otros adjuntos distintos de JPEG/PNG/WebP.
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'view_once' => true,
            'attachment' => UploadedFile::fake()->createWithContent('nota.txt', 'texto no imagen'),
        ])->assertUnprocessable();

        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'view_once' => true,
            'attachment' => UploadedFile::fake()->createWithContent('falso.png', 'no es una imagen'),
        ])->assertUnprocessable();

        // Sticker combinado con view_once.
        $stickerId = $this->makeSticker($creator);
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'view_once' => true,
            'sticker_id' => $stickerId,
        ])->assertUnprocessable();

        $this->assertSame(0, Message::where('conversation_id', $group->id)->count());

        // Grupo archivado: 403 como el resto.
        $group->update(['archived_at' => now()]);
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'view_once' => true,
            'content' => 'No se envía',
        ])->assertForbidden();
        $this->assertSame(0, Message::where('conversation_id', $group->id)->count());
        $this->assertNotNull($member->id);
    }

    public function test_view_once_is_hidden_in_history_replies_latest_message_and_events(): void
    {
        Storage::fake('local');
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        Event::fake([MessageSent::class, NewMessageNotification::class]);

        $secretId = $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'view_once' => true,
            'caption' => 'Secreto citado',
            'attachment' => UploadedFile::fake()->createWithContent('privada.png', $this->pngBytes()),
        ])->assertCreated()->json('id');

        // Respuesta normal citando el mensaje view_once: excerpt vacío.
        $reply = $this->actingAs($member)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Respuesta visible',
            'reply_to_message_id' => $secretId,
        ])->assertCreated()
            ->assertJsonPath('reply_to.excerpt', '');
        $replyId = $reply->json('id');

        $history = $this->actingAs($member)
            ->getJson('/api/conversations/'.$group->id.'/messages')
            ->assertOk()
            ->json();
        $byId = collect($history)->keyBy('id');
        $this->assertSame('', $byId[$secretId]['content']);
        $this->assertNull($byId[$secretId]['attachment']);
        $this->assertNull($byId[$secretId]['sticker']);
        $this->assertTrue($byId[$secretId]['view_once']);
        $this->assertFalse($byId[$secretId]['viewed']);
        $this->assertSame('', $byId[$replyId]['reply_to']['excerpt']);
        $encodedHistory = json_encode($history);
        $this->assertStringNotContainsString('Secreto citado', $encodedHistory);
        $this->assertStringNotContainsString('privada.png', $encodedHistory);
        $this->assertStringNotContainsString('storage_key', $encodedHistory);

        // latest_message de la lista de conversaciones cuando es view_once.
        $secondGroup = Conversation::create(['name' => 'Solo secreto', 'is_group' => true, 'created_by' => $creator->id]);
        $secondGroup->participants()->attach($creator->id, ['role' => 'creator']);
        $secondGroup->participants()->attach($member->id, ['role' => 'member']);
        $latestId = $this->actingAs($creator)->postJson('/api/conversations/'.$secondGroup->id.'/messages', [
            'view_once' => true,
            'content' => 'Secreto último',
        ])->assertCreated()->json('id');
        $conversations = $this->actingAs($member)->getJson('/api/conversations')->assertOk()->json();
        $second = collect($conversations)->firstWhere('id', $secondGroup->id);
        $this->assertSame($latestId, $second['latest_message']['id']);
        $this->assertSame('', $second['latest_message']['content']);
        $this->assertNull($second['latest_message']['attachment']);
        $this->assertTrue($second['latest_message']['view_once']);
        $this->assertStringNotContainsString('Secreto último', json_encode($conversations));
        $this->assertNotNull($otherMember->id);
    }

    public function test_view_reveals_once_author_and_non_member_forbidden_and_viewed_flags_and_event(): void
    {
        Storage::fake('local');
        [$group, $creator, $member, $otherMember, $outsider] = $this->makeGroup();
        $message = Message::create([
            'conversation_id' => $group->id, 'user_id' => $creator->id,
            'content' => 'Secreto único', 'type' => 'text', 'view_once' => true,
        ]);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/messages/'.$message->id.'/view')->assertUnauthorized();

        $this->actingAs($creator)->postJson('/api/messages/'.$message->id.'/view')->assertForbidden();
        $this->actingAs($outsider)->postJson('/api/messages/'.$message->id.'/view')->assertForbidden();
        $this->actingAs($member)->postJson('/api/messages/99999999/view')->assertNotFound();

        // Mensaje normal no view_once: 422.
        $normal = $this->message($group, $creator, 'Normal');
        $this->actingAs($member)->postJson('/api/messages/'.$normal->id.'/view')->assertUnprocessable();

        Event::fake([MessageViewed::class]);
        $response = $this->actingAs($member)->postJson('/api/messages/'.$message->id.'/view')
            ->assertOk()
            ->assertExactJson(['content' => 'Secreto único', 'attachment' => null]);
        $this->assertDatabaseHas('message_views', ['message_id' => $message->id, 'user_id' => $member->id]);

        Event::assertDispatched(MessageViewed::class, function (MessageViewed $event) use ($group, $message) {
            return $event->broadcastAs() === 'message.viewed'
                && $event->broadcastOn()->name === 'private-conversation.'.$group->id
                && $event->broadcastWith() === [
                    'conversation_id' => $group->id,
                    'message_id' => $message->id,
                ];
        });

        // Segunda apertura: 422 y sin fila duplicada.
        $this->actingAs($member)->postJson('/api/messages/'.$message->id.'/view')
            ->assertUnprocessable()
            ->assertJson(['message' => 'Este mensaje ya fue visto.']);
        $this->assertSame(1, DB::table('message_views')->where('message_id', $message->id)->where('user_id', $member->id)->count());

        // viewed: destinatario que ya vio = true; autor = true si alguien vio;
        // otro miembro = false.
        $memberList = collect($this->actingAs($member)->getJson('/api/conversations/'.$group->id.'/messages')->json())->keyBy('id');
        $authorList = collect($this->actingAs($creator)->getJson('/api/conversations/'.$group->id.'/messages')->json())->keyBy('id');
        $otherList = collect($this->actingAs($otherMember)->getJson('/api/conversations/'.$group->id.'/messages')->json())->keyBy('id');
        $this->assertTrue($memberList[$message->id]['viewed']);
        $this->assertTrue($authorList[$message->id]['viewed']);
        $this->assertFalse($otherList[$message->id]['viewed']);
        $this->assertSame('', $memberList[$message->id]['content']);
    }

    public function test_view_with_image_returns_token_and_download_enforces_token_message_user_and_expiry(): void
    {
        Storage::fake('local');
        [$group, $creator, $member, $otherMember] = $this->makeGroup();
        $png = $this->pngBytes();

        $messageId = $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'view_once' => true,
            'caption' => 'Imagen secreta',
            'attachment' => UploadedFile::fake()->createWithContent('privada.png', $png),
        ])->assertCreated()->json('id');

        Event::fake([MessageViewed::class]);

        // Sin token ni tras ver: no se descarga.
        $this->actingAs($member)->get('/api/messages/'.$messageId.'/attachment')->assertForbidden();
        $this->actingAs($creator)->get('/api/messages/'.$messageId.'/attachment')->assertForbidden();

        $view = $this->actingAs($member)->postJson('/api/messages/'.$messageId.'/view')
            ->assertOk()
            ->assertJsonPath('content', 'Imagen secreta')
            ->assertJsonPath('attachment.name', 'privada.png')
            ->assertJsonPath('attachment.mime_type', 'image/png')
            ->assertJsonPath('attachment.size_bytes', strlen($png));
        $token = $view->json('attachment.view_token');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);

        // El autor tampoco puede descargar el adjunto view_once.
        $this->actingAs($creator)->get('/api/messages/'.$messageId.'/attachment?view_token='.urlencode($token))
            ->assertForbidden();

        // Token válido del destinatario para ese mensaje.
        $this->actingAs($member)->get('/api/messages/'.$messageId.'/attachment?view_token='.urlencode($token))
            ->assertOk()
            ->assertHeader('content-type', 'image/png')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff');

        // Token manipulado.
        $this->actingAs($member)->get('/api/messages/'.$messageId.'/attachment?view_token='.urlencode($token.'x'))
            ->assertForbidden();

        // Token de otro destinatario no sirve para el miembro.
        $otherView = $this->actingAs($otherMember)->postJson('/api/messages/'.$messageId.'/view')->assertOk();
        $otherToken = $otherView->json('attachment.view_token');
        $this->actingAs($member)->get('/api/messages/'.$messageId.'/attachment?view_token='.urlencode($otherToken))
            ->assertForbidden();

        // Token vigente para otros 120 s; pasados 121 s expira.
        $this->travel(121)->seconds();
        $this->actingAs($member)->get('/api/messages/'.$messageId.'/attachment?view_token='.urlencode($token))
            ->assertForbidden();
    }

    private function makeGroup(): array
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $otherMember = User::factory()->create();
        $outsider = User::factory()->create();
        $group = Conversation::create([
            'name' => 'Grupo 017',
            'is_group' => true,
            'created_by' => $creator->id,
        ]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        $group->participants()->attach($member->id, ['role' => 'member']);
        $group->participants()->attach($otherMember->id, ['role' => 'member']);

        return [$group, $creator, $member, $otherMember, $outsider];
    }

    private function message(Conversation $conversation, User $author, string $content = 'Hola', array $extra = []): Message
    {
        return Message::create(array_merge([
            'conversation_id' => $conversation->id,
            'user_id' => $author->id,
            'content' => $content,
            'type' => 'text',
        ], $extra));
    }

    private function pngBytes(): string
    {
        return base64_decode(self::PNG_BASE64, true);
    }

    private function makeSticker(User $owner): int
    {
        $png = $this->pngBytes();
        $key = 'stickers/'.uniqid('', true).'.png';
        Storage::disk('local')->put($key, $png);

        return DB::table('stickers')->insertGetId([
            'user_id' => $owner->id,
            'storage_key' => $key,
            'mime_type' => 'image/png',
            'size_bytes' => strlen($png),
            'is_favorite' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
