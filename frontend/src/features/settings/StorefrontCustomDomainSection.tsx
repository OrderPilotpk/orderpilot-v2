import { useState, useEffect } from 'react';
import {
  Globe2,
  CheckCircle2,
  RefreshCw,
  AlertCircle,
  Loader2,
  Unlink,
  Copy,
} from 'lucide-react';
import { workspaceApi } from '../../api/workspace.api';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { ConfirmModal } from '../../components/ui/confirm-modal';

export interface StorefrontCustomDomainSectionProps {
  storefrontDomainData?: any;
  refetchStorefrontDomain?: () => Promise<any>;
  refetchTableSettings?: () => Promise<any>;
}

export function StorefrontCustomDomainSection({
  storefrontDomainData,
  refetchStorefrontDomain = async () => {},
  refetchTableSettings = async () => {},
}: StorefrontCustomDomainSectionProps) {
  const [customDomain, setCustomDomain] = useState('');
  const [isSavingCustomDomain, setIsSavingCustomDomain] = useState(false);
  const [isDisconnectModalOpen, setIsDisconnectModalOpen] = useState(false);
  const [isDisconnectingDomain, setIsDisconnectingDomain] = useState(false);
  const [domainMessage, setDomainMessage] = useState<string | null>(null);
  const [domainError, setDomainError] = useState<string | null>(null);
  const [domainDiagnostics, setDomainDiagnostics] = useState<any>(null);

  useEffect(() => {
    if (storefrontDomainData) {
      setCustomDomain(storefrontDomainData.hostname || '');
      if (storefrontDomainData.diagnostics) {
        setDomainDiagnostics(storefrontDomainData.diagnostics);
      }
    }
  }, [storefrontDomainData]);

  useEffect(() => {
    if (!domainMessage) return;
    const timeout = window.setTimeout(() => setDomainMessage(null), 4000);
    return () => window.clearTimeout(timeout);
  }, [domainMessage]);

  useEffect(() => {
    if (!domainError) return;
    const timeout = window.setTimeout(() => setDomainError(null), 6000);
    return () => window.clearTimeout(timeout);
  }, [domainError]);

  const handleSaveCustomDomain = async () => {
    setIsSavingCustomDomain(true);
    setDomainMessage(null);
    setDomainError(null);
    setDomainDiagnostics(null);
    try {
      await workspaceApi.updateStorefrontDomain(customDomain.trim() || null);
      await refetchStorefrontDomain();
      await refetchTableSettings();
      setDomainMessage(
        customDomain.trim()
          ? 'Domain saved. Configure your DNS CNAME record, then verify it.'
          : 'Custom domain removed. New QR codes will use the default URL.'
      );
    } catch (err: any) {
      setDomainError(err.message || 'Unable to save the custom domain.');
    } finally {
      setIsSavingCustomDomain(false);
    }
  };

  const handleDisconnectCustomDomain = async () => {
    setIsDisconnectingDomain(true);
    setDomainMessage(null);
    setDomainError(null);
    setDomainDiagnostics(null);

    // Step 1: Destructive disconnect mutation
    try {
      await workspaceApi.updateStorefrontDomain('');
    } catch (err: any) {
      const errorMsg =
        err?.response?.data?.message ||
        err?.message ||
        'Failed to disconnect custom domain. Please try again.';
      setDomainError(errorMsg);
      setIsDisconnectModalOpen(false);
      setIsDisconnectingDomain(false);
      return;
    }

    // Step 2: Disconnect accepted by backend
    setIsDisconnectModalOpen(false);
    setCustomDomain('');
    setDomainMessage(
      'Custom domain disconnected. OrderPilot is safely cleaning up its dedicated infrastructure in the background. You can now remove the old custom-domain CNAME records from your DNS provider.'
    );

    // Step 3: Attempt backend state convergence
    try {
      await Promise.all([
        refetchStorefrontDomain(),
        refetchTableSettings(),
      ]);
    } catch {
      setDomainError(
        'Domain disconnect was accepted, but the latest status could not be refreshed. Reload to check cleanup progress.'
      );
    } finally {
      setIsDisconnectingDomain(false);
    }
  };

  const handleVerifyCustomDomain = async () => {
    setIsSavingCustomDomain(true);
    setDomainMessage(null);
    setDomainError(null);
    try {
      const res = await workspaceApi.verifyStorefrontDomain();
      await refetchStorefrontDomain();
      await refetchTableSettings();
      if (res?.diagnostics) {
        setDomainDiagnostics(res.diagnostics);
      }
      if (res?.status === 'active') {
        setDomainMessage('Domain verified and activated. New QR codes will embed it.');
      } else if (res?.status === 'pending_certificate' || res?.status === 'pending_deployment') {
        setDomainMessage('DNS verified! SSL certificate and edge provisioning in progress. Check back shortly.');
      } else {
        setDomainMessage(res?.action_required || 'Verification updated.');
      }
    } catch (err: any) {
      if (err.details && typeof err.details === 'object') {
        setDomainDiagnostics(err.details);
      }
      setDomainError(err.message || 'DNS verification incomplete.');
      await refetchStorefrontDomain();
    } finally {
      setIsSavingCustomDomain(false);
    }
  };

  const handleCopyText = async (text: string, label: string) => {
    if (!text) return;
    try {
      await navigator.clipboard.writeText(text);
      setDomainMessage(`${label} copied to clipboard.`);
    } catch {
      setDomainError(`Unable to copy ${label.toLowerCase()}.`);
    }
  };

  const currentHost = storefrontDomainData?.hostname || '';
  const hostParts = currentHost.split('.').filter(Boolean);
  const hostPrefix = hostParts.length > 2 ? hostParts[0] : (currentHost || 'order');
  const isApex = currentHost.length > 0 && hostParts.length <= 2;
  const currentStatus = storefrontDomainData?.status || (storefrontDomainData?.is_active ? 'active' : 'pending_dns');
  const diagnostics = domainDiagnostics || storefrontDomainData?.diagnostics;
  const isCleanupInProgress = currentStatus === 'pending_deactivation' || currentStatus === 'pending_deletion';

  return (
    <div className="space-y-5 pt-7 border-t border-slate-100">
      <div className="flex items-start justify-between gap-3">
        <div className="flex items-start gap-3">
          <div className="w-9 h-9 rounded-xl bg-blue-50 border border-blue-100 flex items-center justify-center text-blue-600 shrink-0">
            <Globe2 className="w-4.5 h-4.5" />
          </div>
          <div>
            <div className="flex items-center gap-2">
              <h4 className="text-sm font-bold tracking-wide text-slate-900 uppercase">Storefront & QR Domain</h4>
              {currentHost && (
                <span
                  data-testid="domain-status-badge"
                  className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${
                  currentStatus === 'active'
                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                    : isCleanupInProgress
                      ? 'bg-amber-50 text-amber-700 border border-amber-200'
                      : currentStatus === 'pending_certificate' || currentStatus === 'pending_deployment'
                        ? 'bg-blue-50 text-blue-700 border border-blue-200'
                        : currentStatus === 'failed'
                          ? 'bg-rose-50 text-rose-700 border border-rose-200'
                          : 'bg-amber-50 text-amber-700 border border-amber-200'
                }`}>
                  {currentStatus === 'active' && <CheckCircle2 className="w-3 h-3 text-emerald-600" />}
                  {(isCleanupInProgress || currentStatus === 'pending_certificate' || currentStatus === 'pending_deployment') && <RefreshCw className="w-3 h-3 text-blue-600 animate-spin" />}
                  {currentStatus === 'pending_dns' && <AlertCircle className="w-3 h-3 text-amber-600" />}
                  {currentStatus === 'failed' && <AlertCircle className="w-3 h-3 text-rose-600" />}
                  {currentStatus === 'active' ? 'Active & Secured (HTTPS Ready)'
                    : isCleanupInProgress ? 'Disconnecting / Cleanup in progress'
                    : currentStatus === 'pending_certificate' ? 'Validating SSL Certificate'
                    : currentStatus === 'pending_deployment' ? 'Deploying Edge Distribution'
                    : currentStatus === 'failed' ? 'Setup Failed'
                    : 'DNS Setup Required'}
                </span>
              )}
            </div>
            <p className="mt-1 text-xs text-slate-500">Newly generated table QR codes will embed this verified custom domain. Existing printed QR codes will remain intact.</p>
          </div>
        </div>
      </div>

      {currentHost && !storefrontDomainData?.is_active && (
        <div className={`flex flex-col gap-3 rounded-2xl border px-4 py-3.5 ${
          isCleanupInProgress
            ? 'border-amber-200 bg-amber-50/70 text-amber-800'
            : currentStatus === 'pending_certificate' || currentStatus === 'pending_deployment'
              ? 'border-blue-200 bg-blue-50/70 text-blue-800'
              : currentStatus === 'failed'
                ? 'border-rose-200 bg-rose-50/70 text-rose-800'
                : 'border-amber-200 bg-amber-50/70 text-amber-800'
        }`}>
          <div className="flex items-start justify-between gap-4">
            <div className="flex min-w-0 items-start gap-3">
              <div className={`mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full ${
                isCleanupInProgress
                  ? 'bg-amber-100 text-amber-600'
                  : currentStatus === 'pending_certificate' || currentStatus === 'pending_deployment'
                    ? 'bg-blue-100 text-blue-600'
                    : currentStatus === 'failed'
                      ? 'bg-rose-100 text-rose-600'
                      : 'bg-amber-100 text-amber-600'
              }`}>
                {isCleanupInProgress ? <RefreshCw className="w-4 h-4 animate-spin text-amber-600" /> : <AlertCircle className="w-4 h-4" />}
              </div>
              <div className="min-w-0 text-xs">
                <p className="font-bold">
                  {isCleanupInProgress
                    ? `Disconnecting & Infrastructure Cleanup in Progress for ${currentHost}`
                    : currentStatus === 'pending_certificate'
                      ? `SSL Certificate Pending for ${currentHost}`
                      : currentStatus === 'pending_deployment'
                        ? `Edge Distribution Deploying for ${currentHost}`
                        : currentStatus === 'failed'
                          ? `Setup Issue Detected for ${currentHost}`
                          : `DNS Verification Pending for ${currentHost}`}
                </p>
                <p className="mt-1 text-slate-700">
                  {isCleanupInProgress
                    ? 'OrderPilot is safely disabling and cleaning up the dedicated CloudFront distribution and SSL certificate in the background. Your default OrderPilot storefront URL remains active.'
                    : diagnostics?.action_required || domainError || storefrontDomainData?.last_error || 'CNAME record was not found yet. Point this hostname to the OrderPilot target and try again.'}
                </p>
              </div>
            </div>
            {!isCleanupInProgress && (
              <button
                type="button"
                onClick={handleVerifyCustomDomain}
                disabled={isSavingCustomDomain || isDisconnectingDomain}
                className="shrink-0 text-xs font-semibold underline underline-offset-2 hover:opacity-80 disabled:opacity-50"
              >
                {isSavingCustomDomain ? 'Checking...' : 'Run Diagnostics'}
              </button>
            )}
          </div>

          {/* Structured Diagnostics Data */}
          {diagnostics && (
            <div className="mt-1 grid grid-cols-2 gap-2 rounded-xl border border-slate-200/80 bg-white/90 p-3 text-[11px] text-slate-600 sm:grid-cols-4">
              <div>
                <span className="block text-[9px] uppercase tracking-wide text-slate-400">DNS Target</span>
                <span className="font-mono font-medium text-slate-800">{diagnostics.expected_dns_target || '—'}</span>
              </div>
              <div>
                <span className="block text-[9px] uppercase tracking-wide text-slate-400">DNS Matches</span>
                <span className={`font-semibold ${diagnostics.dns_matches ? 'text-emerald-700' : 'text-rose-600'}`}>
                  {diagnostics.dns_matches ? 'Yes (Verified)' : 'No'}
                </span>
              </div>
              <div>
                <span className="block text-[9px] uppercase tracking-wide text-slate-400">SSL Certificate</span>
                <span className="capitalize text-slate-800">{diagnostics.certificate_status || 'Pending'}</span>
              </div>
              <div>
                <span className="block text-[9px] uppercase tracking-wide text-slate-400">HTTPS Ready</span>
                <span className={`font-semibold ${diagnostics.https_ready ? 'text-emerald-700' : 'text-amber-600'}`}>
                  {diagnostics.https_ready ? 'Ready' : 'Pending'}
                </span>
              </div>
            </div>
          )}
        </div>
      )}

      {domainMessage && (
        <div data-testid="domain-success-message" className="rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-3 text-xs text-emerald-700">
          {domainMessage}
        </div>
      )}
      {domainError && (
        <div data-testid="domain-error-message" className="rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-3 text-xs text-rose-700">
          {domainError}
        </div>
      )}
      <div>
        <label className="text-xs font-semibold text-slate-700">Custom Domain Hostname</label>
        <div className="mt-2 grid gap-2.5 lg:grid-cols-[minmax(0,1fr)_auto] items-start">
          <div className="flex h-11 min-w-0 overflow-hidden rounded-[13px] border border-slate-300 bg-white focus-within:border-blue-500 focus-within:ring-2 focus-within:ring-blue-100">
            <span className="inline-flex items-center px-4 text-sm text-slate-400 bg-slate-50/70 border-r border-slate-200 font-mono">https://</span>
            <Input
              value={customDomain}
              onChange={(e) => setCustomDomain(e.target.value)}
              placeholder="order.pizza.com"
              aria-label="Custom Domain Hostname"
              className="h-full min-w-0 border-0 rounded-none px-3 text-sm font-medium text-slate-800 focus:ring-0"
              disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress}
            />
          </div>
          <div className="flex h-11 gap-2 flex-wrap sm:flex-nowrap">
            <Button
              type="button"
              onClick={handleSaveCustomDomain}
              disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress}
              className="h-11 rounded-[13px] bg-slate-950 px-5 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
            >
              {isSavingCustomDomain ? <Loader2 className="w-4 h-4 animate-spin" /> : 'Save Domain'}
            </Button>
            <Button
              type="button"
              onClick={handleVerifyCustomDomain}
              disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress || !storefrontDomainData?.hostname}
              className="h-11 rounded-[13px] bg-blue-600 px-5 text-xs font-semibold text-white hover:bg-blue-700 disabled:opacity-50"
            >
              <CheckCircle2 className="mr-1.5 w-3.5 h-3.5" />
              Verify DNS
            </Button>
            {Boolean(currentHost && storefrontDomainData?.can_manage) && (
              <Button
                type="button"
                variant="outline"
                onClick={() => setIsDisconnectModalOpen(true)}
                disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress}
                className="h-11 rounded-[13px] border-rose-200 px-4 text-xs font-semibold text-rose-600 hover:bg-rose-50 hover:text-rose-700 hover:border-rose-300 transition-colors disabled:opacity-50"
              >
                {isDisconnectingDomain ? (
                  <>
                    <Loader2 className="mr-1.5 w-3.5 h-3.5 animate-spin" />
                    Disconnecting...
                  </>
                ) : (
                  <>
                    <Unlink className="mr-1.5 w-3.5 h-3.5" />
                    Disconnect Domain
                  </>
                )}
              </Button>
            )}
          </div>
        </div>
        <p className="mt-2 text-[11px] text-slate-400">Enter pure hostname only — omit prefixes like <code className="font-mono text-slate-500">https://</code> or trailing slashes.</p>
      </div>

      {Boolean(currentHost && storefrontDomainData?.can_manage) && (
        <ConfirmModal
          isOpen={isDisconnectModalOpen}
          onClose={() => !isDisconnectingDomain && setIsDisconnectModalOpen(false)}
          onConfirm={handleDisconnectCustomDomain}
          title="Disconnect custom domain?"
          description={`This will stop using ${currentHost} as the restaurant storefront domain. OrderPilot will safely remove the associated custom-domain infrastructure in the background. Your default OrderPilot storefront URL will remain available.`}
          confirmText="Disconnect Domain"
          cancelText="Cancel"
          variant="danger"
          isLoading={isDisconnectingDomain}
          loadingText="Disconnecting..."
        />
      )}

      {isApex && (
        <div className="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50/80 p-3 text-xs text-amber-800">
          <AlertCircle className="w-4 h-4 shrink-0 text-amber-600 mt-0.5" />
          <div>
            <strong>Apex / Root Domain Notice:</strong> Apex hostnames (e.g. <code>{currentHost}</code>) do not support standard CNAME records in most DNS providers without special ALIAS/ANAME support. We strongly recommend configuring a subdomain such as <code>menu.{currentHost}</code> or <code>order.{currentHost}</code>.
          </div>
        </div>
      )}

      {/* TWO-STEP DNS SETUP FLOW */}
      {currentHost && (() => {
        const certValidationRecord = storefrontDomainData?.certificate_validation_record || diagnostics?.certificate_validation_record;
        const isCertIssued = storefrontDomainData?.certificate_status === 'issued' || diagnostics?.certificate_status === 'issued';
        const hasDedicatedTarget = Boolean(storefrontDomainData?.dns_target);

        return (
          <div className="space-y-4">
            {/* STAGE 1: Verify Domain Ownership */}
            <div className="rounded-[14px] border border-slate-200 bg-slate-50/70 p-4 space-y-3">
              <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-2 text-xs font-bold text-slate-800">
                  {isCertIssued ? (
                    <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                  ) : (
                    <RefreshCw className="w-4 h-4 text-blue-600 animate-spin" />
                  )}
                  Stage 1: Verify Domain Ownership (SSL Certificate)
                </div>
                <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${
                  isCertIssued ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-blue-50 text-blue-700 border border-blue-200'
                }`}>
                  {isCertIssued ? 'Ownership Verified (Issued)' : 'Validation Required'}
                </span>
              </div>

              {certValidationRecord ? (
                <div className="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-white p-3 sm:grid-cols-[0.7fr_1.3fr_1.5fr_auto] sm:items-center">
                  <div>
                    <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Record Type</span>
                    <strong className="mt-1 block font-mono text-xs text-slate-800">{certValidationRecord.type || 'CNAME'}</strong>
                  </div>
                  <div>
                    <div className="flex items-center justify-between gap-1">
                      <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Name / Host</span>
                      <button type="button" onClick={() => void handleCopyText(certValidationRecord.name, 'Validation Host')} className="text-slate-400 hover:text-slate-700" title="Copy validation host"><Copy className="w-3 h-3" /></button>
                    </div>
                    <strong className="mt-1 block break-all font-mono text-xs text-slate-800">{certValidationRecord.name}</strong>
                  </div>
                  <div>
                    <div className="flex items-center justify-between gap-1">
                      <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Value / Target</span>
                      <button type="button" onClick={() => void handleCopyText(certValidationRecord.value, 'Validation Target')} className="text-slate-400 hover:text-slate-700" title="Copy validation target"><Copy className="w-3 h-3" /></button>
                    </div>
                    <strong className="mt-1 block break-all font-mono text-xs text-blue-700">{certValidationRecord.value}</strong>
                  </div>
                  <div className="sm:text-right">
                    <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Status</span>
                    <span className={`inline-block mt-1 text-[11px] font-medium capitalize ${
                      isCertIssued ? 'text-emerald-700' : 'text-blue-600'
                    }`}>{certValidationRecord.status || (isCertIssued ? 'Issued' : 'Pending')}</span>
                  </div>
                </div>
              ) : (
                <div className="p-3 rounded-xl border border-blue-100 bg-blue-50/50 text-xs text-blue-800">
                  Certificate request submitted. Click <strong>Verify DNS</strong> to check validation status and fetch your DNS ownership record.
                </div>
              )}

              <p className="text-[11px] text-slate-500">
                <strong>Note:</strong> Keep this validation record in DNS. AWS uses it to renew the certificate automatically.
              </p>
            </div>

            {/* STAGE 2: Route Your Storefront */}
            <div className={`rounded-[14px] border p-4 space-y-3 ${
              isCertIssued ? 'border-slate-200 bg-slate-50/70' : 'border-slate-200/60 bg-slate-50/30 opacity-75'
            }`}>
              <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-2 text-xs font-bold text-slate-800">
                  {currentStatus === 'active' ? (
                    <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                  ) : (
                    <Globe2 className="w-4 h-4 text-slate-500" />
                  )}
                  Stage 2: Route Your Storefront (Traffic CNAME)
                </div>
                <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${
                  currentStatus === 'active'
                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                    : isCertIssued
                    ? 'bg-amber-50 text-amber-700 border border-amber-200'
                    : 'bg-slate-100 text-slate-500 border border-slate-200'
                }`}>
                  {currentStatus === 'active'
                    ? 'Traffic Routed (Active)'
                    : isCertIssued
                    ? 'Pending Routing'
                    : 'Locked until Stage 1'}
                </span>
              </div>

              {hasDedicatedTarget ? (
                <div className="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-white p-3 sm:grid-cols-[0.7fr_1.3fr_1.5fr_auto] sm:items-center">
                  <div>
                    <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Record Type</span>
                    <strong className="mt-1 block font-mono text-xs text-slate-800">CNAME</strong>
                  </div>
                  <div>
                    <div className="flex items-center justify-between gap-1">
                      <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Host / Name</span>
                      <button type="button" onClick={() => void handleCopyText(hostPrefix, 'Host')} className="text-slate-400 hover:text-slate-700" title="Copy host"><Copy className="w-3 h-3" /></button>
                    </div>
                    <strong className="mt-1 block font-mono text-xs text-slate-800">{hostPrefix}</strong>
                  </div>
                  <div>
                    <div className="flex items-center justify-between gap-1">
                      <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Points To</span>
                      <button type="button" onClick={() => void handleCopyText(storefrontDomainData?.dns_target, 'DNS Target')} className="text-slate-400 hover:text-slate-700" title="Copy DNS target"><Copy className="w-3 h-3" /></button>
                    </div>
                    <strong className="mt-1 block break-all font-mono text-xs text-blue-700">{storefrontDomainData?.dns_target}</strong>
                  </div>
                  <div className="sm:text-right">
                    <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Status</span>
                    <span className={`inline-block mt-1 text-[11px] font-medium ${
                      currentStatus === 'active' ? 'text-emerald-700' : 'text-amber-600'
                    }`}>
                      {currentStatus === 'active' ? 'Verified' : 'Pending'}
                    </span>
                  </div>
                </div>
              ) : (
                <div className="p-3 rounded-xl border border-slate-200 bg-white/70 text-xs text-slate-500">
                  Your dedicated CloudFront distribution target will appear here once Stage 1 SSL validation is initiated.
                </div>
              )}

              <p className="text-[11px] text-slate-500">
                Point <code>{hostPrefix}</code> to your dedicated target at your DNS provider (e.g. Cloudflare, GoDaddy, Namecheap).
              </p>

              <p className="text-[11px] text-slate-500">
                <strong>Cloudflare note:</strong> If you use Cloudflare DNS, set the proxy status to <em>&quot;DNS only&quot;</em> (grey cloud) during setup so SSL validation and CDN routing can complete.
              </p>
            </div>
          </div>
        );
      })()}

      <div className="pt-2 border-t border-slate-200/60 text-xs text-slate-500">Default URL: <code className="font-mono text-emerald-700">{storefrontDomainData?.default_url || '—'}</code></div>
    </div>
  );
}
