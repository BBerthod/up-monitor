<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Content Security Policy
    |--------------------------------------------------------------------------
    |
    | Every HTML page carries the policy built by App\Http\Middleware\
    | ContentSecurityPolicy. By default browsers only observe it: they report
    | what it would block and block nothing (Content-Security-Policy-Report-Only).
    | Set CSP_ENFORCE=true to make them block, once `php artisan csp:summary`
    | shows no gap left. See docs/operations.md.
    |
    */
    'enforce' => (bool) env('CSP_ENFORCE', false),

    /*
    |--------------------------------------------------------------------------
    | Realtime (Reverb) Host
    |--------------------------------------------------------------------------
    |
    | The address browsers open the websocket to. It is baked in the JavaScript
    | bundle from the VITE_REVERB_* variables, which may differ from the address
    | the server uses (REVERB_*). An address on the app's own host and port is
    | covered by 'self' anyway.
    |
    */
    'realtime' => [
        'host' => env('VITE_REVERB_HOST', env('REVERB_HOST')),
        'port' => env('VITE_REVERB_PORT', env('REVERB_PORT')),
        'scheme' => env('VITE_REVERB_SCHEME', env('REVERB_SCHEME', 'https')),
    ],
];
