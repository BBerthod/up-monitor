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
            'apikey query parameter' => [
                'cURL error 28 for https://api.example.com/GetStats?apikey=fakeBingKey&siteUrl=x',
                'fakeBingKey',
                'cURL error 28 for https://api.example.com/GetStats?apikey=***&siteUrl=x',
            ],
            'oauth form body' => [
                'client_id=42&client_secret=fakeClientSecret&refresh_token=1//fakeRefresh&grant_type=refresh_token',
                'fakeClientSecret',
                'client_id=42&client_secret=***&refresh_token=***&grant_type=refresh_token',
            ],
            'refresh token opening the body' => [
                'refresh_token=1//fakeRefresh&grant_type=refresh_token',
                'fakeRefresh',
                'refresh_token=***&grant_type=refresh_token',
            ],
            'password in a dsn' => [
                'pgsql:host=db.example.com;dbname=up;password=fake-db-pass failed',
                'fake-db-pass',
                'pgsql:host=db.example.com;dbname=up;password=*** failed',
            ],
            'password environment variable' => [
                'DB_PASSWORD=fake-db-pass',
                'fake-db-pass',
                'DB_PASSWORD=***',
            ],
            'signature of a power automate flow' => [
                'POST https://prod-01.example.com:443/workflows/ab/triggers/manual/paths/invoke?sp=run&sig=fake-Sig_123%3D failed',
                'fake-Sig_123',
                'POST https://prod-01.example.com:443/workflows/ab/triggers/manual/paths/invoke?sp=run&sig=*** failed',
            ],
            'basic authorization header' => [
                'Authorization: Basic ZmFrZS11c2VyOmZha2UtcGFzcw== sent',
                'ZmFrZS11c2Vy',
                'Authorization: Basic *** sent',
            ],
            'basic credentials without the header name' => [
                'header "Basic ZmFrZS11c2VyOmZha2UtcGFzcw==" refused',
                'ZmFrZS11c2Vy',
                'header "Basic ***" refused',
            ],
            'x-api-key header' => [
                "curl -H 'x-api-key: fake-api-key-123' https://api.example.com",
                'fake-api-key-123',
                "curl -H 'x-api-key: ***' https://api.example.com",
            ],
            'x-api-key header in a json dump' => [
                '{"X-Api-Key":["fake-api-key-123"],"accept":"*/*"}',
                'fake-api-key-123',
                '{"X-Api-Key":["***"],"accept":"*/*"}',
            ],
            'slack workflow trigger' => [
                'POST https://hooks.slack.com/triggers/T0FAKE/123/fakeTrigger returned 404',
                'fakeTrigger',
                'POST https://hooks.slack.com/triggers/*** returned 404',
            ],
            'teams webhook' => [
                'POST https://contoso.webhook.office.com/webhookb2/fake-guid@fake-tenant/IncomingWebhook/fakeTeamsKey/fake-id returned 404',
                'fakeTeamsKey',
                'POST https://contoso.webhook.office.com/webhookb2/*** returned 404',
            ],
            'zapier hook' => [
                'POST https://hooks.zapier.com/hooks/catch/123456/fakezap/ returned 410',
                'fakezap',
                'POST https://hooks.zapier.com/hooks/catch/*** returned 410',
            ],
            'make hook' => [
                'POST https://hook.eu1.make.com/fakemaketoken123 returned 410',
                'fakemaketoken123',
                'POST https://hook.eu1.make.com/*** returned 410',
            ],
            'n8n webhook' => [
                'POST https://n8n.example.com/webhook/00000000-aaaa-4bbb-8ccc-000000000000 returned 404',
                '00000000-aaaa-4bbb-8ccc-000000000000',
                'POST https://n8n.example.com/webhook/*** returned 404',
            ],
        ];
    }

    /** The log formatters escape quotes, line breaks and sometimes slashes, possibly twice. */
    #[DataProvider('secretProvider')]
    public function test_secrets_are_masked_in_json_and_the_json_stays_valid(string $input, string $secret, string $expected): void
    {
        foreach ([0, JSON_UNESCAPED_SLASHES] as $flags) {
            $line = json_encode([
                'message' => "first line\n{$input}",
                'quoted' => "\"{$input}\"",
                'body' => json_encode(['error' => $input]),
                'email' => 'ops@example.com',
            ], $flags);

            $output = SecretRedactor::redact($line);

            $this->assertStringNotContainsString($secret, $output);
            $decoded = json_decode($output, true);
            $this->assertIsArray($decoded, $output);
            $this->assertEquals([
                'message' => "first line\n{$expected}",
                'quoted' => "\"{$expected}\"",
                'body' => ['error' => $expected],
                'email' => 'ops@example.com',
            ], ['body' => json_decode($decoded['body'], true)] + $decoded);
            $this->assertSame($output, SecretRedactor::redact($output));
        }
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
            'basic in prose' => ['Basic authentication required, basic information missing'],
            'basic challenge' => ['WWW-Authenticate: Basic realm="Restricted"'],
            'password in prose' => ['The password field is required. password: too short'],
            'api key in prose' => ['invalid x-api-key, check the apikey parameter'],
            'sig and design parameters' => ['https://example.com/?design=blue&signal=3'],
            'webhook path without uuid' => ['https://example.com/webhook/github'],
            'make website' => ['https://www.make.com/en/help and https://zapier.com/apps'],
            'json with a port and an email' => ['{"url":"http://example.com:8080","email":"ops@example.com"}'],
        ];
    }

    public function test_redaction_is_idempotent(): void
    {
        $once = SecretRedactor::redact('git clone https\://oauth2\:ghs_FAKE_'.self::FAKE_JWT.'@github.com/o/r.git Bearer fake-token-123456'
            .' https://hooks.slack.com/services/T0/B0/fake https://discord.com/api/webhooks/1/fake'
            .' https://api.telegram.org/bot1:fake/getMe https://example.com/?token=fake&key=fake'
            .' https://example.com/?apikey=fake&sig=fake password=fake x-api-key: fake-api-key-123'
            .' Authorization: Basic ZmFrZS11c2VyOmZha2UtcGFzcw== https://hooks.zapier.com/hooks/catch/1/fake/');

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

    public function test_known_secrets_are_masked_in_every_usual_encoding(): void
    {
        $secret = 'fake/päth+secret "1"';
        $text = implode(' | ', [
            $secret,
            rawurlencode($secret),
            urlencode($secret),
            json_encode($secret),
            json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            htmlspecialchars($secret, ENT_QUOTES),
        ]);

        $this->assertSame('*** | *** | *** | "***" | "***" | ***', SecretRedactor::redactKnown($text, [$secret]));
    }

    public function test_known_url_keeps_only_its_host(): void
    {
        $url = 'https://notifications.example.com/notifications/fake-path-1?x=fake-value-2';

        foreach ([
            "cURL error 6: Could not resolve host: notifications.example.com for {$url}" => 'cURL error 6: Could not resolve host: notifications.example.com for https://notifications.example.com/***',
            'POST '.json_encode($url).' failed' => 'POST "https:\\/\\/notifications.example.com/***" failed',
            'next='.rawurlencode($url) => 'next=https%3A%2F%2Fnotifications.example.com/***',
            'Cannot POST /notifications/fake-path-1?x=fake-value-2' => 'Cannot POST ***',
            'No hook named fake-path-1' => 'No hook named ***',
            'Connection to example.com:443 timed out' => 'Connection to example.com:443 timed out',
        ] as $input => $expected) {
            $this->assertSame($expected, SecretRedactor::redactKnown($input, [], [$url]));
        }
    }

    public function test_known_values_too_short_to_be_secrets_do_not_blank_the_text(): void
    {
        $this->assertSame('a bad gateway', SecretRedactor::redactKnown('a bad gateway', ['', 'a'], ['https://example.com/a']));
    }
}
