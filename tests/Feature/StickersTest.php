<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Events\NewMessageNotification;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Sticker;
use App\Models\StickerCollection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StickersTest extends TestCase
{
    use RefreshDatabase;

    private const GIF_BASE64 = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function test_sticker_migrations_are_reversible(): void
    {
        $this->assertTrue(Schema::hasTable('sticker_collections'));
        $this->assertTrue(Schema::hasTable('stickers'));
        foreach (['id', 'user_id', 'name', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('sticker_collections', $column), 'sticker_collections.'.$column);
        }
        foreach (['id', 'user_id', 'sticker_collection_id', 'storage_key', 'mime_type', 'size_bytes', 'width', 'height', 'is_favorite', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('stickers', $column), 'stickers.'.$column);
        }
        $this->assertTrue(Schema::hasColumn('messages', 'sticker_id'));

        $addDimensions = require database_path('migrations/2026_12_14_000005_add_dimensions_to_stickers_table.php');
        $addStickerId = require database_path('migrations/2026_12_14_000003_add_sticker_id_to_messages.php');
        $createStickers = require database_path('migrations/2026_12_14_000002_create_stickers_table.php');
        $createCollections = require database_path('migrations/2026_12_14_000001_create_sticker_collections_table.php');

        $addDimensions->down();
        $this->assertFalse(Schema::hasColumn('stickers', 'width'));
        $this->assertFalse(Schema::hasColumn('stickers', 'height'));

        $addStickerId->down();
        $this->assertFalse(Schema::hasColumn('messages', 'sticker_id'));

        $createStickers->down();
        $this->assertFalse(Schema::hasTable('stickers'));

        $createCollections->down();
        $this->assertFalse(Schema::hasTable('sticker_collections'));

        // Restaura el esquema para el resto de la suite.
        $createCollections->up();
        $createStickers->up();
        $addStickerId->up();
        $addDimensions->up();
        $this->assertTrue(Schema::hasTable('sticker_collections'));
        $this->assertTrue(Schema::hasTable('stickers'));
        $this->assertTrue(Schema::hasColumn('stickers', 'width'));
        $this->assertTrue(Schema::hasColumn('stickers', 'height'));
        $this->assertTrue(Schema::hasColumn('messages', 'sticker_id'));
    }

    public function test_valid_upload_creates_sticker_with_content_detected_mime_and_no_storage_key(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $png = $this->pngBytes();

        // El formato se detecta por contenido; el nombre no decide la extensión guardada.
        $response = $this->actingAs($user)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('disfraz.txt', $png),
            'is_favorite' => true,
        ])->assertCreated();

        $id = $response->json('id');
        $response->assertExactJson([
            'id' => $id,
            'image_url' => '/api/stickers/'.$id.'/image',
            'width' => 1,
            'height' => 1,
            'is_favorite' => true,
            'collection_id' => null,
        ]);
        $this->assertStringNotContainsString('storage_key', (string) $response->getContent());

        $sticker = Sticker::findOrFail($id);
        $this->assertSame($user->id, $sticker->user_id);
        $this->assertSame('image/png', $sticker->mime_type);
        $this->assertSame(strlen($png), $sticker->size_bytes);
        $this->assertSame(1, $sticker->width);
        $this->assertSame(1, $sticker->height);
        $this->assertTrue($sticker->is_favorite);
        $this->assertStringStartsWith('stickers/', $sticker->storage_key);
        $this->assertStringEndsWith('.png', $sticker->storage_key);
        Storage::disk('local')->assertExists($sticker->storage_key);
        $this->assertArrayNotHasKey('storage_key', $sticker->toArray());

        $this->app['auth']->forgetGuards();
        $this->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('sticker.png', $png),
        ])->assertUnauthorized();
    }

    public function test_upload_size_boundary_and_fake_mime_are_enforced(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $png = $this->pngBytes();

        // Exactamente 2,621,440 bytes se acepta.
        $exact = UploadedFile::fake()->createWithContent('limite.png', $png);
        $exact->sizeToReport = 2621440;
        $this->actingAs($user)->post('/api/stickers', ['image' => $exact])
            ->assertCreated()
            ->assertJsonPath('is_favorite', false);
        $this->assertDatabaseHas('stickers', ['user_id' => $user->id, 'size_bytes' => 2621440]);

        // Un byte más se rechaza sin crear filas ni archivos huérfanos.
        $tooBig = UploadedFile::fake()->createWithContent('grande.png', $png);
        $tooBig->sizeToReport = 2621441;
        $this->actingAs($user)->post('/api/stickers', ['image' => $tooBig])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        // Contenido de texto declarado como JPG: MIME falsificado.
        $this->actingAs($user)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('falso.jpg', 'esto no es una imagen'),
        ])->assertUnprocessable()->assertJsonValidationErrors('image');

        // Falta imagen y tipos inválidos.
        $this->actingAs($user)->post('/api/stickers', [])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->actingAs($user)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('falso.png', 'texto'),
            'collection_id' => 'no-int',
            'is_favorite' => ['no-bool'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['collection_id', 'is_favorite']);

        $this->assertSame(1, Sticker::count());
        $this->assertCount(1, Storage::disk('local')->allFiles('stickers'));
    }

    public function test_valid_gif_upload_uses_gif_extension_and_rejects_fake_gif(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $gif = $this->gifBytes();

        // El formato se detecta por contenido, no por la extensión del nombre.
        $response = $this->actingAs($user)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('animado.txt', $gif),
        ])->assertCreated();

        $sticker = Sticker::findOrFail($response->json('id'));
        $this->assertSame('image/gif', $sticker->mime_type);
        $this->assertStringEndsWith('.gif', $sticker->storage_key);
        $this->assertSame(strlen($gif), $sticker->size_bytes);
        Storage::disk('local')->assertExists($sticker->storage_key);

        // La copia conserva el MIME y la extensión GIF.
        $copyResponse = $this->actingAs($user)
            ->postJson('/api/stickers/'.$sticker->id.'/copy')
            ->assertCreated();
        $copy = Sticker::findOrFail($copyResponse->json('id'));
        $this->assertSame('image/gif', $copy->mime_type);
        $this->assertStringEndsWith('.gif', $copy->storage_key);
        Storage::disk('local')->assertExists($copy->storage_key);

        // Contenido de texto declarado como GIF: MIME falsificado.
        $this->actingAs($user)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('falso.gif', 'esto no es un gif'),
        ])->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame(2, Sticker::count());
    }

    public function test_upload_accepts_4_4_9_16_and_16_9_png_with_real_dimensions(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        // Cuadrado 4:4 (512×512).
        $square = $this->actingAs($user)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('cuadrado.png', $this->pngBytes(512, 512)),
        ])->assertCreated();
        $squareId = $square->json('id');
        $square->assertExactJson([
            'id' => $squareId,
            'image_url' => '/api/stickers/'.$squareId.'/image',
            'width' => 512,
            'height' => 512,
            'is_favorite' => false,
            'collection_id' => null,
        ]);
        $this->assertDatabaseHas('stickers', [
            'id' => $squareId,
            'mime_type' => 'image/png',
            'width' => 512,
            'height' => 512,
        ]);

        // Vertical 9:16 (360×640).
        $vertical = $this->actingAs($user)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('vertical.png', $this->pngBytes(360, 640)),
        ])->assertCreated();
        $verticalId = $vertical->json('id');
        $vertical->assertExactJson([
            'id' => $verticalId,
            'image_url' => '/api/stickers/'.$verticalId.'/image',
            'width' => 360,
            'height' => 640,
            'is_favorite' => false,
            'collection_id' => null,
        ]);
        $this->assertDatabaseHas('stickers', [
            'id' => $verticalId,
            'mime_type' => 'image/png',
            'width' => 360,
            'height' => 640,
        ]);

        // Horizontal 16:9 (640×360).
        $horizontal = $this->actingAs($user)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('horizontal.png', $this->pngBytes(640, 360)),
        ])->assertCreated();
        $horizontalId = $horizontal->json('id');
        $horizontal->assertExactJson([
            'id' => $horizontalId,
            'image_url' => '/api/stickers/'.$horizontalId.'/image',
            'width' => 640,
            'height' => 360,
            'is_favorite' => false,
            'collection_id' => null,
        ]);
        $this->assertDatabaseHas('stickers', [
            'id' => $horizontalId,
            'mime_type' => 'image/png',
            'width' => 640,
            'height' => 360,
        ]);
        $this->assertSame(3, Sticker::count());
        $this->assertCount(3, Storage::disk('local')->allFiles('stickers'));
    }

    public function test_upload_rejects_invalid_proportion_with_clear_message_and_no_orphans(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        foreach ([[400, 300], [300, 400]] as [$width, $height]) {
            $response = $this->actingAs($user)->post('/api/stickers', [
                'image' => UploadedFile::fake()->createWithContent('invalida.png', $this->pngBytes($width, $height)),
            ])->assertUnprocessable()
                ->assertJsonValidationErrors('image')
                ->assertJsonPath('errors.image.0', 'Usa una imagen con proporción 4:4, 9:16 o 16:9.');
            $this->assertSame('Error de validación', $response->json('message'));
        }

        $this->assertSame(0, Sticker::count());
        $this->assertCount(0, Storage::disk('local')->allFiles('stickers'));
    }

    public function test_dimensions_are_serialized_in_library_messages_and_events_with_legacy_null(): void
    {
        Storage::fake('local');
        [$group, $creator, $member, $outsider] = $this->makeGroup();
        $verticalId = $this->actingAs($creator)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('alta.png', $this->pngBytes(360, 640)),
            'is_favorite' => true,
        ])->assertCreated()->json('id');

        // Sticker antiguo sin dimensiones guardadas: se serializa con null.
        $legacy = Sticker::create([
            'user_id' => $creator->id,
            'storage_key' => 'stickers/'.Str::uuid().'.png',
            'mime_type' => 'image/png',
            'size_bytes' => 10,
            'is_favorite' => true,
        ]);

        $library = $this->actingAs($creator)->getJson('/api/stickers')->assertOk();
        $favorites = collect($library->json('favorites'))->keyBy('id');
        $this->assertSame(360, $favorites[$verticalId]['width']);
        $this->assertSame(640, $favorites[$verticalId]['height']);
        $this->assertNull($favorites[$legacy->id]['width']);
        $this->assertNull($favorites[$legacy->id]['height']);
        $this->assertStringNotContainsString('storage_key', (string) $library->getContent());

        Event::fake([MessageSent::class, NewMessageNotification::class]);
        $expectedSummary = [
            'id' => $verticalId,
            'image_url' => '/api/stickers/'.$verticalId.'/image',
            'width' => 360,
            'height' => 640,
        ];
        $response = $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $verticalId,
        ])->assertCreated()->assertJsonPath('sticker', $expectedSummary);
        $messageId = $response->json('id');

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($messageId, $expectedSummary) {
            $payload = $event->broadcastWith();

            return $payload['message']['id'] === $messageId
                && $payload['message']['sticker'] === $expectedSummary
                && !str_contains(json_encode($payload), 'storage_key');
        });
        Event::assertDispatched(NewMessageNotification::class, function (NewMessageNotification $event) use ($messageId, $member, $expectedSummary) {
            $payload = $event->broadcastWith();

            return $event->recipientId === $member->id
                && $payload['message']['id'] === $messageId
                && $payload['message']['sticker'] === $expectedSummary
                && !str_contains(json_encode($payload), 'storage_key');
        });

        $history = $this->actingAs($member)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk();
        $historyMessage = collect($history->json())->firstWhere('id', $messageId);
        $this->assertSame($expectedSummary, $historyMessage['sticker']);
        $this->assertNotNull($outsider->id);
    }

    public function test_copy_preserves_dimensions_and_rejects_invalid_proportion_without_orphans(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $verticalId = $this->actingAs($owner)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('alta.png', $this->pngBytes(360, 640)),
        ])->assertCreated()->json('id');

        $copyResponse = $this->actingAs($owner)
            ->postJson('/api/stickers/'.$verticalId.'/copy')
            ->assertCreated()
            ->assertJsonPath('width', 360)
            ->assertJsonPath('height', 640);
        $copy = Sticker::findOrFail($copyResponse->json('id'));
        $source = Sticker::findOrFail($verticalId);
        $this->assertSame(360, $copy->width);
        $this->assertSame(640, $copy->height);
        $this->assertSame($source->width, $copy->width);
        $this->assertSame($source->height, $copy->height);
        $this->assertNotSame($source->storage_key, $copy->storage_key);
        Storage::disk('local')->assertExists($copy->storage_key);

        // Horizontal 16:9 (640×360): la copia conserva dimensiones y proporción.
        $horizontalId = $this->actingAs($owner)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('horizontal.png', $this->pngBytes(640, 360)),
        ])->assertCreated()->json('id');
        $horizontalCopyResponse = $this->actingAs($owner)
            ->postJson('/api/stickers/'.$horizontalId.'/copy')
            ->assertCreated()
            ->assertJsonPath('width', 640)
            ->assertJsonPath('height', 360);
        $horizontalCopy = Sticker::findOrFail($horizontalCopyResponse->json('id'));
        $horizontalSource = Sticker::findOrFail($horizontalId);
        $this->assertSame(640, $horizontalCopy->width);
        $this->assertSame(360, $horizontalCopy->height);
        $this->assertSame($horizontalSource->width, $horizontalCopy->width);
        $this->assertSame($horizontalSource->height, $horizontalCopy->height);
        $this->assertNotSame($horizontalSource->storage_key, $horizontalCopy->storage_key);
        Storage::disk('local')->assertExists($horizontalCopy->storage_key);

        // Sticker heredado con proporción inválida: 422 y sin copia ni archivo nuevos.
        $invalidKey = 'stickers/'.Str::uuid().'.png';
        $invalidPng = $this->pngBytes(400, 300);
        Storage::disk('local')->put($invalidKey, $invalidPng);
        $invalid = Sticker::create([
            'user_id' => $owner->id,
            'storage_key' => $invalidKey,
            'mime_type' => 'image/png',
            'size_bytes' => strlen($invalidPng),
            'is_favorite' => false,
        ]);
        $countBefore = Sticker::count();
        $filesBefore = count(Storage::disk('local')->allFiles('stickers'));

        $this->actingAs($owner)->postJson('/api/stickers/'.$invalid->id.'/copy')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sticker')
            ->assertJsonPath('errors.sticker.0', 'Usa una imagen con proporción 4:4, 9:16 o 16:9.');

        $this->assertSame($countBefore, Sticker::count());
        $this->assertSame($filesBefore, count(Storage::disk('local')->allFiles('stickers')));
    }

    public function test_collections_are_unique_per_user_and_ownership_is_enforced(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $created = $this->actingAs($owner)->postJson('/api/sticker-collections', ['name' => '  Personas  '])
            ->assertCreated();
        $collectionId = $created->json('id');
        $created->assertExactJson(['id' => $collectionId, 'name' => 'Personas']);

        // Duplicado para el mismo usuario (incluido con espacios) → 422.
        $this->actingAs($owner)->postJson('/api/sticker-collections', ['name' => 'Personas'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
        // Otro usuario puede usar el mismo nombre.
        $this->actingAs($other)->postJson('/api/sticker-collections', ['name' => 'Personas'])
            ->assertCreated()
            ->assertJsonPath('name', 'Personas');

        // Límites de nombre.
        $this->actingAs($owner)->postJson('/api/sticker-collections', ['name' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->actingAs($owner)->postJson('/api/sticker-collections', ['name' => str_repeat('A', 61)])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->actingAs($owner)->postJson('/api/sticker-collections', ['name' => str_repeat('B', 60)])
            ->assertCreated();

        // Subir a colección ajena → 422.
        $this->actingAs($other)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('sticker.png', $this->pngBytes()),
            'collection_id' => $collectionId,
        ])->assertUnprocessable()->assertJsonValidationErrors('collection_id');

        // PATCH con colección ajena → 422; propia → 200.
        $stickerId = $this->uploadSticker($other)->json('id');
        $this->actingAs($other)->patchJson('/api/stickers/'.$stickerId, ['collection_id' => $collectionId])
            ->assertUnprocessable()->assertJsonValidationErrors('collection_id');
        $ownCollection = StickerCollection::where('user_id', $other->id)->firstOrFail();
        $this->actingAs($other)->patchJson('/api/stickers/'.$stickerId, ['collection_id' => $ownCollection->id])
            ->assertOk()->assertJsonPath('collection_id', $ownCollection->id);

        // Copiar con colección ajena → 422.
        $this->actingAs($other)->postJson('/api/stickers/'.$stickerId.'/copy', ['collection_id' => $collectionId])
            ->assertUnprocessable()->assertJsonValidationErrors('collection_id');

        // Borrar colección ajena → 403; propia → 204 y sus stickers quedan sin colección.
        $this->actingAs($other)->deleteJson('/api/sticker-collections/'.$collectionId)->assertForbidden();
        $this->actingAs($owner)->deleteJson('/api/sticker-collections/999999')->assertNotFound();
        $this->actingAs($owner)->post('/api/stickers', [
            'image' => UploadedFile::fake()->createWithContent('en-coleccion.png', $this->pngBytes()),
            'collection_id' => $collectionId,
        ])->assertCreated();
        $inCollection = Sticker::where('sticker_collection_id', $collectionId)->firstOrFail();
        $this->actingAs($owner)->deleteJson('/api/sticker-collections/'.$collectionId)->assertNoContent();
        $this->assertNull($inCollection->fresh()->sticker_collection_id);
        $this->assertDatabaseMissing('sticker_collections', ['id' => $collectionId]);
        $this->assertDatabaseHas('stickers', ['id' => $inCollection->id]);

        $this->app['auth']->forgetGuards();
        $this->deleteJson('/api/sticker-collections/'.$ownCollection->id)->assertUnauthorized();
    }

    public function test_index_lists_favorites_and_collections_independently_without_storage_key(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $other = User::factory()->create();

        $collectionId = $this->actingAs($user)
            ->postJson('/api/sticker-collections', ['name' => 'Reacciones'])
            ->assertCreated()->json('id');
        $favoriteInCollection = $this->uploadSticker($user, [
            'collection_id' => $collectionId,
            'is_favorite' => true,
        ])->assertCreated()->json('id');
        $plainInCollection = $this->uploadSticker($user, [
            'collection_id' => $collectionId,
        ])->assertCreated()->json('id');
        $favoriteOnly = $this->uploadSticker($user, ['is_favorite' => true])
            ->assertCreated()->json('id');
        // Sticker de otro usuario no aparece en el listado.
        $this->uploadSticker($other, ['is_favorite' => true])->assertCreated();

        $response = $this->actingAs($user)->getJson('/api/stickers')->assertOk();
        $payload = $response->json();

        $this->assertSame([$favoriteInCollection, $favoriteOnly], array_column($payload['favorites'], 'id'));
        $this->assertCount(1, $payload['collections']);
        $this->assertSame($collectionId, $payload['collections'][0]['id']);
        $this->assertSame('Reacciones', $payload['collections'][0]['name']);
        $this->assertSame([$favoriteInCollection, $plainInCollection], array_column($payload['collections'][0]['stickers'], 'id'));
        $this->assertSame([
            'id' => $favoriteInCollection,
            'image_url' => '/api/stickers/'.$favoriteInCollection.'/image',
            'width' => 1,
            'height' => 1,
            'is_favorite' => true,
            'collection_id' => $collectionId,
        ], $payload['favorites'][0]);
        $this->assertStringNotContainsString('storage_key', (string) $response->getContent());
        foreach (Sticker::all() as $sticker) {
            $this->assertStringNotContainsString($sticker->storage_key, (string) $response->getContent());
        }

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/stickers')->assertUnauthorized();
    }

    public function test_favorite_and_collection_can_be_toggled_only_by_owner(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $stickerId = $this->uploadSticker($owner)->assertCreated()->json('id');
        $collectionId = $this->actingAs($owner)
            ->postJson('/api/sticker-collections', ['name' => 'Mias'])
            ->assertCreated()->json('id');

        $this->actingAs($owner)->patchJson('/api/stickers/'.$stickerId, ['is_favorite' => true])
            ->assertOk()
            ->assertExactJson([
                'id' => $stickerId,
                'image_url' => '/api/stickers/'.$stickerId.'/image',
                'width' => 1,
                'height' => 1,
                'is_favorite' => true,
                'collection_id' => null,
            ]);
        $this->actingAs($owner)->patchJson('/api/stickers/'.$stickerId, ['collection_id' => $collectionId])
            ->assertOk()->assertJsonPath('is_favorite', true)->assertJsonPath('collection_id', $collectionId);
        // Favorito y colección son independientes: quitar de favoritos conserva la colección.
        $this->actingAs($owner)->patchJson('/api/stickers/'.$stickerId, ['is_favorite' => false])
            ->assertOk()->assertJsonPath('is_favorite', false)->assertJsonPath('collection_id', $collectionId);
        // collection_id null lo saca de la colección.
        $this->actingAs($owner)->patchJson('/api/stickers/'.$stickerId, ['collection_id' => null])
            ->assertOk()->assertJsonPath('collection_id', null);

        $this->actingAs($other)->patchJson('/api/stickers/'.$stickerId, ['is_favorite' => true])
            ->assertForbidden();
        $this->actingAs($owner)->patchJson('/api/stickers/999999', ['is_favorite' => true])
            ->assertNotFound();
        $this->actingAs($owner)->patchJson('/api/stickers/'.$stickerId, ['is_favorite' => 'quizá'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_favorite');

        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/stickers/'.$stickerId, ['is_favorite' => true])->assertUnauthorized();
    }

    public function test_copy_allows_own_and_visible_sticker_and_rejects_foreign_without_orphans(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();

        // Copia propia con nueva clave y favorito/colección propias.
        $sticker = $this->makeSticker($owner);
        $collection = StickerCollection::create(['user_id' => $owner->id, 'name' => 'Copias']);
        $ownCopy = $this->actingAs($owner)->postJson('/api/stickers/'.$sticker->id.'/copy', [
            'collection_id' => $collection->id,
            'is_favorite' => true,
        ])->assertCreated();
        $ownCopyId = $ownCopy->json('id');
        $ownCopy->assertExactJson([
            'id' => $ownCopyId,
            'image_url' => '/api/stickers/'.$ownCopyId.'/image',
            'width' => 1,
            'height' => 1,
            'is_favorite' => true,
            'collection_id' => $collection->id,
        ]);
        $copied = Sticker::findOrFail($ownCopyId);
        $this->assertSame($owner->id, $copied->user_id);
        $this->assertNotSame($sticker->storage_key, $copied->storage_key);
        $this->assertStringStartsWith('stickers/', $copied->storage_key);
        Storage::disk('local')->assertExists($sticker->storage_key);
        Storage::disk('local')->assertExists($copied->storage_key);
        $this->assertSame($sticker->mime_type, $copied->mime_type);
        $this->assertSame($sticker->size_bytes, $copied->size_bytes);

        // Copia visible: sticker ajeno enviado en una conversación del usuario.
        $conversation = Conversation::create(['is_group' => false, 'created_by' => $owner->id]);
        $conversation->participants()->attach([$owner->id, $member->id]);
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $owner->id,
            'content' => '',
            'type' => 'sticker',
            'sticker_id' => $sticker->id,
        ]);
        $this->assertNotNull($message->id);

        $visibleCopyResponse = $this->actingAs($member)
            ->postJson('/api/stickers/'.$sticker->id.'/copy')
            ->assertCreated()
            ->assertJsonPath('is_favorite', false)
            ->assertJsonPath('collection_id', null);
        $visibleCopy = Sticker::findOrFail($visibleCopyResponse->json('id'));
        $this->assertSame($member->id, $visibleCopy->user_id);
        $this->assertNotSame($sticker->storage_key, $visibleCopy->storage_key);
        Storage::disk('local')->assertExists($visibleCopy->storage_key);

        // Ajeno sin conversación visible: 403, sin fila ni archivo nuevos.
        $filesBefore = count(Storage::disk('local')->allFiles('stickers'));
        $countBefore = Sticker::count();
        $this->actingAs($outsider)->postJson('/api/stickers/'.$sticker->id.'/copy', ['is_favorite' => true])
            ->assertForbidden();
        $this->assertSame($countBefore, Sticker::count());
        $this->assertSame($filesBefore, count(Storage::disk('local')->allFiles('stickers')));

        $this->actingAs($member)->postJson('/api/stickers/999999/copy')->assertNotFound();
        $this->actingAs($member)->postJson('/api/stickers/'.$sticker->id.'/copy', ['is_favorite' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_favorite');

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/stickers/'.$sticker->id.'/copy')->assertUnauthorized();
    }

    public function test_delete_blocks_sticker_used_by_message_and_removes_free_sticker_file(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $conversation = Conversation::create(['is_group' => false, 'created_by' => $owner->id]);
        $conversation->participants()->attach([$owner->id, $other->id]);

        $used = $this->makeSticker($owner);
        Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $owner->id,
            'content' => '',
            'type' => 'sticker',
            'sticker_id' => $used->id,
        ]);

        $this->actingAs($owner)->deleteJson('/api/stickers/'.$used->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sticker');
        $this->assertDatabaseHas('stickers', ['id' => $used->id]);
        Storage::disk('local')->assertExists($used->storage_key);

        $free = $this->makeSticker($owner);
        $this->actingAs($other)->deleteJson('/api/stickers/'.$free->id)->assertForbidden();
        $this->actingAs($owner)->deleteJson('/api/stickers/999999')->assertNotFound();
        $this->actingAs($owner)->deleteJson('/api/stickers/'.$free->id)->assertNoContent();
        $this->assertDatabaseMissing('stickers', ['id' => $free->id]);
        Storage::disk('local')->assertMissing($free->storage_key);

        $this->app['auth']->forgetGuards();
        $this->deleteJson('/api/stickers/'.$used->id)->assertUnauthorized();
    }

    public function test_send_sticker_is_exclusive_owned_and_serialized_in_rest_and_events_without_storage_key(): void
    {
        Storage::fake('local');
        [$group, $creator, $member, $outsider] = $this->makeGroup();
        $sticker = $this->makeSticker($creator);
        $sticker->update(['is_favorite' => true]);
        Event::fake([MessageSent::class, NewMessageNotification::class]);

        $response = $this->actingAs($creator)
            ->postJson('/api/conversations/'.$group->id.'/messages', ['sticker_id' => $sticker->id])
            ->assertCreated()
            ->assertJsonPath('type', 'sticker')
            ->assertJsonPath('content', '')
            ->assertJsonPath('attachment', null)
            ->assertJsonPath('sticker', [
                'id' => $sticker->id,
                'image_url' => '/api/stickers/'.$sticker->id.'/image',
                'width' => 1,
                'height' => 1,
            ]);
        $messageId = $response->json('id');
        $this->assertSame(['id', 'image_url', 'width', 'height'], array_keys($response->json('sticker')));
        $this->assertStringNotContainsString('storage_key', (string) $response->getContent());
        $this->assertStringNotContainsString($sticker->storage_key, (string) $response->getContent());
        $this->assertDatabaseHas('messages', [
            'id' => $messageId,
            'conversation_id' => $group->id,
            'user_id' => $creator->id,
            'type' => 'sticker',
            'content' => '',
            'sticker_id' => $sticker->id,
        ]);

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($messageId, $sticker) {
            $payload = $event->broadcastWith();

            return $event->broadcastAs() === 'message.sent'
                && $payload['message']['id'] === $messageId
                && $payload['message']['type'] === 'sticker'
                && $payload['message']['content'] === ''
                && $payload['message']['sticker'] === [
                    'id' => $sticker->id,
                    'image_url' => '/api/stickers/'.$sticker->id.'/image',
                    'width' => 1,
                    'height' => 1,
                ]
                && !str_contains(json_encode($payload), 'storage_key')
                && !str_contains(json_encode($payload), $sticker->storage_key);
        });
        Event::assertDispatched(NewMessageNotification::class, function (NewMessageNotification $event) use ($messageId, $member, $sticker) {
            $payload = $event->broadcastWith();

            return $event->recipientId === $member->id
                && $event->broadcastAs() === 'message.new'
                && $payload['message']['id'] === $messageId
                && $payload['message']['sticker'] === [
                    'id' => $sticker->id,
                    'image_url' => '/api/stickers/'.$sticker->id.'/image',
                    'width' => 1,
                    'height' => 1,
                ]
                && !str_contains(json_encode($payload), 'storage_key')
                && !str_contains(json_encode($payload), $sticker->storage_key);
        });

        // Historial REST: mismo sticker y sin clave de almacenamiento.
        $list = $this->actingAs($member)->getJson('/api/conversations/'.$group->id.'/messages')->assertOk();
        $payload = collect($list->json())->firstWhere('id', $messageId);
        $this->assertSame([
            'id' => $sticker->id,
            'image_url' => '/api/stickers/'.$sticker->id.'/image',
            'width' => 1,
            'height' => 1,
        ], $payload['sticker']);
        $this->assertStringNotContainsString($sticker->storage_key, (string) $list->getContent());

        // Último mensaje de la lista de conversaciones.
        $conversations = $this->actingAs($member)->getJson('/api/conversations')->assertOk();
        $conversationPayload = collect($conversations->json())->firstWhere('id', $group->id);
        $this->assertSame('/api/stickers/'.$sticker->id.'/image', $conversationPayload['latest_message']['sticker']['image_url']);

        // Un mensaje de texto sigue exponiendo sticker: null.
        $textResponse = $this->actingAs($creator)
            ->postJson('/api/conversations/'.$group->id.'/messages', ['content' => 'Hola'])
            ->assertCreated()
            ->assertJsonPath('sticker', null);
        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($textResponse) {
            $payload = $event->broadcastWith();

            return $payload['message']['id'] === $textResponse->json('id')
                && array_key_exists('sticker', $payload['message'])
                && $payload['message']['sticker'] === null;
        });

        // Validaciones de exclusividad y propiedad del sticker.
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $sticker->id,
            'content' => 'texto prohibido',
        ])->assertUnprocessable();
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $sticker->id,
            'caption' => 'caption prohibida',
        ])->assertUnprocessable();
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $sticker->id,
            'attachment' => UploadedFile::fake()->createWithContent('nota.txt', 'texto'),
        ])->assertUnprocessable();
        $this->actingAs($member)->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $sticker->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('sticker_id');
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => 999999,
        ])->assertUnprocessable()->assertJsonValidationErrors('sticker_id');
        $this->actingAs($outsider)->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $sticker->id,
        ])->assertForbidden();

        $this->assertSame(2, Message::where('conversation_id', $group->id)->count());

        // Grupo archivado: no se envían stickers.
        $group->update(['archived_at' => now()]);
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $sticker->id,
        ])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/conversations/'.$group->id.'/messages', [
            'sticker_id' => $sticker->id,
        ])->assertUnauthorized();
    }

    public function test_sticker_image_endpoint_serves_owner_and_members_with_private_headers_and_hides_non_members(): void
    {
        Storage::fake('local');
        [$group, $owner, $member, $outsider] = $this->makeGroup();
        $sticker = $this->makeSticker($owner);
        $png = $this->pngBytes();
        Message::create([
            'conversation_id' => $group->id,
            'user_id' => $owner->id,
            'content' => '',
            'type' => 'sticker',
            'sticker_id' => $sticker->id,
        ]);

        $this->actingAs($owner)->get('/api/stickers/'.$sticker->id.'/image')
            ->assertOk()
            ->assertHeader('content-type', 'image/png')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertStreamedContent($png);

        $this->actingAs($member)->get('/api/stickers/'.$sticker->id.'/image')
            ->assertOk()
            ->assertHeader('content-type', 'image/png')
            ->assertStreamedContent($png);

        // No miembro ni dueño: 404 indistinguible de inexistente.
        $this->actingAs($outsider)->getJson('/api/stickers/'.$sticker->id.'/image')->assertNotFound();
        $this->actingAs($owner)->getJson('/api/stickers/999999/image')->assertNotFound();

        // Archivo con contenido que no es imagen permitida: nunca se sirve como HTML.
        $badKey = 'stickers/'.Str::uuid().'.png';
        Storage::disk('local')->put($badKey, '<html><body><script>alert(1)</script></body></html>');
        $bad = Sticker::create([
            'user_id' => $owner->id,
            'storage_key' => $badKey,
            'mime_type' => 'image/png',
            'size_bytes' => 48,
        ]);
        $badResponse = $this->actingAs($owner)->get('/api/stickers/'.$bad->id.'/image');
        $badResponse->assertNotFound();
        $this->assertStringNotContainsString('text/html', (string) $badResponse->headers->get('content-type'));

        // Archivo ausente: 404.
        $missing = Sticker::create([
            'user_id' => $owner->id,
            'storage_key' => 'stickers/'.Str::uuid().'.png',
            'mime_type' => 'image/png',
            'size_bytes' => 10,
        ]);
        $this->actingAs($owner)->getJson('/api/stickers/'.$missing->id.'/image')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/stickers/'.$sticker->id.'/image')->assertUnauthorized();
    }

    public function test_sticker_image_endpoint_serves_gif_with_private_headers(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $gif = $this->gifBytes();
        $key = 'stickers/'.Str::uuid().'.gif';
        Storage::disk('local')->put($key, $gif);
        $sticker = Sticker::create([
            'user_id' => $owner->id,
            'sticker_collection_id' => null,
            'storage_key' => $key,
            'mime_type' => 'image/gif',
            'size_bytes' => strlen($gif),
            'is_favorite' => false,
        ]);

        $this->actingAs($owner)->get('/api/stickers/'.$sticker->id.'/image')
            ->assertOk()
            ->assertHeader('content-type', 'image/gif')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertStreamedContent($gif);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/stickers/'.$sticker->id.'/image')->assertUnauthorized();
    }

    /**
     * @return array{0: Conversation, 1: User, 2: User, 3: User}
     */
    private function makeGroup(): array
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $group = Conversation::create(['name' => 'Stickers', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        $group->participants()->attach($member->id, ['role' => 'member']);

        return [$group, $creator, $member, $outsider];
    }

    private function makeSticker(User $user, array $attributes = []): Sticker
    {
        $key = 'stickers/'.Str::uuid().'.png';
        $png = $this->pngBytes();
        Storage::disk('local')->put($key, $png);

        return Sticker::create(array_merge([
            'user_id' => $user->id,
            'sticker_collection_id' => null,
            'storage_key' => $key,
            'mime_type' => 'image/png',
            'size_bytes' => strlen($png),
            'width' => 1,
            'height' => 1,
            'is_favorite' => false,
        ], $attributes));
    }

    private function uploadSticker(User $user, array $extra = [])
    {
        return $this->actingAs($user)->post('/api/stickers', array_merge([
            'image' => UploadedFile::fake()->createWithContent('sticker.png', $this->pngBytes()),
        ], $extra));
    }

    /**
     * Genera un PNG RGB real con las dimensiones indicadas (IHDR + IDAT comprimido con zlib).
     */
    private function pngBytes(int $width = 1, int $height = 1): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        };

        $row = "\x00".str_repeat("\xff\xff\xff", $width);
        $raw = str_repeat($row, $height);
        $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', $ihdr)
            .$chunk('IDAT', gzcompress($raw, 9))
            .$chunk('IEND', '');
    }

    private function gifBytes(): string
    {
        $bytes = base64_decode(self::GIF_BASE64, true);
        $this->assertIsString($bytes);

        return $bytes;
    }
}
