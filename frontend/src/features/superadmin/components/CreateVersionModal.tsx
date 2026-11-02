import React, { useState, useEffect } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Loader2, GitCommit, AlertCircle, ArrowRight, Check, X, ShieldAlert } from 'lucide-react';
import { toast } from 'sonner';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../../../components/ui/dialog';
import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import { Switch } from '../../../components/ui/switch';
import { Badge } from '../../../components/ui/badge';
import {
  subscriptionBillingAdminApi,
  KNOWN_FEATURES,
  parsePkrToMinor,
  minorToDecimalString,
  formatPkrMinor,
  type PlanVersion,
  type AdminPlanVersionItem,
  type CreatePlanVersionPayload,
} from '../api/subscriptionBillingAdminApi';

interface CreateVersionModalProps {
  planId: string;
  planName: string;
  currentVersion: PlanVersion | null;
  latestVersion: AdminPlanVersionItem | null;
  subscriberCount: number;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onSuccess?: () => void;
}

export function CreateVersionModal({
  planId,
  planName,
  currentVersion,
  latestVersion,
  subscriberCount,
  open,
  onOpenChange,
  onSuccess,
}: CreateVersionModalProps) {
  const queryClient = useQueryClient();

  // Determine prefill source
  const draftSource = currentVersion || latestVersion;
  const isFallbackDraft = !currentVersion && Boolean(latestVersion);

  const [priceInput, setPriceInput] = useState('');
  const [staffLimit, setStaffLimit] = useState(5);
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [reason, setReason] = useState('');
  const [features, setFeatures] = useState<Record<string, boolean>>({});
  const [formError, setFormError] = useState<string | null>(null);

  useEffect(() => {
    if (open) {
      if (draftSource) {
        setPriceInput(minorToDecimalString(draftSource.price_minor));
        setStaffLimit(draftSource.staff_limit || 5);
        const featMap: Record<string, boolean> = {};
        for (const feat of KNOWN_FEATURES) {
          featMap[feat.key] = Boolean(draftSource.features?.[feat.key]);
        }
        setFeatures(featMap);
      } else {
        setPriceInput('');
        setStaffLimit(5);
        const featMap: Record<string, boolean> = {};
        for (const feat of KNOWN_FEATURES) {
          featMap[feat.key] = false;
        }
        setFeatures(featMap);
      }
      setEffectiveFrom('');
      setReason('');
      setFormError(null);
    }
  }, [open, draftSource]);

  const handleFeatureToggle = (key: string, checked: boolean) => {
    setFeatures((prev) => ({
      ...prev,
      [key]: checked,
    }));
  };

  const mutation = useMutation({
    mutationFn: async (payload: CreatePlanVersionPayload) => {
      return subscriptionBillingAdminApi.createVersion(planId, payload);
    },
    onSuccess: (data) => {
      toast.success(`Version created successfully for "${planName}"`);
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['admin-subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plan-detail', planId] });
      onOpenChange(false);
      onSuccess?.();
    },
    onError: (err: any) => {
      const msg = err?.message || 'Failed to create plan version.';
      setFormError(msg);
      toast.error(msg);
    },
  });

  const parsedNewMinor = parsePkrToMinor(priceInput);

  // Compute diffs for review summary
  const oldPriceMinor = draftSource?.price_minor ?? null;
  const oldStaffLimit = draftSource?.staff_limit ?? null;
  const nextVersion = (latestVersion?.version ?? 0) + 1;
  const previewEffectiveDate = effectiveFrom && !Number.isNaN(new Date(effectiveFrom).getTime())
    ? new Date(effectiveFrom).toLocaleString()
    : 'Select an effective date';

  const addedFeatures: string[] = [];
  const removedFeatures: string[] = [];
  for (const feat of KNOWN_FEATURES) {
    const wasOn = Boolean(draftSource?.features?.[feat.key]);
    const isOn = Boolean(features[feat.key]);
    if (!wasOn && isOn) addedFeatures.push(feat.name);
    if (wasOn && !isOn) removedFeatures.push(feat.name);
  }

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);

    if (parsedNewMinor === null || parsedNewMinor < 0) {
      setFormError('Please enter a valid monthly price in PKR.');
      return;
    }

    if (!Number.isInteger(staffLimit) || staffLimit < 1) {
      setFormError('Staff limit must be a positive integer.');
      return;
    }

    const trimmedReason = reason.trim();
    if (!trimmedReason) {
      setFormError('A version reason explaining the change is mandatory.');
      return;
    }
    if (!effectiveFrom || Number.isNaN(new Date(effectiveFrom).getTime())) {
      setFormError('Select an explicit effective date and time.');
      return;
    }

    const featuresSnapshot: Record<string, boolean> = {};
    for (const feat of KNOWN_FEATURES) {
      featuresSnapshot[feat.key] = Boolean(features[feat.key]);
    }

    const payload: CreatePlanVersionPayload = {
      price_minor: parsedNewMinor,
      currency: 'PKR',
      staff_limit: staffLimit,
      features: featuresSnapshot,
      effective_from: new Date(effectiveFrom).toISOString(),
      reason: trimmedReason,
    };

    mutation.mutate(payload);
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-xl max-h-[90vh] overflow-y-auto">
        <DialogHeader className="pb-3 border-b border-slate-100">
          <div className="flex items-center gap-2.5">
            <span className="p-2 rounded-xl bg-purple-50 text-purple-700 border border-purple-200">
              <GitCommit className="w-5 h-5" />
            </span>
            <div>
              <DialogTitle className="text-base font-bold text-slate-900">
                Create New Version — {planName}
              </DialogTitle>
              <DialogDescription className="text-xs text-slate-500">
                Deploy an immutable financial and feature version. Does not mutate historical records.
              </DialogDescription>
            </div>
          </div>
        </DialogHeader>

        {isFallbackDraft && (
          <div className="p-2.5 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-600 flex items-center gap-2">
            <AlertCircle className="w-4 h-4 text-slate-500 shrink-0" />
            <span>
              No active version found. Prefilled from latest historical/scheduled draft (v{latestVersion?.version}).
            </span>
          </div>
        )}

        <div className="p-3 rounded-xl bg-amber-50/70 border border-amber-200/80 text-xs text-amber-900 flex items-start gap-2.5">
          <ShieldAlert className="w-4 h-4 text-amber-600 mt-0.5 shrink-0" />
          <div className="space-y-0.5">
            <p className="font-semibold">Subscriber Preservation Guarantee</p>
            <p className="text-[11px] text-amber-800">
              {subscriberCount} current subscriber{subscriberCount === 1 ? '' : 's'} keep their assigned plan version. Changes apply to future eligible subscriptions.
            </p>
          </div>
        </div>

        {formError && (
          <div className="p-3 text-xs bg-rose-50 border border-rose-200 text-rose-700 rounded-xl font-medium">
            {formError}
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4 pt-1">
          {/* Price & Staff */}
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div className="space-y-1.5">
              <label className="text-xs font-semibold text-slate-700">New Monthly Price (PKR) *</label>
              <div className="relative">
                <span className="absolute left-3 top-2 text-xs font-semibold text-slate-400">Rs.</span>
                <Input
                  required
                  type="number"
                  step="0.01"
                  min="0"
                  placeholder="e.g. 9999"
                  value={priceInput}
                  onChange={(e) => setPriceInput(e.target.value)}
                  className="h-9 pl-9 text-xs font-semibold"
                />
              </div>
            </div>

            <div className="space-y-1.5">
              <label className="text-xs font-semibold text-slate-700">Staff User Limit *</label>
              <Input
                required
                type="number"
                min="1"
                value={staffLimit}
                onChange={(e) => setStaffLimit(parseInt(e.target.value, 10) || 1)}
                className="h-9 text-xs"
              />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div className="space-y-1.5">
              <label className="text-xs font-semibold text-slate-700">Effective Date & Time *</label>
              <Input
                type="datetime-local"
                required
                value={effectiveFrom}
                onChange={(e) => setEffectiveFrom(e.target.value)}
                className="h-9 text-xs"
              />
              <p className="text-[10px] text-slate-400">Choose when this catalog version becomes available for new subscriptions.</p>
            </div>

            <div className="space-y-1.5">
              <label className="text-xs font-semibold text-slate-700">Mandatory Change Reason *</label>
              <Input
                required
                placeholder="e.g. Annual pricing adjustment & new features"
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                className="h-9 text-xs"
              />
              <p className="text-[10px] text-slate-400">Audit trail description for this version.</p>
            </div>
          </div>

          {/* Features */}
          <div className="space-y-2 pt-2 border-t border-slate-100">
            <div className="flex items-center justify-between">
              <label className="text-xs font-bold text-slate-700 uppercase tracking-wider">Features Selection</label>
              <span className="text-[11px] text-slate-500">
                {Object.values(features).filter(Boolean).length} of {KNOWN_FEATURES.length} enabled
              </span>
            </div>

            <div className="space-y-2 max-h-48 overflow-y-auto pr-1">
              {KNOWN_FEATURES.map((feat) => {
                const checked = Boolean(features[feat.key]);
                return (
                  <div
                    key={feat.key}
                    onClick={() => handleFeatureToggle(feat.key, !checked)}
                    className={`flex items-center justify-between p-2 rounded-xl border transition-colors cursor-pointer text-xs ${
                      checked
                        ? 'border-purple-200 bg-purple-50/40'
                        : 'border-slate-100 bg-slate-50/50 hover:bg-slate-50'
                    }`}
                  >
                    <div>
                      <span className="font-semibold text-slate-900">{feat.name}</span>
                      <p className="text-[10px] text-slate-500">{feat.description}</p>
                    </div>
                    <Switch
                      checked={checked}
                      onCheckedChange={(c) => handleFeatureToggle(feat.key, c)}
                      onClick={(e) => e.stopPropagation()}
                    />
                  </div>
                );
              })}
            </div>
          </div>

          {/* Review / Confirmation Summary */}
          <div className="p-3 rounded-xl bg-slate-50 border border-slate-200/90 space-y-2 text-xs">
            <h5 className="font-bold text-slate-900 uppercase tracking-wider text-[10px]">Change Impact Review</h5>
            <p className="text-[11px] text-slate-600">Version v{nextVersion} · Effective {previewEffectiveDate}. New eligible signups can use it from this date when the plan is published.</p>
            <div className="grid grid-cols-2 gap-2 text-[11px]">
              <div>
                <span className="text-slate-500">Price Change:</span>
                <div className="font-semibold flex items-center gap-1.5 mt-0.5">
                  <span className="text-slate-400">{formatPkrMinor(oldPriceMinor)}</span>
                  <ArrowRight className="w-3 h-3 text-slate-400" />
                  <span className="text-slate-900">{formatPkrMinor(parsedNewMinor)}</span>
                </div>
              </div>
              <div>
                <span className="text-slate-500">Staff Limit:</span>
                <div className="font-semibold flex items-center gap-1.5 mt-0.5">
                  <span className="text-slate-400">{oldStaffLimit ?? '—'}</span>
                  <ArrowRight className="w-3 h-3 text-slate-400" />
                  <span className="text-slate-900">{staffLimit}</span>
                </div>
              </div>
            </div>

            {(addedFeatures.length > 0 || removedFeatures.length > 0) && (
              <div className="pt-2 border-t border-slate-200 flex flex-wrap gap-1 text-[10px]">
                {addedFeatures.map((f) => (
                  <Badge key={f} className="border-emerald-200 bg-emerald-50 text-emerald-700" variant="outline">
                    + {f}
                  </Badge>
                ))}
                {removedFeatures.map((f) => (
                  <Badge key={f} className="border-rose-200 bg-rose-50 text-rose-700" variant="outline">
                    - {f}
                  </Badge>
                ))}
              </div>
            )}
            {addedFeatures.length === 0 && removedFeatures.length === 0 && (
              <p className="border-t border-slate-200 pt-2 text-[10px] text-slate-500">No feature changes.</p>
            )}
            <p className="border-t border-slate-200 pt-2 text-[11px] text-slate-600">Existing subscribers ({subscriberCount}) stay on their assigned plan version; this change does not migrate them.</p>
          </div>

          <DialogFooter className="gap-2 sm:gap-0 pt-2 border-t border-slate-100">
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => onOpenChange(false)}
              disabled={mutation.isPending}
            >
              Cancel
            </Button>
            <Button
              type="submit"
              size="sm"
              disabled={mutation.isPending}
              className="bg-purple-600 hover:bg-purple-700 text-white font-medium"
            >
              {mutation.isPending && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
              {effectiveFrom && new Date(effectiveFrom) > new Date() ? 'Schedule Version' : 'Create Version'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
