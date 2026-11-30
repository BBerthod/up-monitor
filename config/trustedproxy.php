<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Peers allowed to set X-Forwarded-For and X-Forwarded-Proto. Read by
    | App\Http\Middleware\TrustProxies. Comma-separated, CIDR accepted.
    | The default covers private networks and loopback, where Traefik lives:
    | a public peer reached the app directly and its headers are ignored.
    |
    | Any container on the same network is such a peer. With a secret set, a
    | peer is trusted only when it also sends the X-Proxy-Secret header with
    | this value; empty keeps trusting every listed peer.
    |
    */
    'proxies' => env('TRUSTED_PROXIES') ?: '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,127.0.0.1,::1,fc00::/7',

    'secret' => env('TRUSTED_PROXY_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Cloudflare
    |--------------------------------------------------------------------------
    |
    | Behind Cloudflare, Traefik forwards the edge address, so the visitor's IP
    | only exists in CF-Connecting-IP. That header is honoured only when the
    | forwarded address belongs to these ranges: anyone reaching the origin
    | directly could forge it otherwise.
    |
    | Ranges from https://www.cloudflare.com/ips-v4 and /ips-v6, fetched 2026-11-11.
    |
    */
    'cloudflare' => [
        'enabled' => env('TRUST_CLOUDFLARE', true),

        'ranges' => [
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c0::/29',
            '2c0f:f248::/32',
        ],
    ],
];
