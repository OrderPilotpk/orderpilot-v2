import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  SlidersHorizontal,
  Star,
  RefreshCw,
  CheckCircle2,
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

export function AiModelCatalogPanel() {
  const queryClient = useQueryClient();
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
      <div className="rounded-2xl border border-danger/30 bg-danger-soft/60 p-8 text-center">
        <AlertCircle className="mx-auto h-7 w-7 text-danger" />
        <h3 className="mt-2 text-sm font-bold text-danger">Unable to load AI model catalog</h3>
        <p className="mt-1 text-xs text-danger">Please check your connection and retry.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => modelsQuery.refetch()}
          className="mt-3 rounded-xl border-danger/30 text-danger hover:bg-danger-soft text-xs"
        >
          <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
        </Button>
      </div>
    );
  }

  const models = modelsQuery.data;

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
      <section className="rounded-2xl border border-line bg-paper p-5">
        <AiSectionHeading
          icon={SlidersHorizontal}
          title="AI Models & Catalog"
          description="Provider model catalog and internal token pricing metadata. Commercial restaurant billing rates are managed under Commercial Billing."
          action={
            <Button
              type="button"
              onClick={() => syncMutation.mutate()}
              disabled={syncMutation.isPending}
              className="bg-accent hover:bg-accent-strong text-white text-xs font-semibold rounded-xl h-9 px-4"
            >
              <RefreshCw
                className={`mr-1.5 h-3.5 w-3.5 ${syncMutation.isPending ? 'animate-spin' : ''}`}
              />
              {syncMutation.isPending ? 'Syncing Catalog…' : 'Sync Gemini Models'}
            </Button>
          }
        />
      </section>

      <section className="overflow-hidden rounded-2xl border border-line bg-paper">
        <div className="border-b border-line p-5 flex items-center justify-between">
          <div className="flex items-center gap-2.5">
            <div className="flex h-8 w-8 items-center justify-center rounded-xl bg-accent-soft text-accent">
              <Star className="h-4 w-4" />
            </div>
            <div>
              <h3 className="text-sm font-bold text-ink">Registered Models</h3>
              <p className="text-xs text-ink-muted">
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
            <thead className="border-b border-line bg-counter text-xs font-bold text-ink-muted">
              <tr>
                <th className="px-4 py-3">Model</th>
                <th className="px-4 py-3">Provider ID</th>
                <th className="px-4 py-3">Status</th>
                <th className="px-4 py-3">Approval</th>
                <th className="px-4 py-3">Business Access</th>
                <th className="px-4 py-3">Runtime Policy</th>
                <th className="px-4 py-3 text-center">Pricing</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {models.map((model) => {
                const eligible = isModelEligibleForPrimary(model);
                const isDefault = model.is_default;

                return (
                  <tr
                    key={model.id}
                    className={`hover:bg-counter transition-colors ${
                      isDefault ? 'bg-accent-soft/25' : ''
                    }`}
                  >
                    <td className="px-4 py-3">
                      <div className="flex items-center gap-2">
                        <span className="font-bold text-ink">{model.display_name}</span>
                        {isDefault && (
                          <Badge className="bg-accent hover:bg-accent-strong text-white text-xs font-bold py-0 px-2">
                            Global Default
                          </Badge>
                        )}
                      </div>
                      {model.tier && (
                        <div className="text-xs text-ink-subtle capitalize">{model.tier} tier</div>
                      )}
                    </td>

                    <td className="px-4 py-3 font-mono text-xs text-ink-muted">
                      {model.provider_model_id}
                    </td>

                    <td className="px-4 py-3">
                      <AiStatusBadge status={model.status} />
                    </td>

                    <td className="px-4 py-3">
                      {model.approval_status === 'approved' ? (
                        <span className="inline-flex items-center gap-1 text-accent-strong font-medium">
                          <CheckCircle2 className="h-3 w-3 text-accent-strong" /> Approved
                        </span>
                      ) : (
                        <span className="inline-flex items-center gap-1 text-warning font-medium">
                          <AlertCircle className="h-3 w-3 text-warning" /> Discovered / Pending
                        </span>
                      )}
                    </td>

                    <td className="px-4 py-3">
                      {model.enabled_for_businesses ? (
                        <span className="text-accent-strong font-medium">Enabled</span>
                      ) : (
                        <span className="text-ink-subtle">Unavailable</span>
                      )}
                    </td>

                    <td className="px-4 py-3 text-xs">
                      {model.fallback_only ? (
                        <span className="rounded bg-warning-soft px-1.5 py-0.5 text-warning font-semibold border border-warning/30">
                          Fallback Only
                        </span>
                      ) : model.is_internal ? (
                        <span className="rounded bg-counter px-1.5 py-0.5 text-ink-muted font-semibold">
                          Internal Only
                        </span>
                      ) : eligible ? (
                        <span className="text-ink-muted">Primary Runtime Compatible</span>
                      ) : (
                        <span className="text-ink-subtle">Incompatible</span>
                      )}
                    </td>

                    <td className="px-4 py-3 text-center">
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => setViewingPricingModel(model)}
                        className="text-xs h-7 px-2 text-ink-muted hover:text-accent hover:bg-counter"
                      >
                        <Layers className="mr-1 h-3 w-3" />
                        {model.pricing_versions?.length || 0} versions
                      </Button>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      </section>

      {viewingPricingModel && (
        <Dialog open={true} onOpenChange={(open) => !open && setViewingPricingModel(null)}>
          <DialogContent className="max-w-xl max-h-[85vh] overflow-y-auto">
            <DialogHeader>
              <DialogTitle className="text-base font-bold text-ink">
                {viewingPricingModel.display_name} — Internal Token Pricing
              </DialogTitle>
              <DialogDescription className="text-xs text-ink-muted">
                Provider catalog pricing history for <code>{viewingPricingModel.provider_model_id}</code>.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-2">
              {(!viewingPricingModel.pricing_versions ||
                viewingPricingModel.pricing_versions.length === 0) ? (
                <div className="rounded-xl border border-dashed border-line p-6 text-center text-xs text-ink-subtle">
                  No pricing version records available for this model.
                </div>
              ) : (
                viewingPricingModel.pricing_versions.map((version: PricingVersion) => (
                  <div
                    key={version.id}
                    className="rounded-xl border border-line bg-counter p-4 text-xs space-y-3"
                  >
                    <div className="flex items-center justify-between">
                      <div>
                        <span className="font-bold text-ink">Version {version.version}</span>
                        <div className="text-xs text-ink-muted flex items-center gap-1 mt-0.5">
                          <Clock className="h-3 w-3" />
                          {formatDate(version.effective_from)} →{' '}
                          {version.effective_until ? formatDate(version.effective_until) : 'Present'}
                        </div>
                      </div>
                      <AiStatusBadge status={labelize(version.status)} />
                    </div>

                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                      {pricingRows(version.pricing_data).map((row) => (
                        <div key={row.label} className="rounded-lg bg-paper border border-line p-2">
                          <div className="text-xs text-ink-subtle font-semibold">
                            {row.label}
                          </div>
                          <div className="mt-0.5 font-bold text-ink">{row.value}</div>
                        </div>
                      ))}
                    </div>

                    {version.source_url && (
                      <div className="pt-2 border-t border-line flex items-center justify-between">
                        <span className="text-xs text-ink-subtle">Official Provider Reference</span>
                        <a
                          href={version.source_url}
                          target="_blank"
                          rel="noreferrer"
                          className="inline-flex items-center gap-1 text-xs font-semibold text-accent hover:underline"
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
