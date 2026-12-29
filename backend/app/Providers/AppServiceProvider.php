<?php

namespace App\Providers;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Tools\AddDealToCartTool;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\BrowseCatalogTool;
use App\Domain\AI\Tools\BusinessInfoTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\GetCartTool;
use App\Domain\AI\Tools\GetCurrentOrderTool;
use App\Domain\AI\Tools\RemoveFromCartTool;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\AI\Tools\SearchKnowledgeTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\AI\Tools\UpdateCartAddonsTool;
use App\Domain\AI\Tools\UpdateQuantityTool;
use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Domain\WhatsApp\Services\DualWhatsAppGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource::class, \App\Domain\CommercialBilling\Subscriptions\SubscriptionPlanEntitlementSource::class);
        $this->app->singleton(\App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter::class, \App\Domain\CommercialBilling\Subscriptions\DatabaseSubscriptionPeriodWriter::class);
        // Monthly onboarding approval starts the subscription through P4a's MonthlyEnrollmentService (the seam is an interface so tests can substitute).
        $this->app->bind(\App\Domain\CommercialBilling\Onboarding\MonthlyEnrollment::class, \App\Domain\CommercialBilling\Onboarding\ServiceMonthlyEnrollment::class);
        $this->app->bind(\App\Domain\CommercialBilling\Notifications\PaygNoticeTransport::class, \App\Domain\CommercialBilling\Notifications\MailPaygNoticeTransport::class);
        // Monthly payments (W3): the invoice reversal seam. bindIf: the invoice workstream's own binding (if registered first) wins.
        $this->app->singleton(\App\Domain\CommercialBilling\Subscriptions\Payments\InvoiceReversalPort::class, \App\Domain\CommercialBilling\Subscriptions\Payments\InvoiceServiceReversal::class);

        // Monthly SuperAdmin controls (Phase 4): the pending billing-model transition seam. bindIf: the transitions workstream may bind its own.
        $this->app->bindIf(\App\Domain\CommercialBilling\Subscriptions\Admin\PendingTransitionGuard::class, \App\Domain\CommercialBilling\Subscriptions\Admin\TableBackedPendingTransitionGuard::class);

        // Every PostgreSQL connection is opened through the guarded connector (a pass-through outside test contexts).
        $this->app->bind('db.connector.pgsql', fn () => new \App\Support\Testing\GuardedPostgresConnector);
        // Every other driver: in a test environment only in-memory SQLite may be used. Enforced when the connection object is created
        // (before any command can use it), because Laravel dispatches no CommandStarting under APP_ENV=testing and db:wipe on a SQLite
        // file never opens a connection. Transparent outside test environments.
        \App\Support\Testing\TestEnvironmentConnectionGuard::register();

        $this->app->bind(
            WhatsAppGateway::class,
            DualWhatsAppGateway::class
        );

        $this->app->singleton(AiToolRegistry::class, function ($app) {
            $registry = new AiToolRegistry;
            $registry->register($app->make(SearchCatalogTool::class));
            $registry->register($app->make(BrowseCatalogTool::class));
            $registry->register($app->make(BusinessInfoTool::class));
            $registry->register($app->make(SearchKnowledgeTool::class));
            $registry->register($app->make(GetCartTool::class));
            $registry->register($app->make(SetDeliveryAddressTool::class));
            $registry->register($app->make(AddToCartTool::class));
            $registry->register($app->make(AddDealToCartTool::class));
            $registry->register($app->make(UpdateQuantityTool::class));
            $registry->register($app->make(UpdateCartAddonsTool::class));
            $registry->register($app->make(RemoveFromCartTool::class));
            $registry->register($app->make(CreateOrderTool::class));
            $registry->register($app->make(GetCurrentOrderTool::class));

            return $registry;
        });

        $this->app->bind(
            ChatbotEngine::class,
            NativeChatbotEngine::class
        );

        $this->app->bind(
            \App\Domain\Agent\Restaurant\ConsentClassifier::class,
            \App\Domain\Agent\Restaurant\LlmConsentClassifier::class
        );

        $this->app->bind(
            \App\Domain\AI\Contracts\AiLlmClient::class,
            \App\Domain\AI\Clients\ModeAwareAiLlmClient::class
        );

        $this->app->bind(
            \App\Domain\AI\Contracts\AiEmbeddingClient::class,
            \App\Domain\AI\Clients\ModeAwareAiEmbeddingClient::class
        );

        $this->app->bind(
            KnowledgeIndexer::class,
            NativeKnowledgeIndexer::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // N+1 guard: outside production a relation read without eager loading throws, so tests and local runs catch an N+1 query
        // before it ships. Production never throws for this.
        \Illuminate\Database\Eloquent\Model::preventLazyLoading(! $this->app->isProduction());

        // The e-mail log: one line for every mail the transport accepted (never the body, link or code).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSent::class, \App\Models\EmailLog::recordSent(...));

        // Schema/destructive commands (migrate*, db:wipe, db:seed) run, in a test context or against the dedicated test database,
        // only against the connection they will REALLY use (--database or the default), and only if that is a verified
        // throw-away container or SQLite :memory: (see DisposableDatabaseGuard).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, function (\Illuminate\Console\Events\CommandStarting $event): void {
            \App\Support\Testing\DisposableDatabaseGuard::guardCommand(
                $event,
                (string) app()->environment(),
                (string) config('database.default'),
                static fn (string $name): ?array => is_array(config("database.connections.{$name}")) ? config("database.connections.{$name}") : null,
                \App\Support\Testing\DisposableDatabaseGuard::token(),
                \App\Support\Testing\DisposableDatabaseGuard::context(),
            );
        });

        // Default ceiling for the whole API: a logged-in client (by its token) gets 600 requests a minute, which
        // is far above what a dashboard or kitchen screen polls; anything without a token is counted by address.
        \Illuminate\Support\Facades\RateLimiter::for('api', function (\Illuminate\Http\Request $request) {
            $token = $request->bearerToken();

            // A bearer string is not checked here, so a per-token bucket alone let anyone rotate made-up tokens for unlimited
            // budget. Tokens keep their own 600 a minute, under a ceiling per address across every token (about 30 busy
            // dashboards behind one restaurant wifi).
            return $token
                ? [
                    \Illuminate\Cache\RateLimiting\Limit::perMinute(600)->by('token:'.sha1($token)),
                    \Illuminate\Cache\RateLimiting\Limit::perMinute(3000)->by('ip-tokens:'.$request->ip()),
                ]
                : \Illuminate\Cache\RateLimiting\Limit::perMinute(1200)->by('ip:'.$request->ip());
        });

        // The storefront table hub is polled every 10 seconds per open phone. Phones sharing a restaurant wifi share one IP address,
        // so counting per IP starved the guests; the limit counts per table-session token (hashed) and only falls back to the address.
        \Illuminate\Support\Facades\RateLimiter::for('table-session-hub', function (\Illuminate\Http\Request $request) {
            $token = (string) $request->header('X-Table-Session-Token', '');

            return $token !== ''
                ? \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by('table-hub-token:'.sha1($token))
                : \Illuminate\Cache\RateLimiting\Limit::perMinute(120)->by('table-hub-ip:'.$request->ip());
        });

        // Public storefront menu reads, delivery quotes and order submission. Customers on one mobile network (CGNAT) or one
        // restaurant wifi share an address, and unnamed `throttle:N,1` limits share ONE counter per address, so menu browsing used
        // up the order budget and real orders were refused. Each of these has its own counter, per restaurant AND address, so one
        // restaurant's traffic never uses another's budget. A refusal is logged with the restaurant slug only (no personal data, no database lookup).
        // Keyed on the slug as the restaurant lookup normalises it, so padding or case never opens a fresh bucket; every slug that
        // can never resolve shares one bucket per address.
        $storefrontKey = static fn (\Illuminate\Http\Request $request, string $scope): string => $scope.':'
            .sha1(\App\Services\StorefrontTenantResolver::normalizeSlug((string) $request->route('slug')) ?? '#invalid').'|'.$request->ip();
        $storefrontRefusal = static fn (string $scope): \Closure => static function (\Illuminate\Http\Request $request, array $headers) use ($scope) {
            $slug = (string) \App\Services\StorefrontTenantResolver::normalizeSlug((string) $request->route('slug'));
            \Illuminate\Support\Facades\Log::warning('storefront.rate_limited', [
                'limiter' => $scope,
                // The slug, not a database lookup: a flood of refused requests must not cost a query each.
                'restaurant_slug' => $slug !== '' ? $slug : null,
                'route' => $request->route()?->uri(),
            ]);

            throw new \Illuminate\Http\Exceptions\ThrottleRequestsException('Too Many Attempts.', null, $headers);
        };
        \Illuminate\Support\Facades\RateLimiter::for('storefront-menu', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(240)
            ->by($storefrontKey($request, 'sf-menu'))->response($storefrontRefusal('storefront-menu')));
        \Illuminate\Support\Facades\RateLimiter::for('storefront-quote', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
            ->by($storefrontKey($request, 'sf-quote'))->response($storefrontRefusal('storefront-quote')));
        // Orders (table QR and web): 120 a minute per restaurant and address (was 30, shared with menu loads); a table visit that
        // presents its session token is also held to 30 a minute of its own, so one visit cannot use up the address's budget.
        \Illuminate\Support\Facades\RateLimiter::for('storefront-order', function (\Illuminate\Http\Request $request) use ($storefrontKey, $storefrontRefusal) {
            $limits = [
                \Illuminate\Cache\RateLimiting\Limit::perMinute(120)->by($storefrontKey($request, 'sf-order'))->response($storefrontRefusal('storefront-order')),
                // Ceiling per address across all restaurants: one address can never spray orders over many restaurants or slugs.
                \Illuminate\Cache\RateLimiting\Limit::perMinute(300)->by('sf-order-ip:'.$request->ip())->response($storefrontRefusal('storefront-order-ip')),
            ];
            $session = (string) $request->header('X-Table-Session-Token', '');
            if ($session !== '') {
                $limits[] = \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
                    ->by($storefrontKey($request, 'sf-order-session').'|'.sha1($session))->response($storefrontRefusal('storefront-order-session'));
            }

            return $limits;
        });

        // Payment screenshot uploads on the public storefront. Customers on one restaurant wifi share an IP address, so the main limit
        // counts per order AND address (10 a minute: enough for retries of one screenshot), with a higher per-address ceiling
        // (60 a minute) that still stops a script spraying many order ids.
        \Illuminate\Support\Facades\RateLimiter::for('payment-receipt', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('receipt:'.(string) $request->route('orderId').'|'.$request->ip());
        });
        \Illuminate\Support\Facades\RateLimiter::for('payment-receipt-ip', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by('receipt-ip:'.$request->ip());
        });

        if (str_starts_with((string) config('app.url'), 'https://') || app()->environment('production', 'staging')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }
    }
}
