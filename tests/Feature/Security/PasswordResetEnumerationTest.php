<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class PasswordResetEnumerationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create([
            'email' => 'known@example.com',
            'team_id' => Team::factory()->create()->id,
        ]);
    }

    public function test_the_forgot_password_answer_does_not_depend_on_the_account(): void
    {
        Notification::fake();

        $known = $this->answerOf($this->askLink('known@example.com'));
        $throttled = $this->answerOf($this->askLink('known@example.com'));
        $unknown = $this->answerOf($this->askLink('unknown@example.com'));

        $this->assertNotEmpty($known['status_message']);
        $this->assertSame([], $known['errors']);
        $this->assertSame($known, $unknown);
        $this->assertSame($known, $throttled);
        Notification::assertSentToTimes($this->user, ResetPassword::class, 1);
    }

    public function test_the_forgot_password_page_shows_the_answer(): void
    {
        Notification::fake();
        $message = $this->answerOf($this->askLink('unknown@example.com'))['status_message'];

        $this->get(route('password.request'))
            ->assertInertia(fn ($page) => $page->where('status', $message));
    }

    public function test_the_account_is_only_looked_up_after_the_response(): void
    {
        Notification::fake();
        // Never invoked, as if the response were still being sent.
        $this->app->instance(DeferredCallbackCollection::class, new class extends DeferredCallbackCollection
        {
            public function invokeWhen(?\Closure $when = null): void {}
        });
        DB::enableQueryLog();

        $this->askLink('known@example.com')->assertRedirect(route('password.request'));

        $this->assertSame([], DB::getQueryLog());
        Notification::assertNothingSent();
        $this->assertCount(1, $this->app->make(DeferredCallbackCollection::class));
    }

    public function test_a_failed_delivery_is_reported_and_does_not_change_the_answer(): void
    {
        Exceptions::fake();
        $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('SMTP is down'));

        $failed = $this->answerOf($this->askLink('known@example.com'));
        $unknown = $this->answerOf($this->askLink('unknown@example.com'));

        $this->assertSame($unknown, $failed);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'SMTP is down');
    }

    public function test_an_unknown_email_and_an_invalid_token_give_the_same_reset_error(): void
    {
        $invalidToken = $this->answerOf($this->resetPassword('known@example.com'));
        $unknown = $this->answerOf($this->resetPassword('unknown@example.com'));

        $this->assertNotEmpty($invalidToken['errors']);
        $this->assertSame($invalidToken, $unknown);
    }

    public function test_login_and_reset_failures_last_longer_than_a_password_hash(): void
    {
        $duration = fn (): int => $this->timeboxDuration;

        // Laravel's 200 ms can be shorter than bcrypt, which only runs for an existing account.
        $this->assertSame(500_000, $duration->call(Password::broker()));
        $this->assertSame(500_000, $duration->call(Auth::guard('web')));
    }

    private function askLink(string $email): TestResponse
    {
        return $this->from(route('password.request'))->post(route('password.email'), ['email' => $email]);
    }

    private function resetPassword(string $email): TestResponse
    {
        return $this->from(route('password.request'))->post(route('password.update'), [
            'token' => 'invalid-token',
            'email' => $email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);
    }

    /** @return array{status: int, location: string|null, status_message: string|null, errors: array<string, mixed>} */
    private function answerOf(TestResponse $response): array
    {
        return [
            'status' => $response->getStatusCode(),
            'location' => $response->headers->get('Location'),
            'status_message' => session('status'),
            'errors' => session('errors')?->getBag('default')->toArray() ?? [],
        ];
    }
}
