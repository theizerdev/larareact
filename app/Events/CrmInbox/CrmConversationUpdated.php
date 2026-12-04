<?php

namespace App\Events\CrmInbox;

use App\Models\CrmInbox\CrmConversation;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CrmConversationUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public CrmConversation $conversation,
    ) {}
}
