<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\Sticker;
use App\Models\StickerCollection;
use App\Support\MediaMimeDetector;
use App\Support\StickerPresenter;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

/**
 * Stickers privados: colecciones, favoritos, copia y servicio autenticado de
 * imágenes. Toda la autorización se valida en backend.
 */
class StickerController extends Controller
{
    private const MAX_IMAGE_BYTES = 2621440;

    // Proporciones permitidas: 4:4 (cuadrado), 9:16 (vertical) y 16:9 (horizontal) con 3 % de tolerancia.
    private const SQUARE_RATIO = 1.0;

    private const PORTRAIT_RATIO = 0.5625;

    private const LANDSCAPE_RATIO = 16 / 9;

    private const RATIO_TOLERANCE = 0.03;

    private const RATIO_ERROR = 'Usa una imagen con proporción 4:4, 9:16 o 16:9.';

    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /**
     * Devuelve los favoritos y las colecciones del usuario con sus stickers.
     */
    #[OA\Get(
        path: '/api/stickers',
        summary: 'Listar stickers del usuario',
        description: 'Devuelve los favoritos propios y las colecciones del usuario con sus stickers. Cada sticker expone { id, image_url, width, height, is_favorite, collection_id }; width y height son null en stickers antiguos sin dimensiones guardadas (se tratan como 4:4); image_url es relativo (/api/stickers/{id}/image) o null y nunca se expone la clave de almacenamiento.',
        tags: ['Stickers'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Favoritos y colecciones del usuario',
                content: new OA\JsonContent(ref: '#/components/schemas/StickersIndexResponse')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function index(): JsonResponse
    {
        $user = Auth::user();
        $favorites = Sticker::where('user_id', $user->id)
            ->where('is_favorite', true)
            ->orderBy('id')
            ->get();
        $collections = StickerCollection::where('user_id', $user->id)
            ->with('stickers')
            ->orderBy('id')
            ->get();

        return response()->json([
            'favorites' => $favorites
                ->map(fn (Sticker $sticker) => StickerPresenter::data($sticker))
                ->values(),
            'collections' => $collections->map(fn (StickerCollection $collection) => [
                'id' => $collection->id,
                'name' => $collection->name,
                'stickers' => $collection->stickers
                    ->map(fn (Sticker $sticker) => StickerPresenter::data($sticker))
                    ->values(),
            ])->values(),
        ]);
    }

    /**
     * Sube una imagen JPEG/PNG/WebP/GIF de hasta 2.5 MiB y crea el sticker.
     */
    #[OA\Post(
        path: '/api/stickers',
        summary: 'Crear sticker',
        description: 'Crea un sticker propio a partir de una imagen JPEG, PNG, WebP o GIF detectada por contenido y de hasta 2,621,440 bytes. Se leen sus dimensiones reales y se exige proporción 4:4 (cuadrado), 9:16 (vertical) o 16:9 (horizontal) con 3 % de tolerancia; otra proporción responde 422 sin guardar archivo ni fila. La imagen se guarda en disco local privado. collection_id e is_favorite son opcionales; la colección debe pertenecer al usuario autenticado. Devuelve 201 con { id, image_url, width, height, is_favorite, collection_id } sin clave de almacenamiento.',
        tags: ['Stickers'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    type: 'object',
                    required: ['image'],
                    properties: [
                        new OA\Property(property: 'image', type: 'string', format: 'binary'),
                        new OA\Property(property: 'collection_id', type: 'integer', nullable: true),
                        new OA\Property(property: 'is_favorite', type: 'boolean', default: false),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Sticker creado',
                content: new OA\JsonContent(ref: '#/components/schemas/Sticker')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(
                response: 422,
                description: 'Imagen ausente, >2.5 MiB, MIME no permitido, proporción distinta de 4:4, 9:16 o 16:9 o colección ajena',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
            new OA\Response(response: 500, description: 'No se pudo guardar la imagen'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'image' => 'required|file',
            'collection_id' => 'sometimes|nullable|integer|min:1',
            'is_favorite' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();

        $user = Auth::user();
        $collectionId = isset($data['collection_id']) ? (int) $data['collection_id'] : null;
        $collectionError = $this->validateCollection($collectionId, (int) $user->id);
        if ($collectionError) {
            return $collectionError;
        }

        $file = $request->file('image');
        $validated = $this->validateImage($file);
        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        $disk = Storage::disk('local');
        $key = 'stickers/'.Str::uuid().'.'.$validated['extension'];
        if (!$disk->putFileAs('stickers', $file, basename($key))) {
            return response()->json(['message' => 'No se pudo guardar la imagen del sticker.'], 500);
        }

        try {
            $sticker = Sticker::create([
                'user_id' => $user->id,
                'sticker_collection_id' => $collectionId,
                'storage_key' => $key,
                'mime_type' => $validated['mime'],
                'size_bytes' => $validated['size'],
                'width' => $validated['width'],
                'height' => $validated['height'],
                'is_favorite' => $request->boolean('is_favorite'),
            ]);
        } catch (\Throwable) {
            $disk->delete($key);
            return response()->json(['message' => 'No se pudo guardar el sticker.'], 500);
        }

        return response()->json(StickerPresenter::data($sticker), 201);
    }

    /**
     * Actualiza favorito o colección del sticker propio.
     */
    #[OA\Patch(
        path: '/api/stickers/{stickerId}',
        summary: 'Actualizar sticker propio',
        description: 'Modifica is_favorite y/o collection_id (nullable para quitarlo de la colección). Sólo el dueño puede hacerlo; una colección ajena responde 422.',
        tags: ['Stickers'],
        parameters: [
            new OA\Parameter(
                name: 'stickerId',
                in: 'path',
                required: true,
                description: 'ID del sticker',
                schema: new OA\Schema(type: 'integer', example: 5)
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'is_favorite', type: 'boolean'),
                    new OA\Property(property: 'collection_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Sticker actualizado',
                content: new OA\JsonContent(ref: '#/components/schemas/Sticker')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'El sticker pertenece a otro usuario'),
            new OA\Response(response: 404, description: 'Sticker no encontrado'),
            new OA\Response(
                response: 422,
                description: 'Datos inválidos o colección ajena',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function update(Request $request, int $stickerId): JsonResponse
    {
        $sticker = Sticker::find($stickerId);
        if (!$sticker) {
            return response()->json(['message' => 'Sticker no encontrado.'], 404);
        }
        $user = Auth::user();
        if ((int) $sticker->user_id !== (int) $user->id) {
            return response()->json(['message' => 'No tienes acceso a este sticker.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'is_favorite' => 'sometimes|boolean',
            'collection_id' => 'sometimes|nullable|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();

        $collectionId = array_key_exists('collection_id', $data) && $data['collection_id'] !== null
            ? (int) $data['collection_id']
            : null;
        if ($collectionId !== null) {
            if ($collectionError = $this->validateCollection($collectionId, (int) $user->id)) {
                return $collectionError;
            }
        }

        $changes = [];
        if (array_key_exists('is_favorite', $data)) {
            $changes['is_favorite'] = $request->boolean('is_favorite');
        }
        if (array_key_exists('collection_id', $data)) {
            $changes['sticker_collection_id'] = $collectionId;
        }
        if ($changes !== []) {
            $sticker->update($changes);
        }

        return response()->json(StickerPresenter::data($sticker->fresh()));
    }

    /**
     * Borra un sticker propio sólo si no está usado en mensajes.
     */
    #[OA\Delete(
        path: '/api/stickers/{stickerId}',
        summary: 'Eliminar sticker propio',
        description: 'Elimina el sticker y su archivo sólo si pertenece al usuario y no está referenciado por ningún mensaje. Si está en uso responde 422 para no romper historiales.',
        tags: ['Stickers'],
        parameters: [
            new OA\Parameter(
                name: 'stickerId',
                in: 'path',
                required: true,
                description: 'ID del sticker',
                schema: new OA\Schema(type: 'integer', example: 5)
            ),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Sticker eliminado; sin contenido'),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'El sticker pertenece a otro usuario'),
            new OA\Response(response: 404, description: 'Sticker no encontrado'),
            new OA\Response(
                response: 422,
                description: 'El sticker está usado en mensajes',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function destroy(int $stickerId): JsonResponse|\Illuminate\Http\Response
    {
        $sticker = Sticker::find($stickerId);
        if (!$sticker) {
            return response()->json(['message' => 'Sticker no encontrado.'], 404);
        }
        $user = Auth::user();
        if ((int) $sticker->user_id !== (int) $user->id) {
            return response()->json(['message' => 'No tienes acceso a este sticker.'], 403);
        }
        if (Message::where('sticker_id', $sticker->id)->exists()) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['sticker' => ['El sticker está en uso en mensajes y no se puede eliminar.']],
            ], 422);
        }

        $key = $sticker->storage_key;
        $sticker->delete();
        if ($key) {
            Storage::disk('local')->delete($key);
        }

        return response()->noContent();
    }

    /**
     * Copia un sticker propio o recibido en una conversación del usuario.
     */
    #[OA\Post(
        path: '/api/stickers/{stickerId}/copy',
        summary: 'Copiar sticker',
        description: 'Crea una copia propia del sticker con nueva clave de almacenamiento. Se leen las dimensiones reales del archivo, se valida proporción 4:4, 9:16 o 16:9 (3 % de tolerancia; otra proporción responde 422 sin crear copia) y la copia conserva width y height. Permitido si el sticker es propio o aparece en un mensaje de una conversación de la que el usuario es miembro. collection_id e is_favorite son opcionales y la colección debe ser propia.',
        tags: ['Stickers'],
        parameters: [
            new OA\Parameter(
                name: 'stickerId',
                in: 'path',
                required: true,
                description: 'ID del sticker a copiar',
                schema: new OA\Schema(type: 'integer', example: 5)
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'collection_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'is_favorite', type: 'boolean', default: false),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Copia creada para el usuario autenticado',
                content: new OA\JsonContent(ref: '#/components/schemas/Sticker')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'El sticker no es propio ni accesible en una conversación del usuario'),
            new OA\Response(response: 404, description: 'Sticker o archivo no encontrado'),
            new OA\Response(
                response: 422,
                description: 'Datos inválidos, proporción distinta de 4:4, 9:16 o 16:9 o colección ajena',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
            new OA\Response(response: 500, description: 'No se pudo guardar la copia'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function copy(Request $request, int $stickerId): JsonResponse
    {
        $sticker = Sticker::find($stickerId);
        if (!$sticker) {
            return response()->json(['message' => 'Sticker no encontrado.'], 404);
        }
        $user = Auth::user();
        if (!$this->canAccessSticker($sticker, (int) $user->id, true)) {
            return response()->json(['message' => 'No tienes acceso a este sticker.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'collection_id' => 'sometimes|nullable|integer|min:1',
            'is_favorite' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        $collectionId = isset($data['collection_id']) ? (int) $data['collection_id'] : null;
        if ($collectionId !== null) {
            if ($collectionError = $this->validateCollection($collectionId, (int) $user->id)) {
                return $collectionError;
            }
        }

        $sourceKey = $sticker->storage_key;
        $disk = Storage::disk('local');
        if (!$this->isSafeStorageKey($sourceKey) || !$disk->exists($sourceKey)) {
            return response()->json(['message' => 'Sticker no encontrado.'], 404);
        }

        $extension = self::MIME_EXTENSIONS[$sticker->mime_type]
            ?? strtolower(pathinfo($sourceKey, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return response()->json(['message' => 'Sticker no encontrado.'], 404);
        }

        // Se validan las dimensiones reales antes de copiar el archivo para no dejar huérfanos.
        $dimensions = @getimagesize($disk->path($sourceKey));
        if (!is_array($dimensions) || ($dimensions[0] ?? 0) < 1 || ($dimensions[1] ?? 0) < 1) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['sticker' => ['Formato no permitido. Usa una imagen JPEG, PNG, WebP o GIF válida.']],
            ], 422);
        }
        $width = (int) $dimensions[0];
        $height = (int) $dimensions[1];
        if (!$this->isAllowedProportion($width, $height)) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['sticker' => [self::RATIO_ERROR]],
            ], 422);
        }

        $newKey = 'stickers/'.Str::uuid().'.'.$extension;
        if (!$disk->copy($sourceKey, $newKey)) {
            return response()->json(['message' => 'No se pudo guardar la copia del sticker.'], 500);
        }

        try {
            $copy = Sticker::create([
                'user_id' => $user->id,
                'sticker_collection_id' => $collectionId,
                'storage_key' => $newKey,
                'mime_type' => $sticker->mime_type,
                'size_bytes' => $sticker->size_bytes,
                'width' => $width,
                'height' => $height,
                'is_favorite' => $request->boolean('is_favorite'),
            ]);
        } catch (\Throwable) {
            $disk->delete($newKey);
            return response()->json(['message' => 'No se pudo guardar la copia del sticker.'], 500);
        }

        return response()->json(StickerPresenter::data($copy), 201);
    }

    /**
     * Crea una colección con nombre único por usuario.
     */
    #[OA\Post(
        path: '/api/sticker-collections',
        summary: 'Crear colección de stickers',
        description: 'Crea una colección propia con nombre de 1 a 60 caracteres, único entre las colecciones del mismo usuario. Un duplicado responde 422.',
        tags: ['Stickers'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 60, example: 'Favoritos del equipo'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Colección creada',
                content: new OA\JsonContent(ref: '#/components/schemas/StickerCollectionSummary')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(
                response: 422,
                description: 'Nombre vacío, >60 o duplicado para el usuario',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function storeCollection(Request $request): JsonResponse
    {
        $rawName = $request->input('name');
        if (is_string($rawName)) {
            $request->merge(['name' => trim($rawName)]);
        }
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|min:1|max:60',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        $user = Auth::user();
        $name = $data['name'];

        if (StickerCollection::where('user_id', $user->id)->where('name', $name)->exists()) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['name' => ['Ya existe una colección con ese nombre.']],
            ], 422);
        }

        try {
            $collection = StickerCollection::create(['user_id' => $user->id, 'name' => $name]);
        } catch (QueryException) {
            // Otra petición pudo crear la misma colección de forma concurrente.
            if (StickerCollection::where('user_id', $user->id)->where('name', $name)->exists()) {
                return response()->json([
                    'message' => 'Error de validación',
                    'errors' => ['name' => ['Ya existe una colección con ese nombre.']],
                ], 422);
            }
            throw new \RuntimeException('No se pudo crear la colección.');
        }

        return response()->json(['id' => $collection->id, 'name' => $collection->name], 201);
    }

    /**
     * Borra una colección propia; sus stickers quedan sin colección.
     */
    #[OA\Delete(
        path: '/api/sticker-collections/{collectionId}',
        summary: 'Eliminar colección de stickers',
        description: 'Elimina la colección propia; los stickers que contenía se conservan sin colección (collection_id null). Sólo el dueño puede eliminarla.',
        tags: ['Stickers'],
        parameters: [
            new OA\Parameter(
                name: 'collectionId',
                in: 'path',
                required: true,
                description: 'ID de la colección',
                schema: new OA\Schema(type: 'integer', example: 3)
            ),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Colección eliminada; sin contenido'),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'La colección pertenece a otro usuario'),
            new OA\Response(response: 404, description: 'Colección no encontrada'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function destroyCollection(int $collectionId): JsonResponse|\Illuminate\Http\Response
    {
        $collection = StickerCollection::find($collectionId);
        if (!$collection) {
            return response()->json(['message' => 'Colección no encontrada.'], 404);
        }
        $user = Auth::user();
        if ((int) $collection->user_id !== (int) $user->id) {
            return response()->json(['message' => 'No tienes acceso a esta colección.'], 403);
        }

        DB::transaction(function () use ($collection) {
            // Se limpian explícitamente además del nullOnDelete de la FK.
            Sticker::where('sticker_collection_id', $collection->id)
                ->update(['sticker_collection_id' => null]);
            $collection->delete();
        });

        return response()->noContent();
    }

    /**
     * Sirve la imagen privada a su dueño o a miembros con un mensaje que la usa.
     */
    #[OA\Get(
        path: '/api/stickers/{stickerId}/image',
        summary: 'Obtener imagen de sticker',
        description: 'Sirve el binario privado del sticker con el MIME real (JPEG, PNG, WebP o GIF), Cache-Control private, no-store y X-Content-Type-Options nosniff. Permitido al dueño o a miembros de una conversación con un mensaje que use el sticker; responde 404 si no existe, no hay acceso o el archivo no es una imagen permitida.',
        tags: ['Stickers'],
        parameters: [
            new OA\Parameter(
                name: 'stickerId',
                in: 'path',
                required: true,
                description: 'ID del sticker',
                schema: new OA\Schema(type: 'integer', example: 5)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Imagen privada del sticker', content: [
                new OA\MediaType(mediaType: 'image/jpeg', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/png', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/webp', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/gif', schema: new OA\Schema(type: 'string', format: 'binary')),
            ]),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 404, description: 'Sticker inexistente, sin acceso o archivo no válido'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function image(int $stickerId)
    {
        $sticker = Sticker::find($stickerId);
        if (!$sticker) {
            return response()->json(['message' => 'Sticker no encontrado.'], 404);
        }
        $user = Auth::user();
        if (!$this->canAccessSticker($sticker, (int) $user->id)) {
            return response()->json(['message' => 'Sticker no encontrado.'], 404);
        }

        $key = $sticker->storage_key;
        $disk = Storage::disk('local');
        if (!$this->isSafeStorageKey($key) || !$disk->exists($key)) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $actualMime = MediaMimeDetector::detect($disk->path($key));
        if (!in_array($actualMime, array_keys(self::MIME_EXTENSIONS), true)) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $stream = $disk->readStream($key);
        if (!is_resource($stream)) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $actualMime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Detecta el MIME real por contenido y valida tamaño, formato y proporción.
     *
     * @return array{mime: string, extension: string, size: int, width: int, height: int}|JsonResponse
     */
    private function validateImage(?UploadedFile $file): array|JsonResponse
    {
        if (!$file) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['image' => ['La imagen es obligatoria.']],
            ], 422);
        }
        $size = (int) $file->getSize();
        if ($size > self::MAX_IMAGE_BYTES) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['image' => ['La imagen no puede superar 2.5 MB (2,621,440 bytes).']],
            ], 422);
        }
        $mime = MediaMimeDetector::detect($file->getRealPath());
        if (!isset(self::MIME_EXTENSIONS[$mime])) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['image' => ['Formato no permitido. Usa una imagen JPEG, PNG, WebP o GIF válida.']],
            ], 422);
        }

        // getimagesize lee las dimensiones reales de JPEG, PNG, WebP y GIF sin cargar la imagen.
        $dimensions = @getimagesize($file->getRealPath());
        if (!is_array($dimensions) || ($dimensions[0] ?? 0) < 1 || ($dimensions[1] ?? 0) < 1) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['image' => ['Formato no permitido. Usa una imagen JPEG, PNG, WebP o GIF válida.']],
            ], 422);
        }
        $width = (int) $dimensions[0];
        $height = (int) $dimensions[1];
        if (!$this->isAllowedProportion($width, $height)) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['image' => [self::RATIO_ERROR]],
            ], 422);
        }

        return [
            'mime' => $mime,
            'extension' => self::MIME_EXTENSIONS[$mime],
            'size' => $size,
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * Acepta proporción 4:4 (≈1), 9:16 (≈0.5625) o 16:9 (≈1.7778) con 3 % de tolerancia.
     */
    private function isAllowedProportion(int $width, int $height): bool
    {
        if ($width < 1 || $height < 1) {
            return false;
        }
        $ratio = $width / $height;

        return abs($ratio - self::SQUARE_RATIO) <= self::RATIO_TOLERANCE
            || abs($ratio - self::PORTRAIT_RATIO) <= self::RATIO_TOLERANCE
            || abs($ratio - self::LANDSCAPE_RATIO) <= self::RATIO_TOLERANCE;
    }

    /**
     * Verifica que la colección exista y pertenezca al usuario.
     */
    private function validateCollection(?int $collectionId, int $userId): ?JsonResponse
    {
        if ($collectionId === null) {
            return null;
        }
        $exists = StickerCollection::whereKey($collectionId)->where('user_id', $userId)->exists();
        if (!$exists) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['collection_id' => ['La colección no existe o no te pertenece.']],
            ], 422);
        }

        return null;
    }

    /**
     * Acceso a un sticker: dueño o miembro de una conversación con un mensaje
     * que lo usa. Para copiar se exige además que el mensaje sea visible.
     */
    private function canAccessSticker(Sticker $sticker, int $userId, bool $onlyVisible = false): bool
    {
        if ((int) $sticker->user_id === $userId) {
            return true;
        }

        $query = Message::where('sticker_id', $sticker->id)
            ->whereHas('conversation', function ($query) use ($userId) {
                $query->whereHas('participants', fn ($participants) => $participants->whereKey($userId));
            });
        if ($onlyVisible) {
            $query->whereDoesntHave('deletedByUsers', fn ($deleted) => $deleted->where('user_id', $userId));
        }

        return $query->exists();
    }

    private function isSafeStorageKey(?string $key): bool
    {
        if (!is_string($key) || !str_starts_with($key, 'stickers/')) {
            return false;
        }
        $filename = substr($key, strlen('stickers/'));

        return $filename !== '' && basename($filename) === $filename && !str_contains($filename, '..');
    }
}
