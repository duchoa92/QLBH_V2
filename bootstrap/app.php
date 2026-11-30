<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )

    

    // Đăng ký middleware
    ->withMiddleware(function (Middleware $middleware): void {
        // Tailscale Funnel terminates HTTPS and forwards to the local FrankenPHP listener.
        // Trust only local proxy hops so Laravel builds HTTPS links without trusting client-supplied headers from LAN clients.
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO,
        );

        // Đăng ký middleware cho Sanctum
        $middleware->statefulApi();

        // Đăng ký middleware cho Inertia
        $middleware->web(append: [

            \App\Http\Middleware\EnsureInstalled::class,

            \App\Http\Middleware\HandleInertiaRequests::class,

        ]);

        // Đăng ký middleware cho phân quyền
        $middleware->alias([

            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,

            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,

            'role_or_permission' =>
                \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,

        ]);
    })

    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
