<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SupportTypingStatus implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public readonly int $conversationId,
        public readonly string $tenantSlug,
        public readonly string $conversationType,
        public readonly string $authorRole,
        public readonly bool $isTyping
    ) {
    }

    public function broadcastOn(): array
    {
        $inboxChannel = $this->conversationType === 'member'
            ? new PrivateChannel('tenant-support.'.$this->tenantSlug)
            : new PrivateChannel(
                $this->authorRole === 'platform_admin'
                    ? 'tenant-support.'.$this->tenantSlug
                    : 'platform-support'
            );

        return [
            new PrivateChannel('support-conversations.'.$this->conversationId),
            $inboxChannel,
        ];
    }

    public function broadcastAs(): string
    {
        return 'SupportTypingStatus';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'author_role' => $this->authorRole,
            'is_typing' => $this->isTyping,
        ];
    }
}
