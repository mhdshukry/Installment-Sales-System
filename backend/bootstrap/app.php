<?php

use App\Http\Middleware\ActiveUser;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active' => ActiveUser::class,
            'throttle.login' => \Illuminate\Routing\Middleware\ThrottleRequests::class.':login',
            'throttle.api' => \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
            'throttle.password-reset' => \Illuminate\Routing\Middleware\ThrottleRequests::class.':password-reset',
            'throttle.register' => \Illuminate\Routing\Middleware\ThrottleRequests::class.':register',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(function (\Illuminate\Http\Request $request) {
            return $request->is('api/*') || $request->expectsJson();
        });
    })
    ->create();
