<?php

namespace Tests\Feature;

use App\Events\MessageRead;
use App\Mail\EmailChangeMail;
use App\Models\Conversation;
use App\Models\EmailChangeChallenge;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ProfileEmailAndReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_put_cannot_change_email_and_email_start_is_generic(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'current@example.test']);
        $taken = User::factory()->create(['email' => 'taken@example.test']);
        $this->actingAs($user)->putJson('/api/profile', ['email' => 'changed@example.test'])->assertUnprocessable();
        $this->assertSame('current@example.test', $user->fresh()->email);
        $this->actingAs($user)->postJson('/api/profile/email-change', ['email' => $taken->email])
            ->assertStatus(202)->assertJsonStructure(['message']);
        $this->assertDatabaseMissing('email_change_challenges', ['user_id' => $user->id]);
        $this->actingAs($user)->postJson('/api/profile/email-change', ['email' => 'new@example.test'])->assertStatus(202);
        Mail::assertSent(EmailChangeMail::class, fn (EmailChangeMail $mail) => $mail->hasTo('new@example.test') && str_contains($mail->link, '/confirmar-cambio-email?token='));
        $sent = Mail::sent(EmailChangeMail::class)->first();
        parse_str((string) parse_url($sent->link, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('token', $query);
        $this->assertNotSame($query['token'], EmailChangeChallenge::where('user_id', $user->id)->value('token_hash'));
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/profile/email-change', ['email' => 'changed@example.test'])->assertUnauthorized();
    }

    public function test_email_link_uses_lan_origin_when_frontend_url_is_not_configured(): void
    {
        Mail::fake();
        config(['app.frontend_url' => null]);
        $user = User::factory()->create(['email' => 'current@example.test']);

        $this->actingAs($user)
            ->withHeaders(['Origin' => 'http://172.31.70.149:3000', 'Referer' => 'http://172.31.70.149:3000/'])
            ->postJson('/api/profile/email-change', ['email' => 'nuevo@example.test'])
            ->assertStatus(202);

        $sent = Mail::sent(EmailChangeMail::class)->first();
        $this->assertNotNull($sent);
        $this->assertStringStartsWith('http://172.31.70.149:3000/confirmar-cambio-email?token=', $sent->link);
    }

    public function test_email_token_confirms_once_without_session(): void
    {
        $user = User::factory()->create(['email' => 'current@example.test', 'pending_email' => 'next@example.test']);
        $payload = rtrim(strtr(base64_encode(json_encode([
            'user' => $user->id, 'email' => 'next@example.test', 'expires' => now()->addMinutes(30)->timestamp, 'nonce' => 'fictional-test-nonce',
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $token = $payload.'.'.hash_hmac('sha256', $payload, (string) config('app.key'));
        EmailChangeChallenge::create([
            'user_id' => $user->id, 'email' => 'next@example.test', 'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(30),
        ]);
        $this->postJson('/api/profile/email-change/confirm', ['token' => $token])->assertOk();
        $this->assertSame('next@example.test', $user->fresh()->email);
        $this->postJson('/api/profile/email-change/confirm', ['token' => $token])->assertUnprocessable();
        $this->assertNotNull(EmailChangeChallenge::where('user_id', $user->id)->first()->consumed_at);
    }

    public function test_expired_or_altered_email_token_does_not_change_account(): void
    {
        $user = User::factory()->create(['email' => 'current@example.test', 'pending_email' => 'next@example.test']);
        $payload = rtrim(strtr(base64_encode(json_encode([
            'user' => $user->id, 'email' => 'next@example.test', 'expires' => now()->subMinute()->timestamp, 'nonce' => 'expired-test-nonce',
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $token = $payload.'.'.hash_hmac('sha256', $payload, (string) config('app.key'));
        EmailChangeChallenge::create([
            'user_id' => $user->id, 'email' => 'next@example.test', 'token_hash' => hash('sha256', $token),
            'expires_at' => now()->subMinute(),
        ]);
        $this->postJson('/api/profile/email-change/confirm', ['token' => $token])->assertUnprocessable();
        $this->postJson('/api/profile/email-change/confirm', ['token' => $token.'altered'])->assertUnprocessable();
        $this->assertSame('current@example.test', $user->fresh()->email);
        $this->assertSame('next@example.test', $user->fresh()->pending_email);
        $this->assertNull(EmailChangeChallenge::where('user_id', $user->id)->first()->consumed_at);
    }

    public function test_read_endpoint_updates_server_counter_and_broadcasts_only_to_user_channel(): void
    {
        Event::fake([MessageRead::class]);
        $reader = User::factory()->create();
        $sender = User::factory()->create();
        $conversation = Conversation::create(['is_group' => false, 'created_by' => $reader->id]);
        $conversation->participants()->attach([$reader->id, $sender->id]);
        Message::create(['conversation_id' => $conversation->id, 'user_id' => $sender->id, 'content' => 'Mensaje anterior', 'created_at' => now()->subMinute()]);
        $this->actingAs($reader)->postJson('/api/conversations/'.$conversation->id.'/read')
            ->assertOk()->assertJsonPath('conversation_id', $conversation->id)->assertJsonPath('user_id', $reader->id)->assertJsonPath('unread_count', 0);
        Event::assertDispatched(MessageRead::class, fn (MessageRead $event) => $event->userId === $reader->id && $event->conversationId === $conversation->id && $event->unreadCount === 0);
        $event = new MessageRead($conversation->id, $reader->id, 0);
        $this->assertSame('private-user.'.$reader->id, $event->broadcastOn()->name);
        $this->assertSame(['conversation_id' => $conversation->id, 'user_id' => $reader->id, 'unread_count' => 0], $event->broadcastWith());
        $this->actingAs($sender)->postJson('/api/conversations/'.$conversation->id.'/read')->assertOk();
        $outsider = User::factory()->create();
        $this->actingAs($outsider)->postJson('/api/conversations/'.$conversation->id.'/read')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/conversations/'.$conversation->id.'/read')->assertUnauthorized();
    }
}
