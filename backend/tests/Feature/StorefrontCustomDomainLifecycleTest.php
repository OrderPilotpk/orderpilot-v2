<?php

namespace Tests\Feature;

use App\Contracts\StorefrontDomainProviderInterface;
use App\Models\Business;
use App\Models\BusinessStorefrontDomain;
use App\Models\User;
use App\Services\Storefront\MockDomainProvider;
use App\Services\StorefrontDomainProvisioningService;
use App\Services\StorefrontUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontCustomDomainLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private MockDomainProvider $mockProvider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Burger Queen',
            'slug' => 'burger-queen',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'name' => 'Store Owner',
            'email' => 'owner@example.com',
            'password' => bcrypt('secret123'),
            'role' => 'owner',
            'business_id' => $this->business->id,
        ]);

        \App\Models\BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->mockProvider = new MockDomainProvider();
        $this->app->instance(StorefrontDomainProviderInterface::class, $this->mockProvider);
    }

    private function actingAsOwner()
    {
        return $this->actingAs($this->owner)->withHeader('X-Business-Id', (string) $this->business->id);
    }

    protected function tearDown(): void
    {
        StorefrontDomainProvisioningService::$dnsResolver = null;
        parent::tearDown();
    }

    public function test_custom_domain_remains_default_url_until_fully_active(): void
    {
        config(['storefront.base_domain' => 'orderpilot.pk']);
        $resolver = app(StorefrontUrlResolver::class);

        // Before configuration
        $this->assertSame('https://burger-queen.orderpilot.pk', $resolver->baseUrl($this->business));

        // After configuration, status is pending_dns and is_active is false
        $domain = app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');
        $this->assertSame('pending_dns', $domain->status);
        $this->assertFalse($domain->is_active);
        $this->assertFalse($domain->is_verified);
        $this->assertSame('https://burger-queen.orderpilot.pk', $resolver->baseUrl($this->business));
    }

    public function test_cname_alone_does_not_activate_domain_if_cdn_or_cert_is_pending(): void
    {
        $domain = app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        // Simulate DNS CNAME points to correct target
        StorefrontDomainProvisioningService::$dnsResolver = function (string $host) {
            return [
                ['type' => 'CNAME', 'target' => 'storefront.orderpilot.pk', 'host' => $host],
            ];
        };

        // Simulate provider has pending_certificate
        $this->mockProvider->setSimulation(
            status: BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            httpsReady: false,
            certStatus: 'pending_validation',
            deployStatus: 'pending',
            target: 'storefront.orderpilot.pk'
        );

        $response = $this->actingAs($this->owner)
            ->withSession(['business_id' => $this->business->id])
            ->postJson('/api/v1/table-ordering/domain/verify');

        $response->assertOk()
            ->assertJsonPath('data.status', 'pending_certificate')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.is_verified', false)
            ->assertJsonPath('data.diagnostics.dns_matches', true)
            ->assertJsonPath('data.diagnostics.certificate_status', 'pending_validation');

        $this->assertFalse($domain->fresh()->isActive());
    }

    public function test_provider_ready_and_dns_ready_transitions_to_active(): void
    {
        $domain = app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        StorefrontDomainProvisioningService::$dnsResolver = function (string $host) {
            return [
                ['type' => 'CNAME', 'target' => 'storefront.orderpilot.pk', 'host' => $host],
            ];
        };

        $this->mockProvider->setSimulation(
            status: BusinessStorefrontDomain::STATUS_ACTIVE,
            httpsReady: true,
            certStatus: 'issued',
            deployStatus: 'deployed',
            target: 'storefront.orderpilot.pk'
        );

        $response = $this->actingAs($this->owner)
            ->withSession(['business_id' => $this->business->id])
            ->postJson('/api/v1/table-ordering/domain/verify');

        $response->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.is_verified', true)
            ->assertJsonPath('data.canonical_url', 'https://order.burgerqueen.com');

        $this->assertTrue($domain->fresh()->isActive());
    }

    public function test_wrong_cname_diagnostic(): void
    {
        app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        StorefrontDomainProvisioningService::$dnsResolver = function (string $host) {
            return [
                ['type' => 'CNAME', 'target' => 'wrong-target.example.com', 'host' => $host],
            ];
        };

        $response = $this->actingAs($this->owner)
            ->withSession(['business_id' => $this->business->id])
            ->postJson('/api/v1/table-ordering/domain/verify');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'DOMAIN_NOT_VERIFIED')
            ->assertJsonPath('error.details.dns_matches', false)
            ->assertJsonPath('error.details.diagnostic_code', 'WRONG_CNAME_TARGET');
    }

    public function test_missing_cname_diagnostic(): void
    {
        app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        StorefrontDomainProvisioningService::$dnsResolver = function () {
            return [];
        };

        $response = $this->actingAs($this->owner)
            ->withSession(['business_id' => $this->business->id])
            ->postJson('/api/v1/table-ordering/domain/verify');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'DOMAIN_NOT_VERIFIED')
            ->assertJsonPath('error.details.dns_matches', false)
            ->assertJsonPath('error.details.diagnostic_code', 'NO_DNS_RECORDS');
    }

    public function test_conflicting_a_record_diagnostic(): void
    {
        app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        StorefrontDomainProvisioningService::$dnsResolver = function (string $host) {
            return [
                ['type' => 'A', 'ip' => '1.2.3.4', 'host' => $host],
            ];
        };

        $response = $this->actingAs($this->owner)
            ->withSession(['business_id' => $this->business->id])
            ->postJson('/api/v1/table-ordering/domain/verify');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'DOMAIN_NOT_VERIFIED')
            ->assertJsonPath('error.details.diagnostic_code', 'CONFLICTING_DNS_RECORD');
    }

    public function test_cloudflare_proxy_diagnostic(): void
    {
        app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        StorefrontDomainProvisioningService::$dnsResolver = function (string $host) {
            return [
                ['type' => 'A', 'ip' => '104.21.45.67', 'host' => $host],
            ];
        };

        $response = $this->actingAs($this->owner)
            ->withSession(['business_id' => $this->business->id])
            ->postJson('/api/v1/table-ordering/domain/verify');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'DOMAIN_NOT_VERIFIED')
            ->assertJsonPath('error.details.diagnostic_code', 'CLOUDFLARE_PROXY_DETECTED');
    }

    public function test_failed_provider_status(): void
    {
        app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        StorefrontDomainProvisioningService::$dnsResolver = function (string $host) {
            return [
                ['type' => 'CNAME', 'target' => 'storefront.orderpilot.pk', 'host' => $host],
            ];
        };

        $this->mockProvider->setSimulation(
            status: BusinessStorefrontDomain::STATUS_FAILED,
            httpsReady: false,
            certStatus: 'failed',
            deployStatus: 'failed',
            error: 'Certificate validation timed out on CloudFront'
        );

        $response = $this->actingAs($this->owner)
            ->withSession(['business_id' => $this->business->id])
            ->postJson('/api/v1/table-ordering/domain/verify');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'DOMAIN_NOT_VERIFIED')
            ->assertJsonPath('error.details.status', 'failed');
    }

    public function test_staging_custom_domain_configuration_cannot_fall_back_silently_to_production(): void
    {
        $this->app['env'] = 'staging';
        config(['storefront.custom_domain_target' => null]);

        $resolved = StorefrontDomainProvisioningService::resolveConfiguredTarget();
        $this->assertNull($resolved);

        // When custom_domain_target is set explicitly in staging, it resolves properly
        config(['storefront.custom_domain_target' => 'd3gzufv8y5h0h2.cloudfront.net']);
        $resolvedWithTarget = StorefrontDomainProvisioningService::resolveConfiguredTarget();
        $this->assertSame('d3gzufv8y5h0h2.cloudfront.net', $resolvedWithTarget);
    }

    public function test_active_custom_domain_resolves_exactly_its_business_and_not_another(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Pizza Palace',
            'slug' => 'pizza-palace',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => 'active',
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        // Resolves own business
        $this->withHeaders(['X-Storefront-Host' => 'order.burgerqueen.com'])
            ->getJson('/api/v1/storefront/burger-queen/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'burger-queen');

        // Cannot resolve another business
        $this->withHeaders(['X-Storefront-Host' => 'order.burgerqueen.com'])
            ->getJson('/api/v1/storefront/pizza-palace/menu')
            ->assertNotFound();
    }

    public function test_inactive_or_unverified_custom_domain_is_rejected(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'pending.burgerqueen.com',
            'status' => 'pending_dns',
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => true,
        ]);

        $this->withHeaders(['X-Storefront-Host' => 'pending.burgerqueen.com'])
            ->getJson('/api/v1/storefront/burger-queen/menu')
            ->assertNotFound();
    }

    public function test_new_qr_uses_custom_domain_only_after_activation(): void
    {
        $domain = app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        $resolver = app(StorefrontUrlResolver::class);
        $qrUrl = $resolver->tableQrUrl($this->business, '1', 'testtoken123');
        $this->assertStringContainsString('burger-queen.orderpilot.pk', $qrUrl);
        $this->assertStringNotContainsString('order.burgerqueen.com', $qrUrl);

        // Activate
        $domain->update([
            'status' => 'active',
            'is_active' => true,
            'is_verified' => true,
        ]);

        $activeQrUrl = $resolver->tableQrUrl($this->business, '1', 'testtoken123');
        $this->assertStringContainsString('https://order.burgerqueen.com/?table=1', $activeQrUrl);
    }

    public function test_cors_preflight_from_active_verified_custom_storefront_is_allowed(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => 'active',
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $preflight = $this->call('OPTIONS', '/api/v1/storefront/burger-queen/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://order.burgerqueen.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-storefront-host',
        ]);

        $preflight->assertHeader('Access-Control-Allow-Origin', 'https://order.burgerqueen.com');
        $preflight->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    public function test_cors_preflight_from_unverified_or_unknown_domain_is_denied(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'pending.burgerqueen.com',
            'status' => 'pending_dns',
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => true,
        ]);

        $unverifiedPreflight = $this->call('OPTIONS', '/api/v1/storefront/burger-queen/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://pending.burgerqueen.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $unverifiedPreflight->assertHeaderMissing('Access-Control-Allow-Origin');

        $unknownPreflight = $this->call('OPTIONS', '/api/v1/storefront/burger-queen/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://unknown-attacker.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $unknownPreflight->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_unrelated_authenticated_api_cors_is_not_broadened(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => 'active',
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        // Authenticated workspace route
        $preflight = $this->call('OPTIONS', '/api/v1/workspace', [], [], [], [
            'HTTP_ORIGIN' => 'https://order.burgerqueen.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $preflight->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
