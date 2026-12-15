<?php

namespace App\Support;

use App\Models\Message;
use App\Models\MessageMention;
use App\Models\MessageView;
use App\Models\Sticker;
use App\Models\User;

/**
 * Serialización única de mensajes para REST y listados.
 *
 * Mantener una sola forma evita divergencias entre el historial, el último
 * mensaje y el mensaje fijado: mismas reacciones, menciones, respuesta,
 * adjunto y usuario saneado (sin email ni teléfono).
 */
final class MessagePresenter
{
    /**
     * Serializa un mensaje visible para el usuario indicado.
     *
     * Devuelve null si el mensaje está oculto para el visor, igual que un
     * mensaje citado oculto o de otra conversación se omite.
     *
     * Los mensajes de una sola vez nunca exponen contenido, adjunto ni sticker
     * en la serialización normal; el contenido sólo se revela mediante /view.
     *
     * @param  array<int, array{emoji: string, count: int, reacted_by_me: bool}>|null  $reactions
     */
    public static function data(Message $message, int $viewerId, ?array $reactions = null): ?array
    {
        if (self::hiddenFor($message, $viewerId)) {
            return null;
        }

        $source = $message->replyTo;
        if ($source && ((int) $source->conversation_id !== (int) $message->conversation_id || self::hiddenFor($source, $viewerId))) {
            $source = null;
        }

        $user = $message->user;
        if ($reactions === null) {
            $reactions = MessageReactions::summariesFor([$message->id], $viewerId)[$message->id] ?? [];
        }

        // Menciones: sólo id y nombre; nunca email ni teléfono.
        $mentions = $message->mentions;
        if ($mentions->isNotEmpty() && ! $mentions->first()->relationLoaded('user')) {
            $mentions->load('user');
        }

        $isViewOnce = (bool) $message->view_once;
        $sticker = $isViewOnce ? null : $message->sticker;
        $attachment = (! $isViewOnce && $message->attachment) ? $message->attachment : null;

        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'user_id' => $message->user_id,
            'content' => $isViewOnce ? '' : $message->content,
            'type' => $message->type,
            'is_read' => $message->is_read,
            'reply_to_message_id' => $source?->id,
            'reply_to' => $source ? [
                'id' => $source->id, 'user_id' => $source->user_id,
                'user' => $source->user ? ['id' => $source->user->id, 'name' => $source->user->name, 'avatar_url' => AvatarUrls::forUser($source->user)] : null,
                'excerpt' => $source->view_once ? '' : mb_substr($source->content, 0, 120),
            ] : null,
            'attachment' => $attachment ? [
                'name' => $attachment->original_name, 'mime_type' => $attachment->mime_type,
                'size_bytes' => $attachment->size_bytes,
            ] : null,
            'sticker' => $sticker instanceof Sticker ? StickerPresenter::summary($sticker) : null,
            'link_preview' => $isViewOnce ? null : LinkPreviewPresenter::forMessage($message),
            'reactions' => $reactions,
            'mentions' => $mentions->map(fn (MessageMention $mention) => [
                'id' => $mention->user_id,
                'name' => $mention->user?->name,
            ])->values()->all(),
            'mention_all' => (bool) $message->mention_all,
            'view_once' => $isViewOnce,
            'viewed' => $isViewOnce ? self::viewedFor($message, $viewerId) : false,
            'user' => $user ? ['id' => $user->id, 'name' => $user->name, 'avatar_url' => AvatarUrls::forUser($user)] : null,
            'created_at' => $message->created_at,
            'updated_at' => $message->updated_at,
            'edited_at' => $message->edited_at?->toISOString(),
        ];
    }

    /**
     * Usa la relación precargada cuando existe para no consultar por mensaje.
     */
    public static function hiddenFor(Message $message, int $viewerId): bool
    {
        if ($message->relationLoaded('deletedByUsers')) {
            return $message->deletedByUsers->contains(fn (User $user) => (int) $user->id === $viewerId);
        }

        return $message->isDeletedBy($viewerId);
    }

    /**
     * Para el autor: existe alguna vista. Para el resto: existe su propia vista.
     * Sólo se consulta en mensajes view_once; el resto devuelve false.
     */
    private static function viewedFor(Message $message, int $viewerId): bool
    {
        $isAuthor = (int) $message->user_id === $viewerId;

        if ($message->relationLoaded('views')) {
            if ($isAuthor) {
                return $message->views->isNotEmpty();
            }

            return $message->views->contains(fn (MessageView $view) => (int) $view->user_id === $viewerId);
        }

        if ($isAuthor) {
            return $message->views()->exists();
        }

        return $message->viewedBy($viewerId);
    }
}
