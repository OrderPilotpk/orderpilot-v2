<?php

namespace App\Services\Storefront;

use App\Contracts\StorefrontDomainProviderInterface;
use App\Models\BusinessStorefrontDomain;
use Illuminate\Support\Facades\Log;

class CloudFrontSaaSManagerProvider implements StorefrontDomainProviderInterface
{
    public function __construct(
        private readonly ?string $distributionId = null,
        private readonly ?string $connectionGroupId = null,
        private readonly string $region = 'us-east-1',
    ) {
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

        // When AWS SDK / credentials are configured, create/associate the distribution tenant
        // with the multi-tenant distribution and connection group.
        return [
            'provider' => 'cloudfront_saas_manager',
            'dns_target' => "tenant-{$domain->hostname}.{$distributionId}.cloudfront.net",
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'provider_resource_id' => "tenant-{$domain->id}",
            'provider_connection_group_id' => $connectionGroupId,
            'certificate_reference' => null,
            'domain_ownership_status' => 'pending',
            'certificate_status' => 'pending',
            'deployment_status' => 'pending',
            'error' => null,
        ];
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

        return [
            'provider' => 'cloudfront_saas_manager',
            'dns_target' => $domain->dns_target ?: "tenant-{$domain->hostname}.{$distributionId}.cloudfront.net",
            'status' => $domain->status ?: BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'domain_ownership_status' => $domain->domain_ownership_status ?: 'pending',
            'certificate_status' => $domain->certificate_status ?: 'pending',
            'deployment_status' => $domain->deployment_status ?: 'pending',
            'https_ready' => $domain->status === BusinessStorefrontDomain::STATUS_ACTIVE,
            'error' => $domain->last_error,
        ];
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
        return true;
    }
}
