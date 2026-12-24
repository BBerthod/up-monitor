<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\UsesTwoFactor;
use Tests\TestCase;

class TwoFactorSecrecyTest extends TestCase
{
    use RefreshDatabase;
    use UsesTwoFactor;

    public function test_the_secret_is_encrypted_and_the_recovery_codes_are_hashed_in_the_database(): void
    {
        [, $secret, $recoveryCodes] = $this->protectedUser();
        $row = DB::table('two_factor_authentications')->first();

        $this->assertStringNotContainsString($secret, json_encode($row));
        $this->assertSame($secret, Crypt::decryptString($row->secret));
        $this->assertSame(
            array_map(fn (string $code): string => hash('sha256', str_replace('-', '', $code)), $recoveryCodes),
            json_decode($row->recovery_codes, true),
        );
    }

    public function test_no_page_no_api_answer_and_no_serialized_user_carries_them(): void
    {
        [$user, $secret, $recoveryCodes] = $this->protectedUser('super_admin');
        $browser = $this->cookiesOf($this->enterCode($this->enterPassword($user), $this->codeFor($secret)));
        $token = $user->createToken('agent', ['*'])->plainTextToken;

        $outputs = [User::with('twoFactor')->find($user->id)->toJson(), User::with('twoFactor')->get()->toJson()];
        foreach (['dashboard', 'profile.edit', 'settings.index', 'admin.users.index'] as $page) {
            $outputs[] = $this->useBrowser($browser)->get(route($page))->assertOk()->getContent();
        }
        $outputs[] = $this->useBrowser($browser)->get(route('admin.users.edit', $user))->assertOk()->getContent();
        foreach (['/api/monitors', '/api/sites'] as $endpoint) {
            $outputs[] = $this->useBrowser([])->withToken($token)->getJson($endpoint)->assertOk()->getContent();
        }

        $this->assertNoSecretIn(implode("\n", $outputs), $secret, $recoveryCodes);
    }

    public function test_an_api_token_works_without_a_code(): void
    {
        [$user] = $this->protectedUser();
        $token = $user->createToken('cli', ['*'])->plainTextToken;

        $this->useBrowser([])->withToken($token)->getJson('/api/monitors')->assertOk();
    }

    public function test_neither_the_logs_nor_the_session_store_receive_them(): void
    {
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context).' '.($event->context['exception'] ?? '');
        });
        $sessions = '';
        $recordSessions = function () use (&$sessions): void {
            foreach (DB::table('sessions')->pluck('payload') as $payload) {
                $sessions .= base64_decode($payload);
            }
        };

        $user = $this->user();
        $browser = $this->enterPassword($user);
        $this->useBrowser($browser)->post(route('profile.two-factor.store'), ['current_password' => 'password']);
        $recordSessions();
        $secret = $user->twoFactor()->first()->secret;
        $this->useBrowser($browser)->get(route('profile.two-factor.show'))->assertOk();
        $browser = $this->cookiesOf($this->useBrowser($browser)->put(route('profile.two-factor.confirm'), ['code' => $this->codeFor($secret)]));
        $recordSessions();
        $recoveryCodes = $this->useBrowser($browser)->get(route('profile.two-factor.recovery-codes'))->inertiaProps('codes');
        $this->travel(2)->minutes();

        // A valid recovery code refused by the limit is still valid: it must not be kept as old input.
        $pending = $this->enterPassword($user);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->enterCode($pending, $this->wrongCodeFor($secret));
        }
        $this->enterCode($pending, $recoveryCodes[0])->assertSessionHasErrors('code');
        $recordSessions();

        $this->artisan('users:disable-two-factor', ['email' => $user->email])->assertSuccessful();

        $this->assertStringContainsString('two_factor_login', $sessions);
        $this->assertCount(1, $logged);
        $this->assertNoSecretIn($sessions.implode("\n", $logged), $secret, $recoveryCodes);
    }

    /** @param  list<string>  $recoveryCodes */
    private function assertNoSecretIn(string $output, string $secret, array $recoveryCodes): void
    {
        $this->assertStringNotContainsString($secret, $output);

        foreach ($recoveryCodes as $code) {
            $this->assertStringNotContainsStringIgnoringCase($code, $output);
            $this->assertStringNotContainsString(hash('sha256', str_replace('-', '', $code)), $output);
        }
    }
}
