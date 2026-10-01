<?php

namespace App\Services\Storefront;

use App\Contracts\StorefrontDomainProviderInterface;
use App\Jobs\CleanupStorefrontCustomDomainInfrastructure;
use App\Models\BusinessStorefrontDomain;
use Aws\Acm\AcmClient;
use Aws\CloudFront\CloudFrontClient;
use RuntimeException;

class StandardCloudFrontDomainProvider implements StorefrontDomainProviderInterface
{
    private CloudFrontClient $cloudFrontClient;
    private AcmClient $acmClient;
    private ?string $templateDistributionId;
    private string $acmRegion;

    public function __construct(
        ?CloudFrontClient $cloudFrontClient = null,
        ?AcmClient $acmClient = null,
        ?string $templateDistributionId = null,
        ?string $acmRegion = null
    ) {
        $this->acmRegion = $acmRegion ?: (string) config('storefront.standard_cloudfront.acm_region', 'us-east-1');
        $this->templateDistributionId = $templateDistributionId ?: config('storefront.standard_cloudfront.template_distribution_id');

        $this->cloudFrontClient = $cloudFrontClient ?: new CloudFrontClient([
            'version' => 'latest',
            'region' => 'us-east-1',
        ]);

        $this->acmClient = $acmClient ?: new AcmClient([
            'version' => 'latest',
            'region' => $this->acmRegion,
        ]);
    }

    private function requireTemplateDistributionId(): string
    {
        $id = $this->templateDistributionId;
        if (!is_string($id) || trim($id) === '') {
            throw new RuntimeException('STOREFRONT_CLOUDFRONT_TEMPLATE_DISTRIBUTION_ID must be configured for standard_cloudfront provider.');
        }

        return trim($id);
    }

    public function provision(BusinessStorefrontDomain $domain): array
    {
        $hostname = $domain->hostname;
        $certArn = $domain->certificate_reference;

        // 1. Request ACM Certificate in us-east-1 if not already requested
        if (!$certArn) {
            $idempotencyToken = substr(md5('cert-' . $domain->id . '-' . $hostname), 0, 32);
            $tags = [
                ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                ['Key' => 'Hostname', 'Value' => (string) $hostname],
                ['Key' => 'Environment', 'Value' => (string) app()->environment()],
            ];

            $certResult = $this->acmClient->requestCertificate([
                'DomainName' => $hostname,
                'ValidationMethod' => 'DNS',
                'IdempotencyToken' => $idempotencyToken,
                'Tags' => $tags,
            ]);

            $certArn = (string) $certResult['CertificateArn'];
            $domain->update(['certificate_reference' => $certArn]);
        }

        // 2. Describe Certificate to obtain validation CNAME and status
        $certDesc = $this->describeCertificateSafe($certArn);
        $certStatus = strtoupper((string) ($certDesc['Status'] ?? 'PENDING_VALIDATION'));
        $validationRecord = $this->extractValidationRecord($certDesc);

        $metadata = $domain->provider_metadata ?? [];
        if ($validationRecord) {
            $metadata['certificate_validation_record'] = $validationRecord;
        }

        // Handle certificate failure states
        if (in_array($certStatus, ['FAILED', 'VALIDATION_TIMED_OUT', 'REVOKED', 'EXPIRED'], true)) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'certificate_reference' => $certArn,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'pending',
                'provider_metadata' => $metadata,
                'error' => "Certificate validation failed with status: {$certStatus}",
            ];
        }

        // If certificate is not yet issued, return pending_certificate
        if ($certStatus !== 'ISSUED') {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
                'certificate_reference' => $certArn,
                'domain_ownership_status' => 'pending',
                'certificate_status' => 'pending',
                'deployment_status' => 'pending',
                'provider_metadata' => $metadata,
            ];
        }

        // 3. Certificate is ISSUED. Now create or inspect the dedicated CloudFront distribution
        $distId = $domain->provider_resource_id;
        $dnsTarget = $domain->dns_target;

        if (!$distId) {
            $templateId = $this->requireTemplateDistributionId();
            $templateConfigRes = $this->cloudFrontClient->getDistributionConfig(['Id' => $templateId]);
            $templateConfig = $templateConfigRes['DistributionConfig'];

            $distributionConfig = $this->buildDistributionConfig($domain, $templateConfig, $certArn);

            $createRes = $this->cloudFrontClient->createDistribution([
                'DistributionConfig' => $distributionConfig,
            ]);

            $dist = $createRes['Distribution'];
            $distId = (string) $dist['Id'];
            $dnsTarget = (string) $dist['DomainName'];
            $distStatus = (string) ($dist['Status'] ?? 'InProgress');

            $metadata['distribution_domain_name'] = $dnsTarget;

            return [
                'provider' => 'standard_cloudfront',
                'provider_resource_id' => $distId,
                'dns_target' => $dnsTarget,
                'certificate_reference' => $certArn,
                'status' => $distStatus === 'Deployed' ? BusinessStorefrontDomain::STATUS_PENDING_DNS : BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT,
                'domain_ownership_status' => 'verified',
                'certificate_status' => 'issued',
                'deployment_status' => $distStatus === 'Deployed' ? 'deployed' : 'in_progress',
                'provider_metadata' => $metadata,
            ];
        }

        return $this->inspect($domain);
    }

    public function inspect(BusinessStorefrontDomain $domain): array
    {
        $certArn = $domain->certificate_reference;
        if (!$certArn) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING,
                'domain_ownership_status' => 'pending',
                'certificate_status' => 'pending',
                'deployment_status' => 'pending',
                'https_ready' => false,
                'error' => 'Certificate has not been requested yet.',
            ];
        }

        $certDesc = $this->describeCertificateSafe($certArn);
        $certStatus = strtoupper((string) ($certDesc['Status'] ?? 'PENDING_VALIDATION'));
        $validationRecord = $this->extractValidationRecord($certDesc);

        $metadata = $domain->provider_metadata ?? [];
        if ($validationRecord) {
            $metadata['certificate_validation_record'] = $validationRecord;
        }

        if (in_array($certStatus, ['FAILED', 'VALIDATION_TIMED_OUT', 'REVOKED', 'EXPIRED'], true)) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'failed',
                'provider_metadata' => $metadata,
                'https_ready' => false,
                'error' => "Certificate status is {$certStatus}.",
            ];
        }

        if ($certStatus !== 'ISSUED') {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE,
                'domain_ownership_status' => 'pending',
                'certificate_status' => 'pending',
                'deployment_status' => 'pending',
                'provider_metadata' => $metadata,
                'https_ready' => false,
            ];
        }

        // Certificate is ISSUED. Inspect CloudFront distribution.
        $distId = $domain->provider_resource_id;
        if (!$distId) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT,
                'domain_ownership_status' => 'verified',
                'certificate_status' => 'issued',
                'deployment_status' => 'pending',
                'provider_metadata' => $metadata,
                'https_ready' => false,
            ];
        }

        $distRes = $this->cloudFrontClient->getDistribution(['Id' => $distId]);
        $dist = $distRes['Distribution'];
        $distStatus = (string) ($dist['Status'] ?? 'InProgress');
        $distConfig = $dist['DistributionConfig'] ?? [];
        $dnsTarget = (string) ($dist['DomainName'] ?? $domain->dns_target);

        // Security assertion: Aliases must contain exact merchant hostname
        $aliases = $distConfig['Aliases']['Items'] ?? [];
        if (!in_array($domain->hostname, $aliases, true)) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => $dnsTarget,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'issued',
                'deployment_status' => 'failed',
                'provider_metadata' => $metadata,
                'https_ready' => false,
                'error' => 'Distribution alias mismatch: hostname not associated with this distribution.',
            ];
        }

        // Security assertion: ViewerCertificate must match persisted certificate_reference
        $viewerCertArn = $distConfig['ViewerCertificate']['ACMCertificateArn'] ?? null;
        if ($viewerCertArn !== $certArn) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => $dnsTarget,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'failed',
                'provider_metadata' => $metadata,
                'https_ready' => false,
                'error' => 'Distribution certificate mismatch: distribution does not use expected ACM certificate.',
            ];
        }

        $isEnabled = (bool) ($distConfig['Enabled'] ?? false);
        if (!$isEnabled) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => $dnsTarget,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'verified',
                'certificate_status' => 'issued',
                'deployment_status' => 'disabled',
                'provider_metadata' => $metadata,
                'https_ready' => false,
                'error' => 'CloudFront distribution is disabled.',
            ];
        }

        $isDeployed = ($distStatus === 'Deployed');
        $metadata['distribution_domain_name'] = $dnsTarget;

        return [
            'provider' => 'standard_cloudfront',
            'provider_resource_id' => $distId,
            'dns_target' => $dnsTarget,
            'certificate_reference' => $certArn,
            'status' => $isDeployed ? BusinessStorefrontDomain::STATUS_ACTIVE : BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT,
            'domain_ownership_status' => 'verified',
            'certificate_status' => 'issued',
            'deployment_status' => $isDeployed ? 'deployed' : 'in_progress',
            'provider_metadata' => $metadata,
            'https_ready' => $isDeployed,
        ];
    }

    public function verify(BusinessStorefrontDomain $domain): array
    {
        // If certificate is issued and distribution is missing, trigger creation
        if ($domain->certificate_reference && !$domain->provider_resource_id) {
            $certDesc = $this->describeCertificateSafe($domain->certificate_reference);
            if (strtoupper((string) ($certDesc['Status'] ?? '')) === 'ISSUED') {
                return $this->provision($domain);
            }
        }

        return $this->inspect($domain);
    }

    public function deactivate(BusinessStorefrontDomain $domain): bool
    {
        // Immediately dispatch async cleanup job so request is not held open
        CleanupStorefrontCustomDomainInfrastructure::dispatch((int) $domain->id);

        return true;
    }

    private function describeCertificateSafe(string $certArn): array
    {
        $res = $this->acmClient->describeCertificate(['CertificateArn' => $certArn]);
        return (array) ($res['Certificate'] ?? []);
    }

    private function extractValidationRecord(array $certDesc): ?array
    {
        $valOptions = $certDesc['DomainValidationOptions'] ?? [];
        foreach ($valOptions as $opt) {
            if (isset($opt['ResourceRecord'])) {
                return [
                    'type' => (string) ($opt['ResourceRecord']['Type'] ?? 'CNAME'),
                    'name' => (string) ($opt['ResourceRecord']['Name'] ?? ''),
                    'value' => (string) ($opt['ResourceRecord']['Value'] ?? ''),
                    'status' => strtolower((string) ($opt['ValidationStatus'] ?? $certDesc['Status'] ?? 'PENDING_VALIDATION')),
                ];
            }
        }

        return null;
    }

    private function buildDistributionConfig(
        BusinessStorefrontDomain $domain,
        array $templateConfig,
        string $certArn
    ): array {
        return [
            'CallerReference' => 'orderpilot-storefront-' . $domain->id,
            'Aliases' => [
                'Quantity' => 1,
                'Items' => [$domain->hostname],
            ],
            'DefaultRootObject' => $templateConfig['DefaultRootObject'] ?? '',
            'Origins' => $templateConfig['Origins'],
            'OriginGroups' => $templateConfig['OriginGroups'] ?? ['Quantity' => 0, 'Items' => []],
            'DefaultCacheBehavior' => $templateConfig['DefaultCacheBehavior'],
            'CacheBehaviors' => $templateConfig['CacheBehaviors'] ?? ['Quantity' => 0, 'Items' => []],
            'CustomErrorResponses' => $templateConfig['CustomErrorResponses'] ?? ['Quantity' => 0, 'Items' => []],
            'Comment' => 'OrderPilot Storefront for ' . $domain->hostname,
            'Logging' => $templateConfig['Logging'] ?? ['Enabled' => false, 'IncludeCookies' => false, 'Bucket' => '', 'Prefix' => ''],
            'PriceClass' => $templateConfig['PriceClass'] ?? 'PriceClass_All',
            'Enabled' => true,
            'ViewerCertificate' => [
                'ACMCertificateArn' => $certArn,
                'SSLSupportMethod' => 'sni-only',
                'CloudFrontDefaultCertificate' => false,
                'MinimumProtocolVersion' => $templateConfig['ViewerCertificate']['MinimumProtocolVersion'] ?? 'TLSv1.2_2021',
            ],
            'Restrictions' => $templateConfig['Restrictions'] ?? ['GeoRestriction' => ['RestrictionType' => 'none', 'Quantity' => 0]],
            'WebACLId' => $templateConfig['WebACLId'] ?? '',
            'HttpVersion' => $templateConfig['HttpVersion'] ?? 'http2and3',
            'IsIPV6Enabled' => (bool) ($templateConfig['IsIPV6Enabled'] ?? true),
        ];
    }
}
