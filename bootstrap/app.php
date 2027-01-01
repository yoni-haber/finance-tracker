<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Laravel Cloud's load balancer, trust forwarded headers so the
        // app detects HTTPS, sets secure cookies, and sees the real client IP.
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // OAuth libraries and the MCP transport may report caught exceptions
        // containing request details or SQL bindings. Keep them out of logs.
        $exceptions->dontReportWhen(static fn (): bool => app()->bound('request')
            && request()->is('mcp', 'oauth/*', 'settings/revoke-finance'));
        $exceptions->render(static function (Throwable $error, Illuminate\Http\Request $request) {
            if ($request->is('mcp', 'oauth/*', 'settings/revoke-finance')
                && !$error instanceof Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                && !$error instanceof Illuminate\Http\Exceptions\HttpResponseException
                && !$error instanceof Illuminate\Auth\AuthenticationException) {
                return response()->json(['error' => 'server_error'], 500);
            }
        });
    })->create();
