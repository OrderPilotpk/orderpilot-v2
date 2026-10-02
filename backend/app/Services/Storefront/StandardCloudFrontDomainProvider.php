<?php

namespace App\Services\Storefront;

use App\Contracts\StorefrontDomainProviderInterface;
use App\Jobs\CleanupStorefrontCustomDomainInfrastructure;
use App\Models\BusinessStorefrontDomain;
use Aws\Acm\AcmClient;
use Aws\CloudFront\CloudFrontClient;
use Aws\Exception\AwsException;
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

        // 1. Enforce ACM Region: CloudFront viewer ACM certificates MUST be in us-east-1
        if ($this->acmRegion !== 'us-east-1') {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'certificate_reference' => $certArn,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'failed',
                'error' => "INVALID_ACM_REGION: CloudFront viewer certificates must be requested in 'us-east-1', got '{$this->acmRegion}'.",
            ];
        }

        // 2. Fail Fast: Require template distribution ID before requesting ACM certificate
        try {
            $this->requireTemplateDistributionId();
        } catch (\Throwable $e) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => null,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'certificate_reference' => $certArn,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }

        // 3. Request ACM Certificate in us-east-1 if not already requested
        if (!$certArn) {
            $idempotencyToken = substr(md5('cert-' . $domain->id . '-' . $hostname), 0, 32);
            $tags = [
                ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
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
        $metadata['environment'] = (string) app()->environment();
        $metadata['template_distribution_id'] = $this->templateDistributionId;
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

        if (!$distId) {
            // Idempotency / Recovery check: Paginate listDistributions to see if distribution already exists
            try {
                $existing = $this->findExistingDistributionForHostname($hostname);
            } catch (\Throwable $e) {
                return [
                    'provider' => 'standard_cloudfront',
                    'dns_target' => null,
                    'status' => BusinessStorefrontDomain::STATUS_FAILED,
                    'certificate_reference' => $certArn,
                    'domain_ownership_status' => 'failed',
                    'certificate_status' => 'issued',
                    'deployment_status' => 'failed',
                    'provider_metadata' => $metadata,
                    'error' => 'CLOUDFRONT_LIST_FAILED: Failed scanning CloudFront distributions: ' . $e->getMessage(),
                ];
            }

            if ($existing) {
                $validation = $this->validateExistingDistribution($existing['Id'], $domain, $certArn);
                if (!$validation['valid']) {
                    return [
                        'provider' => 'standard_cloudfront',
                        'dns_target' => null,
                        'status' => BusinessStorefrontDomain::STATUS_FAILED,
                        'domain_ownership_status' => 'failed',
                        'certificate_status' => 'issued',
                        'deployment_status' => 'failed',
                        'provider_metadata' => $metadata,
                        'error' => str_starts_with($validation['error'], 'DISTRIBUTION_TAG_OWNERSHIP_MISMATCH')
                            ? $validation['error']
                            : 'DOMAIN_ALIAS_CONFLICT: ' . $validation['error'],
                    ];
                }

                // Valid OrderPilot distribution recovered!
                $distId = (string) $existing['Id'];
                $dnsTarget = (string) $existing['DomainName'];
                $distStatus = (string) ($existing['Status'] ?? 'InProgress');

                $metadata['distribution_domain_name'] = $dnsTarget;
                $domain->update([
                    'provider_resource_id' => $distId,
                    'dns_target' => $dnsTarget,
                    'provider_metadata' => $metadata,
                ]);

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

            // No existing distribution found; create a new one from template
            $templateConfig = $this->getTemplateConfig();

            $distributionConfig = $this->buildDistributionConfig($domain, $templateConfig, $certArn);

            $tags = [
                'Items' => [
                    ['Key' => 'ManagedBy', 'Value' => 'OrderPilot'],
                    ['Key' => 'Purpose', 'Value' => 'StorefrontCustomDomain'],
                    ['Key' => 'Environment', 'Value' => (string) app()->environment()],
                    ['Key' => 'StorefrontDomainId', 'Value' => (string) $domain->id],
                    ['Key' => 'BusinessId', 'Value' => (string) $domain->business_id],
                    ['Key' => 'Hostname', 'Value' => (string) $domain->hostname],
                ],
            ];

            try {
                $createRes = $this->cloudFrontClient->createDistributionWithTags([
                    'DistributionConfigWithTags' => [
                        'DistributionConfig' => $distributionConfig,
                        'Tags' => $tags,
                    ],
                ]);

                $dist = $createRes['Distribution'];
                $distId = (string) $dist['Id'];
                $dnsTarget = (string) $dist['DomainName'];
                $distStatus = (string) ($dist['Status'] ?? 'InProgress');
            } catch (\Throwable $e) {
                // In case of timeout or duplicate alias collision on retry
                $recovery = $this->findExistingDistributionForHostname($hostname);
                if ($recovery) {
                    $validation = $this->validateExistingDistribution($recovery['Id'], $domain, $certArn);
                    if ($validation['valid']) {
                        $distId = (string) $recovery['Id'];
                        $dnsTarget = (string) $recovery['DomainName'];
                        $distStatus = (string) ($recovery['Status'] ?? 'InProgress');
                    } else {
                        return [
                            'provider' => 'standard_cloudfront',
                            'dns_target' => null,
                            'status' => BusinessStorefrontDomain::STATUS_FAILED,
                            'domain_ownership_status' => 'failed',
                            'certificate_status' => 'issued',
                            'deployment_status' => 'failed',
                            'provider_metadata' => $metadata,
                            'error' => str_starts_with($validation['error'], 'DISTRIBUTION_TAG_OWNERSHIP_MISMATCH')
                                ? $validation['error']
                                : 'DOMAIN_ALIAS_CONFLICT: ' . $validation['error'],
                        ];
                    }
                } else {
                    throw $e;
                }
            }

            $metadata['distribution_domain_name'] = $dnsTarget;
            $domain->update([
                'provider_resource_id' => $distId,
                'dns_target' => $dnsTarget,
                'provider_metadata' => $metadata,
            ]);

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
        $metadata['environment'] = (string) app()->environment();
        $metadata['template_distribution_id'] = $this->templateDistributionId;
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
        $distArn = (string) ($dist['ARN'] ?? '');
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

        // Security assertion: Comment must match expected OrderPilot environment marker
        $comment = (string) ($distConfig['Comment'] ?? '');
        $expectedEnv = (string) app()->environment();
        if (!str_contains($comment, "OrderPilot Storefront [{$expectedEnv}]") || !str_contains($comment, $domain->hostname)) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => $dnsTarget,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'issued',
                'deployment_status' => 'failed',
                'provider_metadata' => $metadata,
                'https_ready' => false,
                'error' => 'Distribution environment mismatch: distribution comment does not match current environment.',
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

        // Security assertion: Critical WebUI delivery identity must match template
        if ($this->templateDistributionId && (isset($distConfig['Origins']) || isset($distConfig['DefaultCacheBehavior']))) {
            $templateConfig = $this->getTemplateConfig();
            $identityCheck = $this->validateTemplateWebUiIdentity($distConfig, $templateConfig);
            if (!$identityCheck['valid']) {
                return [
                    'provider' => 'standard_cloudfront',
                    'dns_target' => $dnsTarget,
                    'status' => BusinessStorefrontDomain::STATUS_FAILED,
                    'domain_ownership_status' => 'failed',
                    'certificate_status' => 'issued',
                    'deployment_status' => 'failed',
                    'provider_metadata' => $metadata,
                    'https_ready' => false,
                    'error' => 'Template delivery identity mismatch: ' . $identityCheck['error'],
                ];
            }
        }

        // Security assertion: Dedicated custom domain distributions must not have an unexpected WebACL
        $webAclId = trim((string) ($distConfig['WebACLId'] ?? ''));
        if ($webAclId !== '') {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => $dnsTarget,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'issued',
                'deployment_status' => 'failed',
                'provider_metadata' => $metadata,
                'https_ready' => false,
                'error' => "UNEXPECTED_WEB_ACL: Dedicated distribution has unexpected WebACL '{$webAclId}' attached.",
            ];
        }

        // Security assertion: Strict ownership tags validation
        $tagCheck = $this->validateDistributionOwnershipTags($distArn, $domain);
        if (!$tagCheck['valid']) {
            return [
                'provider' => 'standard_cloudfront',
                'dns_target' => $dnsTarget,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'issued',
                'deployment_status' => 'failed',
                'provider_metadata' => $metadata,
                'https_ready' => false,
                'error' => $tagCheck['error'],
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
        // If certificate_reference is missing, start provisioning (request ACM cert)
        if (empty($domain->certificate_reference)) {
            return $this->provision($domain);
        }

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
        // Immediately dispatch async cleanup job preserving exact UUID string
        CleanupStorefrontCustomDomainInfrastructure::dispatch((string) $domain->id);

        return true;
    }

    protected function findExistingDistributionForHostname(string $hostname): ?array
    {
        $marker = null;
        do {
            $params = ['MaxItems' => '100'];
            if ($marker) {
                $params['Marker'] = $marker;
            }

            $res = $this->cloudFrontClient->listDistributions($params);

            $distList = $res['DistributionList'] ?? [];
            $items = $distList['Items'] ?? [];

            foreach ($items as $item) {
                $aliases = $item['Aliases']['Items'] ?? [];
                if (in_array($hostname, $aliases, true)) {
                    return $item;
                }
            }

            $isTruncated = (bool) ($distList['IsTruncated'] ?? false);
            $marker = $isTruncated ? ($distList['NextMarker'] ?? null) : null;
        } while ($isTruncated && $marker);

        return null;
    }

    protected function validateExistingDistribution(string $distId, BusinessStorefrontDomain $domain, string $expectedCertArn): array
    {
        try {
            $distRes = $this->cloudFrontClient->getDistribution(['Id' => $distId]);
            $dist = $distRes['Distribution'];
            $distArn = (string) ($dist['ARN'] ?? '');
            $config = $dist['DistributionConfig'];

            $aliases = $config['Aliases']['Items'] ?? [];
            if (!in_array($domain->hostname, $aliases, true)) {
                return ['valid' => false, 'error' => 'Distribution does not contain exact hostname.'];
            }

            $certArn = $config['ViewerCertificate']['ACMCertificateArn'] ?? null;
            if ($certArn !== $expectedCertArn) {
                return ['valid' => false, 'error' => 'Distribution uses a different ACM certificate.'];
            }

            $comment = (string) ($config['Comment'] ?? '');
            $expectedEnv = (string) app()->environment();
            if (!str_contains($comment, "OrderPilot Storefront [{$expectedEnv}]") || !str_contains($comment, $domain->hostname)) {
                return ['valid' => false, 'error' => 'Distribution comment does not match OrderPilot environment marker.'];
            }

            // Security assertion: Critical WebUI delivery identity must match template
            if ($this->templateDistributionId && (isset($config['Origins']) || isset($config['DefaultCacheBehavior']))) {
                $templateConfig = $this->getTemplateConfig();
                $identityCheck = $this->validateTemplateWebUiIdentity($config, $templateConfig);
                if (!$identityCheck['valid']) {
                    return $identityCheck;
                }
            }

            // Security assertion: Dedicated custom domain distributions must not have a WebACL
            $webAclId = trim((string) ($config['WebACLId'] ?? ''));
            if ($webAclId !== '') {
                return [
                    'valid' => false,
                    'error' => "UNEXPECTED_WEB_ACL: Dedicated distribution has unexpected WebACL '{$webAclId}' attached.",
                ];
            }

            // Security assertion: Strict ownership tags validation
            $tagValidation = $this->validateDistributionOwnershipTags($distArn, $domain);
            if (!$tagValidation['valid']) {
                return $tagValidation;
            }

            return ['valid' => true];
        } catch (\Throwable $e) {
            return ['valid' => false, 'error' => $e->getMessage()];
        }
    }

    public function validateDistributionOwnershipTags(string $distArn, BusinessStorefrontDomain $domain): array
    {
        if (trim($distArn) === '') {
            return [
                'valid' => false,
                'error' => 'DISTRIBUTION_TAG_OWNERSHIP_MISMATCH: Distribution ARN is missing.',
            ];
        }

        try {
            $tagsRes = $this->cloudFrontClient->listTagsForResource([
                'Resource' => $distArn,
            ]);

            $tagItems = $tagsRes['Tags']['Items'] ?? [];
            $tags = [];
            foreach ($tagItems as $item) {
                if (isset($item['Key'])) {
                    $tags[$item['Key']] = (string) ($item['Value'] ?? '');
                }
            }

            $expected = [
                'ManagedBy' => 'OrderPilot',
                'Purpose' => 'StorefrontCustomDomain',
                'Environment' => (string) app()->environment(),
                'StorefrontDomainId' => (string) $domain->id,
                'BusinessId' => (string) $domain->business_id,
                'Hostname' => (string) $domain->hostname,
            ];

            foreach ($expected as $key => $expectedValue) {
                if (!isset($tags[$key]) || $tags[$key] !== $expectedValue) {
                    $actual = $tags[$key] ?? '<missing>';
                    return [
                        'valid' => false,
                        'error' => "DISTRIBUTION_TAG_OWNERSHIP_MISMATCH: Tag '{$key}' expected '{$expectedValue}', got '{$actual}'.",
                    ];
                }
            }

            return ['valid' => true];
        } catch (\Throwable $e) {
            return [
                'valid' => false,
                'error' => 'DISTRIBUTION_TAG_OWNERSHIP_MISMATCH: Failed retrieving tags for distribution: ' . $e->getMessage(),
            ];
        }
    }

    private ?array $cachedTemplateConfig = null;

    public function getTemplateConfig(): array
    {
        if ($this->cachedTemplateConfig !== null) {
            return $this->cachedTemplateConfig;
        }

        $templateId = $this->requireTemplateDistributionId();
        $templateConfigRes = $this->cloudFrontClient->getDistributionConfig(['Id' => $templateId]);
        $this->cachedTemplateConfig = (array) ($templateConfigRes['DistributionConfig'] ?? []);

        return $this->cachedTemplateConfig;
    }

    public function validateTemplateWebUiIdentity(array $candidateConfig, array $templateConfig): array
    {
        // 1. Validate Origins
        $templateOrigins = $templateConfig['Origins']['Items'] ?? [];
        $candidateOrigins = $candidateConfig['Origins']['Items'] ?? [];

        if (count($templateOrigins) === 0) {
            return ['valid' => false, 'error' => 'Template distribution has no origins configured.'];
        }

        if (count($candidateOrigins) !== count($templateOrigins)) {
            return [
                'valid' => false,
                'error' => 'Origin count mismatch: candidate has ' . count($candidateOrigins) . ', expected ' . count($templateOrigins),
            ];
        }

        $candidateOriginsById = [];
        foreach ($candidateOrigins as $candOrigin) {
            $id = (string) ($candOrigin['Id'] ?? '');
            if ($id !== '') {
                $candidateOriginsById[$id] = $candOrigin;
            }
        }

        foreach ($templateOrigins as $tmplOrigin) {
            $tmplId = (string) ($tmplOrigin['Id'] ?? '');
            if (!isset($candidateOriginsById[$tmplId])) {
                return [
                    'valid' => false,
                    'error' => "Missing expected origin ID '{$tmplId}'.",
                ];
            }

            $candOrigin = $candidateOriginsById[$tmplId];

            // Compare DomainName
            $tmplDomain = (string) ($tmplOrigin['DomainName'] ?? '');
            $candDomain = (string) ($candOrigin['DomainName'] ?? '');
            if ($candDomain !== $tmplDomain) {
                return [
                    'valid' => false,
                    'error' => "Origin DomainName mismatch for origin '{$tmplId}': expected '{$tmplDomain}', got '{$candDomain}'.",
                ];
            }

            // Compare OriginAccessControlId where used
            $tmplOac = (string) ($tmplOrigin['OriginAccessControlId'] ?? '');
            $candOac = (string) ($candOrigin['OriginAccessControlId'] ?? '');
            if ($tmplOac !== $candOac) {
                return [
                    'valid' => false,
                    'error' => "OriginAccessControlId mismatch for origin '{$tmplId}': expected '{$tmplOac}', got '{$candOac}'.",
                ];
            }
        }

        // 2. Validate DefaultCacheBehavior
        $tmplDcb = $templateConfig['DefaultCacheBehavior'] ?? [];
        $candDcb = $candidateConfig['DefaultCacheBehavior'] ?? [];

        // TargetOriginId
        $tmplTargetOrigin = (string) ($tmplDcb['TargetOriginId'] ?? '');
        $candTargetOrigin = (string) ($candDcb['TargetOriginId'] ?? '');
        if ($candTargetOrigin !== $tmplTargetOrigin) {
            return [
                'valid' => false,
                'error' => "DefaultCacheBehavior TargetOriginId mismatch: expected '{$tmplTargetOrigin}', got '{$candTargetOrigin}'.",
            ];
        }

        // CachePolicyId where present
        if (!empty($tmplDcb['CachePolicyId'])) {
            $tmplCp = (string) $tmplDcb['CachePolicyId'];
            $candCp = (string) ($candDcb['CachePolicyId'] ?? '');
            if ($candCp !== $tmplCp) {
                return [
                    'valid' => false,
                    'error' => "DefaultCacheBehavior CachePolicyId mismatch: expected '{$tmplCp}', got '{$candCp}'.",
                ];
            }
        }

        // OriginRequestPolicyId where present
        if (!empty($tmplDcb['OriginRequestPolicyId'])) {
            $tmplOrp = (string) $tmplDcb['OriginRequestPolicyId'];
            $candOrp = (string) ($candDcb['OriginRequestPolicyId'] ?? '');
            if ($candOrp !== $tmplOrp) {
                return [
                    'valid' => false,
                    'error' => "DefaultCacheBehavior OriginRequestPolicyId mismatch: expected '{$tmplOrp}', got '{$candOrp}'.",
                ];
            }
        }

        // ResponseHeadersPolicyId where present
        if (!empty($tmplDcb['ResponseHeadersPolicyId'])) {
            $tmplRhp = (string) $tmplDcb['ResponseHeadersPolicyId'];
            $candRhp = (string) ($candDcb['ResponseHeadersPolicyId'] ?? '');
            if ($candRhp !== $tmplRhp) {
                return [
                    'valid' => false,
                    'error' => "DefaultCacheBehavior ResponseHeadersPolicyId mismatch: expected '{$tmplRhp}', got '{$candRhp}'.",
                ];
            }
        }

        return ['valid' => true];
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
        $env = (string) app()->environment();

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
            'Comment' => "OrderPilot Storefront [{$env}] - {$domain->hostname}",
            'Logging' => $templateConfig['Logging'] ?? ['Enabled' => false, 'IncludeCookies' => false, 'Bucket' => '', 'Prefix' => ''],
            'PriceClass' => $templateConfig['PriceClass'] ?? 'PriceClass_All',
            'Enabled' => true,
            'ViewerCertificate' => [
                'ACMCertificateArn' => $certArn,
                'SSLSupportMethod' => 'sni-only',
                'CloudFrontDefaultCertificate' => false,
                'MinimumProtocolVersion' => 'TLSv1.2_2021',
            ],
            'Restrictions' => $templateConfig['Restrictions'] ?? ['GeoRestriction' => ['RestrictionType' => 'none', 'Quantity' => 0]],
            'WebACLId' => '',
            'HttpVersion' => $templateConfig['HttpVersion'] ?? 'http2and3',
            'IsIPV6Enabled' => (bool) ($templateConfig['IsIPV6Enabled'] ?? true),
        ];
    }
}
