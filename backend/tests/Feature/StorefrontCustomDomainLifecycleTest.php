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
        $this->assertStringContainsString('authoritative managed domain provider', $verification['error']);
    }

    public function test_saving_custom_hostname_calls_request_certificate_in_us_east_1_and_persists_arn(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('requestCertificate')
            ->once()
            ->with(\Mockery::on(function ($args) {
                return $args['DomainName'] === 'order.burgerqueen.com'
                    && $args['ValidationMethod'] === 'DNS'
                    && !empty($args['IdempotencyToken']);
            }))
            ->andReturn([
                'CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/test-cert-uuid',
            ]);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/test-cert-uuid'])
            ->andReturn([
                'Certificate' => [
                    'Status' => 'PENDING_VALIDATION',
                    'DomainValidationOptions' => [
                        [
                            'DomainName' => 'order.burgerqueen.com',
                            'ValidationStatus' => 'PENDING_VALIDATION',
                            'ResourceRecord' => [
                                'Type' => 'CNAME',
                                'Name' => '_abc.order.burgerqueen.com.',
                                'Value' => '_xyz.acm-validations.aws.',
                            ],
                        ],
                    ],
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);

        $this->assertSame('standard_cloudfront', $res['provider']);
        $this->assertSame('arn:aws:acm:us-east-1:123456789012:certificate/test-cert-uuid', $res['certificate_reference']);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, $res['status']);
        $this->assertNotNull($res['provider_metadata']['certificate_validation_record']);
        $this->assertSame('_abc.order.burgerqueen.com.', $res['provider_metadata']['certificate_validation_record']['name']);
        $this->assertSame('_xyz.acm-validations.aws.', $res['provider_metadata']['certificate_validation_record']['value']);
    }

    public function test_duplicate_verify_does_not_request_duplicate_certificate(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        // requestCertificate must NOT be called because certificate_reference already exists
        $mockAcm->shouldNotReceive('requestCertificate');

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/existing-cert'])
            ->andReturn([
                'Certificate' => [
                    'Status' => 'PENDING_VALIDATION',
                    'DomainValidationOptions' => [
                        [
                            'DomainName' => 'order.burgerqueen.com',
                            'ValidationStatus' => 'PENDING_VALIDATION',
                            'ResourceRecord' => [
                                'Type' => 'CNAME',
                                'Name' => '_abc.order.burgerqueen.com.',
                                'Value' => '_xyz.acm-validations.aws.',
                            ],
                        ],
                    ],
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/existing-cert',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, $res['status']);
    }

    public function test_distribution_is_not_created_before_certificate_is_issued(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'PENDING_VALIDATION',
                ],
            ]);

        // createDistribution must NOT be called
        $mockCf->shouldNotReceive('createDistribution');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, $res['status']);
        $this->assertNull($res['dns_target']);
    }

    public function test_failed_or_timed_out_certificate_maps_to_failed(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'VALIDATION_TIMED_OUT',
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);
        $this->assertSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
        $this->assertSame('failed', $res['certificate_status']);
    }

    public function test_issued_certificate_creates_dedicated_distribution_from_template(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'ISSUED',
                ],
            ]);

        // listDistributions checks for existing distribution (none found)
        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => false,
                    'Items' => [],
                ],
            ]);

        // Template GetDistributionConfig
        $mockCf->shouldReceive('getDistributionConfig')
            ->once()
            ->with(['Id' => 'E4VIOQFU5KE7F'])
            ->andReturn([
                'DistributionConfig' => [
                    'CallerReference' => 'template-ref',
                    'Aliases' => [
                        'Quantity' => 1,
                        'Items' => ['shared.orderpilot.pk'],
                    ],
                    'Origins' => [
                        'Quantity' => 1,
                        'Items' => [['Id' => 'S3-origin', 'DomainName' => 'orderpilot-webui.s3.amazonaws.com']],
                    ],
                    'DefaultCacheBehavior' => [
                        'TargetOriginId' => 'S3-origin',
                        'ViewerProtocolPolicy' => 'redirect-to-https',
                    ],
                    'ViewerCertificate' => [
                        'ACMCertificateArn' => 'arn:aws:acm:shared-template-cert',
                        'MinimumProtocolVersion' => 'TLSv1.2_2021',
                    ],
                ],
            ]);

        // CreateDistribution receives whitelisted config with custom alias and custom cert
        $mockCf->shouldNotReceive('createDistribution');

        $mockCf->shouldReceive('createDistributionWithTags')
            ->once()
            ->with(\Mockery::on(function ($args) {
                $payload = $args['DistributionConfigWithTags'] ?? [];
                $config = $payload['DistributionConfig'] ?? [];
                $tagItems = $payload['Tags']['Items'] ?? [];
                $tags = [];
                foreach ($tagItems as $t) {
                    $tags[$t['Key']] = $t['Value'];
                }

                return $config['Aliases']['Items'] === ['order.burgerqueen.com']
                    && $config['ViewerCertificate']['ACMCertificateArn'] === 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'
                    && $config['ViewerCertificate']['SSLSupportMethod'] === 'sni-only'
                    && $config['ViewerCertificate']['CloudFrontDefaultCertificate'] === false
                    && $config['Enabled'] === true
                    && $config['Origins']['Items'][0]['Id'] === 'S3-origin'
                    && $tags['ManagedBy'] === 'OrderPilot'
                    && $tags['Purpose'] === 'StorefrontCustomDomain'
                    && $tags['Environment'] === 'testing'
                    && $tags['Hostname'] === 'order.burgerqueen.com';
            }))
            ->andReturn([
                'Distribution' => [
                    'Id' => 'EDIST123456',
                    'DomainName' => 'd987654321.cloudfront.net',
                    'Status' => 'InProgress',
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);
        $this->assertSame('EDIST123456', $res['provider_resource_id']);
        $this->assertSame('d987654321.cloudfront.net', $res['dns_target']);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT, $res['status']);
        $this->assertSame('issued', $res['certificate_status']);
    }

    public function test_deployed_distribution_with_exact_alias_and_cert_inspects_active(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'ISSUED',
                ],
            ]);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => 'EDIST123456',
            'dns_target' => 'd987654321.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'EDIST123456'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'EDIST123456',
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/EDIST123456',
                    'DomainName' => 'd987654321.cloudfront.net',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Enabled' => true,
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                        'Aliases' => [
                            'Quantity' => 1,
                            'Items' => ['order.burgerqueen.com'],
                        ],
                        'ViewerCertificate' => [
                            'ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
                        ],
                    ],
                ],
            ]);

        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/EDIST123456'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $res = $provider->inspect($domain);
        $this->assertSame(BusinessStorefrontDomain::STATUS_ACTIVE, $res['status']);
        $this->assertSame('deployed', $res['deployment_status']);
        $this->assertTrue($res['https_ready']);
    }

    public function test_distribution_alias_mismatch_fails_closed(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'ISSUED',
                ],
            ]);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'EDIST123456'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'EDIST123456',
                    'DomainName' => 'd987654321.cloudfront.net',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Enabled' => true,
                        'Aliases' => [
                            'Quantity' => 1,
                            'Items' => ['different.attacker.com'], // Mismatch!
                        ],
                        'ViewerCertificate' => [
                            'ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
                        ],
                    ],
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => 'EDIST123456',
            'dns_target' => 'd987654321.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->inspect($domain);
        $this->assertSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
        $this->assertStringContainsString('alias mismatch', $res['error']);
    }

    public function test_cleanup_job_disables_waits_deploys_and_deletes(): void
    {
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => 'EDIST123456',
            'dns_target' => 'd987654321.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        // Phase 1: Distribution is enabled. UpdateDistribution disables it.
        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'EDIST123456'])
            ->andReturn([
                'Distribution' => [
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/EDIST123456',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                    ],
                ],
            ]);

        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/EDIST123456'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        $mockCf->shouldReceive('getDistributionConfig')
            ->once()
            ->with(['Id' => 'EDIST123456'])
            ->andReturn([
                'ETag' => 'ETAG1',
                'DistributionConfig' => [
                    'Enabled' => true,
                ],
            ]);

        $mockCf->shouldReceive('updateDistribution')
            ->once()
            ->with(\Mockery::on(function ($args) {
                return $args['Id'] === 'EDIST123456'
                    && $args['IfMatch'] === 'ETAG1'
                    && $args['DistributionConfig']['Enabled'] === false;
            }));

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);
        $job->handle();

        $domain->refresh();
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION, $domain->status);
        $this->assertSame('disabling', $domain->deployment_status);

        // Phase 2: Distribution is disabled and Deployed! Deletes distribution then certificate.
        $mockCf2 = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm2 = \Mockery::mock(\Aws\Acm\AcmClient::class);

        $mockCf2->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'EDIST123456'])
            ->andReturn([
                'Distribution' => [
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/EDIST123456',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                    ],
                ],
            ]);

        $mockCf2->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/EDIST123456'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        $mockCf2->shouldReceive('getDistributionConfig')
            ->once()
            ->with(['Id' => 'EDIST123456'])
            ->andReturn([
                'ETag' => 'ETAG2',
                'DistributionConfig' => [
                    'Enabled' => false,
                ],
            ]);

        $mockCf2->shouldReceive('getDistributionConfig')
            ->once()
            ->with(['Id' => 'EDIST123456'])
            ->andReturn([
                'ETag' => 'ETAG_LATEST',
            ]);

        $mockCf2->shouldReceive('deleteDistribution')
            ->once()
            ->with([
                'Id' => 'EDIST123456',
                'IfMatch' => 'ETAG_LATEST',
            ]);

        $mockAcm2->shouldReceive('describeCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'])
            ->andReturn([
                'Certificate' => [
                    'InUseBy' => [],
                ],
            ]);

        $mockAcm2->shouldReceive('listTagsForCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'])
            ->andReturn([
                'Tags' => [
                    ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                    ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                    ['Key' => 'Environment', 'Value' => 'testing'],
                    ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                    ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                    ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                ],
            ]);

        $mockAcm2->shouldReceive('deleteCertificate')
            ->once()
            ->with([
                'CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            ]);

        $job2 = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf2, $mockAcm2);
        $job2->handle();

        // Row is deleted after complete cleanup!
        $this->assertNull(BusinessStorefrontDomain::find($domain->id));
    }

    public function test_deactivate_dispatches_cleanup_job_with_exact_string_uuid(): void
    {
        \Illuminate\Support\Facades\Bus::fake();

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => 'EDIST123456',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
        ]);

        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $provider->deactivate($domain);

        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\CleanupStorefrontCustomDomainInfrastructure::class, function ($job) use ($domain) {
            return $job->domainId === (string) $domain->id && is_string($job->domainId);
        });
    }

    public function test_legacy_migration_transitions_active_verified_to_pending_revalidation(): void
    {
        $legacyActive = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'legacy-active.restaurant.com',
            'is_active' => true,
            'is_verified' => true,
            'status' => 'pending_provisioning',
        ]);

        $legacyInactive = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'legacy-inactive.restaurant.com',
            'is_active' => false,
            'is_verified' => false,
            'status' => 'pending_provisioning',
        ]);

        // Execute the exact 2-step backfill logic from migration
        \Illuminate\Support\Facades\DB::table('business_storefront_domains')
            ->where(function ($query) {
                $query->where('is_active', false)
                    ->orWhere('is_verified', false);
            })
            ->update([
                'status' => 'pending_dns',
                'is_active' => false,
                'is_verified' => false,
                'domain_ownership_status' => 'pending',
                'certificate_status' => 'pending',
                'deployment_status' => 'pending',
            ]);

        \Illuminate\Support\Facades\DB::table('business_storefront_domains')
            ->where('is_active', true)
            ->where('is_verified', true)
            ->update([
                'status' => 'pending_revalidation',
                'is_active' => false,
                'is_verified' => false,
                'domain_ownership_status' => 'pending',
                'certificate_status' => 'pending',
                'deployment_status' => 'pending',
            ]);

        $legacyActive->refresh();
        $legacyInactive->refresh();

        $this->assertSame('pending_revalidation', $legacyActive->status);
        $this->assertFalse((bool) $legacyActive->is_active);
        $this->assertFalse((bool) $legacyActive->is_verified);

        $this->assertSame('pending_dns', $legacyInactive->status);
        $this->assertFalse((bool) $legacyInactive->is_active);
        $this->assertFalse((bool) $legacyInactive->is_verified);
    }

    public function test_hostname_released_only_after_cleanup_completes(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $businessB = Business::create([
            'name' => 'Burger King',
            'slug' => 'burger-king',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        // Business A has custom domain
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'menu.sharedbrand.com',
            'provider' => 'standard_cloudfront',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $service = app(StorefrontDomainProvisioningService::class);

        // Removal starts for Business A
        $service->deactivate($domain);
        $domain->refresh();
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION, $domain->status);

        // Business B tries to claim the hostname while cleanup is in progress -> fails
        try {
            $service->provision($businessB, 'menu.sharedbrand.com');
            $this->fail('Expected DOMAIN_ALREADY_IN_USE while cleanup was pending');
        } catch (\RuntimeException $e) {
            $this->assertSame('DOMAIN_ALREADY_IN_USE', $e->getMessage());
        }

        // Now cleanup completes successfully
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);
        $job->handle();

        // Row is deleted
        $this->assertNull(BusinessStorefrontDomain::find($domain->id));

        // Business B can now successfully configure the hostname
        $domainB = $service->provision($businessB, 'menu.sharedbrand.com');
        $this->assertSame($businessB->id, $domainB->business_id);
        $this->assertSame('menu.sharedbrand.com', $domainB->hostname);
    }

    public function test_cleanup_retries_idempotently_if_distribution_already_deleted(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => 'EDIST123456',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        // Distribution is already deleted in AWS (crash/retry case A)
        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->andThrow(new \Aws\Exception\AwsException('Distribution not found', new \Aws\Command('getDistribution'), ['code' => 'NoSuchDistribution']));

        // Should proceed to certificate cleanup
        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['InUseBy' => []]]);

        $mockAcm->shouldReceive('listTagsForCertificate')
            ->once()
            ->andReturn([
                'Tags' => [
                    ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                    ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                    ['Key' => 'Environment', 'Value' => 'testing'],
                    ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                    ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                    ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                ],
            ]);

        $mockAcm->shouldReceive('deleteCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123']);

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);
        $job->handle();

        $this->assertNull(BusinessStorefrontDomain::find($domain->id));
    }

    public function test_cleanup_retries_idempotently_if_certificate_already_deleted(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        // Certificate already deleted in AWS (crash/retry case B)
        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andThrow(new \Aws\Exception\AwsException('Cert not found', new \Aws\Command('describeCertificate'), ['code' => 'ResourceNotFoundException']));

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);
        $job->handle();

        $this->assertNull(BusinessStorefrontDomain::find($domain->id));
    }

    public function test_cleanup_fails_closed_if_certificate_tags_mismatch(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['InUseBy' => []]]);

        // Tags belong to a different business/hostname
        $mockAcm->shouldReceive('listTagsForCertificate')
            ->once()
            ->andReturn([
                'Tags' => [
                    ['Key' => 'ManagedBy', 'Value' => 'OtherEntity'],
                ],
            ]);

        $mockAcm->shouldNotReceive('deleteCertificate');

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);

        try {
            $job->handle();
            $this->fail('Expected CERTIFICATE_OWNERSHIP_MISMATCH');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('CERTIFICATE_OWNERSHIP_MISMATCH', $e->getMessage());
        }

        $domain->refresh();
        $this->assertNotNull(BusinessStorefrontDomain::find($domain->id));
        $this->assertStringContainsString('CERTIFICATE_OWNERSHIP_MISMATCH', $domain->last_error);
    }

    public function test_cleanup_waits_if_certificate_still_in_use(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        // Still in use
        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['InUseBy' => ['arn:aws:cloudfront::123:distribution/ABC']]]);

        $mockAcm->shouldNotReceive('deleteCertificate');

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);
        $job->handle();

        $domain->refresh();
        $this->assertNotNull(BusinessStorefrontDomain::find($domain->id));
        $this->assertStringContainsString('Certificate is still in use', $domain->last_error);
    }

    public function test_distribution_recovery_recovers_existing_matching_distribution(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['Status' => 'ISSUED']]);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => false,
                    'Items' => [
                        [
                            'Id' => 'RECOVERED_ID_1',
                            'DomainName' => 'd_recovered.cloudfront.net',
                            'Status' => 'Deployed',
                            'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        ],
                    ],
                ],
            ]);

        // getDistribution confirms candidate
        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'RECOVERED_ID_1'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'RECOVERED_ID_1',
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/RECOVERED_ID_1',
                    'DomainName' => 'd_recovered.cloudfront.net',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                    ],
                ],
            ]);

        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/RECOVERED_ID_1'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        // createDistribution must NOT be called
        $mockCf->shouldNotReceive('createDistribution');
        $mockCf->shouldNotReceive('createDistributionWithTags');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $res = $provider->provision($domain);
        $this->assertSame('RECOVERED_ID_1', $res['provider_resource_id']);
        $this->assertSame('d_recovered.cloudfront.net', $res['dns_target']);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DNS, $res['status']);
    }

    public function test_distribution_recovery_paginates_and_finds_distribution(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['Status' => 'ISSUED']]);

        // Page 1: Truncated
        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->with(['MaxItems' => '100'])
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => true,
                    'NextMarker' => 'MARKER_PAGE_2',
                    'Items' => [
                        [
                            'Id' => 'OTHER_DIST',
                            'Aliases' => ['Items' => ['other.restaurant.com']],
                        ],
                    ],
                ],
            ]);

        // Page 2: Contains target
        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->with(['MaxItems' => '100', 'Marker' => 'MARKER_PAGE_2'])
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => false,
                    'Items' => [
                        [
                            'Id' => 'RECOVERED_ID_PAGE_2',
                            'DomainName' => 'd_page2.cloudfront.net',
                            'Status' => 'InProgress',
                            'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        ],
                    ],
                ],
            ]);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'RECOVERED_ID_PAGE_2'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'RECOVERED_ID_PAGE_2',
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/RECOVERED_ID_PAGE_2',
                    'DomainName' => 'd_page2.cloudfront.net',
                    'Status' => 'InProgress',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                    ],
                ],
            ]);

        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/RECOVERED_ID_PAGE_2'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        $mockCf->shouldNotReceive('createDistribution');
        $mockCf->shouldNotReceive('createDistributionWithTags');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $res = $provider->provision($domain);
        $this->assertSame('RECOVERED_ID_PAGE_2', $res['provider_resource_id']);
    }

    public function test_conflicting_distribution_fails_closed_with_domain_alias_conflict(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['Status' => 'ISSUED']]);

        // listDistributions finds candidate with conflicting cert/comment
        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => false,
                    'Items' => [
                        [
                            'Id' => 'CONFLICT_ID',
                            'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        ],
                    ],
                ],
            ]);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'CONFLICT_ID'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'CONFLICT_ID',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:999999999999:certificate/other-cert'],
                        'Comment' => 'Another Customer App',
                    ],
                ],
            ]);

        $mockCf->shouldNotReceive('createDistribution');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);
        $this->assertSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
        $this->assertStringContainsString('DOMAIN_ALIAS_CONFLICT', $res['error']);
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

    public function test_case_a_persisted_standard_cloudfront_provider_uses_cleanup_path_when_config_is_configured_target(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config(['storefront.provider' => 'configured_target']);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => 'EDIST123456',
            'dns_target' => 'd987654321.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $service = app(StorefrontDomainProvisioningService::class);
        $service->deactivate($domain);

        // Row MUST NOT simply be deleted (which ConfiguredTargetDomainProvider does)
        $domain->refresh();
        $this->assertNotNull(BusinessStorefrontDomain::find($domain->id));
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION, $domain->status);
        $this->assertFalse($domain->is_active);

        // MUST invoke StandardCloudFrontDomainProvider cleanup path (dispatching cleanup job)
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\CleanupStorefrontCustomDomainInfrastructure::class, function ($job) use ($domain) {
            return $job->domainId === (string) $domain->id;
        });
    }

    public function test_case_b_persisted_configured_target_uses_configured_target_provider_when_config_is_standard_cloudfront(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config(['storefront.provider' => 'standard_cloudfront']);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'configured_target',
            'dns_target' => 'storefront.orderpilot.pk',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $service = app(StorefrontDomainProvisioningService::class);
        $service->deactivate($domain);

        // ConfiguredTargetDomainProvider deactivates by deleting the DB row immediately
        $this->assertNull(BusinessStorefrontDomain::find($domain->id));

        // Must NOT dispatch standard_cloudfront cleanup job
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\CleanupStorefrontCustomDomainInfrastructure::class);
    }

    public function test_case_c_unknown_persisted_provider_verify_fails_closed(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'unknown_provider',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $service = app(StorefrontDomainProvisioningService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('UNSUPPORTED_STOREFRONT_DOMAIN_PROVIDER');
        $service->verify($domain);
    }

    public function test_case_c_unknown_persisted_provider_deactivate_fails_closed(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'unsupported_vendor',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $service = app(StorefrontDomainProvisioningService::class);

        try {
            $service->deactivate($domain);
            $this->fail('Expected UNSUPPORTED_STOREFRONT_DOMAIN_PROVIDER exception was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('UNSUPPORTED_STOREFRONT_DOMAIN_PROVIDER', $e->getMessage());
        }

        // Regression assertion: must not silently change is_primary/is_active/status beforehand
        $domain->refresh();
        $this->assertTrue($domain->is_active);
        $this->assertTrue($domain->is_verified);
        $this->assertTrue($domain->is_primary);
        $this->assertSame(BusinessStorefrontDomain::STATUS_ACTIVE, $domain->status);
    }

    public function test_cleanup_job_fails_closed_if_domain_provider_is_not_standard_cloudfront(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'configured_target',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        // Neither client should be called
        $mockCf->shouldNotReceive('getDistribution');
        $mockCf->shouldNotReceive('updateDistribution');
        $mockCf->shouldNotReceive('deleteDistribution');
        $mockAcm->shouldNotReceive('deleteCertificate');

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('INVALID_PROVIDER_FOR_CLEANUP');
        $job->handle();
    }

    public function test_legacy_pending_revalidation_verify_starts_provisioning_and_progresses_to_pending_certificate(): void
    {
        config(['storefront.provider' => 'standard_cloudfront']);
        config(['storefront.standard_cloudfront.template_distribution_id' => 'E4VIOQFU5KE7F']);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => null,
            'certificate_reference' => null,
            'provider_resource_id' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_REVALIDATION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('requestCertificate')
            ->once()
            ->with(\Mockery::on(function ($args) {
                return $args['DomainName'] === 'order.burgerqueen.com' && $args['ValidationMethod'] === 'DNS';
            }))
            ->andReturn([
                'CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/legacy-cert-123',
            ]);

        $mockAcm->shouldReceive('describeCertificate')
            ->atLeast()->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/legacy-cert-123'])
            ->andReturn([
                'Certificate' => [
                    'Status' => 'PENDING_VALIDATION',
                    'DomainValidationOptions' => [
                        [
                            'DomainName' => 'order.burgerqueen.com',
                            'ValidationStatus' => 'PENDING_VALIDATION',
                            'ResourceRecord' => [
                                'Name' => '_cname.order.burgerqueen.com.',
                                'Type' => 'CNAME',
                                'Value' => '_acm.aws.',
                            ],
                        ],
                    ],
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );
        $this->app->instance(\App\Services\Storefront\StandardCloudFrontDomainProvider::class, $provider);

        $service = app(StorefrontDomainProvisioningService::class);
        $res = $service->verify($domain);

        $domain->refresh();
        $this->assertSame('standard_cloudfront', $domain->provider);
        $this->assertSame('arn:aws:acm:us-east-1:123456789012:certificate/legacy-cert-123', $domain->certificate_reference);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, $domain->status);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, $res['status']);
    }

    public function test_list_distributions_failure_fails_closed_and_does_not_call_create_distribution(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'ISSUED',
                ],
            ]);

        // listDistributions throws an AWS error (e.g. IAM, throttling, or 500)
        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andThrow(new \Aws\Exception\AwsException(
                'AccessDenied: User is not authorized to perform: cloudfront:ListDistributions',
                new \Aws\Command('listDistributions')
            ));

        // createDistribution MUST NOT be called!
        $mockCf->shouldNotReceive('createDistribution');
        $mockCf->shouldNotReceive('getDistributionConfig');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);

        $this->assertSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
        $this->assertStringContainsString('CLOUDFRONT_LIST_FAILED', $res['error']);
    }

    public function test_template_delivery_identity_matching_template_is_valid(): void
    {
        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider();

        $templateConfig = [
            'Origins' => [
                'Quantity' => 1,
                'Items' => [
                    [
                        'Id' => 'orderpilot-webui-s3',
                        'DomainName' => 'orderpilot-webui-prod.s3.us-east-1.amazonaws.com',
                        'OriginAccessControlId' => 'E123456789OAC',
                    ],
                ],
            ],
            'DefaultCacheBehavior' => [
                'TargetOriginId' => 'orderpilot-webui-s3',
                'CachePolicyId' => '658327ea-f89d-4fab-a63d-7e88639e58f6',
                'OriginRequestPolicyId' => '88a5eaf4-2fd4-4709-b370-b4c650ea3fcf',
                'ResponseHeadersPolicyId' => 'eaab4381-ed33-4a86-88ca-d955846393d3',
            ],
        ];

        $candidateConfig = [
            'Origins' => [
                'Quantity' => 1,
                'Items' => [
                    [
                        'Id' => 'orderpilot-webui-s3',
                        'DomainName' => 'orderpilot-webui-prod.s3.us-east-1.amazonaws.com',
                        'OriginAccessControlId' => 'E123456789OAC',
                    ],
                ],
            ],
            'DefaultCacheBehavior' => [
                'TargetOriginId' => 'orderpilot-webui-s3',
                'CachePolicyId' => '658327ea-f89d-4fab-a63d-7e88639e58f6',
                'OriginRequestPolicyId' => '88a5eaf4-2fd4-4709-b370-b4c650ea3fcf',
                'ResponseHeadersPolicyId' => 'eaab4381-ed33-4a86-88ca-d955846393d3',
            ],
        ];

        $res = $provider->validateTemplateWebUiIdentity($candidateConfig, $templateConfig);
        $this->assertTrue($res['valid']);
    }

    public function test_template_delivery_identity_wrong_s3_origin_fails(): void
    {
        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider();

        $templateConfig = [
            'Origins' => [
                'Quantity' => 1,
                'Items' => [
                    [
                        'Id' => 'orderpilot-webui-s3',
                        'DomainName' => 'orderpilot-webui-prod.s3.us-east-1.amazonaws.com',
                        'OriginAccessControlId' => 'E123456789OAC',
                    ],
                ],
            ],
            'DefaultCacheBehavior' => [
                'TargetOriginId' => 'orderpilot-webui-s3',
            ],
        ];

        $candidateConfig = [
            'Origins' => [
                'Quantity' => 1,
                'Items' => [
                    [
                        'Id' => 'orderpilot-webui-s3',
                        'DomainName' => 'attacker-malicious-bucket.s3.us-east-1.amazonaws.com',
                        'OriginAccessControlId' => 'E123456789OAC',
                    ],
                ],
            ],
            'DefaultCacheBehavior' => [
                'TargetOriginId' => 'orderpilot-webui-s3',
            ],
        ];

        $res = $provider->validateTemplateWebUiIdentity($candidateConfig, $templateConfig);
        $this->assertFalse($res['valid']);
        $this->assertStringContainsString('Origin DomainName mismatch', $res['error']);
    }

    public function test_template_delivery_identity_wrong_oac_fails(): void
    {
        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider();

        $templateConfig = [
            'Origins' => [
                'Quantity' => 1,
                'Items' => [
                    [
                        'Id' => 'orderpilot-webui-s3',
                        'DomainName' => 'orderpilot-webui-prod.s3.us-east-1.amazonaws.com',
                        'OriginAccessControlId' => 'E123456789OAC',
                    ],
                ],
            ],
            'DefaultCacheBehavior' => [
                'TargetOriginId' => 'orderpilot-webui-s3',
            ],
        ];

        $candidateConfig = [
            'Origins' => [
                'Quantity' => 1,
                'Items' => [
                    [
                        'Id' => 'orderpilot-webui-s3',
                        'DomainName' => 'orderpilot-webui-prod.s3.us-east-1.amazonaws.com',
                        'OriginAccessControlId' => 'WRONG_OAC_ID',
                    ],
                ],
            ],
            'DefaultCacheBehavior' => [
                'TargetOriginId' => 'orderpilot-webui-s3',
            ],
        ];

        $res = $provider->validateTemplateWebUiIdentity($candidateConfig, $templateConfig);
        $this->assertFalse($res['valid']);
        $this->assertStringContainsString('OriginAccessControlId mismatch', $res['error']);
    }

    public function test_template_delivery_identity_wrong_target_origin_fails(): void
    {
        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider();

        $templateConfig = [
            'Origins' => [
                'Quantity' => 1,
                'Items' => [
                    [
                        'Id' => 'orderpilot-webui-s3',
                        'DomainName' => 'orderpilot-webui-prod.s3.us-east-1.amazonaws.com',
                        'OriginAccessControlId' => 'E123456789OAC',
                    ],
                ],
            ],
            'DefaultCacheBehavior' => [
                'TargetOriginId' => 'orderpilot-webui-s3',
            ],
        ];

        $candidateConfig = [
            'Origins' => [
                'Quantity' => 1,
                'Items' => [
                    [
                        'Id' => 'orderpilot-webui-s3',
                        'DomainName' => 'orderpilot-webui-prod.s3.us-east-1.amazonaws.com',
                        'OriginAccessControlId' => 'E123456789OAC',
                    ],
                ],
            ],
            'DefaultCacheBehavior' => [
                'TargetOriginId' => 'unexpected-target-origin',
            ],
        ];

        $res = $provider->validateTemplateWebUiIdentity($candidateConfig, $templateConfig);
        $this->assertFalse($res['valid']);
        $this->assertStringContainsString('DefaultCacheBehavior TargetOriginId mismatch', $res['error']);
    }

    public function test_template_with_older_tls_does_not_downgrade_restaurant_distribution(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'ISSUED',
                ],
            ]);

        // listDistributions returns empty (clean scan)
        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn(['DistributionList' => ['Items' => []]]);

        // Template has an older, weaker TLS version (e.g. TLSv1.1_2016)
        $mockCf->shouldReceive('getDistributionConfig')
            ->once()
            ->with(['Id' => 'E4VIOQFU5KE7F'])
            ->andReturn([
                'DistributionConfig' => [
                    'DefaultRootObject' => 'index.html',
                    'Origins' => ['Quantity' => 1, 'Items' => []],
                    'DefaultCacheBehavior' => ['TargetOriginId' => 's3'],
                    'ViewerCertificate' => [
                        'MinimumProtocolVersion' => 'TLSv1.1_2016',
                    ],
                ],
            ]);

        // createDistributionWithTags MUST enforce TLSv1.2_2021 regardless of what template contains!
        $mockCf->shouldNotReceive('createDistribution');

        $mockCf->shouldReceive('createDistributionWithTags')
            ->once()
            ->with(\Mockery::on(function ($args) {
                $viewerCert = $args['DistributionConfigWithTags']['DistributionConfig']['ViewerCertificate'] ?? [];
                return $viewerCert['MinimumProtocolVersion'] === 'TLSv1.2_2021';
            }))
            ->andReturn([
                'Distribution' => [
                    'Id' => 'ENEW123456',
                    'DomainName' => 'd123456789.cloudfront.net',
                    'Status' => 'InProgress',
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);
        $this->assertSame('ENEW123456', $res['provider_resource_id']);
    }

    public function test_re_promoting_active_alias_does_not_provision_aws_and_preserves_resources(): void
    {
        $domainA = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'primary.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'provider_resource_id' => 'EDIST111',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123:cert/111',
            'dns_target' => 'd111.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $domainB = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'alias.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'provider_resource_id' => 'EDIST222',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123:cert/222',
            'dns_target' => 'd222.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => false,
        ]);

        // When alias is re-provisioned, it should simply be re-promoted to primary without any AWS provisioning
        $promoted = app(StorefrontDomainProvisioningService::class)->provision($this->business, 'alias.burgerqueen.com');

        $domainA->refresh();
        $domainB->refresh();

        $this->assertFalse($domainA->is_primary);
        $this->assertTrue($domainB->is_primary);
        $this->assertTrue($promoted->is_primary);
        $this->assertSame('alias.burgerqueen.com', $promoted->hostname);
        $this->assertSame('standard_cloudfront', $promoted->provider);
        $this->assertSame('EDIST222', $promoted->provider_resource_id);
        $this->assertSame('arn:aws:acm:us-east-1:123:cert/222', $promoted->certificate_reference);
        $this->assertSame('d222.cloudfront.net', $promoted->dns_target);
        $this->assertSame(BusinessStorefrontDomain::STATUS_ACTIVE, $promoted->status);
        $this->assertTrue($promoted->is_active);
        $this->assertTrue($promoted->is_verified);
    }

    public function test_cleanup_in_progress_rejects_reconnect_with_domain_cleanup_in_progress(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'provider_resource_id' => 'EDIST123',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123:cert/123',
            'dns_target' => 'd123.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => false,
        ]);

        $service = app(StorefrontDomainProvisioningService::class);

        // 1. Throws DOMAIN_CLEANUP_IN_PROGRESS for pending_deactivation
        try {
            $service->provision($this->business, 'order.burgerqueen.com');
            $this->fail('Expected DOMAIN_CLEANUP_IN_PROGRESS exception was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('DOMAIN_CLEANUP_IN_PROGRESS', $e->getMessage());
        }

        // Verify row unchanged
        $domain->refresh();
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION, $domain->status);
        $this->assertSame('standard_cloudfront', $domain->provider);
        $this->assertSame('EDIST123', $domain->provider_resource_id);
        $this->assertSame('arn:aws:acm:us-east-1:123:cert/123', $domain->certificate_reference);
        $this->assertFalse($domain->is_active);

        // 2. Throws DOMAIN_CLEANUP_IN_PROGRESS for pending_deletion
        $domain->update(['status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION]);

        try {
            $service->provision($this->business, 'order.burgerqueen.com');
            $this->fail('Expected DOMAIN_CLEANUP_IN_PROGRESS exception was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('DOMAIN_CLEANUP_IN_PROGRESS', $e->getMessage());
        }

        $domain->refresh();
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DELETION, $domain->status);
        $this->assertSame('standard_cloudfront', $domain->provider);
        $this->assertSame('EDIST123', $domain->provider_resource_id);
    }

    public function test_pending_same_domain_save_preserves_persisted_standard_cloudfront_provider(): void
    {
        // Global config is configured_target
        config(['storefront.provider' => 'configured_target']);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-pending',
            'provider_resource_id' => null,
            'dns_target' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => true,
        ]);

        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'PENDING_VALIDATION',
                ],
            ]);
        // requestCertificate MUST NOT be called because certificate_reference already exists
        $mockAcm->shouldNotReceive('requestCertificate');

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockCf->shouldNotReceive('createDistribution');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );
        $this->app->instance(\App\Services\Storefront\StandardCloudFrontDomainProvider::class, $provider);

        $saved = app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        $this->assertSame('standard_cloudfront', $saved->provider);
        $this->assertSame('arn:aws:acm:us-east-1:123456789012:certificate/cert-pending', $saved->certificate_reference);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, $saved->status);
        $this->assertNull($saved->dns_target);
    }

    public function test_pending_same_domain_save_preserves_persisted_configured_target_provider(): void
    {
        // Global config is standard_cloudfront
        config([
            'storefront.provider' => 'standard_cloudfront',
            'storefront.custom_domain_target' => 'cname.orderpilot.pk',
        ]);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'configured_target',
            'dns_target' => 'cname.orderpilot.pk',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => true,
        ]);

        $saved = app(StorefrontDomainProvisioningService::class)->provision($this->business, 'order.burgerqueen.com');

        $this->assertSame('configured_target', $saved->provider);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DNS, $saved->status);
        $this->assertSame('cname.orderpilot.pk', $saved->dns_target);
    }

    public function test_legacy_domain_with_null_provider_adopts_and_persists_configured_provider(): void
    {
        config(['storefront.provider' => 'configured_target']);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'legacy.burgerqueen.com',
            'provider' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => true,
        ]);

        $saved = app(StorefrontDomainProvisioningService::class)->provision($this->business, 'legacy.burgerqueen.com');

        $this->assertSame('configured_target', $saved->provider);
        $domain->refresh();
        $this->assertSame('configured_target', $domain->provider);
    }

    public function test_standard_cloudfront_fails_fast_when_template_distribution_id_missing(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockAcm->shouldNotReceive('requestCertificate');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            null,
            $mockAcm,
            '', // missing template ID
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);

        $this->assertSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
        $this->assertStringContainsString('STOREFRONT_CLOUDFRONT_TEMPLATE_DISTRIBUTION_ID must be configured', $res['error']);
    }

    public function test_standard_cloudfront_fails_closed_when_acm_region_is_not_us_east_1(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockAcm->shouldNotReceive('requestCertificate');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            null,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'ap-south-1' // invalid region for CloudFront viewer certificate
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);

        $this->assertSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
        $this->assertStringContainsString('INVALID_ACM_REGION', $res['error']);
        $this->assertStringContainsString('us-east-1', $res['error']);
    }

    public function test_create_distribution_does_not_inherit_template_web_acl(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn([
                'Certificate' => [
                    'Status' => 'ISSUED',
                ],
            ]);

        // listDistributions returns empty (clean scan)
        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn(['DistributionList' => ['Items' => []]]);

        // Template distribution config contains a flat-rate plan WAF Web ACL
        $templateWafArn = 'arn:aws:wafv2:us-east-1:074494041605:global/webacl/CreatedByCloudFront-a7479f71/bb73d700-f175-41f9-9c03-e17e27b1a943';
        $mockCf->shouldReceive('getDistributionConfig')
            ->once()
            ->with(['Id' => 'E4VIOQFU5KE7F'])
            ->andReturn([
                'DistributionConfig' => [
                    'DefaultRootObject' => 'index.html',
                    'Origins' => ['Quantity' => 1, 'Items' => []],
                    'DefaultCacheBehavior' => ['TargetOriginId' => 's3'],
                    'WebACLId' => $templateWafArn,
                ],
            ]);

        // createDistributionWithTags MUST have WebACLId = '' and MUST NOT inherit the template WAF ARN
        $mockCf->shouldNotReceive('createDistribution');

        $mockCf->shouldReceive('createDistributionWithTags')
            ->once()
            ->with(\Mockery::on(function ($args) use ($templateWafArn) {
                $config = $args['DistributionConfigWithTags']['DistributionConfig'] ?? [];
                $webAclId = $config['WebACLId'] ?? null;
                return $webAclId === '' && $webAclId !== $templateWafArn;
            }))
            ->andReturn([
                'Distribution' => [
                    'Id' => 'ENEW123456',
                    'DomainName' => 'd123456789.cloudfront.net',
                    'Status' => 'InProgress',
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);
        $this->assertSame('ENEW123456', $res['provider_resource_id']);
    }

    public function test_recovered_distribution_with_empty_web_acl_is_accepted(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['Status' => 'ISSUED']]);

        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => false,
                    'Items' => [
                        [
                            'Id' => 'RECOVERED_EMPTY_WAF',
                            'DomainName' => 'd_recovered.cloudfront.net',
                            'Status' => 'Deployed',
                            'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        ],
                    ],
                ],
            ]);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'RECOVERED_EMPTY_WAF'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'RECOVERED_EMPTY_WAF',
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/RECOVERED_EMPTY_WAF',
                    'DomainName' => 'd_recovered.cloudfront.net',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                        'WebACLId' => '',
                    ],
                ],
            ]);

        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/RECOVERED_EMPTY_WAF'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        $mockCf->shouldNotReceive('createDistribution');
        $mockCf->shouldNotReceive('createDistributionWithTags');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $res = $provider->provision($domain);
        $this->assertSame('RECOVERED_EMPTY_WAF', $res['provider_resource_id']);
        $this->assertNotSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
    }

    public function test_recovered_distribution_with_unexpected_web_acl_fails_closed(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['Status' => 'ISSUED']]);

        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => false,
                    'Items' => [
                        [
                            'Id' => 'RECOVERED_UNEXPECTED_WAF',
                            'DomainName' => 'd_recovered.cloudfront.net',
                            'Status' => 'Deployed',
                            'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        ],
                    ],
                ],
            ]);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'RECOVERED_UNEXPECTED_WAF'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'RECOVERED_UNEXPECTED_WAF',
                    'DomainName' => 'd_recovered.cloudfront.net',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                        'WebACLId' => 'arn:aws:wafv2:us-east-1:074494041605:global/webacl/CreatedByCloudFront-a7479f71/bb73d700-f175-41f9-9c03-e17e27b1a943',
                    ],
                ],
            ]);

        $mockCf->shouldNotReceive('createDistribution');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $res = $provider->provision($domain);
        $this->assertSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
        $this->assertStringContainsString('UNEXPECTED_WEB_ACL', $res['error']);
    }

    public function test_create_distribution_with_tags_called_with_exact_ownership_tags_and_empty_web_acl(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['Status' => 'ISSUED']]);

        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn(['DistributionList' => ['IsTruncated' => false, 'Items' => []]]);

        $mockCf->shouldReceive('getDistributionConfig')
            ->once()
            ->with(['Id' => 'E4VIOQFU5KE7F'])
            ->andReturn([
                'DistributionConfig' => [
                    'DefaultRootObject' => 'index.html',
                    'Origins' => ['Quantity' => 1, 'Items' => [['Id' => 's3-origin', 'DomainName' => 'bucket.s3.amazonaws.com']]],
                    'DefaultCacheBehavior' => ['TargetOriginId' => 's3-origin'],
                    'WebACLId' => 'arn:aws:wafv2:us-east-1:074494041605:global/webacl/TemplateWebAcl/12345',
                ],
            ]);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        // 1. createDistribution is NOT called
        $mockCf->shouldNotReceive('createDistribution');

        // 2. createDistributionWithTags is called with exact 6 ownership tags and empty WebACLId
        $mockCf->shouldReceive('createDistributionWithTags')
            ->once()
            ->with(\Mockery::on(function ($args) use ($domain) {
                $payload = $args['DistributionConfigWithTags'] ?? [];
                $config = $payload['DistributionConfig'] ?? [];
                $tags = $payload['Tags']['Items'] ?? [];

                $tagMap = [];
                foreach ($tags as $t) {
                    $tagMap[$t['Key']] = $t['Value'];
                }

                $expectedTags = [
                    'ManagedBy' => 'OrderPilot',
                    'Purpose' => 'StorefrontCustomDomain',
                    'Environment' => (string) app()->environment(),
                    'StorefrontDomainId' => (string) $domain->id,
                    'BusinessId' => (string) $domain->business_id,
                    'Hostname' => 'order.burgerqueen.com',
                ];

                return count($tags) === 6
                    && $tagMap === $expectedTags
                    && $config['WebACLId'] === '';
            }))
            ->andReturn([
                'Distribution' => [
                    'Id' => 'EDIST_TAGGED_123',
                    'DomainName' => 'd_tagged.cloudfront.net',
                    'Status' => 'InProgress',
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $res = $provider->provision($domain);
        $this->assertSame('EDIST_TAGGED_123', $res['provider_resource_id']);
        $this->assertSame('d_tagged.cloudfront.net', $res['dns_target']);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT, $res['status']);
    }

    public function test_correctly_tagged_recovered_distribution_is_accepted(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['Status' => 'ISSUED']]);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => false,
                    'Items' => [
                        [
                            'Id' => 'RECOVERED_TAGGED_OK',
                            'DomainName' => 'd_recovered.cloudfront.net',
                            'Status' => 'Deployed',
                            'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        ],
                    ],
                ],
            ]);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'RECOVERED_TAGGED_OK'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'RECOVERED_TAGGED_OK',
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/RECOVERED_TAGGED_OK',
                    'DomainName' => 'd_recovered.cloudfront.net',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                        'WebACLId' => '',
                    ],
                ],
            ]);

        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/RECOVERED_TAGGED_OK'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        $mockCf->shouldNotReceive('createDistribution');
        $mockCf->shouldNotReceive('createDistributionWithTags');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $res = $provider->provision($domain);
        $this->assertSame('RECOVERED_TAGGED_OK', $res['provider_resource_id']);
        $this->assertNotSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
    }

    private function assertTagValidationFailsClosed(callable $tagsFactory, string $expectedMissingOrWrong): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['Status' => 'ISSUED']]);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf->shouldReceive('listDistributions')
            ->once()
            ->andReturn([
                'DistributionList' => [
                    'IsTruncated' => false,
                    'Items' => [
                        [
                            'Id' => 'CANDIDATE_DIST_ID',
                            'DomainName' => 'd_cand.cloudfront.net',
                            'Status' => 'Deployed',
                            'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        ],
                    ],
                ],
            ]);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'CANDIDATE_DIST_ID'])
            ->andReturn([
                'Distribution' => [
                    'Id' => 'CANDIDATE_DIST_ID',
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/CANDIDATE_DIST_ID',
                    'DomainName' => 'd_cand.cloudfront.net',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                        'WebACLId' => '',
                    ],
                ],
            ]);

        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/CANDIDATE_DIST_ID'])
            ->andReturn([
                'Tags' => [
                    'Items' => $tagsFactory($domain),
                ],
            ]);

        $mockCf->shouldNotReceive('createDistribution');
        $mockCf->shouldNotReceive('createDistributionWithTags');

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $res = $provider->provision($domain);
        $this->assertSame(BusinessStorefrontDomain::STATUS_FAILED, $res['status']);
        $this->assertStringContainsString('DISTRIBUTION_TAG_OWNERSHIP_MISMATCH', $res['error']);
        $this->assertStringContainsString($expectedMissingOrWrong, $res['error']);
    }

    public function test_recovered_distribution_missing_managed_by_fails_closed(): void
    {
        $this->assertTagValidationFailsClosed(fn ($d) => [
            ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
            ['Key' => 'Environment', 'Value' => 'testing'],
            ['Key' => 'StorefrontDomainId', 'Value' => (string) $d->id],
            ['Key' => 'BusinessId', 'Value' => (string) $d->business_id],
            ['Key' => 'Hostname', 'Value' => (string) $d->hostname],
        ], 'ManagedBy');
    }

    public function test_recovered_distribution_wrong_purpose_fails_closed(): void
    {
        $this->assertTagValidationFailsClosed(fn ($d) => [
            ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
            ['Key' => 'Purpose', 'Value' => 'MarketingLandingPage'],
            ['Key' => 'Environment', 'Value' => 'testing'],
            ['Key' => 'StorefrontDomainId', 'Value' => (string) $d->id],
            ['Key' => 'BusinessId', 'Value' => (string) $d->business_id],
            ['Key' => 'Hostname', 'Value' => (string) $d->hostname],
        ], 'Purpose');
    }

    public function test_recovered_distribution_wrong_environment_fails_closed(): void
    {
        $this->assertTagValidationFailsClosed(fn ($d) => [
            ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
            ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
            ['Key' => 'Environment', 'Value' => 'production'],
            ['Key' => 'StorefrontDomainId', 'Value' => (string) $d->id],
            ['Key' => 'BusinessId', 'Value' => (string) $d->business_id],
            ['Key' => 'Hostname', 'Value' => (string) $d->hostname],
        ], 'Environment');
    }

    public function test_recovered_distribution_wrong_storefront_domain_id_fails_closed(): void
    {
        $this->assertTagValidationFailsClosed(fn ($d) => [
            ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
            ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
            ['Key' => 'Environment', 'Value' => 'testing'],
            ['Key' => 'StorefrontDomainId', 'Value' => '00000000-0000-0000-0000-000000000000'],
            ['Key' => 'BusinessId', 'Value' => (string) $d->business_id],
            ['Key' => 'Hostname', 'Value' => (string) $d->hostname],
        ], 'StorefrontDomainId');
    }

    public function test_recovered_distribution_wrong_business_id_fails_closed(): void
    {
        $this->assertTagValidationFailsClosed(fn ($d) => [
            ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
            ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
            ['Key' => 'Environment', 'Value' => 'testing'],
            ['Key' => 'StorefrontDomainId', 'Value' => (string) $d->id],
            ['Key' => 'BusinessId', 'Value' => '999999'],
            ['Key' => 'Hostname', 'Value' => (string) $d->hostname],
        ], 'BusinessId');
    }

    public function test_recovered_distribution_wrong_hostname_fails_closed(): void
    {
        $this->assertTagValidationFailsClosed(fn ($d) => [
            ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
            ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
            ['Key' => 'Environment', 'Value' => 'testing'],
            ['Key' => 'StorefrontDomainId', 'Value' => (string) $d->id],
            ['Key' => 'BusinessId', 'Value' => (string) $d->business_id],
            ['Key' => 'Hostname', 'Value' => 'other.burgerqueen.com'],
        ], 'Hostname');
    }

    public function test_cleanup_refuses_to_update_or_delete_distribution_with_wrong_or_missing_ownership_tags(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => 'EDIST_WRONG_TAGS',
            'dns_target' => 'd987654321.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'EDIST_WRONG_TAGS'])
            ->andReturn([
                'Distribution' => [
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/EDIST_WRONG_TAGS',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                    ],
                ],
            ]);

        // Wrong tags on distribution (e.g. wrong Purpose)
        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/EDIST_WRONG_TAGS'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'UnrelatedInfrastructure'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        // MUST NOT call updateDistribution or deleteDistribution!
        $mockCf->shouldNotReceive('updateDistribution');
        $mockCf->shouldNotReceive('deleteDistribution');
        $mockAcm->shouldNotReceive('deleteCertificate');

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);

        try {
            $job->handle();
            $this->fail('Expected DISTRIBUTION_TAG_OWNERSHIP_MISMATCH');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('DISTRIBUTION_TAG_OWNERSHIP_MISMATCH', $e->getMessage());
        }

        $domain->refresh();
        $this->assertNotNull(BusinessStorefrontDomain::find($domain->id));
        $this->assertStringContainsString('DISTRIBUTION_TAG_OWNERSHIP_MISMATCH', $domain->last_error);
    }

    public function test_cleanup_with_all_exact_tags_follows_existing_normal_cleanup_flow(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => 'EDIST_CLEANUP_OK',
            'dns_target' => 'd987654321.cloudfront.net',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        // Distribution is already disabled and Deployed
        $mockCf->shouldReceive('getDistribution')
            ->once()
            ->with(['Id' => 'EDIST_CLEANUP_OK'])
            ->andReturn([
                'Distribution' => [
                    'ARN' => 'arn:aws:cloudfront::123456789012:distribution/EDIST_CLEANUP_OK',
                    'Status' => 'Deployed',
                    'DistributionConfig' => [
                        'Aliases' => ['Items' => ['order.burgerqueen.com']],
                        'ViewerCertificate' => ['ACMCertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'],
                        'Comment' => 'OrderPilot Storefront [testing] - order.burgerqueen.com',
                    ],
                ],
            ]);

        $mockCf->shouldReceive('listTagsForResource')
            ->once()
            ->with(['Resource' => 'arn:aws:cloudfront::123456789012:distribution/EDIST_CLEANUP_OK'])
            ->andReturn([
                'Tags' => [
                    'Items' => [
                        ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                        ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                        ['Key' => 'Environment', 'Value' => 'testing'],
                        ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                        ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                        ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                    ],
                ],
            ]);

        $mockCf->shouldReceive('getDistributionConfig')
            ->twice()
            ->with(['Id' => 'EDIST_CLEANUP_OK'])
            ->andReturn([
                'ETag' => 'CLEANUP_ETAG',
                'DistributionConfig' => [
                    'Enabled' => false,
                ],
            ]);

        $mockCf->shouldReceive('deleteDistribution')
            ->once()
            ->with([
                'Id' => 'EDIST_CLEANUP_OK',
                'IfMatch' => 'CLEANUP_ETAG',
            ]);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'])
            ->andReturn([
                'Certificate' => [
                    'InUseBy' => [],
                ],
            ]);

        $mockAcm->shouldReceive('listTagsForCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123'])
            ->andReturn([
                'Tags' => [
                    ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                    ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                    ['Key' => 'Environment', 'Value' => 'testing'],
                    ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                    ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                    ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                ],
            ]);

        $mockAcm->shouldReceive('deleteCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123']);

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);
        $job->handle();

        $this->assertNull(BusinessStorefrontDomain::find($domain->id));
    }

    public function test_acm_certificate_request_includes_purpose_storefront_custom_domain(): void
    {
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);
        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockAcm->shouldReceive('requestCertificate')
            ->once()
            ->with(\Mockery::on(function ($args) use ($domain) {
                $tags = $args['Tags'] ?? [];
                $tagMap = [];
                foreach ($tags as $t) {
                    $tagMap[$t['Key']] = $t['Value'];
                }

                return $args['DomainName'] === 'order.burgerqueen.com'
                    && $args['ValidationMethod'] === 'DNS'
                    && ($tagMap['ManagedBy'] ?? null) === 'OrderPilot'
                    && ($tagMap['Purpose'] ?? null) === 'StorefrontCustomDomain'
                    && ($tagMap['Environment'] ?? null) === (string) app()->environment()
                    && ($tagMap['StorefrontDomainId'] ?? null) === (string) $domain->id
                    && ($tagMap['BusinessId'] ?? null) === (string) $domain->business_id
                    && ($tagMap['Hostname'] ?? null) === 'order.burgerqueen.com';
            }))
            ->andReturn([
                'CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/new-acm-cert',
            ]);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->with(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/new-acm-cert'])
            ->andReturn([
                'Certificate' => [
                    'Status' => 'PENDING_VALIDATION',
                ],
            ]);

        $provider = new \App\Services\Storefront\StandardCloudFrontDomainProvider(
            $mockCf,
            $mockAcm,
            'E4VIOQFU5KE7F',
            'us-east-1'
        );

        $res = $provider->provision($domain);
        $this->assertSame('arn:aws:acm:us-east-1:123456789012:certificate/new-acm-cert', $domain->fresh()->certificate_reference);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, $res['status']);
    }

    public function test_acm_cleanup_requires_exact_purpose_and_environment_tags(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-123',
            'provider_resource_id' => null,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
            'is_active' => false,
            'is_verified' => false,
        ]);

        $mockCf = \Mockery::mock(\Aws\CloudFront\CloudFrontClient::class);
        $mockAcm = \Mockery::mock(\Aws\Acm\AcmClient::class);

        $mockAcm->shouldReceive('describeCertificate')
            ->once()
            ->andReturn(['Certificate' => ['InUseBy' => []]]);

        // Missing Purpose and Environment
        $mockAcm->shouldReceive('listTagsForCertificate')
            ->once()
            ->andReturn([
                'Tags' => [
                    ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                    ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                    ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                    ['Key' => 'Hostname', 'Value' => 'order.burgerqueen.com'],
                ],
            ]);

        $mockAcm->shouldNotReceive('deleteCertificate');

        $job = new \App\Jobs\CleanupStorefrontCustomDomainInfrastructure($domain->id, $mockCf, $mockAcm);

        try {
            $job->handle();
            $this->fail('Expected CERTIFICATE_OWNERSHIP_MISMATCH');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('CERTIFICATE_OWNERSHIP_MISMATCH', $e->getMessage());
        }

        $domain->refresh();
        $this->assertNotNull(BusinessStorefrontDomain::find($domain->id));
        $this->assertStringContainsString('CERTIFICATE_OWNERSHIP_MISMATCH', $domain->last_error);
    }

    public function test_put_empty_hostname_triggers_deactivate_dispatches_cleanup_job_and_returns_default_storefront(): void
    {
        \Illuminate\Support\Facades\Bus::fake();

        config(['storefront.base_domain' => 'orderpilot.pk']);

        // Create an active primary domain for this business
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'menu.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-xyz',
            'provider_resource_id' => 'EDIST_XYZ',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_primary' => true,
            'is_active' => true,
            'is_verified' => true,
        ]);

        // Unrelated business domain
        $otherBusiness = \App\Models\Business::create([
            'name' => 'Pizza Palace',
            'slug' => 'pizza-palace',
            'is_active' => true,
        ]);
        $otherDomain = BusinessStorefrontDomain::create([
            'business_id' => $otherBusiness->id,
            'hostname' => 'order.pizzapalace.com',
            'provider' => 'standard_cloudfront',
            'certificate_reference' => 'arn:aws:acm:us-east-1:123456789012:certificate/cert-other',
            'provider_resource_id' => 'EDIST_OTHER',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_primary' => true,
            'is_active' => true,
            'is_verified' => true,
        ]);

        $response = $this->actingAsOwner()
            ->putJson('/api/v1/table-ordering/domain', [
                'hostname' => '',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.hostname', null)
            ->assertJsonPath('data.default_url', 'https://burger-queen.orderpilot.pk')
            ->assertJsonPath('data.canonical_url', 'https://burger-queen.orderpilot.pk');

        // Target domain is transitioned to pending_deactivation / pending_deletion and is no longer primary
        $domain->refresh();
        $this->assertFalse((bool) $domain->is_primary);
        $this->assertFalse((bool) $domain->is_active);
        $this->assertFalse((bool) $domain->is_verified);
        $this->assertSame(BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION, $domain->status);

        // Cleanup job was dispatched with exact string UUID
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\CleanupStorefrontCustomDomainInfrastructure::class, function ($job) use ($domain) {
            return $job->domainId === (string) $domain->id;
        });

        // Unrelated domain remains completely untouched
        $otherDomain->refresh();
        $this->assertTrue((bool) $otherDomain->is_primary);
        $this->assertTrue((bool) $otherDomain->is_active);
        $this->assertTrue((bool) $otherDomain->is_verified);
        $this->assertSame(BusinessStorefrontDomain::STATUS_ACTIVE, $otherDomain->status);

        // Subsequent GET /table-ordering/domain returns default URL and no primary custom domain
        $getRes = $this->actingAsOwner()->getJson('/api/v1/table-ordering/domain');
        $getRes->assertOk()
            ->assertJsonPath('data.hostname', null)
            ->assertJsonPath('data.default_url', 'https://burger-queen.orderpilot.pk');
    }

    public function test_unauthorized_user_cannot_disconnect_storefront_domain(): void
    {
        \Illuminate\Support\Facades\Bus::fake();

        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'menu.burgerqueen.com',
            'provider' => 'standard_cloudfront',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_primary' => true,
            'is_active' => true,
            'is_verified' => true,
        ]);

        $operator = \App\Models\User::factory()->create();
        \App\Models\BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $operator->id,
            'role' => 'operator',
        ]);

        $response = $this->actingAs($operator)
            ->withHeader('X-Business-Id', (string) $this->business->id)
            ->putJson('/api/v1/table-ordering/domain', [
                'hostname' => '',
            ]);

        $response->assertForbidden();

        // Domain must not have changed
        $domain->refresh();
        $this->assertTrue((bool) $domain->is_primary);
        $this->assertTrue((bool) $domain->is_active);
        $this->assertTrue((bool) $domain->is_verified);
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\CleanupStorefrontCustomDomainInfrastructure::class);
    }
}
