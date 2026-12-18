<?php

use App\Http\Middleware\BlockDuringImpersonation;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserIsMentor;
use App\Http\Middleware\EnsureUserIsStudent;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        channels: __DIR__.'/../routes/channels.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->throttleApi('60,1');
        $middleware->append(SecurityHeaders::class);
        $middleware->statefulApi();
        $middleware->alias([
            'not-impersonating' => BlockDuringImpersonation::class,
            'admin' => EnsureUserIsAdmin::class,
            'student' => EnsureUserIsStudent::class,
            'mentor' => EnsureUserIsMentor::class,
            'active' => EnsureUserIsActive::class,
        ]);

        // A suspended account is refused straight after authentication.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureUserIsActive::class);

        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureUserIsStudent::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureUserIsMentor::class);

        // Refuse non-admins before any route-model binding can 404 on them.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureUserIsAdmin::class);

        // There is no web login route: the default route('login') made every
        // API guest without "Accept: application/json" a 500. API guests get no
        // redirect (so the handler answers JSON 401); anything else is sent to
        // the SPA's login page.
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*')
                ? null
                : rtrim((string) config('app.frontend_url'), '/').'/login',
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
