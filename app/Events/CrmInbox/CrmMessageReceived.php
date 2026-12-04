<?php

namespace App\Events\CrmInbox;

use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmMessage;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CrmMessageReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public CrmMessage $message,
        public CrmConversation $conversation,
    ) {}
}
