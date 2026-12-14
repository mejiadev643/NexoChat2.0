<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Cifrado de `messages.content` con el cast EncryptedContent y migración de filas legadas.
 */
class EncryptedMessageContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_created_via_api_is_encrypted_in_database_and_decrypted_by_api(): void
    {
        [$conversation, $creator, $member] = $this->makeConversation();
        $plain = 'Mensaje confidencial de prueba';

        $response = $this->actingAs($creator)
            ->postJson('/api/conversations/'.$conversation->id.'/messages', ['content' => $plain])
            ->assertCreated()
            ->assertJsonPath('content', $plain);

        $messageId = $response->json('id');
        $raw = DB::table('messages')->where('id', $messageId)->value('content');
        $this->assertIsString($raw);
        $this->assertNotSame($plain, $raw);
        $this->assertStringNotContainsString($plain, $raw);
        $this->assertSame($plain, Crypt::decryptString($raw));
        $this->assertSame($plain, Message::find($messageId)->content);

        $this->actingAs($member)
            ->getJson('/api/conversations/'.$conversation->id.'/messages')
            ->assertOk()
            ->assertJsonPath('0.content', $plain);
    }

    public function test_saving_model_twice_does_not_double_encrypt_content(): void
    {
        [$conversation, $creator] = $this->makeConversation();
        $plain = 'Sin doble cifrado';
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $creator->id,
            'content' => $plain,
        ]);

        $raw = DB::table('messages')->where('id', $message->id)->value('content');
        $this->assertNotSame($plain, $raw);

        // Asignar un payload ya cifrado lo conserva tal cual.
        $message->content = $raw;
        $message->save();
        $this->assertSame($raw, DB::table('messages')->where('id', $message->id)->value('content'));

        // Guardar dos veces el texto descifrado no acumula capas de cifrado.
        $reloaded = Message::find($message->id);
        $reloaded->content = $reloaded->content;
        $reloaded->save();
        $reloaded->content = $reloaded->content;
        $reloaded->save();

        $rawAfter = DB::table('messages')->where('id', $message->id)->value('content');
        $this->assertSame($plain, Crypt::decryptString($rawAfter));
    }

    public function test_legacy_plaintext_rows_are_readable_and_command_encrypts_idempotently(): void
    {
        [$conversation, $creator, $member] = $this->makeConversation();
        $plain = 'Fila legada en claro';
        $id = DB::table('messages')->insertGetId([
            'conversation_id' => $conversation->id,
            'user_id' => $creator->id,
            'content' => $plain,
            'type' => 'text',
            'is_read' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Lectura por modelo y API sin error; el cast devuelve el texto legado.
        $this->assertSame($plain, Message::find($id)->content);
        $this->actingAs($member)
            ->getJson('/api/conversations/'.$conversation->id.'/messages')
            ->assertOk()
            ->assertJsonPath('0.content', $plain);

        // --dry-run cuenta pero no modifica la fila.
        $this->artisan('messages:encrypt-content', ['--dry-run' => true])
            ->expectsOutput('Mensajes en claro detectados: 1')
            ->assertSuccessful();
        $this->assertSame($plain, DB::table('messages')->where('id', $id)->value('content'));

        // Primera ejecución real: cifra la fila legada.
        $this->artisan('messages:encrypt-content')
            ->expectsOutput('Mensajes cifrados: 1')
            ->assertSuccessful();
        $encrypted = DB::table('messages')->where('id', $id)->value('content');
        $this->assertNotSame($plain, $encrypted);
        $this->assertStringNotContainsString($plain, $encrypted);
        $this->assertSame($plain, Crypt::decryptString($encrypted));

        // Segunda ejecución: no cambia lo ya cifrado.
        $this->artisan('messages:encrypt-content')
            ->expectsOutput('Mensajes cifrados: 0')
            ->assertSuccessful();
        $this->assertSame($encrypted, DB::table('messages')->where('id', $id)->value('content'));
    }

    public function test_reply_excerpt_and_latest_message_return_decrypted_content(): void
    {
        [$conversation, $creator, $member] = $this->makeConversation();
        $original = 'Texto original para citar';
        $sourceId = $this->actingAs($creator)
            ->postJson('/api/conversations/'.$conversation->id.'/messages', ['content' => $original])
            ->assertCreated()
            ->json('id');

        $reply = 'Respuesta a la cita';
        $this->actingAs($member)
            ->postJson('/api/conversations/'.$conversation->id.'/messages', [
                'content' => $reply,
                'reply_to_message_id' => $sourceId,
            ])
            ->assertCreated()
            ->assertJsonPath('content', $reply)
            ->assertJsonPath('reply_to.excerpt', $original);

        $this->actingAs($creator)
            ->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('0.latest_message.content', $reply);

        $history = $this->actingAs($creator)
            ->getJson('/api/conversations/'.$conversation->id.'/messages')
            ->assertOk()
            ->json();
        $this->assertSame($original, $history[0]['content']);
        $this->assertSame($original, $history[1]['reply_to']['excerpt']);
    }

    private function makeConversation(): array
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $conversation = Conversation::create([
            'name' => 'Grupo cifrado',
            'is_group' => true,
            'created_by' => $creator->id,
        ]);
        $conversation->participants()->attach($creator->id, ['role' => 'creator']);
        $conversation->participants()->attach($member->id, ['role' => 'member']);

        return [$conversation, $creator, $member];
    }
}
