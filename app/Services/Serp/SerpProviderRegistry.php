<?php

namespace App\Services\Serp;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

class SerpProviderRegistry
{
    /** @var array<string, class-string<SerpProvider>> */
    private const PROVIDERS = ['dataforseo' => DataForSeoProvider::class];

    public function __construct(private Container $container) {}

    public function resolve(string $name): SerpProvider
    {
        $class = self::PROVIDERS[$name] ?? throw new InvalidArgumentException("Unknown SERP provider: {$name}");

        return $this->container->make($class);
    }

    public function forTier(string $tier): SerpProvider
    {
        $name = config("monitoring.keyword_serp.providers.{$tier}");

        if (! is_string($name) || $name === '') {
            throw new InvalidArgumentException("No SERP provider for tier: {$tier}");
        }

        return $this->resolve($name);
    }

    /** @return list<string> */
    public function configuredNames(): array
    {
        return array_values(array_unique(config('monitoring.keyword_serp.providers', [])));
    }
}
