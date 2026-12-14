<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// Oferta de transferencia dirigida sólo al destinatario actual.
class OwnershipTransferOffered implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $conversationId,
        public ?string $groupName,
        public int $targetId,
        public array $requestedBy,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('user.'.$this->targetId);
    }

    public function broadcastAs(): string
    {
        return 'ownership.transfer.offered';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'group_name' => $this->groupName,
            'requested_by' => $this->requestedBy,
        ];
    }
}
