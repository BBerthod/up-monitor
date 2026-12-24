<?php

namespace App\Support;

use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;

/**
 * Masks credentials in free-form text coming from outside (Dokploy build errors,
 * HTTP error bodies, exception messages quoting a webhook URL) before it is stored,
 * mailed or logged.
 *
 * Dokploy's failure webhook embeds the full `git clone` command, installation
 * token included. Redaction is applied at write time, and is idempotent: running
 * it on already redacted text changes nothing.
 *
 * It also runs on JSON-encoded log lines, hence the fragments below: a slash may be
 * escaped, a line break is the two characters "\n", and the closing quote of a string
 * must survive.
 */
class SecretRedactor
{
    public const MASK = '***';

    /** A slash, escaped by any number of json_encode() rounds. */
    private const SLASH = '\\\\*/';

    /** Start of a token. The "n" of an escaped line break does not belong to the word after it. */
    private const START = '(?:(?<![A-Za-z0-9])|(?<=\\\\[nrt]))';

    /** A query parameter or form field, up to a quote or the backslash escaping a double quote. */
    private const PARAMETER = '(?:[^&\#\s"\'`\\\\]++|\\\\++(?!"))++';

    /** Same for a header, possibly dumped in an array: 8 characters or more, to leave prose alone. */
    private const HEADER = '(?=[^\s"\'`]{8})(?:[^,\]}\s"\'`\\\\]++|\\\\++(?!"))++';

    /** What separates a header name from its value, in clear, in JSON or in a PHP dump. */
    private const HEADER_SEPARATOR = '[\\\\"\'\]]*\s*(?::|=>)\s*[\\\\"\'\[]*';

    private const URL_PATH = '(?:[A-Za-z0-9@%._~-]++|\\\\*/)++';

    /** Shorter known values would blank ordinary text. */
    private const MIN_SECRET_LENGTH = 4;

    private const MIN_URL_PART_LENGTH = 8;

    public static function redact(string $text): string
    {
        // scheme://user:secret@ — also the escaped form "https\://user\:secret@".
        $text = self::mask('(:'.self::SLASH.self::SLASH.'[^\s:/@"\\\\]*\\\\?:)(?:[^\s@/"\\\\]++|\\\\++(?!"))++(?=@)', $text);

        // Webhook secrets carried in the URL path. The host stays readable.
        // Slack: hooks.slack.com/services/<team>/<bot>/<secret>, and workflow triggers.
        $text = self::mask('(hooks\.slack\.com'.self::SLASH.'(?:services|triggers|workflows)'.self::SLASH.')'.self::URL_PATH, $text);

        // Discord (and the legacy discordapp.com): /api[/vN]/webhooks/<id>/<token>.
        $text = self::mask(
            '(discord(?:app)?\.com'.self::SLASH.'api(?:'.self::SLASH.'v\d+)?'.self::SLASH.'webhooks'.self::SLASH.'\d+'.self::SLASH.')[A-Za-z0-9_-]+',
            $text
        );

        // Teams: <tenant>.webhook.office.com/webhookb2/<ids and key>. Its Power Automate
        // successor carries the secret in the "sig" parameter.
        $text = self::mask('(\.webhook\.office\.com'.self::SLASH.'webhookb2'.self::SLASH.')'.self::URL_PATH, $text);

        // Zapier: hooks.zapier.com/hooks/catch/<account>/<key>.
        $text = self::mask('(hooks\.zapier\.com'.self::SLASH.'hooks'.self::SLASH.'[a-z]+'.self::SLASH.')'.self::URL_PATH, $text);

        // Make (formerly Integromat): hook.<zone>.make.com/<key>.
        $text = self::mask('((?<![A-Za-z0-9-])hook\.(?:[a-z0-9]+\.)?(?:make(?:\.celonis)?|integromat)\.com'.self::SLASH.')'.self::URL_PATH, $text);

        // n8n, on any host: /webhook/<uuid>, /webhook-test/<uuid>.
        $text = self::mask('(/webhook(?:-test)?'.self::SLASH.')[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}', $text);

        // Telegram bot token: /bot<id>:<token>/.
        $text = self::mask('(/bot\d+:)[A-Za-z0-9_-]+', $text);

        // Common credential query parameters: ?token=, &key=, secret=, sig=, auth=.
        $text = self::mask('([?&](?:token|key|secret|sig|auth)=)'.self::PARAMETER, $text);

        // Names explicit enough to be masked outside a query string too: form body, DSN, DB_PASSWORD=.
        $text = self::mask('('.self::START.'(?:api_?key|access_token|refresh_token|client_secret|password)=)'.self::PARAMETER, $text);

        // GitHub tokens: ghp_/gho_/ghu_/ghs_/ghr_ (new ones are "ghs_<x>_<JWT>", with
        // dots and dashes) and fine-grained "github_pat_". Masked up to the next
        // whitespace, "@" or quote.
        $text = self::mask('('.self::START.')(?:gh[pousr]_|github_pat_)(?:[^\s@"\'`\\\\]++|\\\\++(?!"))++', $text, '');

        // Authorization header values.
        $text = self::mask('('.self::START.'Bearer\s+)(?:[A-Za-z0-9\-._~+]|\\\\*/){8,}+=*', $text);
        $text = self::mask('(authorization'.self::HEADER_SEPARATOR.'Basic\s+)'.self::HEADER, $text);
        $text = self::redactBareBasicCredentials($text);

        // API key headers: x-api-key, x-goog-api-key.
        $text = self::mask('(x-(?:goog-)?api-key'.self::HEADER_SEPARATOR.')'.self::HEADER, $text);

        // Anthropic tokens (API keys and routine trigger tokens): sk-ant-...
        $text = self::mask('('.self::START.')sk-ant-[A-Za-z0-9_-]+', $text, '');

        // Bare JWTs.
        return self::mask('((?<![A-Za-z0-9_-])|(?<=\\\\[nrt]))eyJ[A-Za-z0-9_-]+\.eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*', $text, '');
    }

    /**
     * Redacts $text, and every occurrence of values already known to be secret, in the
     * encodings an error message may quote them in. For URLs, everything but the host is
     * secret; the host stays readable to diagnose the failure.
     *
     * @param  list<string>  $secrets
     * @param  list<string>  $urls
     */
    public static function redactKnown(string $text, array $secrets, array $urls = []): string
    {
        $hosts = [];

        foreach ($urls as $url) {
            $parts = parse_url($url);

            if (! isset($parts['host'])) {
                $secrets[] = $url;

                continue;
            }

            $hosts[] = $parts['host'];
            $secrets = [...$secrets, ...self::urlSecrets($url)];

            $text = preg_replace(
                '#(?:(?<![A-Za-z0-9.-])|(?<=%2F))('.preg_quote($parts['host'], '#').'(?::\d+)?)(?:'.self::SLASH.'|\?|%2F|%3F)(?:[^\s"\'`<>\\\\]++|\\\\++(?!"))++#i',
                '$1/'.self::MASK,
                $text
            ) ?? $text;
        }

        $replacements = [];
        foreach (array_filter($secrets, fn (string $secret): bool => strlen($secret) >= self::MIN_SECRET_LENGTH) as $secret) {
            foreach (self::encodings($secret) as $encoded) {
                $replacements[$encoded] = self::MASK;
            }
        }
        // strtr() takes the longest match first: a host containing a secret word is kept whole.
        foreach ($hosts as $host) {
            $replacements[$host] = $host;
            $replacements[strtolower($host)] = strtolower($host);
        }
        unset($replacements['']);

        return self::redact(strtr($text, $replacements));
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

    /** Masks what follows the first group of $pattern. On a regex failure the text is kept. */
    private static function mask(string $pattern, string $text, string $flags = 'i'): string
    {
        return preg_replace("#{$pattern}#{$flags}", '$1'.self::MASK, $text) ?? $text;
    }

    /** "Basic <base64>" without its header name: only when it decodes to "user:password", unlike prose. */
    private static function redactBareBasicCredentials(string $text): string
    {
        return preg_replace_callback(
            '#('.self::START.'Basic\s+)([A-Za-z0-9+/]{4,}+={0,2})#i',
            fn (array $match): string => preg_match('/^[^\x00-\x1F\x7F]*:[^\x00-\x1F\x7F]*$/u', (string) base64_decode($match[2], true)) === 1
                ? $match[1].self::MASK
                : $match[0],
            $text
        ) ?? $text;
    }

    /**
     * Parts of a URL that can be quoted without its host: credentials, path, query and
     * their components. Short ones and plain route words ("webhooks") are left out.
     *
     * @return list<string>
     */
    private static function urlSecrets(string $url): array
    {
        $forms = [$url];
        try {
            // What the HTTP client really requests, and therefore quotes.
            $forms[] = (string) new Uri($url);
        } catch (MalformedUriException) {
        }

        $secrets = [];
        foreach ($forms as $form) {
            $parts = parse_url($form) ?: [];
            $target = ($parts['path'] ?? '').(isset($parts['query']) ? "?{$parts['query']}" : '');
            $components = array_filter(
                [$parts['user'] ?? '', $parts['pass'] ?? '', ...preg_split('#[/?&=;]#', $target)],
                fn (string $component): bool => preg_match('/^[a-z_-]{1,15}$/i', $component) !== 1,
            );
            $secrets = [...$secrets, $target, $parts['path'] ?? '', ...$components];
        }

        return array_values(array_filter($secrets, fn (string $secret): bool => strlen($secret) >= self::MIN_URL_PART_LENGTH));
    }

    /** @return list<string> */
    private static function encodings(string $secret): array
    {
        return [
            $secret,
            rawurldecode($secret),
            rawurlencode($secret),
            urlencode($secret),
            htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE),
            substr((string) json_encode($secret, JSON_INVALID_UTF8_SUBSTITUTE), 1, -1),
            substr((string) json_encode($secret, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1),
        ];
    }
}
