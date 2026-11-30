<?php

namespace App\Support;

/**
 * Masks credentials in free-form text coming from outside (Dokploy build errors,
 * HTTP error bodies, exception messages quoting a webhook URL) before it is stored,
 * mailed or logged.
 *
 * Dokploy's failure webhook embeds the full `git clone` command, installation
 * token included. Redaction is applied at write time, and is idempotent: running
 * it on already redacted text changes nothing.
 */
class SecretRedactor
{
    public const MASK = '***';

    public static function redact(string $text): string
    {
        // scheme://user:secret@ — also the escaped form "https\://user\:secret@".
        $text = preg_replace(
            '#([A-Za-z][A-Za-z0-9+.\-]*\\\\?://[^\s:/@\\\\]*\\\\?:)[^\s@/]+@#',
            '$1'.self::MASK.'@',
            $text
        ) ?? $text;

        // Webhook secrets carried in the URL path. The host stays readable.
        // Slack: hooks.slack.com/services/<team>/<bot>/<secret>.
        $text = preg_replace(
            '#(hooks\.slack\.com/services/)[A-Za-z0-9_/-]+#i',
            '$1'.self::MASK,
            $text
        ) ?? $text;

        // Discord (and the legacy discordapp.com): /api[/vN]/webhooks/<id>/<token>.
        $text = preg_replace(
            '#(discord(?:app)?\.com/api(?:/v\d+)?/webhooks/\d+/)[A-Za-z0-9_-]+#i',
            '$1'.self::MASK,
            $text
        ) ?? $text;

        // Telegram bot token: /bot<id>:<token>/.
        $text = preg_replace(
            '#(/bot\d+:)[A-Za-z0-9_-]+#',
            '$1'.self::MASK,
            $text
        ) ?? $text;

        // Common credential query parameters: ?token=, &key=, secret=, api_key=, access_token=.
        $text = preg_replace(
            '/([?&](?:token|key|secret|api_key|access_token)=)[^&#\s"\'`]+/i',
            '$1'.self::MASK,
            $text
        ) ?? $text;

        // GitHub tokens: ghp_/gho_/ghu_/ghs_/ghr_ (new ones are "ghs_<x>_<JWT>", with
        // dots and dashes) and fine-grained "github_pat_". Masked up to the next
        // whitespace, "@" or quote.
        $text = preg_replace(
            '/(?<![A-Za-z0-9])(?:gh[pousr]_|github_pat_)[^\s@"\'`]+/',
            self::MASK,
            $text
        ) ?? $text;

        // Authorization header values.
        $text = preg_replace(
            '/\b(Bearer\s+)[A-Za-z0-9\-._~+\/]{8,}=*/i',
            '$1'.self::MASK,
            $text
        ) ?? $text;

        // Anthropic tokens (API keys and routine trigger tokens): sk-ant-...
        $text = preg_replace(
            '/(?<![A-Za-z0-9])sk-ant-[A-Za-z0-9_-]+/',
            self::MASK,
            $text
        ) ?? $text;

        // Bare JWTs.
        return preg_replace(
            '/(?<![A-Za-z0-9_-])eyJ[A-Za-z0-9_-]+\.eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*/',
            self::MASK,
            $text
        ) ?? $text;
    }

    /**
     * Redacts every string found in an array, at any depth. Other types are kept as is.
     */
    public static function redactArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = self::redact($value);
            } elseif (is_array($value)) {
                $data[$key] = self::redactArray($value);
            }
        }

        return $data;
    }
}
