<?php

namespace Database\Factories;

use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

class AiReferralDailyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'day' => now()->subDay()->toDateString(),
            'source' => 'chatgpt.com',
            'sessions' => 10,
            'engaged_sessions' => 7,
            'conversions' => 1,
            'landing_pages' => [['path' => '/', 'sessions' => 10]],
        ];
    }
}
