<?php

namespace App\Contracts;

use App\Models\BusinessStorefrontDomain;

interface StorefrontDomainProviderInterface
{
    /**
     * Provision cloud / CDN resources for this custom domain.
     *
     * @return array{
     *     provider: string,
     *     dns_target: ?string,
     *     status: string,
     *     provider_resource_id?: ?string,
     *     provider_connection_group_id?: ?string,
     *     certificate_reference?: ?string,
     *     domain_ownership_status?: ?string,
     *     certificate_status?: ?string,
     *     deployment_status?: ?string,
     *     provider_metadata?: ?array,
     *     error?: ?string
     * }
     */
    public function provision(BusinessStorefrontDomain $domain): array;

    /**
     * Inspect cloud / CDN status of this domain.
     *
     * @return array{
     *     provider: string,
     *     dns_target: ?string,
     *     status: string,
     *     domain_ownership_status?: ?string,
     *     certificate_status?: ?string,
     *     deployment_status?: ?string,
     *     provider_metadata?: ?array,
     *     https_ready: bool,
     *     error?: ?string
     * }
     */
    public function inspect(BusinessStorefrontDomain $domain): array;

    /**
     * Verify cloud / CDN domain ownership and SSL certificates.
     *
     * @return array{
     *     status: string,
     *     https_ready: bool,
     *     domain_ownership_status?: ?string,
     *     certificate_status?: ?string,
     *     deployment_status?: ?string,
     *     provider_metadata?: ?array,
     *     error?: ?string
     * }
     */
    public function verify(BusinessStorefrontDomain $domain): array;

    /**
     * Deactivate / release cloud resources for this domain.
     */
    public function deactivate(BusinessStorefrontDomain $domain): bool;
}
