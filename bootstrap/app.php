<?php

use App\Http\Middleware\BrowserSecurityHeaders;
use App\Http\Middleware\EnsureAccountOpen;
use App\Http\Middleware\PrivateApi;
use App\Http\Middleware\VerifySessionIdentity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(BrowserSecurityHeaders::class);
        $middleware->web(append: [VerifySessionIdentity::class]);
        $middleware->alias(['private-api' => PrivateApi::class, 'account-open' => EnsureAccountOpen::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code', 'recovery_code', 'token', 'password', 'password_confirmation', 'current_password']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
