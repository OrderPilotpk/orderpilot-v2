<?php

namespace App\Services\Storefront;

use App\Contracts\StorefrontDomainProviderInterface;
use App\Models\BusinessStorefrontDomain;

class MockDomainProvider implements StorefrontDomainProviderInterface
{
    private string $target = 'storefront.orderpilot.pk';
    private string $status = BusinessStorefrontDomain::STATUS_ACTIVE;
    private bool $httpsReady = true;
    private ?string $domainOwnershipStatus = 'verified';
    private ?string $certificateStatus = 'issued';
    private ?string $deploymentStatus = 'deployed';
    private ?string $error = null;

    public function setSimulation(
        string $status = BusinessStorefrontDomain::STATUS_ACTIVE,
        bool $httpsReady = true,
        ?string $certStatus = 'issued',
        ?string $deployStatus = 'deployed',
        ?string $error = null,
        string $target = 'storefront.orderpilot.pk',
        ?string $ownershipStatus = 'verified'
    ): self {
        $this->status = $status;
        $this->httpsReady = $httpsReady;
        $this->certificateStatus = $certStatus;
        $this->deploymentStatus = $deployStatus;
        $this->error = $error;
        $this->target = $target;
        $this->domainOwnershipStatus = $ownershipStatus;

        return $this;
    }

    public function provision(BusinessStorefrontDomain $domain): array
    {
        return [
            'provider' => 'mock',
            'dns_target' => $this->target,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'provider_resource_id' => 'mock-res-123',
            'provider_connection_group_id' => 'mock-cg-123',
            'certificate_reference' => 'arn:aws:acm:mock-cert',
            'domain_ownership_status' => $this->domainOwnershipStatus,
            'certificate_status' => $this->certificateStatus,
            'deployment_status' => $this->deploymentStatus,
            'error' => $this->error,
        ];
    }

    public function inspect(BusinessStorefrontDomain $domain): array
    {
        return [
            'provider' => 'mock',
            'dns_target' => $this->target,
            'status' => $this->status,
            'domain_ownership_status' => $this->domainOwnershipStatus,
            'certificate_status' => $this->certificateStatus,
            'deployment_status' => $this->deploymentStatus,
            'https_ready' => $this->httpsReady,
            'error' => $this->error,
        ];
    }

    public function verify(BusinessStorefrontDomain $domain): array
    {
        return [
            'status' => $this->status,
            'https_ready' => $this->httpsReady,
            'domain_ownership_status' => $this->domainOwnershipStatus,
            'certificate_status' => $this->certificateStatus,
            'deployment_status' => $this->deploymentStatus,
            'error' => $this->error,
        ];
    }

    public function deactivate(BusinessStorefrontDomain $domain): bool
    {
        return true;
    }
}
