<?php

declare(strict_types=1);

namespace App\Mcp\Auth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use Override;
use SensitiveParameter;

final class FinanceTokenResponse extends BearerTokenResponse
{
    #[Override]
    public function setRefreshToken(#[SensitiveParameter] RefreshTokenEntityInterface $refreshToken): void
    {
        if (in_array('offline_access', $this->scopeNames(), true)) {
            parent::setRefreshToken($refreshToken);
        }
    }

    #[Override]
    protected function getExtraParams(#[SensitiveParameter] AccessTokenEntityInterface $accessToken): array
    {
        return ['scope' => implode(' ', $this->scopeNames()), 'resource' => config('app.url') . '/mcp'];
    }

    /** @return array<array-key, string> */
    private function scopeNames(): array
    {
        return array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $this->accessToken->getScopes());
    }
}
