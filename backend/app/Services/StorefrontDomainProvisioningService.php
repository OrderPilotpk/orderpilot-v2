<?php

namespace App\Services;

use App\Contracts\StorefrontDomainProviderInterface;
use App\Models\Business;
use App\Models\BusinessStorefrontDomain;
use App\Services\Storefront\StandardCloudFrontDomainProvider;
use App\Services\Storefront\ConfiguredTargetDomainProvider;
use App\Services\Storefront\MockDomainProvider;
use App\Support\StorefrontHostname;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class StorefrontDomainProvisioningService
{
    /**
     * Optional custom DNS resolver closure for unit and feature testing.
     * signature: fn (string $hostname, int $type): array
     */
    public static ?\Closure $dnsResolver = null;

    public function __construct(
        private readonly ?StorefrontDomainProviderInterface $provider = null,
    ) {
    }

    public static function resolveConfiguredTarget(): ?string
    {
        $target = config('storefront.custom_domain_target');
        if (is_string($target) && trim($target) !== '') {
            return rtrim(strtolower(trim($target)), '.');
        }

        if (app()->environment('testing')) {
            return 'storefront.orderpilot.pk';
        }

        // Deployed environments (both staging AND production) must fail closed
        // if custom domain target/provider is missing, rather than silently falling back.
        return null;
    }

    public function getConfiguredProvider(): StorefrontDomainProviderInterface
    {
        if ($this->provider) {
            return $this->provider;
        }

        $configuredProvider = (string) config('storefront.provider', 'configured_target');

        // If mock provider is bound in testing container without explicit config override
        if ($configuredProvider === 'configured_target' && app()->bound(StorefrontDomainProviderInterface::class)) {
            $bound = app(StorefrontDomainProviderInterface::class);
            if ($bound instanceof MockDomainProvider) {
                return $bound;
            }
        }

        return $this->createProviderInstance($configuredProvider);
    }

    public function resolveProviderForDomain(BusinessStorefrontDomain $domain): StorefrontDomainProviderInterface
    {
        $providerKey = $domain->provider;
        if (!empty($providerKey)) {
            return $this->createProviderInstance((string) $providerKey);
        }

        // For legacy rows where provider is NULL, use the currently configured provider as migration/revalidation provider
        $configuredProvider = (string) config('storefront.provider', 'configured_target');
        $instance = $this->createProviderInstance($configuredProvider);

        // Persist the selected provider onto the legacy row
        $domain->update(['provider' => $configuredProvider]);

        return $instance;
    }

    public function getProvider(?BusinessStorefrontDomain $domain = null): StorefrontDomainProviderInterface
    {
        if ($domain !== null) {
            return $this->resolveProviderForDomain($domain);
        }

        return $this->getConfiguredProvider();
    }

    public function createProviderInstance(string $providerKey): StorefrontDomainProviderInterface
    {
        if ($providerKey === 'standard_cloudfront') {
            return app()->bound(StandardCloudFrontDomainProvider::class)
                ? app(StandardCloudFrontDomainProvider::class)
                : new StandardCloudFrontDomainProvider();
        }

        if ($providerKey === 'mock') {
            return app()->bound(MockDomainProvider::class)
                ? app(MockDomainProvider::class)
                : (app()->bound(StorefrontDomainProviderInterface::class) ? app(StorefrontDomainProviderInterface::class) : new MockDomainProvider());
        }

        if ($providerKey === 'configured_target') {
            return app()->bound(ConfiguredTargetDomainProvider::class)
                ? app(ConfiguredTargetDomainProvider::class)
                : new ConfiguredTargetDomainProvider();
        }

        throw new RuntimeException("UNSUPPORTED_STOREFRONT_DOMAIN_PROVIDER: Provider '{$providerKey}' is not supported. Supported values: standard_cloudfront, configured_target, mock.");
    }

    public function provision(Business $business, string $hostname): BusinessStorefrontDomain
    {
        $normalized = StorefrontHostname::normalize($hostname);
        $baseDomain = StorefrontHostname::normalize((string) config('storefront.base_domain', 'orderpilot.pk'));

        if ($normalized === $baseDomain || str_ends_with($normalized, '.' . $baseDomain)) {
            throw new InvalidArgumentException('Use a custom domain owned by your restaurant, not an OrderPilot domain.');
        }

        // Query existing hostname row before selecting provider
        $existingDomain = BusinessStorefrontDomain::query()
            ->where('hostname', $normalized)
            ->first();

        if ($existingDomain) {
            if ($existingDomain->business_id !== $business->id) {
                throw new RuntimeException('DOMAIN_ALREADY_IN_USE');
            }

            // Block re-add while cleanup is in progress
            if (in_array($existingDomain->status, [
                BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
                BusinessStorefrontDomain::STATUS_PENDING_DELETION,
            ], true)) {
                throw new RuntimeException('DOMAIN_CLEANUP_IN_PROGRESS');
            }

            // Re-promoting an existing active alias: do not re-provision ACM or CloudFront
            if ($existingDomain->status === BusinessStorefrontDomain::STATUS_ACTIVE && $existingDomain->is_active && $existingDomain->is_verified) {
                if ($existingDomain->is_primary) {
                    return $existingDomain;
                }

                return DB::transaction(function () use ($business, $existingDomain) {
                    BusinessStorefrontDomain::query()
                        ->where('business_id', $business->id)
                        ->where('is_primary', true)
                        ->where('id', '!=', $existingDomain->id)
                        ->update(['is_primary' => false]);

                    $existingDomain->update([
                        'is_primary' => true,
                        'last_checked_at' => now(),
                    ]);

                    return $existingDomain->fresh();
                });
            }

            // Existing domain for same business: resolve provider from row
            $provider = $this->resolveProviderForDomain($existingDomain);
            $providerKey = (string) $existingDomain->provider;
        } else {
            // Brand new hostname row: use currently configured provider
            $provider = $this->getConfiguredProvider();
            $providerKey = (string) config('storefront.provider', 'configured_target');
            if ($provider instanceof MockDomainProvider) {
                $providerKey = 'mock';
            } elseif ($provider instanceof StandardCloudFrontDomainProvider) {
                $providerKey = 'standard_cloudfront';
            } elseif ($provider instanceof ConfiguredTargetDomainProvider) {
                $providerKey = 'configured_target';
            }
        }

        // 1. Transaction 1: Create or update domain row in pending_provisioning status
        $domain = DB::transaction(function () use ($business, $normalized, $providerKey, $existingDomain) {
            $currentPrimary = BusinessStorefrontDomain::query()
                ->where('business_id', $business->id)
                ->where('is_primary', true)
                ->first();

            if ($currentPrimary && (!$existingDomain || $currentPrimary->id !== $existingDomain->id)) {
                // Demote old primary to alias
                $currentPrimary->update(['is_primary' => false]);
            }

            $domain = $existingDomain ?: BusinessStorefrontDomain::query()->firstOrNew(['hostname' => $normalized]);
            $domain->business_id = $business->id;
            $domain->hostname = $normalized;
            $domain->provider = $providerKey;
            $domain->is_primary = true;
            $domain->status = BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING;
            $domain->is_active = false;
            $domain->is_verified = false;
            $domain->verified_at = null;
            $domain->last_checked_at = now();
            $domain->save();

            return $domain;
        });

        // 2. Provider operation OUTSIDE the database transaction
        try {
            $providerResult = $provider->provision($domain);
        } catch (\Throwable $e) {
            $providerResult = [
                'provider' => $providerKey,
                'dns_target' => $domain->dns_target,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }

        // 3. Transaction 2: Update provider IDs and status in a short second transaction
        DB::transaction(function () use ($domain, $providerResult, $providerKey) {
            $domain->refresh();

            // Determine dns_target preserving existing where present
            $target = $providerResult['dns_target'] ?? $domain->dns_target;
            if (!$target && ($providerKey === 'configured_target' || ($providerResult['provider'] ?? '') === 'configured_target')) {
                $target = self::resolveConfiguredTarget();
            }

            $domain->dns_target = $target;
            $domain->provider = $providerResult['provider'] ?? $providerKey;
            $domain->provider_resource_id = $providerResult['provider_resource_id'] ?? $domain->provider_resource_id;
            $domain->provider_connection_group_id = $providerResult['provider_connection_group_id'] ?? $domain->provider_connection_group_id;
            $domain->certificate_reference = $providerResult['certificate_reference'] ?? $domain->certificate_reference;
            $domain->domain_ownership_status = $providerResult['domain_ownership_status'] ?? ($domain->domain_ownership_status ?: 'pending');
            $domain->certificate_status = $providerResult['certificate_status'] ?? ($domain->certificate_status ?: 'pending');
            $domain->deployment_status = $providerResult['deployment_status'] ?? ($domain->deployment_status ?: 'pending');
            $domain->provider_metadata = $providerResult['provider_metadata'] ?? $domain->provider_metadata;
            $domain->status = $providerResult['status'] ?? BusinessStorefrontDomain::STATUS_PENDING_DNS;
            $domain->last_error = $providerResult['error'] ?? null;
            $domain->last_checked_at = now();
            $domain->save();
        });

        return $domain->fresh();
    }

    public function diagnose(BusinessStorefrontDomain $domain): array
    {
        // 1. Consult provider first
        $providerResult = $this->resolveProviderForDomain($domain)->inspect($domain);
        $providerStatus = $providerResult['status'] ?? BusinessStorefrontDomain::STATUS_PENDING_DNS;
        $ownershipStatus = $providerResult['domain_ownership_status'] ?? 'pending';
        $certStatus = $providerResult['certificate_status'] ?? 'pending';
        $deployStatus = $providerResult['deployment_status'] ?? 'pending';
        $httpsReady = (bool) ($providerResult['https_ready'] ?? false);
        $providerError = $providerResult['error'] ?? null;
        $providerMetadata = $providerResult['provider_metadata'] ?? $domain->provider_metadata ?? [];
        $certValidationRecord = $providerMetadata['certificate_validation_record'] ?? null;

        $expectedTarget = $providerResult['dns_target'] ?? $domain->dns_target ?: self::resolveConfiguredTarget();

        if (!$expectedTarget && $providerStatus === BusinessStorefrontDomain::STATUS_FAILED) {
            return [
                'hostname' => $domain->hostname,
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'expected_dns_target' => null,
                'observed_dns_records' => [],
                'dns_matches' => false,
                'domain_ownership_status' => 'failed',
                'certificate_status' => 'failed',
                'deployment_status' => 'failed',
                'provider_status' => 'failed',
                'https_ready' => false,
                'certificate_validation_record' => $certValidationRecord,
                'last_checked_at' => now()->toISOString(),
                'action_required' => $providerError ?: 'Custom storefront domain target is not configured for this environment.',
                'diagnostic_code' => 'TARGET_NOT_CONFIGURED',
            ];
        }

        if (!$expectedTarget) {
            return [
                'hostname' => $domain->hostname,
                'status' => $providerStatus === BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE ? BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE : BusinessStorefrontDomain::STATUS_FAILED,
                'expected_dns_target' => null,
                'observed_dns_records' => [],
                'dns_matches' => false,
                'domain_ownership_status' => $ownershipStatus,
                'certificate_status' => $certStatus,
                'deployment_status' => $deployStatus,
                'provider_status' => $providerStatus,
                'https_ready' => false,
                'certificate_validation_record' => $certValidationRecord,
                'last_checked_at' => now()->toISOString(),
                'action_required' => $providerStatus === BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE
                    ? 'Add the ACM CNAME validation record in DNS to verify domain ownership with AWS.'
                    : ($providerError ?: 'Custom storefront domain target is not configured for this environment.'),
                'diagnostic_code' => $providerStatus === BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE ? 'CERTIFICATE_VALIDATION_PENDING' : 'TARGET_NOT_CONFIGURED',
            ];
        }

        $expectedNormalized = rtrim(strtolower($expectedTarget), '.');
        $observedRecords = $this->fetchDnsRecords($domain->hostname);

        $cnameRecords = array_values(array_filter($observedRecords, fn ($r) => ($r['type'] ?? '') === 'CNAME'));
        $aRecords = array_values(array_filter($observedRecords, fn ($r) => in_array($r['type'] ?? '', ['A', 'AAAA'], true)));

        $dnsMatches = false;
        $diagnosticCode = 'UNKNOWN';
        $actionRequired = null;

        if (!empty($cnameRecords)) {
            $matchingCname = collect($cnameRecords)->first(function (array $rec) use ($expectedNormalized) {
                return rtrim(strtolower((string) ($rec['target'] ?? '')), '.') === $expectedNormalized;
            });

            if ($matchingCname) {
                $dnsMatches = true;
                $diagnosticCode = 'DNS_MATCH';
            } else {
                $observedTarget = rtrim(strtolower((string) ($cnameRecords[0]['target'] ?? 'unknown')), '.');
                $diagnosticCode = 'WRONG_CNAME_TARGET';
                $actionRequired = "CNAME record points to {$observedTarget}, but must point to {$expectedTarget}.";
            }
        } elseif (!empty($aRecords)) {
            $isCloudflare = $this->detectCloudflareProxy($aRecords);
            if ($isCloudflare) {
                $diagnosticCode = 'CLOUDFLARE_PROXY_DETECTED';
                $actionRequired = 'Cloudflare proxy (orange cloud) is active. Temporarily change the record to "DNS only" (grey cloud) so SSL verification and CDN routing can complete.';
            } else {
                $ips = implode(', ', array_slice(array_column($aRecords, 'ip'), 0, 3));
                $diagnosticCode = 'CONFLICTING_DNS_RECORD';
                $actionRequired = "Hostname has an A record pointing to [{$ips}]. Replace the A record with a CNAME record pointing to {$expectedTarget}.";
            }
        } else {
            $diagnosticCode = 'NO_DNS_RECORDS';
            $actionRequired = "No DNS record found for {$domain->hostname}. Add a CNAME record pointing to {$expectedTarget}.";
        }

        // Determine unified lifecycle status
        $finalStatus = BusinessStorefrontDomain::STATUS_PENDING_DNS;
        if ($providerError && $providerStatus === BusinessStorefrontDomain::STATUS_FAILED) {
            $finalStatus = BusinessStorefrontDomain::STATUS_FAILED;
            $diagnosticCode = 'PROVIDER_FAILED';
            $actionRequired = $actionRequired ?: $providerError;
        } elseif ($certStatus !== 'issued' && ($providerStatus === BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE || $providerStatus === BusinessStorefrontDomain::STATUS_PENDING_PROVISIONING)) {
            $finalStatus = BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE;
            $diagnosticCode = 'CERTIFICATE_VALIDATION_PENDING';
            $actionRequired = 'Add the ACM CNAME validation record in DNS to verify domain ownership with AWS.';
        } elseif ($deployStatus !== 'deployed' && ($providerStatus === BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT)) {
            $finalStatus = BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT;
            $diagnosticCode = 'DISTRIBUTION_DEPLOYING';
            $actionRequired = 'SSL certificate issued. Dedicated CloudFront distribution is deploying.';
        } elseif (!$dnsMatches) {
            $finalStatus = BusinessStorefrontDomain::STATUS_PENDING_DNS;
        } elseif ($httpsReady || $providerStatus === BusinessStorefrontDomain::STATUS_ACTIVE) {
            $finalStatus = BusinessStorefrontDomain::STATUS_ACTIVE;
            $diagnosticCode = 'DNS_MATCH';
            $actionRequired = null;
        }

        return [
            'hostname' => $domain->hostname,
            'status' => $finalStatus,
            'expected_dns_target' => $expectedTarget,
            'observed_dns_records' => $observedRecords,
            'dns_matches' => $dnsMatches,
            'domain_ownership_status' => $ownershipStatus,
            'certificate_status' => $certStatus,
            'deployment_status' => $deployStatus,
            'provider_status' => $providerStatus,
            'https_ready' => $httpsReady,
            'certificate_validation_record' => $certValidationRecord,
            'last_checked_at' => now()->toISOString(),
            'action_required' => $actionRequired,
            'diagnostic_code' => $diagnosticCode,
        ];
    }

    public function verify(BusinessStorefrontDomain $domain): array
    {
        // 1. Trigger provider verification / progression
        $providerResult = $this->resolveProviderForDomain($domain)->verify($domain);

        // Update provider fields from verification attempt
        $domain->update([
            'dns_target' => $providerResult['dns_target'] ?? $domain->dns_target,
            'provider_resource_id' => $providerResult['provider_resource_id'] ?? $domain->provider_resource_id,
            'certificate_reference' => $providerResult['certificate_reference'] ?? $domain->certificate_reference,
            'domain_ownership_status' => $providerResult['domain_ownership_status'] ?? $domain->domain_ownership_status,
            'certificate_status' => $providerResult['certificate_status'] ?? $domain->certificate_status,
            'deployment_status' => $providerResult['deployment_status'] ?? $domain->deployment_status,
            'provider_metadata' => $providerResult['provider_metadata'] ?? $domain->provider_metadata,
            'last_error' => $providerResult['error'] ?? null,
            'last_checked_at' => now(),
        ]);

        $diagnostics = $this->diagnose($domain);

        if ($diagnostics['status'] === BusinessStorefrontDomain::STATUS_ACTIVE) {
            $domain->update([
                'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
                'is_active' => true,
                'is_verified' => true,
                'is_primary' => true,
                'verified_at' => $domain->verified_at ?: now(),
                'domain_ownership_status' => 'verified',
                'certificate_status' => 'issued',
                'deployment_status' => 'deployed',
                'last_checked_at' => now(),
                'last_error' => null,
            ]);
            $diagnostics['status'] = BusinessStorefrontDomain::STATUS_ACTIVE;
            $diagnostics['https_ready'] = true;
            $diagnostics['action_required'] = null;
        } elseif ($diagnostics['status'] === BusinessStorefrontDomain::STATUS_FAILED) {
            $domain->update([
                'status' => BusinessStorefrontDomain::STATUS_FAILED,
                'is_active' => false,
                'is_verified' => false,
                'last_checked_at' => now(),
                'last_error' => $diagnostics['action_required'] ?? $providerResult['error'] ?? 'Provider verification failed',
            ]);
            $diagnostics['status'] = BusinessStorefrontDomain::STATUS_FAILED;
        } else {
            $domain->update([
                'status' => $diagnostics['status'],
                'is_active' => false,
                'is_verified' => false,
                'last_checked_at' => now(),
                'last_error' => $diagnostics['action_required'],
            ]);
        }

        return $diagnostics;
    }

    public function deactivate(BusinessStorefrontDomain $domain): void
    {
        $provider = $this->resolveProviderForDomain($domain);

        $domain->update([
            'is_active' => false,
            'is_verified' => false,
            'is_primary' => false,
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DEACTIVATION,
            'last_checked_at' => now(),
        ]);

        $provider->deactivate($domain);
    }

    protected function fetchDnsRecords(string $hostname): array
    {
        if (self::$dnsResolver instanceof \Closure) {
            return (array) call_user_func(self::$dnsResolver, $hostname, DNS_ALL);
        }

        $records = [];
        $cnameRecords = @dns_get_record($hostname, DNS_CNAME) ?: [];
        foreach ($cnameRecords as $rec) {
            $records[] = [
                'type' => 'CNAME',
                'target' => $rec['target'] ?? null,
                'host' => $rec['host'] ?? $hostname,
                'ttl' => $rec['ttl'] ?? 300,
            ];
        }

        $aRecords = @dns_get_record($hostname, DNS_A) ?: [];
        foreach ($aRecords as $rec) {
            $records[] = [
                'type' => 'A',
                'ip' => $rec['ip'] ?? null,
                'host' => $rec['host'] ?? $hostname,
                'ttl' => $rec['ttl'] ?? 300,
            ];
        }

        $aaaaRecords = @dns_get_record($hostname, DNS_AAAA) ?: [];
        foreach ($aaaaRecords as $rec) {
            $records[] = [
                'type' => 'AAAA',
                'ipv6' => $rec['ipv6'] ?? null,
                'host' => $rec['host'] ?? $hostname,
                'ttl' => $rec['ttl'] ?? 300,
            ];
        }

        return $records;
    }

    protected function detectCloudflareProxy(array $aRecords): bool
    {
        foreach ($aRecords as $rec) {
            $ip = (string) ($rec['ip'] ?? '');
            if ($ip === '') {
                continue;
            }
            // Standard Cloudflare IPv4 ranges include 104.16.0.0/12, 172.64.0.0/13, 162.158.0.0/15, 108.162.192.0/18
            if (preg_match('/^(?:104\.(?:1[6-9]|2[0-9]|3[0-1])|172\.(?:6[4-9]|7[0-1])|162\.15[8-9]|108\.162|198\.41\.(?:12[8-9]|1[3-9][0-9]|2[0-5][0-9]))\./', $ip)) {
                return true;
            }
        }
        return false;
    }
}
