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
        $isHttpsReady = $this->checkHttpsHandshake($domain->hostname);

        $status = $domain->status ?: BusinessStorefrontDomain::STATUS_PENDING_DNS;
        if ($isHttpsReady && $domain->is_verified) {
            $status = BusinessStorefrontDomain::STATUS_ACTIVE;
        }

        return [
            'provider' => 'configured_target',
            'dns_target' => $target,
            'status' => $status,
            'domain_ownership_status' => $domain->domain_ownership_status ?: ($domain->is_verified ? 'verified' : 'pending'),
            'certificate_status' => $isHttpsReady ? 'issued' : ($domain->certificate_status ?: 'pending'),
            'deployment_status' => $isHttpsReady ? 'deployed' : ($domain->deployment_status ?: 'pending'),
            'https_ready' => $isHttpsReady,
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

    /**
     * Test whether the domain actively completes an SSL handshake.
     * When testing, we skip live network handshakes.
     */
    protected function checkHttpsHandshake(string $hostname): bool
    {
        if (app()->environment('testing')) {
            return true;
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $hostname,
                'SNI_enabled' => true,
            ],
        ]);

        $socket = @stream_socket_client(
            "ssl://{$hostname}:443",
            $errno,
            $errstr,
            3,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($socket) {
            fclose($socket);
            return true;
        }

        return false;
    }
}
