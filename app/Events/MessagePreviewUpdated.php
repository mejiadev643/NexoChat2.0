<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento message.preview en conversation.{id}: informa el resultado del job
 * de vista previa, incluido link_preview null cuando no se pudo obtener.
 */
class MessagePreviewUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array{url: string, title: ?string, description: ?string, site_name: ?string, image_url: ?string}|null  $linkPreview
     */
    public function __construct(
        public int $conversationId,
        public int $messageId,
        public ?array $linkPreview,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('conversation.'.$this->conversationId);
    }

    public function broadcastAs(): string
    {
        return 'message.preview';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'link_preview' => $this->linkPreview,
        ];
    }
}
