<?php

namespace App\Events\CrmInbox;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CrmAgentAvailabilityUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $userId,
        public int $empresaId,
        public string $availability,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('crm-inbox.empresa.' . $this->empresaId)];
    }

    public function broadcastAs(): string
    {
        return 'agent.availability';
    }

    /**
     * @return array{user_id: int, availability: string}
     */
    public function broadcastWith(): array
    {
        return [
            'user_id' => $this->userId,
            'availability' => $this->availability,
        ];
    }
}
