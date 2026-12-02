<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserAccessRevoked implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public readonly int $userId,
        public readonly string $reason
    ) {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('user-status.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'UserAccessRevoked';
    }

    public function broadcastWith(): array
    {
        return ['reason' => $this->reason];
    }
}
