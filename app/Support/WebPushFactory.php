<?php

namespace App\Support;

use GuzzleHttp\HandlerStack;
use Minishlink\WebPush\WebPush;

/**
 * The only place that builds a web push client. The endpoint is a URL chosen by
 * the user, so the library's own Guzzle client goes through the SafeHttp guard
 * and never follows a redirect.
 */
class WebPushFactory
{
    /** @var callable|null */
    private $handler;

    /**
     * @param  callable|null  $handler  Guzzle handler, replaced in tests; null picks the default one.
     */
    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler;
    }

    /**
     * @throws \ErrorException when the VAPID keys are missing or invalid.
     */
    public function make(): WebPush
    {
        $stack = HandlerStack::create($this->handler);
        $stack->push(SafeHttp::middleware());

        return new WebPush([
            'VAPID' => [
                'subject' => config('app.url'),
                'publicKey' => config('services.webpush.vapid.public_key'),
                'privateKey' => config('services.webpush.vapid.private_key'),
            ],
        ], clientOptions: ['handler' => $stack, 'allow_redirects' => false]);
    }
}
