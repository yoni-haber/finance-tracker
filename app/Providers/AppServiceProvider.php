<?php

declare(strict_types=1);

namespace App\Providers;

use App\Mcp\Auth\FinanceAccessToken;
use App\Mcp\Auth\FinanceTokenResponse;
use DateInterval;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Override;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    #[Override]
    public function register(): void
    {
        Passport::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::authorizationView('mcp.authorize');
        Passport::tokensCan(['finance:read' => 'Read finance reports', 'offline_access' => 'Renew access']);
        Passport::useAuthorizationServerResponseType(new FinanceTokenResponse());
        Passport::useAccessTokenEntity(FinanceAccessToken::class);
        Passport::tokensExpireIn(new DateInterval('PT15M'));
        Passport::refreshTokensExpireIn(new DateInterval('P30D'));
    }
}
