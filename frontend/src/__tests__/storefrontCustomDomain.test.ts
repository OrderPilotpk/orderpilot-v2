import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const settingsSource = readFileSync(
  new URL('../features/settings/SettingsPage.tsx', import.meta.url),
  'utf8',
);

describe('Storefront Custom Domain UI Architecture & Contracts', () => {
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
});
