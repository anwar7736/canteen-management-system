<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TenantDataChanged implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(public readonly string $tenantSlug)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('tenant-data.'.$this->tenantSlug)];
    }

    public function broadcastAs(): string
    {
        return 'TenantDataChanged';
    }

    public function broadcastWith(): array
    {
        return ['tenant_slug' => $this->tenantSlug];
    }
}
