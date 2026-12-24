<?php

namespace Tests\Feature;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Public routes that anyone on the internet can call have a request limit, and the whole API has a ceiling.
 * The limits are high enough for real customers (phones on one mobile network share an address) and low
 * enough that a flood is stopped.
 */
class PublicEndpointThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function routeMiddleware(string $method, string $uri): array
    {
        $route = collect(app('router')->getRoutes()->getRoutes())->first(
            fn (Route $r) => in_array($method, $r->methods(), true) && $r->uri() === $uri
        );
        $this->assertNotNull($route, "route {$method} {$uri} exists");

        return $this->app['router']->gatherRouteMiddleware($route);
    }

    public function test_the_public_and_webhook_routes_have_their_limits(): void
    {
        $expected = [
            ['GET', 'api/v1/storefront/resolve', 'throttle:120,1,storefront-resolve'],
            // Menu reads, quotes and orders: named limiters counted per restaurant and address (StorefrontPublicRateLimitTest).
            ['GET', 'api/v1/storefront/{slug}/menu', 'throttle:storefront-menu'],
            ['POST', 'api/v1/storefront/{slug}/orders', 'throttle:storefront-order'],
            ['POST', 'api/v1/storefront/{slug}/web-orders', 'throttle:storefront-order'],
            ['POST', 'api/v1/storefront/{slug}/delivery-quote', 'throttle:storefront-quote'],
            ['GET', 'api/v1/whatsapp/meta-webhook', 'throttle:60,1'],
            ['POST', 'api/v1/whatsapp/meta-webhook', 'throttle:1200,1'],
            ['POST', 'api/internal/v1/whatsapp/events', 'throttle:1200,1'],
        ];

        foreach ($expected as [$method, $uri, $limit]) {
            $this->assertContains(ThrottleRequests::class.':'.substr($limit, strlen('throttle:')), $this->routeMiddleware($method, $uri), "{$method} {$uri} should have {$limit}");
        }
    }

    public function test_a_flood_on_the_public_menu_is_stopped_but_another_address_is_not_affected(): void
    {
        $menu = '/api/v1/storefront/no-such-restaurant/menu';

        for ($i = 1; $i <= 240; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson($menu)->assertStatus(404);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson($menu)->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])->getJson($menu)->assertStatus(404);
    }

    public function test_the_whole_api_has_a_default_ceiling_per_token_or_per_address(): void
    {
        $this->assertContains('throttle:api', $this->app['router']->getMiddlewareGroups()['api']);

        $limiter = RateLimiter::limiter('api');
        $this->assertNotNull($limiter);

        $withToken = Request::create('/api/v1/orders', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer secret-token-1']);
        $otherToken = Request::create('/api/v1/orders', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer secret-token-2']);
        $anonymous = Request::create('/api/v1/anything', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.9']);

        /** @var Limit $a */
        [$a, $aCeiling] = $limiter($withToken);
        [$b, $bCeiling] = $limiter($otherToken);
        $c = $limiter($anonymous);

        $this->assertSame(600, $a->maxAttempts);
        // Made-up tokens cannot be rotated for unlimited budget: every token from one address shares a ceiling.
        $this->assertSame(3000, $aCeiling->maxAttempts);
        $this->assertSame($aCeiling->key, $bCeiling->key);
        $this->assertNotSame($a->key, $b->key, 'each token is counted on its own');
        $this->assertStringNotContainsString('secret-token', $a->key, 'the token itself is never used as a cache key');
        $this->assertSame(1200, $c->maxAttempts);
        $this->assertSame('ip:198.51.100.9', $c->key);
    }

    public function test_nginx_sends_browser_protection_headers_and_hides_its_version(): void
    {
        $nginx = file_get_contents(base_path('docker/nginx.conf'));

        foreach (['X-Content-Type-Options "nosniff" always', 'Referrer-Policy', 'Strict-Transport-Security', 'Permissions-Policy', 'server_tokens off', 'client_header_timeout', 'client_body_timeout'] as $directive) {
            $this->assertStringContainsString($directive, $nginx, "nginx.conf should contain {$directive}");
        }
        $this->assertStringNotContainsString('X-Powered-By', $nginx);
    }
}
