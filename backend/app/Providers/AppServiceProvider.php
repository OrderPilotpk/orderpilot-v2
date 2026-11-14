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
        // Destructive commands (migrate:fresh, db:wipe, ...) against PostgreSQL in a test context, or against the dedicated
        // test database name anywhere, run only against a verified throw-away container (see DisposableDatabaseGuard).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, function (\Illuminate\Console\Events\CommandStarting $event): void {
            $driver = (string) config('database.default');
            $connection = (array) config("database.connections.{$driver}", []);
            \App\Support\Testing\DisposableDatabaseGuard::guardCommand($event, (string) app()->environment(), $driver, $connection, env('DISPOSABLE_PG_TOKEN'));
        });

        // Default ceiling for the whole API: a logged-in client (by its token) gets 600 requests a minute, which
        // is far above what a dashboard or kitchen screen polls; anything without a token is counted by address.
        \Illuminate\Support\Facades\RateLimiter::for('api', function (\Illuminate\Http\Request $request) {
            $token = $request->bearerToken();

            return $token
                ? \Illuminate\Cache\RateLimiting\Limit::perMinute(600)->by('token:'.sha1($token))
                : \Illuminate\Cache\RateLimiting\Limit::perMinute(1200)->by('ip:'.$request->ip());
        });

        if (str_starts_with((string) config('app.url'), 'https://') || app()->environment('production', 'staging')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }
    }
}
