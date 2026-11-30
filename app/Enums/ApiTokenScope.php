<?php

namespace App\Enums;

/**
 * Fixed scopes offered when creating a personal API token from the settings.
 * A token without `*` reaches only the API routes declaring one of its
 * abilities (see RequireDeclaredTokenAbility).
 */
enum ApiTokenScope: string
{
    case FULL = 'full';
    case SEO_READ = 'seo_read';
    case SEO_WRITE = 'seo_write';

    public function label(): string
    {
        return match ($this) {
            self::FULL => 'Full access',
            self::SEO_READ => 'SEO read-only',
            self::SEO_WRITE => 'SEO read + write',
        };
    }

    /** @return list<string> */
    public function abilities(): array
    {
        return match ($this) {
            self::FULL => ['*'],
            self::SEO_READ => ['seo:read'],
            self::SEO_WRITE => ['seo:read', 'seo:write', 'keywords:write'],
        };
    }

    /**
     * The preset whose abilities match, in any order; null for a token created otherwise.
     *
     * @param  list<string>  $abilities
     */
    public static function fromAbilities(array $abilities): ?self
    {
        sort($abilities);

        foreach (self::cases() as $scope) {
            $expected = $scope->abilities();
            sort($expected);
            if ($expected === $abilities) {
                return $scope;
            }
        }

        return null;
    }
}
