<?php

declare(strict_types=1);

use App\Http\Middleware\FinanceBearer;
use App\Http\Middleware\FinanceEndpoint;
use App\Http\Middleware\FinanceOAuth;
use App\Mcp\Auth\Grants;
use App\Mcp\FinanceServer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

Route::middleware([FinanceEndpoint::class, 'throttle:90,1,finance-ip'])->group(function (): void {
    Route::get('/.well-known/oauth-protected-resource/{path?}', static fn (): array => [
        'resource' => config('app.url') . '/mcp',
        'authorization_servers' => [config('app.url')],
        'scopes_supported' => ['finance:read', 'offline_access'],
        'bearer_methods_supported' => ['header'],
    ])->where('path', 'mcp')->name('mcp.oauth.protected-resource.nested');

    Route::get('/.well-known/oauth-authorization-server', static fn (): array => [
        'issuer' => config('app.url'),
        'authorization_endpoint' => config('app.url') . '/oauth/authorize',
        'token_endpoint' => config('app.url') . '/oauth/token',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'scopes_supported' => ['finance:read', 'offline_access'],
        'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
        'code_challenge_methods_supported' => ['S256'],
        'authorization_response_iss_parameter_supported' => true,
    ]);

    Route::post('/oauth/token', [AccessTokenController::class, 'issueToken'])
        ->middleware(['throttle:12,1,finance-token', FinanceOAuth::class])->name('passport.token');

    Route::middleware(['web', 'auth'])->group(function (): void {
        Route::post('/settings/revoke-finance', static function (Request $request) {
            $user = $request->user();
            abort_if($user === null, 403);
            Grants::revoke($user);
            $request->session()->forget(['finance.consent', 'authToken', 'authRequest']);

            return to_route('profile.edit')->with('status', 'finance-revoked');
        })->name('finance.revoke');

        Route::middleware(FinanceOAuth::class)->name('passport.authorizations.')->group(function (): void {
            Route::get('/oauth/authorize', [AuthorizationController::class, 'authorize'])->name('authorize');
            Route::post('/oauth/authorize', [ApproveAuthorizationController::class, 'approve'])->name('approve');
            Route::delete('/oauth/authorize', [DenyAuthorizationController::class, 'deny'])->name('deny');
        });
    });

    Mcp::web('/mcp', FinanceServer::class)->middleware(FinanceBearer::class);
});
