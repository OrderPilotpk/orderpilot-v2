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
        // Only the AWS load balancer is trusted to say who the client is. It sits in the VPC (private address
        // ranges) and adds the real client address at the END of X-Forwarded-For, so the address list a client
        // sends itself cannot change who it is. Trusting every sender ('*') let a client pick its own address and
        // walk around every address-based limit. TRUSTED_PROXIES (comma separated) replaces the default ranges;
        // the loopback entries are for local development behind a tunnel.
        $middleware->trustProxies(
            // An empty TRUSTED_PROXIES counts as unset: trusting nobody would make every client look like the load balancer.
            at: array_values(array_filter(array_map('trim', explode(',', trim((string) env('TRUSTED_PROXIES', '')) !== ''
                ? (string) env('TRUSTED_PROXIES')
                : '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,100.64.0.0/10,127.0.0.1,::1'
            )))),
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_AWS_ELB
        );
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
            'premium' => \App\Http\Middleware\RequirePremiumFeature::class,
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

        // An id in the address that is not shaped like a uuid (for example /customers/not-a-uuid) makes PostgreSQL refuse the
        // query (SQLSTATE 22P02). It names nothing, so the answer is "not found", not a server error. Only that one case
        // is turned into a 404; every other database error still fails loudly.
        $exceptions->render(function (\Illuminate\Database\QueryException $e, $request) {
            if (($request->is('api/*') || $request->expectsJson())
                && (string) $e->getCode() === '22P02'
                && str_contains($e->getMessage(), 'uuid')) {
                \Illuminate\Support\Facades\Log::info('Refused a malformed id', ['route' => $request->route()?->uri() ?? $request->path()]);

                return \App\Support\ApiResponse::error(
                    'NOT_FOUND',
                    'The requested resource was not found.',
                    404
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
