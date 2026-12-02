<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SupportMessageSent implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public readonly int $conversationId,
        public readonly int $messageId,
        public readonly int $tenantId,
        public readonly string $tenantSlug,
        public readonly string $conversationType
    ) {
    }

    public function broadcastOn(): array
    {
        $inboxChannel = $this->conversationType === 'platform'
            ? new PrivateChannel('platform-support')
            : new PrivateChannel('tenant-support.'.$this->tenantSlug);

        return [
            new PrivateChannel('support-conversations.'.$this->conversationId),
            $inboxChannel,
        ];
    }

    public function broadcastAs(): string
    {
        return 'SupportMessageSent';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'tenant_slug' => $this->tenantSlug,
            'conversation_type' => $this->conversationType,
        ];
    }
}
