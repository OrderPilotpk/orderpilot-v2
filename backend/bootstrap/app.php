<?php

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
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        // A ceiling for every API route, on top of the tighter limits some routes set for themselves ('api' limiter, AppServiceProvider).
        $middleware->throttleApi('api');
        $middleware->redirectGuestsTo(fn (\Illuminate\Http\Request $request) => null);
        $middleware->prepend(\App\Http\Middleware\StorefrontCustomDomainCors::class);
        $middleware->prepend(\App\Http\Middleware\SetTokenFromCookie::class);
        $middleware->prependToGroup('api', \App\Http\Middleware\SetTokenFromCookie::class);

        $middleware->alias([
            'tenant' => \App\Http\Middleware\SetTenantContext::class,
            'business.member' => \App\Http\Middleware\EnsureBusinessMember::class,
            'business.role' => \App\Http\Middleware\EnsureBusinessRole::class,
            'capability' => \App\Http\Middleware\RequireCapability::class,
            'kds.station' => \App\Http\Middleware\AuthenticateKitchenStation::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'VALIDATION_ERROR',
                    $e->getMessage(),
                    422,
                    $e->errors()
                );
            }
        });

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'UNAUTHENTICATED',
                    'Your session has expired. Please log in to continue.',
                    401
                );
            }
        });

        $exceptions->render(function (\App\Exceptions\BusinessSuspendedException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'BUSINESS_SUSPENDED',
                    $e->getMessage(),
                    403
                );
            }
        });

        $exceptions->render(function (\App\Exceptions\EmailVerificationRequiredException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'EMAIL_VERIFICATION_REQUIRED',
                    $e->getMessage(),
                    403
                );
            }
        });

        $exceptions->render(function (\App\Exceptions\RegistrationPendingException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'REGISTRATION_PENDING',
                    $e->getMessage(),
                    403
                );
            }
        });

        $exceptions->render(function (\App\Exceptions\RegistrationRejectedException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'REGISTRATION_REJECTED',
                    $e->getMessage(),
                    403
                );
            }
        });

        $exceptions->render(function (\App\Exceptions\TrialExpiredException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'TRIAL_EXPIRED',
                    $e->getMessage(),
                    403
                );
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'TOO_MANY_REQUESTS',
                    $e->getMessage(),
                    429
                );
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiResponse::error(
                    'NOT_FOUND',
                    'The requested resource was not found.',
                    404
                );
            }
        });
    })->create();
