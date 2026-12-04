<?php

namespace App\Events\CrmInbox;

use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmMessage;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CrmMessageReceived implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public CrmMessage $message,
        public CrmConversation $conversation,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('crm-inbox.empresa.' . $this->conversation->empresa_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.received';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'conversation' => $this->conversation->fresh([
                'contact',
                'tags:id,name,color',
                'assignedUser:id,name',
                'sucursal:id,nombre',
            ])?->toArray(),
            'message' => $this->message->fresh([
                'sender:id,name',
                'replyTo:id,direction,body,message_type,media_filename,sender_user_id',
            ])?->toArray(),
        ];
    }
}
