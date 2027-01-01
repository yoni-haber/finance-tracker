<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FinanceEndpoint
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('finance-mcp.client_id') || !$request->isSecure()
            || $request->getSchemeAndHttpHost() !== config('app.url')) {
            return response('', 404);
        }

        if (strlen($request->getContent()) > 32768) {
            return response('', 413);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
