<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'dataforseo' => [
        'login' => env('DATAFORSEO_LOGIN'),
        'password' => env('DATAFORSEO_PASSWORD'),
        'base_url' => env('DATAFORSEO_BASE_URL', 'https://api.dataforseo.com'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'webpush' => [
        'vapid' => [
            'public_key' => env('VAPID_PUBLIC_KEY'),
            'private_key' => env('VAPID_PRIVATE_KEY'),
        ],
    ],

    'dokploy' => [
        'webhook_secret' => env('DOKPLOY_WEBHOOK_SECRET'),
        'api_token' => env('DOKPLOY_API_TOKEN'),
        'base_url' => env('DOKPLOY_BASE_URL'),
    ],

    'ai' => [
        // Set AI_PROVIDER=gemini to enable LLM-generated narrations in SEO digests.
        // Any other value (or omitted) falls back to the deterministic NullProvider.
        'provider' => env('AI_PROVIDER', 'null'),
        'api_key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL', 'gemini-2.5-flash'),
    ],

    // Claude Code routines (API trigger), used by the `claude` notification channel.
    'claude_routines' => [
        'version' => env('CLAUDE_ROUTINES_API_VERSION', '2026-10-21'),
        'base_url' => env('CLAUDE_ROUTINES_BASE_URL', 'https://api.anthropic.com'),
    ],

    'bing' => [
        // Bing Webmaster Tools API key. When empty, Bing collection is skipped.
        'api_key' => env('BING_WEBMASTER_API_KEY'),
    ],

    'google' => [
        // Legacy single-key support (kept for backward compatibility).
        'pagespeed_api_key' => env('GOOGLE_PAGESPEED_API_KEY'),

        // Multi-key rotation: comma-separated list of API keys.
        // Example: GOOGLE_PAGESPEED_API_KEYS="key1,key2,key3"
        // When set, keys are rotated round-robin; each key has a daily quota
        // counter capped at 400 calls (conservative margin below Google's 500/day limit).
        // If empty, falls back to GOOGLE_PAGESPEED_API_KEY (single key).
        // If both are empty, the API is called without a key (very low quota).
        'pagespeed_api_keys' => env('GOOGLE_PAGESPEED_API_KEYS'),

        // Service-account credentials for GSC and GA4 APIs.
        // Split from a service-account JSON key file into two env vars.
        // GOOGLE_GSC_CLIENT_EMAIL  = the "client_email" field
        // GOOGLE_GSC_PRIVATE_KEY   = the "private_key" field (newlines as \n or literal)
        'client_email' => env('GOOGLE_GSC_CLIENT_EMAIL'),
        'private_key' => env('GOOGLE_GSC_PRIVATE_KEY'),

        // GA4 numeric property ID (e.g. "123456789").
        'ga4_property_id' => env('GOOGLE_GA4_PROPERTY_ID'),
    ],

    // AdSense Management API v2 — real per-site earnings.
    //
    // Prefers the OAuth connection below. Falls back to the service-account
    // credentials of GSC/GA4 above with the adsense.readonly scope, which the
    // API answers with no account and PERMISSION_DENIED on reports.
    'adsense' => [
        // Default publisher account ("pub-XXXXXXXXXXXXXXXX"), used for every
        // site that does not override it via Site::adsense_account_id. Most
        // fleets serve all their sites from a single account.
        'account_id' => env('ADSENSE_ACCOUNT_ID'),

        // OAuth 2.0 "web server" client. The Management API v2 rejects service
        // accounts, so an admin connects the AdSense account once from
        // /admin/adsense and Up keeps the encrypted refresh token. Without a
        // connection the collector keeps the service-account flow above.
        // The redirect URI must match the one declared on the Google client;
        // when empty, the absolute URL of the admin.adsense.callback route is used.
        'oauth_client_id' => env('ADSENSE_OAUTH_CLIENT_ID'),
        'oauth_client_secret' => env('ADSENSE_OAUTH_CLIENT_SECRET'),
        'oauth_redirect_uri' => env('ADSENSE_OAUTH_REDIRECT_URI'),
    ],

];
