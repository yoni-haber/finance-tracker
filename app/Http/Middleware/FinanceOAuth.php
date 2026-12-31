<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Mcp\Auth\Grants;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FinanceOAuth
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $client = config('finance-mcp.client_id');
        $issuer = config('app.url');
        $resource = $issuer . '/mcp';

        if ($request->routeIs('passport.token')) {
            if ($request->getContentTypeFormat() !== 'form' || $request->query->count()
                || $request->input('resource') !== $resource
                || ($request->getUser() ?? $request->input('client_id')) !== $client
                || $request->input('client_id', $client) !== $client
                || !in_array($request->input('grant_type'), ['authorization_code', 'refresh_token'], true)) {
                return response()->json(['error' => 'invalid_request'], 400);
            }

            return Grants::locked(fn (): Response => $next($request));
        }

        $user = $request->user();
        abort_unless($user !== null && $user->hasVerifiedEmail(), 403);
        if ($request->isMethod('GET')) {
            if ($request->query('client_id') !== $client || $request->query('resource') !== $resource
                || $request->query('response_type') !== 'code'
                || $request->query('redirect_uri') !== 'https://chatgpt.com/connector_platform_oauth_redirect'
                || $request->query('code_challenge_method') !== 'S256'
                || !is_string($request->query('code_challenge'))
                || !preg_match('/\A[A-Za-z0-9_-]{43}\z/', $request->query('code_challenge'))
                || !is_string($request->query('state')) || !$request->filled('state')
                || !in_array($request->query('scope'), ['finance:read', 'finance:read offline_access', 'offline_access finance:read'], true)) {
                return response()->json(['error' => 'invalid_request'], 400);
            }
            $request->query->set('prompt', 'consent');
            $request->session()->put('finance.consent', [$user->id, $client, $issuer]);
        } elseif ($request->session()->pull('finance.consent') !== [$user->id, $client, $issuer]) {
            return response('', 403);
        }

        $response = $next($request);
        $location = $response->headers->get('Location');
        if ($location !== null && str_starts_with($location, 'https://chatgpt.com/connector_platform_oauth_redirect?')) {
            $response->headers->set('Location', $location . '&iss=' . rawurlencode($issuer));
        }

        return $response;
    }
}
