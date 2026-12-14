<?php

namespace Tests\Feature;

use App\Events\MessagePreviewUpdated;
use App\Events\MessageSent;
use App\Events\NewMessageNotification;
use App\Jobs\FetchLinkPreview;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Support\LinkPreviewFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class LinkPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rQAAAABJRU5ErkJggg==';

    public function test_link_preview_migration_is_reversible(): void
    {
        $this->assertTrue(Schema::hasColumn('messages', 'link_preview'));
        $this->assertTrue(Schema::hasColumn('messages', 'link_preview_image'));

        $migration = require database_path('migrations/2026_12_12_000001_add_link_preview_to_messages.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('messages', 'link_preview'));
        $this->assertFalse(Schema::hasColumn('messages', 'link_preview_image'));

        // Restaura el esquema para el resto de la suite.
        $migration->up();
        $this->assertTrue(Schema::hasColumn('messages', 'link_preview'));
        $this->assertTrue(Schema::hasColumn('messages', 'link_preview_image'));
    }

    public function test_job_fetch_success_saves_metadata_image_and_emits_event(): void
    {
        Storage::fake('local');
        Event::fake([MessagePreviewUpdated::class]);
        [$conversation, $creator] = $this->makeConversation();
        $message = $this->makeMessage($conversation, $creator);
        $png = $this->pngBytes();

        $this->bindResolver(['page.test' => ['93.184.216.34'], 'cdn.test' => ['93.184.216.35']]);
        Http::fake([
            'https://page.test/*' => Http::response(
                '<html><head>'
                .'<meta property="og:title" content="Título OG">'
                .'<meta property="og:description" content="Descripción OG">'
                .'<meta property="og:site_name" content="Sitio">'
                .'<meta property="og:image" content="https://cdn.test/img.png">'
                .'</head></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            ),
            'https://cdn.test/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        $job = new FetchLinkPreview($message->id, 'https://page.test/articulo');
        $job->handle(app(LinkPreviewFetcher::class));
        $message->refresh();

        $this->assertSame([
            'url' => 'https://page.test/articulo',
            'title' => 'Título OG',
            'description' => 'Descripción OG',
            'site_name' => 'Sitio',
        ], $message->link_preview);
        $this->assertIsString($message->link_preview_image);
        $this->assertStringStartsWith('link-previews/', $message->link_preview_image);
        $this->assertStringEndsWith('.png', $message->link_preview_image);
        Storage::disk('local')->assertExists($message->link_preview_image);

        Event::assertDispatched(MessagePreviewUpdated::class, function (MessagePreviewUpdated $event) use ($conversation, $message) {
            $payload = $event->broadcastWith();

            return $event->broadcastAs() === 'message.preview'
                && $event->broadcastOn()->name === 'private-conversation.'.$conversation->id
                && $payload === [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'link_preview' => [
                        'url' => 'https://page.test/articulo',
                        'title' => 'Título OG',
                        'description' => 'Descripción OG',
                        'site_name' => 'Sitio',
                        'image_url' => '/api/messages/'.$message->id.'/preview-image',
                    ],
                ]
                && !str_contains(json_encode($payload), 'link_preview_image')
                && !str_contains(json_encode($payload), (string) $message->link_preview_image);
        });
    }

    public function test_job_fetch_without_og_uses_title_and_description_fallbacks_and_truncates(): void
    {
        Storage::fake('local');
        Event::fake([MessagePreviewUpdated::class]);
        [$conversation, $creator] = $this->makeConversation();
        $message = $this->makeMessage($conversation, $creator);
        $longTitle = str_repeat('T', 250);
        $longDescription = str_repeat('D', 450);

        $this->bindResolver(['page.test' => ['93.184.216.34']]);
        Http::fake([
            'https://page.test/*' => Http::response(
                '<html><head><title>'.$longTitle.'</title>'
                .'<meta name="description" content="'.$longDescription.'"></head></html>',
                200,
                ['Content-Type' => 'text/html']
            ),
        ]);

        (new FetchLinkPreview($message->id, 'https://page.test/no-og'))->handle(app(LinkPreviewFetcher::class));
        $message->refresh();

        $this->assertSame('https://page.test/no-og', $message->link_preview['url']);
        $this->assertSame(str_repeat('T', 200), $message->link_preview['title']);
        $this->assertSame(str_repeat('D', 400), $message->link_preview['description']);
        $this->assertNull($message->link_preview['site_name']);
        $this->assertNull($message->link_preview_image);

        Event::assertDispatched(MessagePreviewUpdated::class, function (MessagePreviewUpdated $event) {
            $preview = $event->broadcastWith()['link_preview'];

            return is_array($preview)
                && $preview['site_name'] === null
                && $preview['image_url'] === null;
        });
    }

    public function test_job_without_network_keeps_message_and_emits_null_preview(): void
    {
        Storage::fake('local');
        Event::fake([MessagePreviewUpdated::class]);
        [$conversation, $creator] = $this->makeConversation();
        $message = $this->makeMessage($conversation, $creator);

        $this->bindResolver(['page.test' => ['93.184.216.34']]);
        Http::fake(function () {
            throw new ConnectionException('Could not resolve host');
        });

        (new FetchLinkPreview($message->id, 'https://page.test/sin-red'))->handle(app(LinkPreviewFetcher::class));
        $message->refresh();

        $this->assertNull($message->link_preview);
        $this->assertNull($message->link_preview_image);
        Event::assertDispatched(MessagePreviewUpdated::class, function (MessagePreviewUpdated $event) use ($conversation, $message) {
            $payload = $event->broadcastWith();

            return $event->broadcastAs() === 'message.preview'
                && $event->broadcastOn()->name === 'private-conversation.'.$conversation->id
                && $payload === [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'link_preview' => null,
                ];
        });
    }

    public function test_job_timeout_returns_null_preview_without_throwing(): void
    {
        Storage::fake('local');
        Event::fake([MessagePreviewUpdated::class]);
        [$conversation, $creator] = $this->makeConversation();
        $message = $this->makeMessage($conversation, $creator);

        $this->bindResolver(['page.test' => ['93.184.216.34']]);
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out after 5000 milliseconds');
        });

        (new FetchLinkPreview($message->id, 'https://page.test/lento'))->handle(app(LinkPreviewFetcher::class));
        $message->refresh();

        $this->assertNull($message->link_preview);
        $this->assertNull($message->link_preview_image);
        Event::assertDispatched(MessagePreviewUpdated::class, fn (MessagePreviewUpdated $event) => $event->broadcastWith()['link_preview'] === null);
    }

    public function test_html_larger_than_limit_is_rejected(): void
    {
        Storage::fake('local');
        Event::fake([MessagePreviewUpdated::class]);
        [$conversation, $creator] = $this->makeConversation();
        $message = $this->makeMessage($conversation, $creator);

        $this->bindResolver(['page.test' => ['93.184.216.34']]);
        Http::fake([
            'https://page.test/*' => Http::response(
                str_repeat('a', LinkPreviewFetcher::MAX_HTML_BYTES + 1),
                200,
                ['Content-Type' => 'text/html']
            ),
        ]);

        (new FetchLinkPreview($message->id, 'https://page.test/grande'))->handle(app(LinkPreviewFetcher::class));
        $message->refresh();

        $this->assertNull($message->link_preview);
        $this->assertNull($message->link_preview_image);
        Event::assertDispatched(MessagePreviewUpdated::class, fn (MessagePreviewUpdated $event) => $event->broadcastWith()['link_preview'] === null);
    }

    public function test_ssrf_blocks_private_ips_schemes_credentials_and_ports_without_requests(): void
    {
        Http::fake();
        $fetcher = new LinkPreviewFetcher();

        $blockedUrls = [
            'http://127.0.0.1/x',
            'http://10.0.0.5/x',
            'http://172.16.0.1/x',
            'http://192.168.1.5/x',
            'http://169.254.169.254/latest/meta-data',
            'http://0.0.0.0/x',
            'http://[::1]/',
            'http://[fc00::1]/',
            'http://[fe80::1]/',
            'http://[::ffff:127.0.0.1]/',
            'ftp://93.184.216.34/x',
            'file:///etc/passwd',
            'http://93.184.216.34:8080/x',
            'http://user:pass@93.184.216.34/x',
        ];

        foreach ($blockedUrls as $url) {
            $this->assertNull($fetcher->fetch($url), 'Debía bloquear '.$url);
        }

        $this->app->instance(LinkPreviewFetcher::class, new LinkPreviewFetcher(
            fn (string $host) => $host === 'privada.test' ? ['10.0.0.7'] : []
        ));
        $this->assertNull(app(LinkPreviewFetcher::class)->fetch('https://privada.test/x'));

        Http::assertNothingSent();
    }

    public function test_ssrf_revalidates_redirects_and_blocks_private_destination(): void
    {
        Http::fake([
            'https://public.test/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/internal']),
        ]);
        $this->bindResolver(['public.test' => ['93.184.216.34']]);

        $this->assertNull(app(LinkPreviewFetcher::class)->fetch('https://public.test/start'));

        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
    }

    public function test_follows_at_most_three_redirects(): void
    {
        Http::fake([
            'https://public.test/*' => Http::response('', 302, ['Location' => 'https://public.test/otra']),
        ]);
        $this->bindResolver(['public.test' => ['93.184.216.34']]);

        $this->assertNull(app(LinkPreviewFetcher::class)->fetch('https://public.test/inicio'));
        // Petición inicial + 3 redirecciones; la cuarta redirección se rechaza.
        Http::assertSentCount(4);
    }

    public function test_invalid_image_content_is_not_stored_and_preview_keeps_metadata(): void
    {
        Storage::fake('local');
        Event::fake([MessagePreviewUpdated::class]);
        [$conversation, $creator] = $this->makeConversation();
        $message = $this->makeMessage($conversation, $creator);

        $this->bindResolver(['page.test' => ['93.184.216.34'], 'cdn.test' => ['93.184.216.35']]);
        Http::fake([
            'https://page.test/*' => Http::response(
                '<html><head><meta property="og:title" content="Título"><meta property="og:image" content="https://cdn.test/falsa.png"></head></html>',
                200,
                ['Content-Type' => 'text/html']
            ),
            'https://cdn.test/*' => Http::response('<html><body>no es imagen</body></html>', 200, ['Content-Type' => 'image/png']),
        ]);

        (new FetchLinkPreview($message->id, 'https://page.test/articulo'))->handle(app(LinkPreviewFetcher::class));
        $message->refresh();

        $this->assertSame('Título', $message->link_preview['title']);
        $this->assertNull($message->link_preview_image);
        Event::assertDispatched(MessagePreviewUpdated::class, function (MessagePreviewUpdated $event) {
            $preview = $event->broadcastWith()['link_preview'];

            return is_array($preview) && $preview['image_url'] === null;
        });
    }

    public function test_image_larger_than_limit_is_not_stored(): void
    {
        Storage::fake('local');
        Event::fake([MessagePreviewUpdated::class]);
        [$conversation, $creator] = $this->makeConversation();
        $message = $this->makeMessage($conversation, $creator);

        $this->bindResolver(['page.test' => ['93.184.216.34'], 'cdn.test' => ['93.184.216.35']]);
        Http::fake([
            'https://page.test/*' => Http::response(
                '<html><head><meta property="og:title" content="Título"><meta property="og:image" content="https://cdn.test/gigante.png"></head></html>',
                200,
                ['Content-Type' => 'text/html']
            ),
            'https://cdn.test/*' => Http::response(
                str_repeat('a', LinkPreviewFetcher::MAX_IMAGE_BYTES + 1),
                200,
                ['Content-Type' => 'image/png']
            ),
        ]);

        (new FetchLinkPreview($message->id, 'https://page.test/articulo'))->handle(app(LinkPreviewFetcher::class));
        $message->refresh();

        $this->assertSame('Título', $message->link_preview['title']);
        $this->assertNull($message->link_preview_image);
        Event::assertDispatched(MessagePreviewUpdated::class, function (MessagePreviewUpdated $event) {
            $preview = $event->broadcastWith()['link_preview'];

            return is_array($preview) && $preview['image_url'] === null;
        });
    }

    public function test_preview_image_endpoint_requires_membership_and_serves_safe_headers(): void
    {
        Storage::fake('local');
        [$conversation, $creator, $member, $outsider] = $this->makeConversation();
        $png = $this->pngBytes();
        $key = 'link-previews/'.Str::uuid().'.png';
        Storage::disk('local')->put($key, $png);
        $message = $this->makeMessage($conversation, $creator, 'Enlace', [
            'link_preview' => ['url' => 'https://example.test', 'title' => 'T', 'description' => null, 'site_name' => null],
            'link_preview_image' => $key,
        ]);

        $this->actingAs($member)->get('/api/messages/'.$message->id.'/preview-image')
            ->assertOk()
            ->assertHeader('content-type', 'image/png')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertStreamedContent($png);

        $this->actingAs($outsider)->getJson('/api/messages/'.$message->id.'/preview-image')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/messages/'.$message->id.'/preview-image')->assertUnauthorized();
    }

    public function test_preview_image_endpoint_returns_404_when_missing_hidden_or_not_an_image(): void
    {
        Storage::fake('local');
        [$conversation, $creator, $member] = $this->makeConversation();
        $withoutImage = $this->makeMessage($conversation, $creator);

        $this->actingAs($member)->getJson('/api/messages/'.$withoutImage->id.'/preview-image')->assertNotFound();
        $this->actingAs($member)->getJson('/api/messages/99999999/preview-image')->assertNotFound();

        $missingKey = 'link-previews/'.Str::uuid().'.png';
        $missingFile = $this->makeMessage($conversation, $creator, 'Enlace', [
            'link_preview' => ['url' => 'https://example.test', 'title' => 'T', 'description' => null, 'site_name' => null],
            'link_preview_image' => $missingKey,
        ]);
        $this->actingAs($member)->getJson('/api/messages/'.$missingFile->id.'/preview-image')->assertNotFound();

        $htmlKey = 'link-previews/'.Str::uuid().'.png';
        Storage::disk('local')->put($htmlKey, '<html><body><script>alert(1)</script></body></html>');
        $htmlFile = $this->makeMessage($conversation, $creator, 'Enlace', [
            'link_preview' => ['url' => 'https://example.test', 'title' => 'T', 'description' => null, 'site_name' => null],
            'link_preview_image' => $htmlKey,
        ]);
        $response = $this->actingAs($member)->get('/api/messages/'.$htmlFile->id.'/preview-image');
        $response->assertNotFound();
        $this->assertStringNotContainsString('text/html', (string) $response->headers->get('content-type'));

        $hidden = $this->makeMessage($conversation, $creator, 'Oculto', [
            'link_preview' => ['url' => 'https://example.test', 'title' => 'T', 'description' => null, 'site_name' => null],
            'link_preview_image' => $htmlKey,
        ]);
        $hidden->deletedByUsers()->attach($member->id);
        $this->actingAs($member)->getJson('/api/messages/'.$hidden->id.'/preview-image')->assertNotFound();
    }

    public function test_sending_message_with_url_dispatches_one_preview_job_for_json_and_caption(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$conversation, $creator] = $this->makeConversation();

        $jsonResponse = $this->actingAs($creator)->postJson('/api/conversations/'.$conversation->id.'/messages', [
            'content' => 'Mira https://example.test/a.',
        ])->assertCreated();
        $jsonResponse->assertJsonPath('link_preview', null);

        Queue::assertPushed(FetchLinkPreview::class, function (FetchLinkPreview $job) use ($jsonResponse) {
            return $job->messageId === $jsonResponse->json('id')
                && $job->url === 'https://example.test/a'
                && $job->tries === 1
                && $job->afterCommit === true;
        });

        $multipart = $this->actingAs($creator)->post('/api/conversations/'.$conversation->id.'/messages', [
            'caption' => 'Adjunto https://example.test/caption',
            'attachment' => UploadedFile::fake()->createWithContent('nota.txt', 'texto adjunto'),
        ])->assertCreated();

        Queue::assertPushed(FetchLinkPreview::class, fn (FetchLinkPreview $job) => $job->messageId === $multipart->json('id')
            && $job->url === 'https://example.test/caption');

        $this->actingAs($creator)->postJson('/api/conversations/'.$conversation->id.'/messages', [
            'content' => 'Sin ningún enlace',
        ])->assertCreated();

        Queue::assertPushed(FetchLinkPreview::class, 2);
    }

    public function test_preview_event_is_emitted_after_job_and_failure_does_not_break_send(): void
    {
        Storage::fake('local');
        Event::fake([MessagePreviewUpdated::class]);
        [$conversation, $creator] = $this->makeConversation();
        $this->bindResolver(['page.test' => ['93.184.216.34']]);
        Http::fake(function () {
            throw new ConnectionException('sin salida a internet');
        });

        $response = $this->actingAs($creator)->postJson('/api/conversations/'.$conversation->id.'/messages', [
            'content' => 'Enlace https://page.test/caido',
        ])->assertCreated();
        $response->assertJsonPath('link_preview', null);

        $message = Message::find($response->json('id'));
        $this->assertNotNull($message);
        $this->assertNull($message->link_preview);
        $this->assertNull($message->link_preview_image);

        Event::assertDispatched(MessagePreviewUpdated::class, function (MessagePreviewUpdated $event) use ($message) {
            return $event->broadcastAs() === 'message.preview'
                && $event->broadcastWith() === [
                    'conversation_id' => $message->conversation_id,
                    'message_id' => $message->id,
                    'link_preview' => null,
                ];
        });
    }

    public function test_serialization_includes_link_preview_with_image_url_and_never_has_storage_key(): void
    {
        Storage::fake('local');
        [$conversation, $creator, $member] = $this->makeConversation();
        $png = $this->pngBytes();
        $key = 'link-previews/'.Str::uuid().'.png';
        Storage::disk('local')->put($key, $png);

        $old = $this->makeMessage($conversation, $creator, 'Mensaje antiguo');
        $withPreview = $this->makeMessage($conversation, $creator, 'Mensaje con enlace', [
            'link_preview' => [
                'url' => 'https://example.test/nota',
                'title' => 'Nota',
                'description' => 'Resumen',
                'site_name' => 'Sitio',
            ],
            'link_preview_image' => $key,
        ]);

        $list = $this->actingAs($member)->getJson('/api/conversations/'.$conversation->id.'/messages')->assertOk();
        $byId = collect($list->json())->keyBy('id');
        $this->assertNull($byId[$old->id]['link_preview']);
        $this->assertSame([
            'url' => 'https://example.test/nota',
            'title' => 'Nota',
            'description' => 'Resumen',
            'site_name' => 'Sitio',
            'image_url' => '/api/messages/'.$withPreview->id.'/preview-image',
        ], $byId[$withPreview->id]['link_preview']);
        $listEncoded = json_encode($list->json());
        $this->assertStringNotContainsString('link_preview_image', $listEncoded);
        $this->assertStringNotContainsString($key, $listEncoded);

        $conversations = $this->actingAs($member)->getJson('/api/conversations')->assertOk();
        $conversationPayload = collect($conversations->json())->firstWhere('id', $conversation->id);
        $this->assertSame('/api/messages/'.$withPreview->id.'/preview-image', $conversationPayload['latest_message']['link_preview']['image_url']);

        $loaded = $withPreview->load('user', 'attachment', 'mentions.user');
        $sentPayload = (new MessageSent($loaded))->broadcastWith();
        $newPayload = (new NewMessageNotification($loaded, $member->id))->broadcastWith();
        foreach ([$sentPayload, $newPayload] as $payload) {
            $this->assertSame([
                'url' => 'https://example.test/nota',
                'title' => 'Nota',
                'description' => 'Resumen',
                'site_name' => 'Sitio',
                'image_url' => '/api/messages/'.$withPreview->id.'/preview-image',
            ], $payload['message']['link_preview']);
            $encoded = json_encode($payload);
            $this->assertStringNotContainsString('link_preview_image', $encoded);
            $this->assertStringNotContainsString($key, $encoded);
        }
    }

    public function test_new_message_events_include_null_link_preview(): void
    {
        [$conversation, $creator, $member] = $this->makeConversation();
        Event::fake([MessageSent::class, NewMessageNotification::class]);

        $response = $this->actingAs($creator)->postJson('/api/conversations/'.$conversation->id.'/messages', [
            'content' => 'Sin enlace todavía',
        ])->assertCreated();

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($response) {
            $payload = $event->broadcastWith();

            return array_key_exists('link_preview', $payload['message'])
                && $payload['message']['link_preview'] === null
                && $payload['message']['id'] === $response->json('id');
        });
        Event::assertDispatched(NewMessageNotification::class, function (NewMessageNotification $event) use ($member) {
            $payload = $event->broadcastWith();

            return $event->recipientId === $member->id
                && array_key_exists('link_preview', $payload['message'])
                && $payload['message']['link_preview'] === null;
        });
    }

    /**
     * @return array{0: Conversation, 1: User, 2: User, 3: User}
     */
    private function makeConversation(): array
    {
        $creator = User::factory()->create(['phone' => '3000000200']);
        $member = User::factory()->create(['phone' => '3000000201']);
        $outsider = User::factory()->create(['phone' => '3000000202']);
        $conversation = Conversation::create(['is_group' => false, 'created_by' => $creator->id]);
        $conversation->participants()->attach([$creator->id, $member->id]);

        return [$conversation, $creator, $member, $outsider];
    }

    private function makeMessage(Conversation $conversation, User $author, string $content = 'Hola', array $extra = []): Message
    {
        return Message::create(array_merge([
            'conversation_id' => $conversation->id,
            'user_id' => $author->id,
            'content' => $content,
            'type' => 'text',
        ], $extra));
    }

    /**
     * Sustituye la resolución DNS real por IPs públicas ficticias para los dominios de prueba.
     *
     * @param  array<string, array<int, string>>  $map
     */
    private function bindResolver(array $map = []): void
    {
        $this->app->instance(LinkPreviewFetcher::class, new LinkPreviewFetcher(
            function (string $host) use ($map): array {
                if (isset($map[$host])) {
                    return $map[$host];
                }
                if (str_ends_with($host, '.test')) {
                    return ['93.184.216.34'];
                }

                return [];
            }
        ));
    }

    private function pngBytes(): string
    {
        $bytes = base64_decode(self::PNG_BASE64, true);
        $this->assertIsString($bytes);

        return $bytes;
    }
}
