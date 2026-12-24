<?php

namespace Database\Factories;

use App\Enums\HeartbeatPingStatus;
use App\Models\Heartbeat;
use App\Models\HeartbeatPing;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HeartbeatPing>
 */
class HeartbeatPingFactory extends Factory
{
    protected $model = HeartbeatPing::class;

    public function definition(): array
    {
        return [
            'heartbeat_id' => Heartbeat::factory(),
            'status' => HeartbeatPingStatus::SUCCESS,
            'duration_seconds' => null,
            'size_bytes' => null,
            'exit_code' => null,
            'message' => null,
            'created_at' => now(),
        ];
    }

    public function withSize(int $bytes): static
    {
        return $this->state(fn (): array => ['size_bytes' => $bytes]);
    }

    public function failed(?int $exitCode = 1): static
    {
        return $this->state(fn (): array => [
            'status' => HeartbeatPingStatus::FAIL,
            'exit_code' => $exitCode,
        ]);
    }
}
