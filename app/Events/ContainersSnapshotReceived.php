<?php

namespace App\Events;

use App\Models\Server;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ContainersSnapshotReceived implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Server $server,
        public array $counts,
        public string $capturedAt,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('team.'.$this->server->team_id);
    }

    public function broadcastAs(): string
    {
        return 'server.containers.received';
    }

    public function broadcastWith(): array
    {
        return [
            'server' => ['id' => $this->server->id, 'name' => $this->server->name],
            'counts' => $this->counts,
            'captured_at' => $this->capturedAt,
        ];
    }
}
