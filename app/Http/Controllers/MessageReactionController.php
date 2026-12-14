<?php

namespace App\Http\Controllers;

use App\Events\MessageReactionsUpdated;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Support\MessageReactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

/**
 * Reacciones libres: una por persona y mensaje, reemplazable y removible.
 * Se acepta cualquier emoji válido (no sólo el set rápido); la validación y el
 * orden viven en App\Support\MessageReactions. Toda la autorización se valida
 * aquí; el frontend nunca decide el acceso.
 */
class MessageReactionController extends Controller
{
    #[OA\Put(
        path: '/api/messages/{messageId}/reaction',
        summary: 'Reaccionar a un mensaje',
        description: 'Crea o reemplaza la reacción del usuario autenticado. Acepta cualquier emoji válido: 1–32 bytes UTF-8, 1–8 puntos de código y al menos un símbolo/emoji (admite selectores de variación, ZWJ, tonos de piel y keycap). Los seis rápidos (👍, ❤️, 😂, 😮, 😢, 🙏) son sólo atajos de UI. Se rechazan letras, dígitos, espacios, `<`, `>` y cadenas vacías con 422 sin mutar la reacción previa. Autorización en orden: 401 sin sesión, 404 mensaje inexistente u oculto para el usuario, 403 no miembro, 403 grupo archivado y 422 emoji inválido. Tras el commit se emite message.reaction en el canal privado conversation.{id}. Rate limit: PUT y DELETE comparten un limitador de 60 peticiones por minuto por usuario autenticado.',
        tags: ['Reacciones'],
        parameters: [
            new OA\Parameter(
                name: 'messageId',
                in: 'path',
                required: true,
                description: 'ID del mensaje',
                schema: new OA\Schema(type: 'integer', example: 12)
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['emoji'],
                properties: [
                    new OA\Property(
                        property: 'emoji',
                        type: 'string',
                        maxLength: 32,
                        example: '👍',
                        description: 'Cualquier emoji válido: 1–32 bytes UTF-8, 1–8 puntos de código y al menos un símbolo/emoji. Admite selectores de variación (U+FE0F), ZWJ (U+200D), tonos de piel (U+1F3FB–U+1F3FF) y keycap. Atajos rápidos frecuentes: 👍, ❤️, 😂, 😮, 😢, 🙏. Se rechazan letras, dígitos, espacios, `<`, `>` y cadenas vacías.'
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Reacción guardada o reemplazada', content: new OA\JsonContent(ref: '#/components/schemas/MessageReactionsResponse')),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'No miembro o grupo archivado'),
            new OA\Response(response: 404, description: 'Mensaje inexistente u oculto para el usuario'),
            new OA\Response(response: 422, description: 'Emoji inválido: vacío, letras, dígitos, espacios, `<`/`>` o más de 32 bytes/8 puntos de código', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
            new OA\Response(
                response: 429,
                description: 'Límite de 60 peticiones por minuto y usuario superado. PUT y DELETE comparten el mismo contador por usuario autenticado; cuerpo { message }.',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'message', type: 'string', example: 'Too Many Attempts.')]
                )
            ),
            new OA\Response(response: 500, description: 'No se pudo guardar la reacción'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function update(Request $request, int $messageId): JsonResponse
    {
        $message = $this->authorizedMessage($request, $messageId);
        if ($message instanceof JsonResponse) {
            return $message;
        }

        $validator = Validator::make($request->all(), [
            // `required` y `string` cubren vacío y tipos; la regla de cierre
            // aplica las restricciones de emoji libre (bytes, puntos de código
            // y rangos Unicode) definidas en App\Support\MessageReactions.
            'emoji' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!MessageReactions::isValidEmoji($value)) {
                        $fail('El emoji no es válido.');
                    }
                },
            ],
        ], [
            'emoji.required' => 'Selecciona un emoji.',
            'emoji.string' => 'El emoji no es válido.',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        }

        $emoji = (string) $validator->validated()['emoji'];
        $user = $request->user();

        return $this->mutate($message, (int) $user->id, $emoji);
    }

    #[OA\Delete(
        path: '/api/messages/{messageId}/reaction',
        summary: 'Quitar mi reacción',
        description: 'Elimina la reacción del usuario autenticado. Idempotente: sin reacción previa responde 200 con el estado actual. Mismas reglas de autorización que PUT y emite message.reaction con emoji null después del commit. Rate limit: PUT y DELETE comparten un limitador de 60 peticiones por minuto por usuario autenticado.',
        tags: ['Reacciones'],
        parameters: [
            new OA\Parameter(
                name: 'messageId',
                in: 'path',
                required: true,
                description: 'ID del mensaje',
                schema: new OA\Schema(type: 'integer', example: 12)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Reacción eliminada o inexistente', content: new OA\JsonContent(ref: '#/components/schemas/MessageReactionsResponse')),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'No miembro o grupo archivado'),
            new OA\Response(response: 404, description: 'Mensaje inexistente u oculto para el usuario'),
            new OA\Response(
                response: 429,
                description: 'Límite de 60 peticiones por minuto y usuario superado. PUT y DELETE comparten el mismo contador por usuario autenticado; cuerpo { message }.',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'message', type: 'string', example: 'Too Many Attempts.')]
                )
            ),
            new OA\Response(response: 500, description: 'No se pudo guardar la reacción'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function destroy(Request $request, int $messageId): JsonResponse
    {
        $message = $this->authorizedMessage($request, $messageId);
        if ($message instanceof JsonResponse) {
            return $message;
        }

        return $this->mutate($message, (int) $request->user()->id, null);
    }

    /**
     * Orden de autorización de la spec: 401 (middleware) → 404 inexistente →
     * 403 no miembro → 404 oculto → 403 archivado.
     */
    private function authorizedMessage(Request $request, int $messageId): Message|JsonResponse
    {
        $message = Message::with('conversation')->find($messageId);
        if (!$message || !$message->conversation) {
            return $this->notFound();
        }

        $user = $request->user();
        $conversation = $message->conversation;

        if (!$conversation->isMember((int) $user->id)) {
            return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
        }
        if ($message->isDeletedBy((int) $user->id)) {
            return $this->notFound();
        }
        if ($conversation->archived_at !== null) {
            return response()->json(['message' => 'El grupo está archivado en modo lectura.'], 403);
        }

        return $message;
    }

    private function mutate(Message $message, int $userId, ?string $emoji): JsonResponse
    {
        try {
            $rows = DB::transaction(function () use ($message, $userId, $emoji) {
                if ($emoji === null) {
                    // Idempotente: borrar sin fila existente no es un error.
                    MessageReaction::where('message_id', $message->id)->where('user_id', $userId)->delete();
                } else {
                    // ON CONFLICT (message_id, user_id) DO UPDATE: seguro ante concurrencia.
                    $now = now();
                    MessageReaction::upsert(
                        [[
                            'message_id' => $message->id,
                            'user_id' => $userId,
                            'emoji' => $emoji,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]],
                        ['message_id', 'user_id'],
                        ['emoji', 'updated_at']
                    );
                }

                return MessageReaction::where('message_id', $message->id)
                    ->get(['emoji', 'user_id']);
            });
        } catch (\Throwable $exception) {
            return response()->json(['message' => 'No se pudo guardar la reacción.'], 500);
        }

        // Se emite sólo después de que la transacción haya confirmado. Un fallo
        // del broadcast no revierte el estado persistido ni rompe la respuesta.
        try {
            event(new MessageReactionsUpdated(
                (int) $message->conversation_id,
                (int) $message->id,
                $userId,
                $emoji,
                MessageReactions::counts($rows)
            ));
        } catch (\Throwable $exception) {
            // Sin datos personales: sólo identificadores internos y el tipo de error.
            Log::warning('No se pudo emitir el evento message.reaction.', [
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);
        }

        return response()->json([
            'message_id' => $message->id,
            'reactions' => MessageReactions::summarize($rows, $userId),
        ]);
    }

    private function notFound(): JsonResponse
    {
        // Mismo cuerpo para inexistente y oculto: no permite distinguirlos.
        return response()->json(['message' => 'Mensaje no encontrado.'], 404);
    }
}
