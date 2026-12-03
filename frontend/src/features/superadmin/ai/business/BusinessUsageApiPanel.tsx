import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  KeyRound,
  RefreshCw,
  Settings2,
  CheckCircle2,
  AlertCircle,
  XCircle,
  Eye,
  EyeOff,
  ShieldCheck,
  Server,
  Lock,
  Trash2,
  Bot,
} from 'lucide-react';
import { toast } from 'sonner';
import { adminAiApi } from '../api/adminAiApi';
import { type AiModel } from '../../../settings/api/aiUsageApi';
import { Button } from '../../../../components/ui/button';
import { Badge } from '../../../../components/ui/badge';
import { Skeleton } from '../../../../components/ui/skeleton';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from '../../../../components/ui/dialog';

export function BusinessUsageApiPanel({
  businessId,
  businessName,
}: {
  businessId: string;
  businessName: string;
}) {
  const queryClient = useQueryClient();

  // Form states
  const [providerMode, setProviderMode] = useState<'managed' | 'business_api' | null>(null);
  const [selectedModelId, setSelectedModelId] = useState<string | null | undefined>(undefined);
  const [reason, setReason] = useState<string>('');

  // BYOK key dialogs
  const [showKeyModal, setShowKeyModal] = useState<boolean>(false);
  const [apiKeyInput, setApiKeyInput] = useState<string>('');
  const [showSecret, setShowSecret] = useState<boolean>(false);
  const [showRemoveConfirm, setShowRemoveConfirm] = useState<boolean>(false);

  // Queries
  const usageQuery = useQuery({
    queryKey: ['admin-ai-business-usage', businessId],
    queryFn: () => adminAiApi.getBusinessUsage(businessId),
  });

  const modelsQuery = useQuery({
    queryKey: ['admin-ai-models'],
    queryFn: adminAiApi.getModels,
  });

  const refreshAll = () => {
    queryClient.invalidateQueries({ queryKey: ['admin-ai-business-usage', businessId] });
    queryClient.invalidateQueries({ queryKey: ['admin-ai-businesses'] });
    queryClient.invalidateQueries({ queryKey: ['admin-ai-overview'] });
  };

  // Mutations
  const updateProviderMutation = useMutation({
    mutationFn: () => {
      const mode = providerMode ?? (usageQuery.data!.ai.provider.provider_mode as 'managed' | 'business_api');
      const modelId =
        selectedModelId === undefined
          ? usageQuery.data!.ai.provider.selected_model?.id ?? null
          : selectedModelId;

      return adminAiApi.updateProvider(businessId, {
        provider_mode: mode,
        selected_model_id: modelId,
        reason: reason.trim(),
      });
    },
    onSuccess: () => {
      toast.success('AI runtime configuration updated');
      setReason('');
      refreshAll();
    },
    onError: (err: Error) => toast.error(`Configuration update failed: ${err.message}`),
  });

  const saveKeyMutation = useMutation({
    mutationFn: () => adminAiApi.saveCredential(businessId, apiKeyInput.trim()),
    onSuccess: () => {
      toast.success('Gemini API key saved & encrypted');
      setApiKeyInput('');
      setShowKeyModal(false);
      refreshAll();
    },
    onError: (err: Error) => toast.error(`Saving API key failed: ${err.message}`),
  });

  const testKeyMutation = useMutation({
    mutationFn: () => adminAiApi.verifyCredential(businessId),
    onSuccess: (res) => {
      if (res.status === 'valid') {
        toast.success('Gemini API key verified successfully');
      } else {
        toast.error(`Connection verification status: ${res.status}`);
      }
      refreshAll();
    },
    onError: (err: Error) => toast.error(`Verification failed: ${err.message}`),
  });

  const removeKeyMutation = useMutation({
    mutationFn: () => adminAiApi.removeCredential(businessId),
    onSuccess: () => {
      toast.success('BYOK credential removed');
      setShowRemoveConfirm(false);
      refreshAll();
    },
    onError: (err: Error) => toast.error(`Failed to remove credential: ${err.message}`),
  });

  if (usageQuery.isLoading || modelsQuery.isLoading) {
    return (
      <div className="space-y-5">
        <Skeleton className="h-44 rounded-2xl" />
        <Skeleton className="h-56 rounded-2xl" />
      </div>
    );
  }

  if (usageQuery.isError || modelsQuery.isError || !usageQuery.data) {
    return (
      <div className="rounded-2xl border border-danger/30 bg-danger-soft/60 p-8 text-center">
        <AlertCircle className="mx-auto h-7 w-7 text-danger" />
        <h3 className="mt-2 text-sm font-bold text-danger">Unable to load AI runtime configuration</h3>
        <p className="mt-1 text-xs text-danger">Please check permissions and retry.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => {
            usageQuery.refetch();
            modelsQuery.refetch();
          }}
          className="mt-3 rounded-lg border-danger/30 text-danger text-xs"
        >
          <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
        </Button>
      </div>
    );
  }

  const provider = usageQuery.data.ai.provider;
  const models = modelsQuery.data ?? [];

  // Filter only canonical business-selectable runtime models
  const eligibleModels = models.filter(
    (m: AiModel) =>
      m.provider === 'gemini' &&
      m.status === 'active' &&
      (m.approval_status === 'approved' || m.approval_status === undefined) &&
      (m.runtime_compatible ?? true) &&
      (m.business_selectable ?? m.enabled_for_businesses) &&
      !m.fallback_only &&
      !m.is_internal
  );

  const globalDefaultModel = models.find((m) => m.is_default);

  const activeMode = providerMode ?? (provider.provider_mode as 'managed' | 'business_api');
  const activeModelId =
    selectedModelId === undefined ? provider.selected_model?.id ?? '' : selectedModelId ?? '';


  const isOverride = Boolean(activeModelId);

  const isUsableCredential = provider.credential.configured && provider.credential.status !== 'invalid' && provider.credential.status !== 'revoked';
  const isSavedModeBYOK = provider.provider_mode === 'business_api';


  return (
    <div className="space-y-6">
      {/* Header */}
      <header className="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-4">
        <div>
          <h2 className="text-base font-bold text-ink">AI Runtime Configuration</h2>
          <p className="text-xs text-ink-muted">
            SuperAdmin runtime and provider credential controls for <strong>{businessName}</strong>.
            Tenant workspace owners cannot mutate these settings.
          </p>
        </div>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={refreshAll}
          className="rounded-lg text-xs font-semibold h-9"
        >
          <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Refresh
        </Button>
      </header>

      {/* Section 1: Provider & Model Policy */}
      <section className="rounded-2xl border border-line bg-paper p-6 space-y-5">
        <div className="flex items-center gap-2.5 border-b border-line pb-3">
          <div className="flex h-8 w-8 items-center justify-center rounded-xl bg-accent-soft text-accent">
            <Settings2 className="h-4 w-4" />
          </div>
          <div>
            <h3 className="text-sm font-bold text-ink">Runtime Execution Policy</h3>
            <p className="text-xs text-ink-muted">Configure provider infrastructure mode and model routing.</p>
          </div>
        </div>

        <div className="grid gap-4 md:grid-cols-2 text-xs">
          {/* Provider Mode Selection */}
          <div className="space-y-1.5">
            <label htmlFor="ai-provider-mode-select" className="font-semibold text-ink block">
              Provider Mode <span className="text-danger">*</span>
            </label>
            <select
              id="ai-provider-mode-select"
              value={activeMode}
              onChange={(e) => setProviderMode(e.target.value as 'managed' | 'business_api')}
              className="w-full rounded-xl border border-line bg-paper px-3 py-2 text-xs text-ink focus:border-accent focus:outline-none"
            >
              <option value="managed">Managed by OrderPilot (Platform Gemini Key)</option>
              <option value="business_api">BYOK / Business API Key (Customer Owned)</option>
            </select>
            <p className="text-xs text-ink-subtle">
              {activeMode === 'managed'
                ? 'Uses OrderPilot-managed Google Gemini credential injected from AWS Secrets Manager.'
                : 'Uses this business’s custom Gemini API key. Requires a valid API key configured below.'}
            </p>
          </div>

          {/* Model Selection */}
          <div className="space-y-1.5">
            <label htmlFor="ai-model-select" className="font-semibold text-ink block">
              Runtime Model <span className="text-danger">*</span>
            </label>
            <select
              id="ai-model-select"
              value={activeModelId}
              onChange={(e) => setSelectedModelId(e.target.value || null)}
              className="w-full rounded-xl border border-line bg-paper px-3 py-2 text-xs text-ink focus:border-accent focus:outline-none"
            >
              <option value="">
                Inherit Global Default ({globalDefaultModel?.display_name ?? 'Default'})
              </option>
              {eligibleModels.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.display_name} ({m.provider_model_id})
                </option>
              ))}
            </select>
            <p className="text-xs text-ink-subtle">
              {isOverride ? (
                <span className="text-warning font-medium">● Explicit business override active</span>
              ) : (
                <span className="text-accent-strong font-medium">
                  ● Inheriting platform global default ({globalDefaultModel?.display_name ?? 'Active'})
                </span>
              )}
            </p>
          </div>
        </div>

        {/* Reason */}
        <div className="space-y-1.5 text-xs">
          <label htmlFor="ai-config-reason-input" className="font-semibold text-ink block">
            Reason for Policy Change <span className="text-danger">*</span>
          </label>
          <input
            id="ai-config-reason-input"
            type="text"
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            placeholder="e.g., Customer requested BYOK configuration / Custom model rollout"
            maxLength={500}
            className="w-full rounded-xl border border-line px-3 py-2 text-xs text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
          />
        </div>


        {activeMode === 'business_api' && !isUsableCredential && (
          <div className="rounded-xl border border-warning/30 bg-warning-soft p-3 text-xs text-warning">
            <AlertCircle className="mb-1 h-4 w-4 text-warning" />
            <strong>Usable credential required.</strong> Please add a valid Gemini API Key before saving BYOK runtime policy.
          </div>
        )}
        <Button
          type="button"
          disabled={!reason.trim() || updateProviderMutation.isPending || (activeMode === 'business_api' && !isUsableCredential)}
          onClick={() => updateProviderMutation.mutate()}
          className="bg-accent hover:bg-accent-strong text-white rounded-lg text-xs font-semibold h-9 px-4"
        >
          {updateProviderMutation.isPending ? 'Saving Policy…' : 'Save Runtime Policy'}
        </Button>

      </section>

      {/* Section 2: Credential & BYOK State */}
      <section className="rounded-2xl border border-line bg-paper p-6 space-y-5">
        <div className="flex items-center gap-2.5 border-b border-line pb-3">
          <div className="flex h-8 w-8 items-center justify-center rounded-xl bg-accent-soft text-accent">
            <KeyRound className="h-4 w-4" />
          </div>
          <div>
            <h3 className="text-sm font-bold text-ink">Provider Credential Status</h3>
            <p className="text-xs text-ink-muted">
              {activeMode === 'managed'
                ? 'Platform-managed credential configuration.'
                : 'Customer-provided Gemini API key (BYOK).'}
            </p>
          </div>
        </div>

        {activeMode === 'managed' && (
          <div className="rounded-xl border border-line bg-counter p-4 text-xs space-y-2">
            <div className="flex items-center gap-2">
              <ShieldCheck className="h-[18px] w-[18px] text-accent" />
              <span className="font-bold text-ink">Managed Platform Credential</span>
              <Badge className="bg-accent-soft text-accent-strong text-xs font-semibold py-0 px-2">
                AWS Secrets Manager
              </Badge>
            </div>
            <p className="text-ink-muted leading-relaxed text-xs">
              This business routes AI requests through OrderPilot’s managed infrastructure. Provider API keys are never stored in the database or exposed to tenant workspaces.
            </p>
          </div>
        )}
        {(activeMode === 'business_api' || provider.credential.configured) && (
          <div className="space-y-4 text-xs">
            {/* BYOK Status Card */}
            <div className="rounded-xl border border-line bg-counter p-4 space-y-3">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <KeyRound className="h-4 w-4 text-ink" />
                  <span className="font-bold text-ink">BYOK Credential State</span>
                </div>
                <div>
                  {provider.credential.configured ? (
                    provider.credential.status === 'valid' ? (
                      <span className="inline-flex items-center gap-1 text-accent-strong font-semibold bg-accent-soft px-2.5 py-0.5 rounded-full border border-accent/30">
                        <CheckCircle2 className="h-3.5 w-3.5" /> Valid Key Configured
                      </span>
                    ) : (
                      <span className="inline-flex items-center gap-1 text-warning font-semibold bg-warning-soft px-2.5 py-0.5 rounded-full border border-warning/30">
                        <AlertCircle className="h-3.5 w-3.5" /> {provider.credential.status ?? 'Unverified'}
                      </span>
                    )
                  ) : (
                    <span className="inline-flex items-center gap-1 text-ink-muted font-medium bg-counter px-2.5 py-0.5 rounded-full border border-line">
                      <XCircle className="h-3.5 w-3.5" /> Not Configured
                    </span>
                  )}
                </div>
              </div>

              {provider.credential.configured && (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-2 border-t border-line">
                  <div>
                    <span className="text-ink-subtle block text-xs font-semibold">Masked Secret</span>
                    <span className="font-mono font-bold text-ink">
                      ••••••••{provider.credential.last_four ?? ''}
                    </span>
                  </div>
                  <div>
                    <span className="text-ink-subtle block text-xs font-semibold">Verification</span>
                    <span className="text-ink">
                      {provider.credential.verified_at
                        ? `Verified on ${new Date(provider.credential.verified_at).toLocaleString()}`
                        : 'Not yet verified against Gemini'}
                    </span>
                  </div>
                </div>
              )}
            </div>

            {/* BYOK Action Buttons */}
            <div className="flex flex-wrap items-center gap-2 pt-1">
              <Button
                type="button"
                onClick={() => {
                  setApiKeyInput('');
                  setShowKeyModal(true);
                }}
                className="bg-accent hover:bg-accent-strong text-white rounded-lg text-xs h-9 px-4 font-semibold"
              >
                <KeyRound className="mr-1.5 h-3.5 w-3.5" />
                {provider.credential.configured ? 'Replace API Key' : 'Add Gemini API Key'}
              </Button>

              {provider.credential.configured && (
                <>
                  <Button
                    type="button"
                    variant="outline"
                    onClick={() => testKeyMutation.mutate()}
                    disabled={testKeyMutation.isPending}
                    className="rounded-lg border-line text-xs h-9 px-3.5 font-semibold text-ink hover:bg-counter"
                  >
                    <RefreshCw
                      className={`mr-1.5 h-3.5 w-3.5 ${testKeyMutation.isPending ? 'animate-spin' : ''}`}
                    />
                    {testKeyMutation.isPending ? 'Testing…' : 'Test Connection'}
                  </Button>


                  <div className="flex flex-col gap-1">
                    <Button
                      type="button"
                      variant="outline"
                      disabled={isSavedModeBYOK}
                      onClick={() => setShowRemoveConfirm(true)}
                      className="rounded-lg border-danger/30 text-xs h-9 px-3.5 font-semibold text-danger hover:bg-danger-soft disabled:opacity-50"
                    >
                      <Trash2 className="mr-1.5 h-3.5 w-3.5" /> Remove Key
                    </Button>
                    {isSavedModeBYOK && (
                      <span className="text-xs text-warning font-medium">
                        Switch to Managed before removing this key.
                      </span>
                    )}
                  </div>

                </>
              )}
            </div>
          </div>
        )}
      </section>

      {/* Dialog: Add / Replace Key */}
      {showKeyModal && (
        <Dialog open={true} onOpenChange={(open) => !open && setShowKeyModal(false)}>
          <DialogContent className="max-w-md">
            <DialogHeader>
              <DialogTitle className="text-base font-bold text-ink">
                {provider.credential.configured ? 'Replace Gemini API Key' : 'Configure Gemini API Key'}
              </DialogTitle>

              <DialogDescription className="text-xs text-ink-muted">
                The API key is encrypted at rest using OrderPilot application encryption and is never returned after saving.
                {isSavedModeBYOK && provider.credential.configured && (
                  <span className="block mt-2 text-warning font-semibold">
                    Warning: Replacing this key while BYOK is actively handling traffic may temporarily leave an unverified credential handling runtime execution.
                  </span>
                )}
              </DialogDescription>

            </DialogHeader>

            <div className="space-y-3 py-2 text-xs">
              <div>
                <label htmlFor="gemini-key-input" className="block font-semibold text-ink mb-1">
                  Gemini API Key <span className="text-danger">*</span>
                </label>
                <div className="relative">
                  <input
                    id="gemini-key-input"
                    type={showSecret ? 'text' : 'password'}
                    autoComplete="new-password"
                    value={apiKeyInput}
                    onChange={(e) => setApiKeyInput(e.target.value)}
                    placeholder="AIzaSy..."
                    className="w-full rounded-xl border border-line px-3 py-2 pr-9 font-mono text-xs text-ink focus:border-accent focus:outline-none"
                  />
                  <button
                    type="button"
                    onClick={() => setShowSecret(!showSecret)}
                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-ink-subtle hover:text-ink-muted p-0.5"
                  >
                    {showSecret ? <EyeOff className="h-3.5 w-3.5" /> : <Eye className="h-3.5 w-3.5" />}
                  </button>
                </div>
              </div>
            </div>

            <DialogFooter className="gap-2 sm:gap-0">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => {
                  setApiKeyInput('');
                  setShowKeyModal(false);
                }}
                className="rounded-lg text-xs h-9"
              >
                Cancel
              </Button>
              <Button
                type="button"
                size="sm"
                disabled={apiKeyInput.trim().length < 8 || saveKeyMutation.isPending}
                onClick={() => saveKeyMutation.mutate()}
                className="bg-accent hover:bg-accent-strong text-white rounded-lg text-xs h-9"
              >
                {saveKeyMutation.isPending ? 'Saving & Encrypting…' : 'Save Key'}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}

      {/* Dialog: Remove Key Confirmation */}
      {showRemoveConfirm && (
        <Dialog open={true} onOpenChange={(open) => !open && setShowRemoveConfirm(false)}>
          <DialogContent className="max-w-md">
            <DialogHeader>
              <DialogTitle className="text-base font-bold text-danger">
                Remove BYOK Credential?
              </DialogTitle>
              <DialogDescription className="text-xs text-ink-muted">
                Removing this credential will cause customer-owned AI runtime calls for <strong>{businessName}</strong> to fail closed until a replacement key is saved or provider mode is switched to Managed.
              </DialogDescription>
            </DialogHeader>

            <DialogFooter className="gap-2 sm:gap-0">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setShowRemoveConfirm(false)}
                className="rounded-lg text-xs h-9"
              >
                Cancel
              </Button>
              <Button
                type="button"
                size="sm"
                disabled={removeKeyMutation.isPending}
                onClick={() => removeKeyMutation.mutate()}
                className="bg-danger hover:bg-danger text-white rounded-lg text-xs h-9"
              >
                {removeKeyMutation.isPending ? 'Removing…' : 'Confirm Removal'}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </div>
  );
}
