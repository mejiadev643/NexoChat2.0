<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use OpenApi\Attributes as OA;

class AvatarController extends Controller
{
    private const MIME_BY_EXTENSION = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    #[OA\Get(
        path: '/api/users/{userId}/avatar',
        summary: 'Obtener avatar personal privado',
        description: 'Requiere sesión. Permite el avatar propio o de otro usuario con quien se comparte una conversación/grupo actual; aparecer en búsqueda no concede acceso. Devuelve sólo JPEG, PNG o WebP con Cache-Control private, no-store y X-Content-Type-Options nosniff; 404 sin foto o recurso no visible. No expone la clave de storage.',
        tags: ['Perfil'],
        parameters: [new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Imagen privada', content: [
                new OA\MediaType(mediaType: 'image/jpeg', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/png', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/webp', schema: new OA\Schema(type: 'string', format: 'binary')),
            ]),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 404, description: 'Foto ausente o usuario no visible'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function userAvatar(Request $request, int $userId)
    {
        $target = User::find($userId);
        if (!$target || !$target->avatar) return response()->json(['message' => 'Avatar no encontrado.'], 404);

        if ((int) $target->id !== (int) $request->user()->id && !$this->sharesConversationWith($target, (int) $request->user()->id)) {
            return response()->json(['message' => 'Avatar no encontrado.'], 404);
        }

        return $this->streamPrivateImage($target->avatar, 'profile-avatars');
    }

    #[OA\Get(
        path: '/api/conversations/{conversationId}/avatar',
        summary: 'Obtener avatar privado del grupo',
        description: 'Requiere sesión y membresía actual. Devuelve sólo JPEG, PNG o WebP con Cache-Control private, no-store y X-Content-Type-Options nosniff; 403 para no miembro y 404 sin grupo/foto. No expone la clave de storage.',
        tags: ['Grupos'],
        parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Imagen privada', content: [
                new OA\MediaType(mediaType: 'image/jpeg', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/png', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/webp', schema: new OA\Schema(type: 'string', format: 'binary')),
            ]),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'No miembro actual'),
            new OA\Response(response: 404, description: 'Grupo o foto no encontrados'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function conversationAvatar(Request $request, int $conversationId)
    {
        $conversation = Conversation::where('is_group', true)->find($conversationId);
        if (!$conversation) return response()->json(['message' => 'Grupo no encontrado.'], 404);
        if (!$conversation->isMember((int) $request->user()->id)) return response()->json(['message' => 'No tienes acceso a este grupo.'], 403);
        if (!$conversation->avatar) return response()->json(['message' => 'Avatar no encontrado.'], 404);

        return $this->streamPrivateImage($conversation->avatar, 'group-avatars');
    }

    private function sharesConversationWith(User $target, int $viewerId): bool
    {
        return Conversation::query()
            ->whereHas('participants', fn ($query) => $query->whereKey($target->id))
            ->whereHas('participants', fn ($query) => $query->whereKey($viewerId))
            ->exists();
    }

    private function streamPrivateImage(string $key, string $directory)
    {
        if (!str_starts_with($key, $directory.'/')) return response()->json(['message' => 'Avatar no encontrado.'], 404);
        $filename = substr($key, strlen($directory) + 1);
        if (basename($filename) !== $filename) return response()->json(['message' => 'Avatar no encontrado.'], 404);

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $expectedMime = self::MIME_BY_EXTENSION[$extension] ?? null;
        $disk = Storage::disk('local');
        if (!$expectedMime || !$disk->exists($key)) return response()->json(['message' => 'Avatar no encontrado.'], 404);

        $path = $disk->path($key);
        $actualMime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($actualMime !== $expectedMime) return response()->json(['message' => 'Avatar no encontrado.'], 404);

        $stream = $disk->readStream($key);
        if (!is_resource($stream)) return response()->json(['message' => 'Avatar no encontrado.'], 404);

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $actualMime,
            'Content-Disposition' => 'inline; filename="avatar.'.$extension.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
