<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetLinkHostTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_link_uses_the_configured_url_whatever_host_was_requested(): void
    {
        config(['app.url' => 'https://up.example.com/']);

        $this->assertStringStartsWith(
            'https://up.example.com/reset-password/',
            $this->linkRequestedThrough('http://forged.example.net'),
        );
    }

    public function test_the_link_is_https_in_production_even_when_the_configured_url_is_not(): void
    {
        config(['app.url' => 'http://up.example.com']);
        $this->app->detectEnvironment(fn () => 'production');
        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith(
            'https://up.example.com/reset-password/',
            $this->linkRequestedThrough('https://forged.example.net'),
        );
    }

    private function linkRequestedThrough(string $origin): string
    {
        Notification::fake();
        $user = User::factory()->create([
            'email' => 'known@example.com',
            'team_id' => Team::factory()->create()->id,
        ]);

        // Leaves production once booted: CSRF is only skipped while testing.
        $this->app->detectEnvironment(fn () => 'testing');
        $this->post($origin.'/forgot-password', ['email' => $user->email])->assertRedirect();

        $link = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $mail) use ($user, &$link): bool {
            $link = $mail->toMail($user)->actionUrl;

            return true;
        });
        $this->assertStringEndsWith('?email=known%40example.com', $link);

        return $link;
    }
}
