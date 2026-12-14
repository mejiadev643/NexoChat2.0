<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// El destinatario declinó la oferta: se notifica a ambas partes sin cambiar roles.
class OwnershipTransferDeclined implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $conversationId,
        public int $requestedById,
        public int $targetId,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('user.'.$this->requestedById),
            new PrivateChannel('user.'.$this->targetId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'ownership.transfer.declined';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'requested_by_id' => $this->requestedById,
            'target_id' => $this->targetId,
        ];
    }
}
