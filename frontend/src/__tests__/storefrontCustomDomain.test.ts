import { describe, expect, it, vi, beforeEach } from 'vitest';
import { readFileSync } from 'node:fs';
import { workspaceApi } from '../api/workspace.api';
import * as httpModule from '../api/http';

const settingsSource = readFileSync(
  new URL('../features/settings/SettingsPage.tsx', import.meta.url),
  'utf8',
);

describe('Storefront Custom Domain UI Architecture & Contracts', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('contains no SaaS Manager terminology in user-facing UI or comments', () => {
    expect(settingsSource).not.toMatch(/saas manager/i);
    expect(settingsSource).not.toMatch(/distribution tenants/i);
    expect(settingsSource).not.toMatch(/connection group/i);
  });

  it('displays default storefront URL unconditionally', () => {
    expect(settingsSource).toContain('Default URL:');
    expect(settingsSource).toContain('storefrontDomainData?.default_url');
  });

  it('renders Stage 1 Certificate DNS validation instructions and values', () => {
    expect(settingsSource).toContain('Stage 1: Verify Domain Ownership (SSL Certificate)');
    expect(settingsSource).toContain('certValidationRecord');
    expect(settingsSource).toContain('Keep this validation record in DNS. AWS uses it to renew the certificate automatically.');
    expect(settingsSource).toContain('certValidationRecord.name');
    expect(settingsSource).toContain('certValidationRecord.value');
    expect(settingsSource).toContain('certValidationRecord.type');
  });

  it('renders Stage 2 Traffic DNS routing instructions and values', () => {
    expect(settingsSource).toContain('Stage 2: Route Your Storefront (Traffic CNAME)');
    expect(settingsSource).toContain('storefrontDomainData?.dns_target');
    expect(settingsSource).toContain('Cloudflare note:');
    expect(settingsSource).toContain('set the proxy status to');
    expect(settingsSource).toContain('DNS only');
    expect(settingsSource).toContain('Apex / Root Domain Notice:');
  });

  it('provides copy buttons that copy exact backend DNS names and values', () => {
    expect(settingsSource).toContain('handleCopyText(certValidationRecord.name');
    expect(settingsSource).toContain('handleCopyText(certValidationRecord.value');
    expect(settingsSource).toContain('handleCopyDnsTarget');
  });

  it('renders distinct UI states for pending certificate, deployment, traffic DNS, and active', () => {
    // Pending certificate
    expect(settingsSource).toContain("currentStatus === 'pending_certificate'");
    expect(settingsSource).toContain('Validating SSL Certificate');
    expect(settingsSource).toContain('SSL Certificate Pending for');

    // Pending deployment
    expect(settingsSource).toContain("currentStatus === 'pending_deployment'");
    expect(settingsSource).toContain('Deploying Edge Distribution');
    expect(settingsSource).toContain('Edge Distribution Deploying for');

    // Pending DNS
    expect(settingsSource).toContain("currentStatus === 'pending_dns'");
    expect(settingsSource).toContain('DNS Setup Required');

    // Active
    expect(settingsSource).toContain("currentStatus === 'active'");
    expect(settingsSource).toContain('Active & Secured (HTTPS Ready)');
  });

  it('renders explicit actionable UI for certificate or distribution failure', () => {
    expect(settingsSource).toContain("currentStatus === 'failed'");
    expect(settingsSource).toContain('Setup Failed');
    expect(settingsSource).toContain('Setup Issue Detected for');
    expect(settingsSource).toContain('diagnostics?.action_required');
  });

  describe('Disconnect Domain Feature', () => {
    it('renders Disconnect Domain button only when a hostname exists and user can manage', () => {
      expect(settingsSource).toContain('Boolean(currentHost && storefrontDomainData?.can_manage)');
      expect(settingsSource).toContain('Disconnect Domain');
      expect(settingsSource).toContain('border-rose-200');
      expect(settingsSource).toContain('text-rose-600');
    });

    it('requires explicit confirmation dialog before disconnecting and explicitly mentions hostname', () => {
      expect(settingsSource).toContain('ConfirmModal');
      expect(settingsSource).toContain('title="Disconnect custom domain?"');
      expect(settingsSource).toContain('This will stop using ${currentHost} as the restaurant storefront domain.');
      expect(settingsSource).toContain('OrderPilot will safely remove the associated custom-domain infrastructure in the background.');
      expect(settingsSource).toContain('Your default OrderPilot storefront URL will remain available.');
      expect(settingsSource).toContain('confirmText="Disconnect Domain"');
      expect(settingsSource).toContain('cancelText="Cancel"');
      expect(settingsSource).toContain('variant="danger"');
    });

    it('implements double-submit protection and renders Disconnecting... loading state', () => {
      expect(settingsSource).toContain('isDisconnectingDomain');
      expect(settingsSource).toContain('loadingText="Disconnecting..."');
      expect(settingsSource).toContain('disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress}');
    });

    it('sends exactly PUT /table-ordering/domain with empty hostname through the API client', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          hostname: null,
          default_url: 'https://test-restaurant.orderpilot.pk',
          canonical_url: 'https://test-restaurant.orderpilot.pk',
          can_manage: true,
        },
      } as any);

      const result = await workspaceApi.updateStorefrontDomain('');

      expect(mockApiClient).toHaveBeenCalledTimes(1);
      expect(mockApiClient).toHaveBeenCalledWith('/table-ordering/domain', {
        method: 'PUT',
        body: JSON.stringify({ hostname: '' }),
      });
      expect(result.hostname).toBeNull();
      expect(result.default_url).toBe('https://test-restaurant.orderpilot.pk');
    });

    it('converges state on success and shows async cleanup notice plus DNS provider advice', () => {
      expect(settingsSource).toContain('await workspaceApi.updateStorefrontDomain(\'\');');
      expect(settingsSource).toContain('await refetchStorefrontDomain();');
      expect(settingsSource).toContain('await refetchTableSettings();');
      expect(settingsSource).toContain('setIsDisconnectModalOpen(false);');
      expect(settingsSource).toContain('setCustomDomain(\'\');');
      expect(settingsSource).toContain('Custom domain disconnected. OrderPilot is safely cleaning up its dedicated infrastructure in the background.');
      expect(settingsSource).toContain('You can now remove the old custom-domain CNAME records from your DNS provider.');
    });

    it('preserves existing domain and displays error message if disconnect fails', () => {
      expect(settingsSource).toContain('setDomainError(err.message || \'Unable to disconnect the custom domain.\');');
      expect(settingsSource).toContain('setIsDisconnectModalOpen(false);');
      expect(settingsSource).toContain('setIsDisconnectingDomain(false);');
      expect(settingsSource).toContain('{domainError && <div className="rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-3 text-xs text-rose-700">{domainError}</div>}');
    });

    it('renders non-actionable cleanup-in-progress state during pending_deactivation or pending_deletion', () => {
      expect(settingsSource).toContain("currentStatus === 'pending_deactivation' || currentStatus === 'pending_deletion'");
      expect(settingsSource).toContain('Disconnecting / Cleanup in progress');
      expect(settingsSource).toContain('Disconnecting & Infrastructure Cleanup in Progress for');
      expect(settingsSource).toContain('disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress || !storefrontDomainData?.hostname}');
    });
  });
});
