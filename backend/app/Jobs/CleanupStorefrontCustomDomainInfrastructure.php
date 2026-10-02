<?php

namespace App\Jobs;

use App\Models\BusinessStorefrontDomain;
use Aws\Acm\AcmClient;
use Aws\CloudFront\CloudFrontClient;
use Aws\Exception\AwsException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class CleanupStorefrontCustomDomainInfrastructure implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 20;

    public function backoff(): array
    {
        return [30, 60, 120, 180, 300];
    }

    public function __construct(
        public readonly string $domainId,
        public readonly ?CloudFrontClient $cloudFrontClient = null,
        public readonly ?AcmClient $acmClient = null
    ) {}

    public function handle(): void
    {
        $domain = BusinessStorefrontDomain::find($this->domainId);
        if (!$domain) {
            return;
        }

        if ($domain->provider !== 'standard_cloudfront') {
            throw new RuntimeException("INVALID_PROVIDER_FOR_CLEANUP: Domain {$domain->id} has provider '{$domain->provider}', expected 'standard_cloudfront'.");
        }

        // Never reactivate a domain during cleanup
        $domain->update([
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => false,
        ]);

        $cfClient = $this->cloudFrontClient ?: (app()->bound(CloudFrontClient::class) ? app(CloudFrontClient::class) : new CloudFrontClient([
            'version' => 'latest',
            'region' => 'us-east-1',
        ]));

        $acmRegion = (string) config('storefront.standard_cloudfront.acm_region', 'us-east-1');
        $acmClient = $this->acmClient ?: (app()->bound(AcmClient::class) ? app(AcmClient::class) : new AcmClient([
            'version' => 'latest',
            'region' => $acmRegion,
        ]));

        $distId = $domain->provider_resource_id;
        $certArn = $domain->certificate_reference;

        try {
            // ==========================================
            // Step 1: CloudFront Distribution Cleanup
            // ==========================================
            if ($distId) {
                try {
                    $distRes = $cfClient->getDistribution(['Id' => $distId]);
                    $dist = $distRes['Distribution'];
                    $distArn = (string) ($dist['ARN'] ?? '');
                    $distConfig = $dist['DistributionConfig'];

                    // Ownership validation before any mutation
                    $aliases = $distConfig['Aliases']['Items'] ?? [];
                    $viewerCertArn = $distConfig['ViewerCertificate']['ACMCertificateArn'] ?? null;
                    $comment = (string) ($distConfig['Comment'] ?? '');
                    $env = (string) app()->environment();

                    if (!in_array($domain->hostname, $aliases, true)
                        || ($certArn && $viewerCertArn !== $certArn)
                        || !str_contains($comment, "OrderPilot Storefront [{$env}]")
                        || !str_contains($comment, $domain->hostname)
                    ) {
                        throw new RuntimeException("DISTRIBUTION_OWNERSHIP_MISMATCH: CloudFront distribution {$distId} does not match domain {$domain->hostname} ownership requirements.");
                    }

                    // Security assertion: Ownership tags validation before any mutation
                    if (trim($distArn) === '') {
                        throw new RuntimeException("DISTRIBUTION_TAG_OWNERSHIP_MISMATCH: CloudFront distribution {$distId} ARN is missing.");
                    }

                    $tagsRes = $cfClient->listTagsForResource([
                        'Resource' => $distArn,
                    ]);
                    $tagItems = $tagsRes['Tags']['Items'] ?? [];
                    $cfTags = [];
                    foreach ($tagItems as $item) {
                        if (isset($item['Key'])) {
                            $cfTags[$item['Key']] = (string) ($item['Value'] ?? '');
                        }
                    }

                    $expectedTags = [
                        'ManagedBy' => 'OrderPilot',
                        'Purpose' => 'StorefrontCustomDomain',
                        'Environment' => $env,
                        'StorefrontDomainId' => (string) $domain->id,
                        'BusinessId' => (string) $domain->business_id,
                        'Hostname' => (string) $domain->hostname,
                    ];

                    foreach ($expectedTags as $k => $expectedVal) {
                        if (!isset($cfTags[$k]) || $cfTags[$k] !== $expectedVal) {
                            $actualVal = $cfTags[$k] ?? '<missing>';
                            throw new RuntimeException("DISTRIBUTION_TAG_OWNERSHIP_MISMATCH: CloudFront distribution {$distId} tag '{$k}' expected '{$expectedVal}', got '{$actualVal}'.");
                        }
                    }

                    $distConfigRes = $cfClient->getDistributionConfig(['Id' => $distId]);
                    $currentConfig = $distConfigRes['DistributionConfig'];
                    $eTag = (string) ($distConfigRes['ETag'] ?? '');

                    if ((bool) ($currentConfig['Enabled'] ?? false)) {
                        // Disable distribution
                        $currentConfig['Enabled'] = false;
                        $cfClient->updateDistribution([
                            'Id' => $distId,
                            'IfMatch' => $eTag,
                            'DistributionConfig' => $currentConfig,
                        ]);

                        $domain->update([
                            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
                            'deployment_status' => 'disabling',
                        ]);

                        $this->release(60);
                        return;
                    }

                    // Distribution is disabled. Check if deployed
                    $distStatus = (string) ($dist['Status'] ?? 'InProgress');
                    if ($distStatus !== 'Deployed') {
                        $domain->update([
                            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
                            'deployment_status' => 'disabling',
                        ]);

                        $this->release(60);
                        return;
                    }

                    // Distribution is disabled and Deployed! We can delete it.
                    $latestConfigRes = $cfClient->getDistributionConfig(['Id' => $distId]);
                    $latestETag = (string) ($latestConfigRes['ETag'] ?? $eTag);

                    $cfClient->deleteDistribution([
                        'Id' => $distId,
                        'IfMatch' => $latestETag,
                    ]);

                    $distId = null;
                    $domain->update([
                        'provider_resource_id' => null,
                        'dns_target' => null,
                        'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
                        'deployment_status' => 'deleted',
                    ]);
                } catch (AwsException $e) {
                    if ($e->getAwsErrorCode() === 'NoSuchDistribution' || str_contains($e->getMessage(), 'NoSuchDistribution')) {
                        // Idempotency: distribution was already deleted
                        $distId = null;
                        $domain->update([
                            'provider_resource_id' => null,
                            'dns_target' => null,
                            'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
                            'deployment_status' => 'deleted',
                        ]);
                    } else {
                        throw $e;
                    }
                }
            }

            // ==========================================
            // Step 2: ACM Certificate Cleanup
            // ==========================================
            if ($certArn) {
                try {
                    $certDescRes = $acmClient->describeCertificate(['CertificateArn' => $certArn]);
                    $cert = $certDescRes['Certificate'] ?? [];

                    // Safety check 1: InUseBy must be empty
                    $inUseBy = $cert['InUseBy'] ?? [];
                    if (!empty($inUseBy)) {
                        $domain->update([
                            'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
                            'last_error' => 'Certificate is still in use by edge resources.',
                        ]);

                        $this->release(60);
                        return;
                    }

                    // Safety check 2: Verify ownership tags
                    $tagsRes = $acmClient->listTagsForCertificate(['CertificateArn' => $certArn]);
                    $tagsList = $tagsRes['Tags'] ?? [];
                    $tags = [];
                    foreach ($tagsList as $t) {
                        $tags[$t['Key']] = $t['Value'];
                    }

                    $expectedEnv = (string) app()->environment();
                    if (($tags['ManagedBy'] ?? '') !== 'OrderPilot'
                        || ($tags['Purpose'] ?? '') !== 'StorefrontCustomDomain'
                        || ($tags['Environment'] ?? '') !== $expectedEnv
                        || ($tags['StorefrontDomainId'] ?? '') !== (string) $domain->id
                        || ($tags['BusinessId'] ?? '') !== (string) $domain->business_id
                        || ($tags['Hostname'] ?? '') !== (string) $domain->hostname
                    ) {
                        throw new RuntimeException("CERTIFICATE_OWNERSHIP_MISMATCH: Certificate {$certArn} tags do not match OrderPilot ownership requirements.");
                    }

                    $acmClient->deleteCertificate([
                        'CertificateArn' => $certArn,
                    ]);

                    $certArn = null;
                    $domain->update([
                        'certificate_reference' => null,
                        'certificate_status' => 'deleted',
                        'domain_ownership_status' => 'released',
                    ]);
                } catch (AwsException $e) {
                    if ($e->getAwsErrorCode() === 'ResourceNotFoundException' || str_contains($e->getMessage(), 'ResourceNotFoundException')) {
                        // Idempotency: certificate was already deleted
                        $certArn = null;
                        $domain->update([
                            'certificate_reference' => null,
                            'certificate_status' => 'deleted',
                            'domain_ownership_status' => 'released',
                        ]);
                    } else {
                        throw $e;
                    }
                }
            }

            // ==========================================
            // Step 3: Release Hostname After Complete Success
            // ==========================================
            // Only after all AWS resources are successfully verified/deleted,
            // delete the DB row so the hostname is released for future legitimate use.
            $domain->delete();

        } catch (\Throwable $e) {
            Log::error('Custom domain infrastructure cleanup failed', [
                'domain_id' => $domain->id,
                'hostname' => $domain->hostname,
                'error' => $e->getMessage(),
            ]);

            $domain->update([
                'last_error' => 'Cleanup error: ' . $e->getMessage(),
                'last_checked_at' => now(),
            ]);

            throw $e;
        }
    }
}
