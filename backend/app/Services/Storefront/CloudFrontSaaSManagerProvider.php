<?php

namespace App\Services\Storefront;

use App\Contracts\StorefrontDomainProviderInterface;
use App\Models\BusinessStorefrontDomain;
use Aws\CloudFront\CloudFrontClient;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Log;

class CloudFrontSaaSManagerProvider implements StorefrontDomainProviderInterface
{
    private ?CloudFrontClient $client = null;

    public function __construct(
        ?CloudFrontClient $client = null,
        private readonly ?string $distributionId = null,
        private readonly ?string $connectionGroupId = null,
        private readonly string $region = 'us-east-1',
    ) {
        $this->client = $client;
    }

    public function getClient(): CloudFrontClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        return new CloudFrontClient([
            'region' => $this->region,
            'version' => 'latest',
        ]);
    }

    public function provision(BusinessStorefrontDomain $domain): array
    {
        $distributionId = $this->distributionId ?: config('storefront.cloudfront.distribution_id');
        $connectionGroupId = $this->connectionGroupId ?: config('storefront.cloudfront.connection_group_id');

        if (!$distributionId || !$connectionGroupId) {
            return [
                'provider' => 'cloudfront_saas_manager',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'unconfigured',
                'certificate_status' => 'unconfigured',
                'deployment_status' => 'unconfigured',
                'error' => 'CloudFront SaaS Manager distribution or connection group is not configured in this environment.',
            ];
        }

        try {
            $client = $this->getClient();

            // 1. Resolve RoutingEndpoint from the ConnectionGroup
            $cgResult = $client->getConnectionGroup([
                'Identifier' => $connectionGroupId,
            ]);
            $routingEndpoint = $cgResult['ConnectionGroup']['RoutingEndpoint'] ?? null;
            if (!$routingEndpoint) {
                return [
                    'provider' => 'cloudfront_saas_manager',
                    'dns_target' => null,
                    'status' => BusinessStorefrontDomain::STATUS_FAILED,
                    'domain_ownership_status' => 'failed',
                    'certificate_status' => 'failed',
                    'deployment_status' => 'failed',
                    'error' => "RoutingEndpoint not found on CloudFront ConnectionGroup {$connectionGroupId}.",
                ];
            }

            // 2. Idempotency: Check if tenant already exists for this domain
            $existingTenant = null;
            try {
                $lookup = $client->getDistributionTenantByDomain([
                    'Domain' => $domain->hostname,
                ]);
                $existingTenant = $lookup['DistributionTenant'] ?? null;
            } catch (AwsException $e) {
                if ($e->getAwsErrorCode() !== 'EntityNotFound') {
                    Log::warning("Could not lookup distribution tenant by domain: {$e->getMessage()}");
                }
            }

            if ($existingTenant) {
                $tenantId = $existingTenant['Id'] ?? null;
                $certStatus = $this->extractCertificateStatus($existingTenant);
                $deployStatus = strtolower((string) ($existingTenant['Status'] ?? 'in_progress'));
                $lifecycleStatus = $this->mapLifecycleStatus($deployStatus, $certStatus);

                return [
                    'provider' => 'cloudfront_saas_manager',
                    'dns_target' => $routingEndpoint,
                    'status' => $lifecycleStatus,
                    'provider_resource_id' => $tenantId,
                    'provider_connection_group_id' => $connectionGroupId,
                    'certificate_reference' => $this->extractCertificateArn($existingTenant),
                    'domain_ownership_status' => 'verified',
                    'certificate_status' => $certStatus,
                    'deployment_status' => $deployStatus,
                    'error' => null,
                ];
            }

            // 3. Create Distribution Tenant
            // Unique tenant name format: orderpilot-{business_id}-{sanitized_hostname}
            $cleanName = preg_replace('/[^a-zA-Z0-9.-]/', '-', "op-{$domain->business_id}-{$domain->hostname}");
            $cleanName = substr(trim($cleanName, '-'), 0, 128);

            $createParams = [
                'DistributionId' => $distributionId,
                'Name' => $cleanName,
                'Domains' => [
                    ['Domain' => $domain->hostname],
                ],
                'ConnectionGroupId' => $connectionGroupId,
                'Enabled' => true,
                'ManagedCertificateRequest' => [
                    'ValidationTokenHost' => 'cloudfront',
                    'PrimaryDomainName' => $domain->hostname,
                ],
            ];

            $createResult = $client->createDistributionTenant($createParams);
            $tenant = $createResult['DistributionTenant'] ?? [];
            $tenantId = $tenant['Id'] ?? null;
            $certStatus = $this->extractCertificateStatus($tenant);
            $deployStatus = strtolower((string) ($tenant['Status'] ?? 'in_progress'));
            $lifecycleStatus = $this->mapLifecycleStatus($deployStatus, $certStatus);

            return [
                'provider' => 'cloudfront_saas_manager',
                'dns_target' => $routingEndpoint,
                'status' => $lifecycleStatus,
                'provider_resource_id' => $tenantId,
                'provider_connection_group_id' => $connectionGroupId,
                'certificate_reference' => $this->extractCertificateArn($tenant),
                'domain_ownership_status' => 'pending',
                'certificate_status' => $certStatus,
                'deployment_status' => $deployStatus,
                'error' => null,
            ];
        } catch (AwsException $e) {
            Log::error("CloudFront SaaS Manager provisioning failed: {$e->getMessage()}", [
                'code' => $e->getAwsErrorCode(),
                'hostname' => $domain->hostname,
            ]);

            return [
                'provider' => 'cloudfront_saas_manager',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'failed',
                'error' => $e->getAwsErrorMessage() ?: $e->getMessage(),
            ];
        }
    }

    public function inspect(BusinessStorefrontDomain $domain): array
    {
        $distributionId = $this->distributionId ?: config('storefront.cloudfront.distribution_id');
        $connectionGroupId = $this->connectionGroupId ?: config('storefront.cloudfront.connection_group_id');

        if (!$distributionId || !$connectionGroupId) {
            return [
                'provider' => 'cloudfront_saas_manager',
                'dns_target' => $domain->dns_target,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'unconfigured',
                'certificate_status' => 'unconfigured',
                'deployment_status' => 'unconfigured',
                'https_ready' => false,
                'error' => 'CloudFront SaaS Manager is not configured.',
            ];
        }

        try {
            $client = $this->getClient();

            // Resolve routing endpoint if missing
            $dnsTarget = $domain->dns_target;
            if (!$dnsTarget) {
                $cgResult = $client->getConnectionGroup(['Identifier' => $connectionGroupId]);
                $dnsTarget = $cgResult['ConnectionGroup']['RoutingEndpoint'] ?? null;
            }

            // Tenant must exist to inspect
            $tenantId = $domain->provider_resource_id;
            $tenant = null;

            if ($tenantId) {
                $tenantResult = $client->getDistributionTenant(['Identifier' => $tenantId]);
                $tenant = $tenantResult['DistributionTenant'] ?? null;
            } else {
                // Try looking up by domain
                $lookup = $client->getDistributionTenantByDomain(['Domain' => $domain->hostname]);
                $tenant = $lookup['DistributionTenant'] ?? null;
            }

            if (!$tenant) {
                return [
                    'provider' => 'cloudfront_saas_manager',
                    'dns_target' => $dnsTarget,
                    'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
                    'domain_ownership_status' => 'pending',
                    'certificate_status' => 'pending',
                    'deployment_status' => 'pending',
                    'https_ready' => false,
                    'error' => 'Distribution tenant not yet created in AWS CloudFront.',
                ];
            }

            $certArn = $this->extractCertificateArn($tenant);
            $certStatus = $this->extractCertificateStatus($tenant);

            // If Certificate ARN exists, query GetManagedCertificateDetails for deep validation
            if ($certArn) {
                try {
                    $certDetails = $client->getManagedCertificateDetails([
                        'Identifier' => $certArn,
                    ]);
                    $managedStatus = $certDetails['ManagedCertificateDetails']['CertificateStatus'] ?? null;
                    if ($managedStatus) {
                        $certStatus = strtolower((string) $managedStatus);
                    }
                } catch (\Throwable $e) {
                    Log::debug("getManagedCertificateDetails failed: {$e->getMessage()}");
                }
            }

            $deployStatus = strtolower((string) ($tenant['Status'] ?? 'in_progress'));
            $isEnabled = (bool) ($tenant['Enabled'] ?? false);
            $domainStatus = $this->extractDomainStatus($tenant, $domain->hostname);

            $lifecycleStatus = $this->mapLifecycleStatus($deployStatus, $certStatus, $isEnabled, $domainStatus);
            $httpsReady = ($lifecycleStatus === BusinessStorefrontDomain::STATUS_ACTIVE);

            return [
                'provider' => 'cloudfront_saas_manager',
                'dns_target' => $dnsTarget,
                'status' => $lifecycleStatus,
                'domain_ownership_status' => $domainStatus,
                'certificate_status' => $certStatus,
                'deployment_status' => $deployStatus,
                'https_ready' => $httpsReady,
                'error' => in_array($certStatus, ['failed', 'validation-timed-out', 'revoked', 'expired'], true)
                    ? "SSL certificate validation failed with AWS status: {$certStatus}"
                    : null,
            ];
        } catch (AwsException $e) {
            Log::error("CloudFront SaaS Manager inspection failed: {$e->getMessage()}", [
                'code' => $e->getAwsErrorCode(),
                'hostname' => $domain->hostname,
            ]);

            return [
                'provider' => 'cloudfront_saas_manager',
                'dns_target' => $domain->dns_target,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'failed',
                'https_ready' => false,
                'error' => $e->getAwsErrorMessage() ?: $e->getMessage(),
            ];
        }
    }

    public function verify(BusinessStorefrontDomain $domain): array
    {
        $inspection = $this->inspect($domain);

        return [
            'status' => $inspection['status'],
            'https_ready' => $inspection['https_ready'],
            'domain_ownership_status' => $inspection['domain_ownership_status'],
            'certificate_status' => $inspection['certificate_status'],
            'deployment_status' => $inspection['deployment_status'],
            'error' => $inspection['error'],
        ];
    }

    public function deactivate(BusinessStorefrontDomain $domain): bool
    {
        $tenantId = $domain->provider_resource_id;
        if (!$tenantId) {
            return true;
        }

        try {
            $client = $this->getClient();
            $client->deleteDistributionTenant([
                'Id' => $tenantId,
            ]);
            return true;
        } catch (\Throwable $e) {
            Log::warning("Could not delete distribution tenant {$tenantId}: {$e->getMessage()}");
            return false;
        }
    }

    private function mapLifecycleStatus(
        string $deployStatus,
        string $certStatus,
        bool $isEnabled = true,
        string $domainStatus = 'active'
    ): string {
        if (in_array($certStatus, ['failed', 'validation-timed-out', 'revoked', 'expired'], true)) {
            return BusinessStorefrontDomain::STATUS_FAILED;
        }

        if (in_array($certStatus, ['pending-validation', 'pending', 'inactive'], true)) {
            return BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE;
        }

        if ($certStatus === 'issued') {
            if ($deployStatus === 'deployed' && $isEnabled && $domainStatus === 'active') {
                return BusinessStorefrontDomain::STATUS_ACTIVE;
            }
            return BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT;
        }

        return BusinessStorefrontDomain::STATUS_PENDING_DNS;
    }

    private function extractCertificateArn(array $tenant): ?string
    {
        return $tenant['Customizations']['Certificate']['Arn'] ?? null;
    }

    private function extractCertificateStatus(array $tenant): string
    {
        $certArn = $tenant['Customizations']['Certificate']['Arn'] ?? null;
        if (!$certArn) {
            return 'pending';
        }
        return 'pending-validation';
    }

    private function extractDomainStatus(array $tenant, string $hostname): string
    {
        $domains = $tenant['Domains'] ?? [];
        foreach ($domains as $d) {
            if (strcasecmp((string) ($d['Domain'] ?? ''), $hostname) === 0) {
                return strtolower((string) ($d['Status'] ?? 'pending'));
            }
        }
        return 'pending';
    }
}
