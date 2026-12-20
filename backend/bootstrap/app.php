<?php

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
        // API clients get 401 JSON (see withExceptions); never look up a named 'login' route.
        $middleware->redirectGuestsTo('/login');
        // Set TRUSTED_PROXIES (a real environment variable) only when hosted behind a proxy,
        // so that audit logs and login throttling see the visitor's address.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies);
        }
        $middleware->alias([
            'perm' => \App\Http\Middleware\RequirePermission::class,
            'staff' => \App\Http\Middleware\StaffSession::class,
            'member' => \App\Http\Middleware\MemberChannel::class,
            'mpesa.ip' => \App\Http\Middleware\MpesaIpWhitelist::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
