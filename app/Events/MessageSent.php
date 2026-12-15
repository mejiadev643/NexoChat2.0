<?php

namespace App\Events;

use App\Models\Message;
use App\Models\MessageMention;
use App\Models\Sticker;
use App\Support\AvatarUrls;
use App\Support\LinkPreviewPresenter;
use App\Support\StickerPresenter;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Message $message) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('conversation.'.$this->message->conversation_id);
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        $message = $this->message->loadMissing(['user', 'attachment', 'sticker', 'mentions.user']);
        $isViewOnce = (bool) $message->view_once;

        return [
            'message' => [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'user_id' => $message->user_id,
                // Un mensaje view_once nunca revela contenido ni adjunto en eventos.
                'content' => $isViewOnce ? '' : $message->content,
                'type' => $message->type,
                'reply_to_message_id' => $message->reply_to_message_id,
                'attachment' => (! $isViewOnce && $message->attachment) ? [
                    'name' => $message->attachment->original_name,
                    'mime_type' => $message->attachment->mime_type,
                    'size_bytes' => $message->attachment->size_bytes,
                ] : null,
                'sticker' => (! $isViewOnce && $message->sticker instanceof Sticker)
                    ? StickerPresenter::summary($message->sticker)
                    : null,
                'link_preview' => $isViewOnce ? null : LinkPreviewPresenter::forMessage($message),
                // Mensaje recién creado: el modelo del cliente siempre incluye reactions.
                'reactions' => [],
                'mentions' => $message->mentions->map(fn (MessageMention $mention) => [
                    'id' => $mention->user_id,
                    'name' => $mention->user?->name,
                ])->values()->all(),
                'mention_all' => (bool) $message->mention_all,
                'view_once' => $isViewOnce,
                'viewed' => false,
                'user' => $message->user ? ['id' => $message->user->id, 'name' => $message->user->name, 'avatar_url' => AvatarUrls::forUser($message->user)] : null,
                'created_at' => $message->created_at,
                'edited_at' => $message->edited_at?->toISOString(),
            ],
        ];
    }
}
