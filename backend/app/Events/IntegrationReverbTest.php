<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Isolated diagnostic event for Admin > Integrations > Laravel Reverb. Carries only a one-time nonce. */
class IntegrationReverbTest implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $adminId, public string $nonce)
    {
    }

    public function broadcastOn(): array
    {
        // Dedicated channel so the Admin test is not tied to the already-subscribed notifications channel.
        return [new PrivateChannel('integration.reverb-test.'.$this->adminId)];
    }

    public function broadcastAs(): string
    {
        return 'integration.reverb_test';
    }

    public function broadcastWith(): array
    {
        return ['nonce' => $this->nonce];
    }
}
