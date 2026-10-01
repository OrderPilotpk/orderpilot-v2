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

    public function test_legacy_active_and_verified_row_is_not_automatically_assumed_active_by_boot_hook(): void
    {
        $domain = new BusinessStorefrontDomain();
        $domain->business_id = $this->business->id;
        $domain->hostname = 'legacy.burgerqueen.com';
        $domain->is_active = true;
        $domain->is_verified = true;
        $domain->status = BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING;
        $domain->save();

        // Must NOT be auto-promoted to active by booted saving hook
        $fresh = $domain->fresh();
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING, $fresh->status);
        $this->assertFalse($fresh->isActive());
    }

    public function test_configured_target_domain_provider_does_not_deadlock_and_cannot_fake_activate(): void
    {
        $provider = new \App\Services\Storefront\ConfiguredTargetDomainProvider('d3gzufv8y5h0h2.cloudfront.net');
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'dns_target' => 'd3gzufv8y5h0h2.cloudfront.net',
            'is_active' => false,
            'is_verified' => false,
        ]);

        $inspection = $provider->inspect($domain);
        $this->assertSame('pending_dns', $inspection['status']);
        $this->assertFalse($inspection['https_ready']);

        $verification = $provider->verify($domain);
        $this->assertFalse($verification['https_ready']);
        $this->assertStringContainsString('requires CloudFront SaaS Manager', $verification['error']);
    }

    public function test_cloudfront_provider_creates_distribution_tenant_and_persists_routing_endpoint(): void
    {
        $mockClient = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        // 1. getConnectionGroup returns ConnectionGroup.RoutingEndpoint
        $mockClient->shouldReceive('getConnectionGroup')
            ->once()
            ->with(['Identifier' => 'cg-test-123'])
            ->andReturn([
                'ConnectionGroup' => [
                    'Id' => 'cg-test-123',
                    'RoutingEndpoint' => 'd111222333.cloudfront.net',
                ],
            ]);

        // 2. getDistributionTenantByDomain checks for existing tenant
        $mockClient->shouldReceive('getDistributionTenantByDomain')
            ->once()
            ->with(['Domain' => 'order.burgerqueen.com'])
            ->andThrow(new \Aws\Exception\AwsException(
                'EntityNotFound',
                new \Aws\Command('getDistributionTenantByDomain'),
                ['code' => 'EntityNotFound']
            ));

        // 3. createDistributionTenant creates the distribution tenant
        $mockClient->shouldReceive('createDistributionTenant')
            ->once()
            ->with(\Mockery::on(function ($args) {
                return $args['DistributionId'] === 'E4VIOQFU5KE7F'
                    && $args['ConnectionGroupId'] === 'cg-test-123'
                    && $args['Domains'][0]['Domain'] === 'order.burgerqueen.com'
                    && $args['Enabled'] === true
                    && ($args['ManagedCertificateRequest']['ValidationTokenHost'] ?? '') === 'cloudfront';
            }))
            ->andReturn([
                'DistributionTenant' => [
                    'Id' => 'tenant-real-aws-id-456',
                    'Status' => 'in_progress',
                    'Customizations' => [
                        'Certificate' => [
                            'Arn' => 'arn:aws:cloudfront::123456789012:managed-certificate/mc-123',
                        ],
                    ],
                ],
            ]);

        $cfProvider = new \App\Services\Storefront\CloudFrontSaaSManagerProvider(
            $mockClient,
            'E4VIOQFU5KE7F',
            'cg-test-123'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $cfProvider->provision($domain);

        $this->assertSame('cloudfront_saas_manager', $res['provider']);
        $this->assertSame('d111222333.cloudfront.net', $res['dns_target']);
        $this->assertSame('tenant-real-aws-id-456', $res['provider_resource_id']);
        $this->assertSame('cg-test-123', $res['provider_connection_group_id']);
        $this->assertSame('arn:aws:cloudfront::123456789012:managed-certificate/mc-123', $res['certificate_reference']);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, $res['status']);
    }

    public function test_cloudfront_provider_reuses_existing_tenant_idempotently(): void
    {
        $mockClient = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockClient->shouldReceive('getConnectionGroup')
            ->once()
            ->with(['Identifier' => 'cg-test-123'])
            ->andReturn([
                'ConnectionGroup' => [
                    'RoutingEndpoint' => 'd111222333.cloudfront.net',
                ],
            ]);

        $mockClient->shouldReceive('getDistributionTenantByDomain')
            ->once()
            ->with(['Domain' => 'order.burgerqueen.com'])
            ->andReturn([
                'DistributionTenant' => [
                    'Id' => 'existing-tenant-id-789',
                    'Status' => 'in_progress',
                    'Customizations' => [
                        'Certificate' => [
                            'Arn' => 'arn:aws:cloudfront::123456789012:managed-certificate/mc-789',
                        ],
                    ],
                ],
            ]);

        $cfProvider = new \App\Services\Storefront\CloudFrontSaaSManagerProvider(
            $mockClient,
            'E4VIOQFU5KE7F',
            'cg-test-123'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $cfProvider->provision($domain);
        $this->assertSame('existing-tenant-id-789', $res['provider_resource_id']);
        $this->assertSame('d111222333.cloudfront.net', $res['dns_target']);
    }

    public function test_cloudfront_inspect_maps_pending_managed_certificate(): void
    {
        $mockClient = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockClient->shouldReceive('getDistributionTenant')
            ->once()
            ->with(['Identifier' => 'tenant-123'])
            ->andReturn([
                'DistributionTenant' => [
                    'Id' => 'tenant-123',
                    'Status' => 'in_progress',
                    'Enabled' => true,
                    'Domains' => [
                        ['Domain' => 'order.burgerqueen.com', 'Status' => 'active'],
                    ],
                    'Customizations' => [
                        'Certificate' => [
                            'Arn' => 'arn:aws:cloudfront::123:managed-certificate/mc-123',
                        ],
                    ],
                ],
            ]);

        $mockClient->shouldReceive('getManagedCertificateDetails')
            ->once()
            ->with(['Identifier' => 'arn:aws:cloudfront::123:managed-certificate/mc-123'])
            ->andReturn([
                'ManagedCertificateDetails' => [
                    'CertificateStatus' => 'pending-validation',
                ],
            ]);

        $cfProvider = new \App\Services\Storefront\CloudFrontSaaSManagerProvider(
            $mockClient,
            'E4VIOQFU5KE7F',
            'cg-test-123'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'dns_target' => 'd111.cloudfront.net',
            'provider_resource_id' => 'tenant-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $inspect = $cfProvider->inspect($domain);
        $this->assertSame('pending_certificate', $inspect['status']);
        $this->assertSame('pending-validation', $inspect['certificate_status']);
        $this->assertFalse($inspect['https_ready']);
    }

    public function test_cloudfront_inspect_maps_issued_certificate_and_ready_tenant_to_active(): void
    {
        $mockClient = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockClient->shouldReceive('getDistributionTenant')
            ->once()
            ->with(['Identifier' => 'tenant-123'])
            ->andReturn([
                'DistributionTenant' => [
                    'Id' => 'tenant-123',
                    'Status' => 'deployed',
                    'Enabled' => true,
                    'Domains' => [
                        ['Domain' => 'order.burgerqueen.com', 'Status' => 'active'],
                    ],
                    'Customizations' => [
                        'Certificate' => [
                            'Arn' => 'arn:aws:cloudfront::123:managed-certificate/mc-123',
                        ],
                    ],
                ],
            ]);

        $mockClient->shouldReceive('getManagedCertificateDetails')
            ->once()
            ->with(['Identifier' => 'arn:aws:cloudfront::123:managed-certificate/mc-123'])
            ->andReturn([
                'ManagedCertificateDetails' => [
                    'CertificateStatus' => 'issued',
                ],
            ]);

        $cfProvider = new \App\Services\Storefront\CloudFrontSaaSManagerProvider(
            $mockClient,
            'E4VIOQFU5KE7F',
            'cg-test-123'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'dns_target' => 'd111.cloudfront.net',
            'provider_resource_id' => 'tenant-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $inspect = $cfProvider->inspect($domain);
        $this->assertSame('active', $inspect['status']);
        $this->assertSame('issued', $inspect['certificate_status']);
        $this->assertTrue($inspect['https_ready']);
    }

    public function test_cloudfront_inspect_maps_failed_certificate_to_failed(): void
    {
        $mockClient = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockClient->shouldReceive('getDistributionTenant')
            ->once()
            ->with(['Identifier' => 'tenant-123'])
            ->andReturn([
                'DistributionTenant' => [
                    'Id' => 'tenant-123',
                    'Status' => 'in_progress',
                    'Enabled' => true,
                    'Domains' => [
                        ['Domain' => 'order.burgerqueen.com', 'Status' => 'active'],
                    ],
                    'Customizations' => [
                        'Certificate' => [
                            'Arn' => 'arn:aws:cloudfront::123:managed-certificate/mc-123',
                        ],
                    ],
                ],
            ]);

        $mockClient->shouldReceive('getManagedCertificateDetails')
            ->once()
            ->with(['Identifier' => 'arn:aws:cloudfront::123:managed-certificate/mc-123'])
            ->andReturn([
                'ManagedCertificateDetails' => [
                    'CertificateStatus' => 'validation-timed-out',
                ],
            ]);

        $cfProvider = new \App\Services\Storefront\CloudFrontSaaSManagerProvider(
            $mockClient,
            'E4VIOQFU5KE7F',
            'cg-test-123'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'dns_target' => 'd111.cloudfront.net',
            'provider_resource_id' => 'tenant-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $inspect = $cfProvider->inspect($domain);
        $this->assertSame('failed', $inspect['status']);
        $this->assertSame('validation-timed-out', $inspect['certificate_status']);
        $this->assertFalse($inspect['https_ready']);
        $this->assertNotNull($inspect['error']);
    }

    public function test_normal_storefront_domain_get_is_side_effect_free_and_does_not_call_diagnose(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'dns_target' => 'target.orderpilot.pk',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => true,
        ]);

        // If diagnose() were called, this dnsResolver would be invoked
        $dnsCalled = false;
        StorefrontDomainProvisioningService::$dnsResolver = function () use (&$dnsCalled) {
            $dnsCalled = true;
            return [];
        };

        $response = $this->actingAs($this->owner)
            ->withSession(['business_id' => $this->business->id])
            ->getJson('/api/v1/table-ordering/domain');

        $response->assertOk()
            ->assertJsonPath('data.hostname', 'order.burgerqueen.com')
            ->assertJsonPath('data.status', 'pending_dns')
            ->assertJsonPath('data.diagnostics', null);

        $this->assertFalse($dnsCalled, 'GET /table-ordering/domain must not trigger DNS resolution');
    }

    public function test_custom_cors_origin_and_x_storefront_host_mismatch_is_denied(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => 'active',
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $response = $this->call('GET', '/api/v1/storefront/burger-queen/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://order.burgerqueen.com',
            'HTTP_X_STOREFRONT_HOST' => 'different-host.attacker.com',
        ]);

        $response->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
