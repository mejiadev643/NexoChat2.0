<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Sanctum solo trata la petición como stateful si viene del frontend.
        $this->withHeader('Origin', 'http://localhost:3000');
        // Sin esto, postJson/getJson no envían cookies y el test no probaría
        // la autenticación real por cookie de sesión.
        $this->withCredentials();
    }

    public function test_csrf_cookie_route_returns_no_content(): void
    {
        $response = $this->get('/sanctum/csrf-cookie');

        $response->assertNoContent();
        $response->assertCookie('XSRF-TOKEN');
    }

    public function test_register_creates_user_and_session_without_token(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Ana Prueba',
            'email' => 'ana@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('user.email', 'ana@example.test')
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('token_type');

        $response->assertCookie(config('session.cookie'));
        $this->assertDatabaseHas('users', ['email' => 'ana@example.test']);
    }

    public function test_register_rejects_mismatched_password_confirmation(): void
    {
        $email = 'mismatch@example.test';

        $this->postJson('/api/register', [
            'name' => 'Ana Prueba',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'different123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_login_returns_user_and_allows_profile_with_session_cookie(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.test',
            'password' => Hash::make('password123'),
        ]);

        $login = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $login
            ->assertOk()
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('token_type');

        $sessionCookie = $login->getCookie(config('session.cookie'));
        $this->assertNotNull($sessionCookie);

        // El navegador reenvía la cookie httpOnly en la siguiente petición.
        $this->withCookie($sessionCookie->getName(), $sessionCookie->getValue());

        // Simula una petición nueva: sin estado de guards en memoria.
        Auth::forgetGuards();

        $this->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_login_rejects_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'login@example.test',
            'password' => Hash::make('password123'),
        ]);

        $this->postJson('/api/login', [
            'email' => 'login@example.test',
            'password' => 'incorrecta',
        ])->assertUnauthorized();
    }

    public function test_login_validates_required_fields(): void
    {
        $this->postJson('/api/login', [
            'email' => 'no-es-un-email',
        ])->assertUnprocessable();
    }

    public function test_profile_requires_an_authenticated_session(): void
    {
        $this->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_logout_invalidates_the_session(): void
    {
        $user = User::factory()->create([
            'email' => 'logout@example.test',
            'password' => Hash::make('password123'),
        ]);

        $login = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertOk();

        $sessionCookie = $login->getCookie(config('session.cookie'));
        $this->assertNotNull($sessionCookie);
        $this->withCookie($sessionCookie->getName(), $sessionCookie->getValue());

        // Petición nueva para cerrar sesión usando solo la cookie.
        Auth::forgetGuards();
        $this->postJson('/api/logout')->assertNoContent();

        // La cookie anterior ya no representa una sesión válida.
        Auth::forgetGuards();
        $this->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_broadcasting_auth_allows_conversation_participants(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $conversation = Conversation::create([
            'is_group' => false,
            'created_by' => $user->id,
        ]);
        $conversation->participants()->attach($user->id);

        $payload = [
            'channel_name' => 'private-conversation.' . $conversation->id,
            'socket_id' => '1234.5678',
        ];

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', $payload)
            ->assertOk();

        $this->actingAs($other)
            ->postJson('/broadcasting/auth', $payload)
            ->assertForbidden();
    }

    /**
     * El canal de presencia `online` es la fuente real del estado «En línea».
     * User::isOnline() (caché) queda solo como respaldo REST mientras el
     * WebSocket no está listo; por eso aquí se valida la autorización del canal.
     */
    public function test_broadcasting_auth_allows_presence_online_without_exposing_pii(): void
    {
        $user = User::factory()->create([
            'name' => 'Ana Presencia',
            'email' => 'presencia@example.test',
            'phone' => '+34000000000',
        ]);

        $response = $this->actingAs($user)->postJson('/broadcasting/auth', [
            'channel_name' => 'presence-online',
            'socket_id' => '1234.5678',
        ]);

        $response->assertOk();

        $channelData = json_decode($response->json('channel_data'), true);

        // Pusher serializa user_id como string en channel_data.
        $this->assertSame((string) $user->id, $channelData['user_id']);
        $this->assertSame([
            'id' => $user->id,
            'name' => 'Ana Presencia',
        ], $channelData['user_info']);

        // Sin PII: ni email ni teléfono, tampoco en el JSON serializado.
        $this->assertArrayNotHasKey('email', $channelData['user_info']);
        $this->assertArrayNotHasKey('phone', $channelData['user_info']);
        $this->assertStringNotContainsString('presencia@example.test', $response->json('channel_data'));
        $this->assertStringNotContainsString('+34000000000', $response->json('channel_data'));
    }

    public function test_broadcasting_auth_rejects_presence_online_without_session(): void
    {
        $this->postJson('/broadcasting/auth', [
            'channel_name' => 'presence-online',
            'socket_id' => '1234.5678',
        ])->assertUnauthorized();
    }
}
