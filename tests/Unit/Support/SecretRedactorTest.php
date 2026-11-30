<?php

namespace Tests\Unit\Support;

use App\Support\SecretRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecretRedactorTest extends TestCase
{
    private const FAKE_JWT = 'eyJhbGciOiJIUzI1NiJ9.eyJmYWtlIjoicGF5bG9hZCJ9.c2lnbmF0dXJlLWZha2U';

    #[DataProvider('secretProvider')]
    public function test_secrets_are_masked(string $input, string $secret, string $expected): void
    {
        $output = SecretRedactor::redact($input);

        $this->assertStringNotContainsString($secret, $output);
        $this->assertSame($expected, $output);
    }

    public static function secretProvider(): array
    {
        $jwt = self::FAKE_JWT;

        return [
            'dokploy escaped clone url with new-style token' => [
                'git clone --branch main --depth 1  https\://oauth2\:ghs_FAKE1_'.$jwt.'@github.com/Owner/Repo.git /tmp/x',
                'ghs_FAKE1_',
                'git clone --branch main --depth 1  https\://oauth2\:***@github.com/Owner/Repo.git /tmp/x',
            ],
            'plain url credentials' => [
                'fatal: unable to access https://deploy:s3cr3t-fake@example.com/repo.git',
                's3cr3t-fake',
                'fatal: unable to access https://deploy:***@example.com/repo.git',
            ],
            'classic github token' => [
                'token ghp_FAKEfakeFAKEfake1234567890 rejected',
                'ghp_FAKEfake',
                'token *** rejected',
            ],
            'github token between quotes' => [
                'auth "ghs_FAKE_a.b-c" failed',
                'ghs_FAKE_a',
                'auth "***" failed',
            ],
            'fine-grained pat' => [
                'github_pat_FAKE11AAAA_bbbbCCCC rejected',
                'github_pat_FAKE',
                '*** rejected',
            ],
            'bearer header' => [
                'Authorization: Bearer fake-token-value_123.abc',
                'fake-token-value',
                'Authorization: Bearer ***',
            ],
            'anthropic token' => [
                'trigger rejected for sk-ant-oat01-FAKE_fake-Token123 on call',
                'sk-ant-oat01-FAKE',
                'trigger rejected for *** on call',
            ],
            'bare jwt' => [
                'session '.$jwt.' expired',
                'eyJhbGciOiJIUzI1NiJ9',
                'session *** expired',
            ],
            'slack webhook path' => [
                'POST https://hooks.slack.com/services/T0FAKE/B0FAKE/fakeSlackSecret123 returned 404',
                'fakeSlackSecret123',
                'POST https://hooks.slack.com/services/*** returned 404',
            ],
            'discord webhook path' => [
                'POST https://discord.com/api/webhooks/123456789/fake-Discord_token returned 401',
                'fake-Discord_token',
                'POST https://discord.com/api/webhooks/123456789/*** returned 401',
            ],
            'discordapp webhook path with api version' => [
                'POST https://discordapp.com/api/v10/webhooks/123456789/fakeDiscordAppToken?wait=true failed',
                'fakeDiscordAppToken',
                'POST https://discordapp.com/api/v10/webhooks/123456789/***?wait=true failed',
            ],
            'telegram bot token' => [
                'cURL error for https://api.telegram.org/bot123456:AAFakeTelegram-token_x/sendMessage',
                'AAFakeTelegram-token_x',
                'cURL error for https://api.telegram.org/bot123456:***/sendMessage',
            ],
            'token query parameter' => [
                'GET https://ntfy.example.com/topic?token=fakeQueryToken&x=1 failed',
                'fakeQueryToken',
                'GET https://ntfy.example.com/topic?token=***&x=1 failed',
            ],
            'key query parameter' => [
                'GET https://api.example.com/v1?x=1&key=fakeQueryKey',
                'fakeQueryKey',
                'GET https://api.example.com/v1?x=1&key=***',
            ],
            'secret query parameter' => [
                'POST https://hooks.example.com/in?Secret=fakeQuerySecret#frag',
                'fakeQuerySecret',
                'POST https://hooks.example.com/in?Secret=***#frag',
            ],
            'api_key and access_token query parameters' => [
                'GET https://api.example.com/?api_key=fakeApiKey&access_token=fakeApiKey2 "x"',
                'fakeApiKey',
                'GET https://api.example.com/?api_key=***&access_token=*** "x"',
            ],
        ];
    }

    #[DataProvider('cleanProvider')]
    public function test_text_without_secret_is_unchanged(string $input): void
    {
        $this->assertSame($input, SecretRedactor::redact($input));
    }

    public static function cleanProvider(): array
    {
        return [
            'plain message' => ['Build failed'],
            'url without credentials' => ['Could not resolve https://example.com:8443/path?a=b'],
            'url with port and at sign in path' => ['https://example.com:8080/users/@me'],
            'email' => ['Contact ops@example.com for help'],
            'status line' => ['Expected status 200, got 500'],
            'bearer in prose' => ['Bearer token required'],
            'git word' => ['ghost_town is not a token'],
            'query parameter ending with key' => ['https://example.com/?monkey=banana&tokens=2'],
            'discord channel url' => ['https://discord.com/channels/123456789/987654321'],
            'path containing bot' => ['https://example.com/robots/bot-list'],
        ];
    }

    public function test_redaction_is_idempotent(): void
    {
        $once = SecretRedactor::redact('git clone https\://oauth2\:ghs_FAKE_'.self::FAKE_JWT.'@github.com/o/r.git Bearer fake-token-123456'
            .' https://hooks.slack.com/services/T0/B0/fake https://discord.com/api/webhooks/1/fake'
            .' https://api.telegram.org/bot1:fake/getMe https://example.com/?token=fake&key=fake');

        $this->assertSame($once, SecretRedactor::redact($once));
    }

    public function test_redact_array_walks_nested_strings_and_keeps_other_types(): void
    {
        $output = SecretRedactor::redactArray([
            ['url' => 'https://example.com', 'passed' => false, 'status_code' => null, 'error' => 'Bearer fake-token-123456'],
            ['nested' => ['error' => 'ghp_FAKEfakeFAKEfake1234567890']],
        ]);

        $this->assertSame('Bearer ***', $output[0]['error']);
        $this->assertSame('https://example.com', $output[0]['url']);
        $this->assertFalse($output[0]['passed']);
        $this->assertNull($output[0]['status_code']);
        $this->assertSame('***', $output[1]['nested']['error']);
    }
}
