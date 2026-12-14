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

class NewMessageNotification implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Message $message, public int $recipientId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('user.'.$this->recipientId);
    }

    public function broadcastAs(): string
    {
        return 'message.new';
    }

    public function broadcastWith(): array
    {
        $message = $this->message->loadMissing(['user', 'attachment', 'sticker', 'mentions.user']);
        $count = Message::where('conversation_id', $message->conversation_id)
            ->where('user_id', '!=', $this->recipientId)
            ->whereDoesntHave('deletedByUsers', fn ($query) => $query->where('user_id', $this->recipientId))
            ->where('created_at', '>', function ($query) use ($message) {
                $query->select('last_read_at')->from('conversation_participants')
                    ->where('conversation_id', $message->conversation_id)->where('user_id', $this->recipientId);
            })->count();

        return [
            'message' => [
                'id' => $message->id, 'conversation_id' => $message->conversation_id,
                'user_id' => $message->user_id, 'content' => $message->content, 'type' => $message->type,
                'reply_to_message_id' => $message->reply_to_message_id, 'created_at' => $message->created_at,
                'user' => $message->user ? ['id' => $message->user->id, 'name' => $message->user->name, 'avatar_url' => AvatarUrls::forUser($message->user)] : null,
                'attachment' => $message->attachment ? ['name' => $message->attachment->original_name, 'mime_type' => $message->attachment->mime_type, 'size_bytes' => $message->attachment->size_bytes] : null,
                'sticker' => $message->sticker instanceof Sticker
                    ? StickerPresenter::summary($message->sticker)
                    : null,
                'link_preview' => LinkPreviewPresenter::forMessage($message),
                'reactions' => [],
                'mentions' => $message->mentions->map(fn (MessageMention $mention) => [
                    'id' => $mention->user_id,
                    'name' => $mention->user?->name,
                ])->values()->all(),
            ],
            'conversation_id' => $message->conversation_id,
            'unread_count' => $count,
        ];
    }
}
