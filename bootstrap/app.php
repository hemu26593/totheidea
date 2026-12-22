<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\StartSessionWithoutCapabilityUrls;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Named so routes can compose it explicitly; also appended to the web
        // group so no authenticated route can omit it by accident. The
        // middleware is a no-op for guests.
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
        ]);

        $middleware->web(append: [
            EnsureUserIsActive::class,
        ]);

        // The external participant form's URL IS its credential, and
        // StartSession writes every GET's full URL into the session as
        // `_previous.url`. That write happens after the route pipeline has
        // finished and just before the session is saved, so no route-scoped
        // middleware can undo it - it has to be prevented where it happens.
        // The replacement defers to the framework for every route but the two
        // it names (ADR-022).
        $middleware->web(replace: [
            StartSession::class => StartSessionWithoutCapabilityUrls::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
