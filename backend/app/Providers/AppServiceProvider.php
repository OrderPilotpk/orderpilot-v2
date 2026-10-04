<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            \App\Domain\WhatsApp\Contracts\WhatsAppGateway::class,
            \App\Domain\WhatsApp\Services\DualWhatsAppGateway::class
        );

        $this->app->singleton(\App\Domain\AI\Tools\AiToolRegistry::class, function ($app) {
            $registry = new \App\Domain\AI\Tools\AiToolRegistry();
            $registry->register($app->make(\App\Domain\AI\Tools\SearchCatalogTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\BrowseCatalogTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\BusinessInfoTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\SearchKnowledgeTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\GetCartTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\SetDeliveryAddressTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\AddToCartTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\AddDealToCartTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\UpdateQuantityTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\UpdateCartAddonsTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\RemoveFromCartTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\CreateOrderTool::class));
            $registry->register($app->make(\App\Domain\AI\Tools\GetCurrentOrderTool::class));
            return $registry;
        });

        $this->app->bind(
            \App\Domain\AI\Contracts\ChatbotEngine::class,
            \App\Domain\AI\Services\NativeChatbotEngine::class
        );

        $this->app->bind(
            \App\Domain\AI\Contracts\AiLlmClient::class,
            \App\Domain\AI\Clients\ModeAwareAiLlmClient::class
        );

        $this->app->bind(
            \App\Domain\Knowledge\Contracts\KnowledgeIndexer::class,
            \App\Domain\Knowledge\Services\NativeKnowledgeIndexer::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
