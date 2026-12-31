<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\AccessToken;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Symfony\Component\HttpFoundation\Response;

final class FinanceBearer
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $issuer = config('app.url');
        if (!in_array($request->header('Origin'), [null, $issuer, 'https://chatgpt.com'], true)) {
            return response('', 403);
        }

        $guard = auth()->guard('finance');
        $guard->forgetUser();
        $bearer = $request->bearerToken();
        $user = $bearer ? $request->user('finance') : null;
        $token = $user?->currentAccessToken();
        if (!$user instanceof User || !$user->hasVerifiedEmail() || !$token instanceof AccessToken
            || $token->oauth_client_id !== config('finance-mcp.client_id')
            || !in_array('finance:read', $token->oauth_scopes, true)
            || array_diff($token->oauth_scopes, ['finance:read', 'offline_access'])) {
            return response('', 401);
        }

        // The Passport guard has already verified signature, time, client,
        // user and revocation against this exact bearer token.
        $jwt = (new Parser(new JoseEncoder()))->parse($bearer);
        if (!$jwt->hasBeenIssuedBy($issuer) || !$jwt->isPermittedFor($issuer . '/mcp')) {
            return response('', 401);
        }

        if (!$request->isJson() || $request->query->count()) {
            return response('', 400);
        }

        $key = 'finance-mcp:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return response('', 429, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key);

        return $next($request);
    }
}
