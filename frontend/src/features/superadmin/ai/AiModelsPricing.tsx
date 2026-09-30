import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  SlidersHorizontal,
  Star,
  RefreshCw,
  Info,
  CheckCircle2,
  XCircle,
  AlertCircle,
  Clock,
  Layers,
  ExternalLink,
} from 'lucide-react';
import { toast } from 'sonner';
import { adminAiApi } from './api/adminAiApi';
import { AiSectionHeading, AiStatusBadge } from './AiUsageUi';
import { labelize, pricingRows } from './api/adminAiViewModels';
import { type AiModel, type PricingVersion, formatDate } from '../../settings/api/aiUsageApi';
import { Button } from '../../../components/ui/button';
import { Badge } from '../../../components/ui/badge';
import { Skeleton } from '../../../components/ui/skeleton';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from '../../../components/ui/dialog';

export function AiModelsPricing() {
  const queryClient = useQueryClient();
  const [selectedModelForDefault, setSelectedModelForDefault] = useState<AiModel | null>(null);
  const [defaultReason, setDefaultReason] = useState<string>('');
  const [viewingPricingModel, setViewingPricingModel] = useState<AiModel | null>(null);

  const modelsQuery = useQuery({
    queryKey: ['admin-ai-models'],
    queryFn: adminAiApi.getModels,
  });

  const syncMutation = useMutation({
    mutationFn: adminAiApi.discoverModels,
    onSuccess: (data) => {
      toast.success(`Synced Gemini catalog: ${data.discovered} discovered, ${data.updated} updated`);
      queryClient.invalidateQueries({ queryKey: ['admin-ai-models'] });
    },
    onError: (err: Error) => {
      toast.error(`Model synchronization failed: ${err.message}`);
    },
  });

  const setDefaultMutation = useMutation({
    mutationFn: ({ modelId, reason }: { modelId: string; reason: string }) =>
      adminAiApi.setDefaultModel(modelId, reason),
    onSuccess: (updated) => {
      toast.success(`Global default model set to ${updated.display_name}`);
      setSelectedModelForDefault(null);
      setDefaultReason('');
      queryClient.invalidateQueries({ queryKey: ['admin-ai-models'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-settings'] });
      queryClient.invalidateQueries({ queryKey: ['admin-ai-businesses'] });
    },
    onError: (err: Error) => {
      toast.error(`Failed to update default model: ${err.message}`);
    },
  });

  if (modelsQuery.isLoading) {
    return (
      <div className="space-y-4">
        <Skeleton className="h-28 rounded-2xl" />
        <Skeleton className="h-96 rounded-2xl" />
      </div>
    );
  }

  if (modelsQuery.isError || !modelsQuery.data) {
    return (
      <div className="rounded-2xl border border-rose-200 bg-rose-50/60 p-8 text-center">
        <AlertCircle className="mx-auto h-7 w-7 text-rose-600" />
        <h3 className="mt-2 text-sm font-bold text-rose-800">Unable to load AI model catalog</h3>
        <p className="mt-1 text-xs text-rose-600">Please check your connection and retry.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => modelsQuery.refetch()}
          className="mt-3 rounded-xl border-rose-300 text-rose-700 hover:bg-rose-100 text-xs"
        >
          <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
        </Button>
      </div>
    );
  }

  const models = modelsQuery.data;

  // Canonical runtime eligibility check
  const isModelEligibleForPrimary = (m: AiModel): boolean => {
    return (
      m.provider === 'gemini' &&
      m.status === 'active' &&
      (m.approval_status === 'approved' || m.approval_status === undefined) &&
      (m.runtime_compatible ?? true) &&
      (m.business_selectable ?? m.enabled_for_businesses) &&
      !m.fallback_only &&
      !m.is_internal
    );
  };

  return (
    <div className="space-y-6">
      {/* Header section with Sync Models CTA */}
      <section className="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs">
        <AiSectionHeading
          icon={SlidersHorizontal}
          title="AI Models & Catalog"
          description="Provider model catalog and internal token pricing metadata. Commercial restaurant billing rates are managed under Commercial Billing."
          action={
            <Button
              type="button"
              onClick={() => syncMutation.mutate()}
              disabled={syncMutation.isPending}
              className="bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold rounded-xl h-9 px-4"
            >
              <RefreshCw
                className={`mr-1.5 h-3.5 w-3.5 ${syncMutation.isPending ? 'animate-spin' : ''}`}
              />
              {syncMutation.isPending ? 'Syncing Catalog…' : 'Sync Gemini Models'}
            </Button>
          }
        />
      </section>

      {/* Models Table */}
      <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
        <div className="border-b border-slate-100 p-5 flex items-center justify-between">
          <div className="flex items-center gap-2.5">
            <div className="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-50 text-[#16A34A]">
              <Star className="h-4 w-4" />
            </div>
            <div>
              <h3 className="text-sm font-bold text-slate-900">Registered Models</h3>
              <p className="text-xs text-slate-500">
                Models available in the platform catalog and their runtime eligibility.
              </p>
            </div>
          </div>
          <Badge variant="secondary" className="text-xs font-semibold">
            {models.length} Models
          </Badge>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full min-w-[1000px] text-left text-xs">
            <thead className="border-b border-slate-100 bg-slate-50/75 text-[10px] uppercase font-bold text-slate-500 tracking-wider">
              <tr>
                <th className="px-4 py-3">Model</th>
                <th className="px-4 py-3">Provider ID</th>
                <th className="px-4 py-3">Status</th>
                <th className="px-4 py-3">Approval</th>
                <th className="px-4 py-3">Business Access</th>
                <th className="px-4 py-3">Runtime Policy</th>
                <th className="px-4 py-3 text-center">Pricing</th>
                <th className="px-4 py-3 text-center">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {models.map((model) => {
                const eligible = isModelEligibleForPrimary(model);
                const isDefault = model.is_default;

                return (
                  <tr
                    key={model.id}
                    className={`hover:bg-slate-50/80 transition-colors ${
                      isDefault ? 'bg-emerald-50/25' : ''
                    }`}
                  >
                    <td className="px-4 py-3">
                      <div className="flex items-center gap-2">
                        <span className="font-bold text-slate-900">{model.display_name}</span>
                        {isDefault && (
                          <Badge className="bg-[#16A34A] hover:bg-[#15803D] text-white text-[9px] font-bold uppercase tracking-wider py-0 px-2">
                            Global Default
                          </Badge>
                        )}
                      </div>
                      {model.tier && (
                        <div className="text-[11px] text-slate-400 capitalize">{model.tier} tier</div>
                      )}
                    </td>

                    <td className="px-4 py-3 font-mono text-[11px] text-slate-600">
                      {model.provider_model_id}
                    </td>

                    <td className="px-4 py-3">
                      <AiStatusBadge status={model.status} />
                    </td>

                    <td className="px-4 py-3">
                      {model.approval_status === 'approved' ? (
                        <span className="inline-flex items-center gap-1 text-emerald-700 font-medium">
                          <CheckCircle2 className="h-3 w-3 text-emerald-600" /> Approved
                        </span>
                      ) : (
                        <span className="inline-flex items-center gap-1 text-amber-700 font-medium">
                          <AlertCircle className="h-3 w-3 text-amber-600" /> Discovered / Pending
                        </span>
                      )}
                    </td>

                    <td className="px-4 py-3">
                      {model.enabled_for_businesses ? (
                        <span className="text-emerald-700 font-medium">Enabled</span>
                      ) : (
                        <span className="text-slate-400">Unavailable</span>
                      )}
                    </td>

                    <td className="px-4 py-3 text-[11px]">
                      {model.fallback_only ? (
                        <span className="rounded bg-amber-50 px-1.5 py-0.5 text-amber-700 font-semibold border border-amber-200">
                          Fallback Only
                        </span>
                      ) : model.is_internal ? (
                        <span className="rounded bg-slate-100 px-1.5 py-0.5 text-slate-600 font-semibold">
                          Internal Only
                        </span>
                      ) : eligible ? (
                        <span className="text-slate-600">Primary Runtime Compatible</span>
                      ) : (
                        <span className="text-slate-400">Incompatible</span>
                      )}
                    </td>

                    <td className="px-4 py-3 text-center">
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => setViewingPricingModel(model)}
                        className="text-xs h-7 px-2 text-slate-600 hover:text-[#16A34A] hover:bg-slate-100"
                      >
                        <Layers className="mr-1 h-3 w-3" />
                        {model.pricing_versions?.length || 0} versions
                      </Button>
                    </td>

                    <td className="px-4 py-3 text-center">
                      {isDefault ? (
                        <span className="text-[11px] font-semibold text-[#16A34A]">Active Default</span>
                      ) : (
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          disabled={!eligible || setDefaultMutation.isPending}
                          onClick={() => {
                            setSelectedModelForDefault(model);
                            setDefaultReason('');
                          }}
                          className="rounded-xl border-slate-200 text-[11px] h-7 px-2.5 font-semibold text-slate-700 hover:bg-emerald-50 hover:text-[#16A34A] hover:border-emerald-300 disabled:opacity-40"
                          title={
                            !eligible
                              ? 'Model must be active, approved, and runtime-compatible to be set as default'
                              : undefined
                          }
                        >
                          Set Default
                        </Button>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      </section>

      {/* Dialog: Set as Global Default */}
      {selectedModelForDefault && (
        <Dialog open={true} onOpenChange={(open) => !open && setSelectedModelForDefault(null)}>
          <DialogContent className="max-w-md">
            <DialogHeader>
              <DialogTitle className="text-base font-bold text-slate-900">
                Change Global Default Model
              </DialogTitle>
              <DialogDescription className="text-xs text-slate-500">
                Set <strong>{selectedModelForDefault.display_name}</strong> (
                <code>{selectedModelForDefault.provider_model_id}</code>) as the authoritative platform
                runtime model. Businesses without an explicit override will inherit this model.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-3 py-2">
              <label htmlFor="default-reason-input" className="block text-xs font-semibold text-slate-700">
                Reason for change <span className="text-rose-500">*</span>
              </label>
              <input
                id="default-reason-input"
                type="text"
                value={defaultReason}
                onChange={(e) => setDefaultReason(e.target.value)}
                placeholder="e.g., Upgrade to Gemini 1.5 Pro runtime"
                maxLength={500}
                className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
              <p className="text-[11px] text-slate-400">
                This reason is recorded in the immutable SuperAdmin audit log.
              </p>
            </div>

            <DialogFooter className="gap-2 sm:gap-0">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setSelectedModelForDefault(null)}
                className="rounded-xl text-xs h-9"
              >
                Cancel
              </Button>
              <Button
                type="button"
                size="sm"
                disabled={!defaultReason.trim() || setDefaultMutation.isPending}
                onClick={() =>
                  setDefaultMutation.mutate({
                    modelId: selectedModelForDefault.id,
                    reason: defaultReason.trim(),
                  })
                }
                className="bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl text-xs h-9"
              >
                {setDefaultMutation.isPending ? 'Updating…' : 'Confirm Change'}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}

      {/* Dialog: Model Pricing History */}
      {viewingPricingModel && (
        <Dialog open={true} onOpenChange={(open) => !open && setViewingPricingModel(null)}>
          <DialogContent className="max-w-xl max-h-[85vh] overflow-y-auto">
            <DialogHeader>
              <DialogTitle className="text-base font-bold text-slate-900">
                {viewingPricingModel.display_name} — Internal Token Pricing
              </DialogTitle>
              <DialogDescription className="text-xs text-slate-500">
                Provider catalog pricing history for <code>{viewingPricingModel.provider_model_id}</code>.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-2">
              {(!viewingPricingModel.pricing_versions ||
                viewingPricingModel.pricing_versions.length === 0) ? (
                <div className="rounded-xl border border-dashed border-slate-200 p-6 text-center text-xs text-slate-400">
                  No pricing version records available for this model.
                </div>
              ) : (
                viewingPricingModel.pricing_versions.map((version: PricingVersion) => (
                  <div
                    key={version.id}
                    className="rounded-xl border border-slate-200 bg-slate-50/50 p-4 text-xs space-y-3"
                  >
                    <div className="flex items-center justify-between">
                      <div>
                        <span className="font-bold text-slate-900">Version {version.version}</span>
                        <div className="text-[11px] text-slate-500 flex items-center gap-1 mt-0.5">
                          <Clock className="h-3 w-3" />
                          {formatDate(version.effective_from)} →{' '}
                          {version.effective_until ? formatDate(version.effective_until) : 'Present'}
                        </div>
                      </div>
                      <AiStatusBadge status={labelize(version.status)} />
                    </div>

                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                      {pricingRows(version.pricing_data).map((row) => (
                        <div key={row.label} className="rounded-lg bg-white border border-slate-200/80 p-2">
                          <div className="text-[10px] text-slate-400 uppercase font-semibold">
                            {row.label}
                          </div>
                          <div className="mt-0.5 font-bold text-slate-900">{row.value}</div>
                        </div>
                      ))}
                    </div>

                    {version.source_url && (
                      <div className="pt-2 border-t border-slate-200/60 flex items-center justify-between">
                        <span className="text-[11px] text-slate-400">Official Provider Reference</span>
                        <a
                          href={version.source_url}
                          target="_blank"
                          rel="noreferrer"
                          className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#16A34A] hover:underline"
                        >
                          View source <ExternalLink className="h-3 w-3" />
                        </a>
                      </div>
                    )}
                  </div>
                ))
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setViewingPricingModel(null)}
                className="rounded-xl text-xs h-9"
              >
                Close
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </div>
  );
}
