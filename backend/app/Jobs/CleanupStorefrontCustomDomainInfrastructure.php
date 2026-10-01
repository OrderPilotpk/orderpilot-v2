<?php

namespace App\Jobs;

use App\Models\BusinessStorefrontDomain;
use Aws\Acm\AcmClient;
use Aws\CloudFront\CloudFrontClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CleanupStorefrontCustomDomainInfrastructure implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 30;
    public int $backoff = 30;

    public function __construct(
        public readonly string|int $domainId,
        public readonly ?CloudFrontClient $cloudFrontClient = null,
        public readonly ?AcmClient $acmClient = null
    ) {}

    public function handle(): void
    {
        $domain = BusinessStorefrontDomain::find($this->domainId);
        if (!$domain) {
            return;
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
            // Step 1: Handle CloudFront Distribution Cleanup
            if ($distId) {
                $distConfigRes = $cfClient->getDistributionConfig(['Id' => $distId]);
                $distConfig = $distConfigRes['DistributionConfig'];
                $eTag = (string) ($distConfigRes['ETag'] ?? '');

                if ((bool) ($distConfig['Enabled'] ?? false)) {
                    // Disable distribution
                    $distConfig['Enabled'] = false;
                    $cfClient->updateDistribution([
                        'Id' => $distId,
                        'IfMatch' => $eTag,
                        'DistributionConfig' => $distConfig,
                    ]);

                    $domain->update([
                        'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
                        'deployment_status' => 'disabling',
                    ]);

                    // Release back to queue to wait for deployment
                    $this->release(30);
                    return;
                }

                // Distribution is disabled. Check if deployed
                $distRes = $cfClient->getDistribution(['Id' => $distId]);
                $distStatus = (string) ($distRes['Distribution']['Status'] ?? 'InProgress');

                if ($distStatus !== 'Deployed') {
                    $domain->update([
                        'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
                        'deployment_status' => 'disabling',
                    ]);

                    $this->release(30);
                    return;
                }

                // Distribution is disabled and Deployed! We can delete it.
                // Fetch latest ETag before deletion
                $latestConfigRes = $cfClient->getDistributionConfig(['Id' => $distId]);
                $latestETag = (string) ($latestConfigRes['ETag'] ?? $eTag);

                $cfClient->deleteDistribution([
                    'Id' => $distId,
                    'IfMatch' => $latestETag,
                ]);

                $domain->update([
                    'provider_resource_id' => null,
                    'dns_target' => null,
                    'status' => BusinessStorefrontDomain::STATUS_PENDING_DELETION,
                    'deployment_status' => 'deleted',
                ]);
            }

            // Step 2: Handle ACM Certificate Cleanup (only after distribution is deleted)
            if ($certArn) {
                // Safety check: ensure certificate belongs to this domain record
                $acmClient->deleteCertificate([
                    'CertificateArn' => $certArn,
                ]);

                $domain->update([
                    'certificate_reference' => null,
                    'certificate_status' => 'deleted',
                    'domain_ownership_status' => 'released',
                ]);
            }

            $domain->update([
                'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
                'last_error' => null,
                'last_checked_at' => now(),
            ]);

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
