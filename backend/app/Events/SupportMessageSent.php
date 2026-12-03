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
        public readonly string $conversationType,
        public readonly ?int $memberUserId = null
    ) {
    }

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('support-conversations.'.$this->conversationId),
            new PrivateChannel('tenant-support.'.$this->tenantSlug),
        ];

        if ($this->conversationType === 'platform') {
            $channels[] = new PrivateChannel('platform-support');
        } elseif ($this->memberUserId !== null) {
            $channels[] = new PrivateChannel('user-support.'.$this->memberUserId);
        }

        return $channels;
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
