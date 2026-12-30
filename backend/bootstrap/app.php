<?php

use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\EnsureCenterRole;
use App\Http\Middleware\EnsureCourseEnrollment;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\ValidateApiCsrf;
use App\Http\Middleware\ValidateTenantAccess;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The Next.js server proxies /api/* rewrites to Laravel, so without
        // trusted proxies every visitor shares the proxy's IP address and
        // IP-based rate limiting (and login throttling) collapses into one
        // bucket. Trust the proxy chain that forwards X-Forwarded-For;
        // restrict TRUSTED_PROXIES to your proxy addresses/networks when
        // Laravel is reachable other than through Next.js.
        $trustedProxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES', '*'))
        )));

        // Symfony's IpUtils does not treat '*' as a wildcard (verified
        // against the installed version: IpUtils::checkIp($ip, '*') is
        // false), so a bare '*' entry silently disables all
        // X-Forwarded-* handling. Expand it to explicit CIDRs to keep
        // the intended trust-all-behind-the-proxy behavior.
        if ($trustedProxies === ['*']) {
            $trustedProxies = ['0.0.0.0/0', '::/0'];
        }

        $middleware->trustProxies(at: $trustedProxies !== [] ? $trustedProxies : ['0.0.0.0/0', '::/0']);

        $middleware->priority([
            ValidateApiCsrf::class,
            AuthenticateJwt::class,
            EnsureEmailIsVerified::class,
            ValidateTenantAccess::class,
            EnsureCenterRole::class,
            EnsureCourseEnrollment::class,
        ]);

        $middleware->alias([
            'auth.jwt' => AuthenticateJwt::class,
            'verified.api' => EnsureEmailIsVerified::class,
            'csrf.api' => ValidateApiCsrf::class,
            'tenant' => ValidateTenantAccess::class,
            'role' => EnsureCenterRole::class,
            'enrollment' => EnsureCourseEnrollment::class,
            'platform.admin' => EnsurePlatformAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })
    ->create();
