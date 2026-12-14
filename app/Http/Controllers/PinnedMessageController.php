<?php

namespace App\Http\Controllers;

use App\Events\MessagePinned;
use App\Events\MessageUnpinned;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PinnedMessage;
use App\Support\MessagePresenter;
use App\Support\MessageReactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

/**
 * Fijado de un mensaje por conversación.
 *
 * Un único fijado por conversación: fijar otro reemplaza al anterior. La
 * autorización se valida siempre en backend: miembro, grupo archivado en sólo
 * lectura y, en grupos, sólo creador o admin. En directos decide cualquiera de
 * los dos participantes.
 */
class PinnedMessageController extends Controller
{
    #[OA\Put(
        path: '/api/conversations/{conversationId}/pin',
        summary: 'Fijar mensaje',
        description: 'Fija un mensaje en la conversación; si ya había uno, lo reemplaza (un solo fijado por conversación). Autorización en orden: 401 sin sesión, 404 conversación inexistente, 403 no miembro, 403 grupo archivado, 403 en grupos sin rol creator/admin, 422 message_id ausente o inválido, 404 mensaje inexistente u oculto para el usuario y 422 mensaje de otra conversación. Devuelve `{ pinned }` con la misma serialización que el resto de mensajes (reacciones, menciones, reply_to, adjunto y usuario sin PII) y emite message.pinned en el canal privado conversation.{id} después del commit.',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(
                name: 'conversationId',
                in: 'path',
                required: true,
                description: 'ID de la conversación',
                schema: new OA\Schema(type: 'integer', example: 3)
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['message_id'],
                properties: [
                    new OA\Property(property: 'message_id', type: 'integer', minimum: 1, example: 12),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Mensaje fijado o reemplazado',
                content: new OA\JsonContent(ref: '#/components/schemas/PinnedMessageResponse')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'No miembro, grupo archivado o rol insuficiente en grupo'),
            new OA\Response(response: 404, description: 'Conversación inexistente, o mensaje inexistente u oculto para el usuario'),
            new OA\Response(response: 422, description: 'message_id ausente o inválido, o mensaje de otra conversación', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function update(Request $request, int $conversationId): JsonResponse
    {
        $conversation = $this->authorizedConversation($request, $conversationId);
        if ($conversation instanceof JsonResponse) {
            return $conversation;
        }

        $validator = Validator::make($request->all(), [
            'message_id' => 'required|integer|min:1',
        ], [
            'message_id.required' => 'Indica el mensaje que quieres fijar.',
            'message_id.integer' => 'El mensaje no es válido.',
            'message_id.min' => 'El mensaje no es válido.',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        }

        $userId = (int) $request->user()->id;
        $messageId = (int) $validator->validated()['message_id'];

        try {
            $message = DB::transaction(function () use ($conversation, $userId, $messageId) {
                // Se bloquea la conversación para que el reemplazo del fijado sea
                // atómico frente a otra petición concurrente.
                $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
                if (! $locked) {
                    return response()->json(['message' => 'Conversación no encontrada.'], 404);
                }
                if (! $locked->isMember($userId)) {
                    return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
                }
                if ($locked->archived_at) {
                    return response()->json(['message' => 'El grupo está archivado en modo lectura.'], 403);
                }
                if (! $this->canPin($locked, $userId)) {
                    return response()->json(['message' => 'No tienes permisos para esta acción.'], 403);
                }

                $message = Message::whereKey($messageId)->lockForUpdate()->first();
                if (! $message || MessagePresenter::hiddenFor($message, $userId)) {
                    return response()->json(['message' => 'Mensaje no encontrado.'], 404);
                }
                if ((int) $message->conversation_id !== (int) $locked->id) {
                    return response()->json([
                        'message' => 'Error de validación',
                        'errors' => ['message_id' => ['El mensaje no pertenece a esta conversación.']],
                    ], 422);
                }

                // Un solo fijado por conversación: reemplaza el anterior si existe.
                PinnedMessage::updateOrCreate(
                    ['conversation_id' => $locked->id],
                    ['message_id' => $message->id, 'pinned_by' => $userId]
                );

                return $message;
            });
        } catch (\Throwable $exception) {
            return response()->json(['message' => 'No se pudo fijar el mensaje.'], 500);
        }

        if ($message instanceof JsonResponse) {
            return $message;
        }

        // Se emite sólo después de que la transacción haya confirmado.
        $this->broadcastSafely(new MessagePinned((int) $conversation->id, (int) $message->id, $userId));

        $message->load(['user', 'attachment', 'sticker', 'views', 'deletedByUsers', 'replyTo.user', 'replyTo.deletedByUsers', 'mentions.user']);
        $reactions = MessageReactions::summariesFor([$message->id], $userId)[$message->id] ?? [];

        return response()->json([
            'pinned' => MessagePresenter::data($message, $userId, $reactions),
        ]);
    }

    #[OA\Delete(
        path: '/api/conversations/{conversationId}/pin',
        summary: 'Quitar mensaje fijado',
        description: 'Quita el mensaje fijado de la conversación. Es idempotente: sin fijado previo responde 200 con `{ pinned: null }`. Mismas reglas de autorización que PUT. Si existía un fijado, emite message.unpinned en el canal privado conversation.{id} después del commit; si no existía, no emite evento.',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(
                name: 'conversationId',
                in: 'path',
                required: true,
                description: 'ID de la conversación',
                schema: new OA\Schema(type: 'integer', example: 3)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Mensaje fijado eliminado o inexistente',
                content: new OA\JsonContent(ref: '#/components/schemas/PinnedMessageResponse')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'No miembro, grupo archivado o rol insuficiente en grupo'),
            new OA\Response(response: 404, description: 'Conversación inexistente'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function destroy(Request $request, int $conversationId): JsonResponse
    {
        $conversation = $this->authorizedConversation($request, $conversationId);
        if ($conversation instanceof JsonResponse) {
            return $conversation;
        }

        $userId = (int) $request->user()->id;

        try {
            $removed = DB::transaction(function () use ($conversation, $userId) {
                $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
                if (! $locked) {
                    return response()->json(['message' => 'Conversación no encontrada.'], 404);
                }
                if (! $locked->isMember($userId)) {
                    return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
                }
                // Grupo archivado: sólo lectura, tampoco se puede quitar el fijado.
                if ($locked->archived_at) {
                    return response()->json(['message' => 'El grupo está archivado en modo lectura.'], 403);
                }
                if (! $this->canPin($locked, $userId)) {
                    return response()->json(['message' => 'No tienes permisos para esta acción.'], 403);
                }

                $pinned = PinnedMessage::where('conversation_id', $locked->id)->first();
                if (! $pinned) {
                    return null;
                }

                $messageId = (int) $pinned->message_id;
                $pinned->delete();

                return $messageId;
            });
        } catch (\Throwable $exception) {
            return response()->json(['message' => 'No se pudo quitar el mensaje fijado.'], 500);
        }

        if ($removed instanceof JsonResponse) {
            return $removed;
        }

        if ($removed !== null) {
            $this->broadcastSafely(new MessageUnpinned((int) $conversation->id, $removed, $userId));
        }

        return response()->json(['pinned' => null]);
    }

    /**
     * Orden de autorización de la spec: 404 conversación → 403 no miembro →
     * 403 archivado → 403 rol en grupos. En directos basta ser participante.
     */
    private function authorizedConversation(Request $request, int $conversationId): Conversation|JsonResponse
    {
        $conversation = Conversation::find($conversationId);
        if (! $conversation) {
            return response()->json(['message' => 'Conversación no encontrada.'], 404);
        }

        $userId = (int) $request->user()->id;
        if (! $conversation->isMember($userId)) {
            return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
        }
        if ($conversation->archived_at) {
            return response()->json(['message' => 'El grupo está archivado en modo lectura.'], 403);
        }
        if (! $this->canPin($conversation, $userId)) {
            return response()->json(['message' => 'No tienes permisos para esta acción.'], 403);
        }

        return $conversation;
    }

    private function canPin(Conversation $conversation, int $userId): bool
    {
        if (! $conversation->is_group) {
            return true;
        }

        return in_array($conversation->roleFor($userId), ['creator', 'admin'], true);
    }

    /**
     * Un fallo del broadcast no revierte el estado persistido ni rompe la
     * respuesta. El log sólo incluye identificadores internos y el tipo de error.
     */
    private function broadcastSafely(object $event): void
    {
        try {
            event($event);
        } catch (\Throwable $exception) {
            Log::warning('No se pudo emitir un evento de fijado.', [
                'event' => $event::class,
                'exception' => $exception::class,
            ]);
        }
    }
}
