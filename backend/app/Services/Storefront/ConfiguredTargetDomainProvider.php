<?php

namespace App\Services\Storefront;

use App\Contracts\StorefrontDomainProviderInterface;
use App\Models\BusinessStorefrontDomain;
use App\Services\StorefrontDomainProvisioningService;

class ConfiguredTargetDomainProvider implements StorefrontDomainProviderInterface
{
    public function __construct(
        private readonly ?string $forcedTarget = null,
    ) {
    }

    public function provision(BusinessStorefrontDomain $domain): array
    {
        $target = $this->forcedTarget ?: StorefrontDomainProvisioningService::resolveConfiguredTarget();

        if (!$target) {
            return [
                'provider' => 'configured_target',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'unconfigured',
                'certificate_status' => 'unconfigured',
                'deployment_status' => 'unconfigured',
                'error' => 'Custom storefront domain target is not configured for this environment.',
            ];
        }

        return [
            'provider' => 'configured_target',
            'dns_target' => $target,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'provider_resource_id' => null,
            'provider_connection_group_id' => null,
            'certificate_reference' => null,
            'domain_ownership_status' => 'pending',
            'certificate_status' => 'pending',
            'deployment_status' => 'pending',
            'error' => null,
        ];
    }

    public function inspect(BusinessStorefrontDomain $domain): array
    {
        $target = $this->forcedTarget ?: $domain->dns_target ?: StorefrontDomainProvisioningService::resolveConfiguredTarget();

        // ConfiguredTargetDomainProvider is strictly diagnostic/manual.
        // A generic CNAME target does not prove CloudFront TLS/distribution readiness
        // without an authoritative provider.
        // It cannot automatically activate domains.
        $status = $domain->status ?: BusinessStorefrontDomain::STATUS_PENDING_DNS;
        if ($status === BusinessStorefrontDomain::STATUS_ACTIVE && (!$domain->is_active || !$domain->is_verified)) {
            $status = BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT;
        }

        return [
            'provider' => 'configured_target',
            'dns_target' => $target,
            'status' => $status,
            'domain_ownership_status' => $domain->domain_ownership_status ?: 'pending',
            'certificate_status' => $domain->certificate_status ?: 'pending',
            'deployment_status' => $domain->deployment_status ?: 'pending',
            'https_ready' => ($status === BusinessStorefrontDomain::STATUS_ACTIVE && $domain->is_verified),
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
            'error' => $inspection['error'] ?: 'Automated activation requires an authoritative managed domain provider.',
        ];
    }

    public function deactivate(BusinessStorefrontDomain $domain): bool
    {
        // ConfiguredTarget has no cloud resources to clean up.
        // Delete the row so the hostname is immediately released.
        $domain->delete();
        return true;
    }
}
