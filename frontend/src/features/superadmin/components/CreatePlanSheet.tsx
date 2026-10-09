import React, { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Loader2, Plus, Sparkles, Check, HelpCircle } from 'lucide-react';
import { toast } from 'sonner';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import { Switch } from '../../../components/ui/switch';
import { Badge } from '../../../components/ui/badge';
import {
  subscriptionBillingAdminApi,
  KNOWN_FEATURES,
  parsePkrToMinor,
  type CreatePlanPayload,
} from '../api/subscriptionBillingAdminApi';

interface CreatePlanSheetProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

export function CreatePlanSheet({ open, onOpenChange }: CreatePlanSheetProps) {
  const queryClient = useQueryClient();

  const [name, setName] = useState('');
  const [slug, setSlug] = useState('');
  const [slugManual, setSlugManual] = useState(false);
  const [description, setDescription] = useState('');
  const [priceInput, setPriceInput] = useState('');
  const [staffLimit, setStaffLimit] = useState(5);
  const [isPublic, setIsPublic] = useState(false);
  const [reason, setReason] = useState('Initial plan release');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [features, setFeatures] = useState<Record<string, boolean>>(() => {
    const initial: Record<string, boolean> = {};
    for (const feat of KNOWN_FEATURES) {
      // Default common essential features
      initial[feat.key] = ['order_placement', 'catalog_sync', 'whatsapp_gateway', 'ai_bot'].includes(feat.key);
    }
    return initial;
  });

  const [formError, setFormError] = useState<string | null>(null);

  const resetForm = () => {
    setName('');
    setSlug('');
    setSlugManual(false);
    setDescription('');
    setPriceInput('');
    setStaffLimit(5);
    setIsPublic(false);
    setReason('Initial plan release');
    setEffectiveFrom('');
    const initial: Record<string, boolean> = {};
    for (const feat of KNOWN_FEATURES) {
      initial[feat.key] = ['order_placement', 'catalog_sync', 'whatsapp_gateway', 'ai_bot'].includes(feat.key);
    }
    setFeatures(initial);
    setFormError(null);
  };

  const handleNameChange = (val: string) => {
    setName(val);
    if (!slugManual) {
      const generated = val
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-|-$/g, '');
      setSlug(generated);
    }
  };

  const handleSlugChange = (val: string) => {
    setSlug(val);
    setSlugManual(true);
  };

  const handleFeatureToggle = (key: string, checked: boolean) => {
    setFeatures((prev) => ({
      ...prev,
      [key]: checked,
    }));
  };

  const mutation = useMutation({
    mutationFn: async (payload: CreatePlanPayload) => {
      return subscriptionBillingAdminApi.createPlan(payload);
    },
    onSuccess: (data) => {
      toast.success(`Plan "${data.name}" created successfully`);
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['admin-subscription-plans'] });
      resetForm();
      onOpenChange(false);
    },
    onError: (err: any) => {
      const msg = err?.message || 'Failed to create subscription plan.';
      setFormError(msg);
      toast.error(msg);
    },
  });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);

    const trimmedName = name.trim();
    if (!trimmedName) {
      setFormError('Plan name is required.');
      return;
    }

    const trimmedSlug = slug.trim();
    if (!trimmedSlug) {
      setFormError('Slug is required.');
      return;
    }

    const priceMinor = parsePkrToMinor(priceInput);
    if (priceMinor === null || priceMinor < 0) {
      setFormError('Please enter a valid monthly price in PKR (e.g. 5000 or 4999.50).');
      return;
    }

    if (!staffLimit || staffLimit < 1) {
      setFormError('Staff limit must be a positive integer.');
      return;
    }

    const trimmedReason = reason.trim();
    if (!trimmedReason) {
      setFormError('A version reason is required.');
      return;
    }

    // Build strict boolean features record for all KNOWN_FEATURES
    const featuresSnapshot: Record<string, boolean> = {};
    for (const feat of KNOWN_FEATURES) {
      featuresSnapshot[feat.key] = Boolean(features[feat.key]);
    }

    const payload: CreatePlanPayload = {
      name: trimmedName,
      slug: trimmedSlug,
      description: description.trim() || undefined,
      price_minor: priceMinor,
      currency: 'PKR',
      staff_limit: staffLimit,
      features: featuresSnapshot,
      is_public: isPublic,
      is_active: true,
      reason: trimmedReason,
      effective_from: effectiveFrom ? new Date(effectiveFrom).toISOString() : undefined,
    };

    mutation.mutate(payload);
  };

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent side="right" className="w-full sm:max-w-xl overflow-y-auto p-6 flex flex-col">
        <SheetHeader className="pb-4 border-b border-slate-100">
          <div className="flex items-center gap-2">
            <span className="p-2 rounded-xl bg-emerald-50 text-emerald-700 border border-emerald-200">
              <Plus className="w-4 h-4" />
            </span>
            <div>
              <SheetTitle className="text-lg font-bold text-slate-900">Create Subscription Plan</SheetTitle>
              <SheetDescription className="text-xs text-slate-500">
                Configure a new Monthly subscription tier and initial immutable financial version.
              </SheetDescription>
            </div>
          </div>
        </SheetHeader>

        {formError && (
          <div className="my-3 p-3 text-xs bg-rose-50 border border-rose-200 text-rose-700 rounded-xl font-medium">
            {formError}
          </div>
        )}

        <form onSubmit={handleSubmit} className="flex-1 space-y-6 pt-4">
          {/* Plan Basics */}
          <div className="space-y-4">
            <h4 className="text-xs font-bold uppercase tracking-wider text-slate-400">1. Plan Identity</h4>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <label className="text-xs font-semibold text-slate-700">Plan Name *</label>
                <Input
                  required
                  placeholder="e.g. Growth"
                  value={name}
                  onChange={(e) => handleNameChange(e.target.value)}
                  className="h-9 text-xs"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold text-slate-700">URL Slug *</label>
                <Input
                  required
                  placeholder="e.g. growth"
                  value={slug}
                  onChange={(e) => handleSlugChange(e.target.value)}
                  className="h-9 text-xs font-mono"
                />
              </div>
            </div>

            <div className="space-y-1.5">
              <label className="text-xs font-semibold text-slate-700">Description</label>
              <textarea
                rows={2}
                placeholder="Brief description of who this plan is tailored for..."
                value={description}
                onChange={(e) => setDescription(e.target.value)}
                className="w-full text-xs p-2.5 rounded-lg border border-slate-200 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500"
              />
            </div>
          </div>

          {/* Pricing & Staff Seats */}
          <div className="space-y-4 pt-2 border-t border-slate-100">
            <h4 className="text-xs font-bold uppercase tracking-wider text-slate-400">2. Financial Terms (PKR Only)</h4>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <label className="text-xs font-semibold text-slate-700">Monthly Price (PKR) *</label>
                <div className="relative">
                  <span className="absolute left-3 top-2 text-xs font-semibold text-slate-400">Rs.</span>
                  <Input
                    required
                    type="number"
                    step="0.01"
                    min="0"
                    placeholder="e.g. 8999"
                    value={priceInput}
                    onChange={(e) => setPriceInput(e.target.value)}
                    className="h-9 pl-9 text-xs font-semibold"
                  />
                </div>
                <p className="text-[10px] text-slate-400">Enter full amount in PKR. Calculated accurately in minor units.</p>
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
                <p className="text-[10px] text-slate-400">Maximum staff members that can be invited.</p>
              </div>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <label className="text-xs font-semibold text-slate-700">Effective Date</label>
                <Input
                  type="datetime-local"
                  value={effectiveFrom}
                  onChange={(e) => setEffectiveFrom(e.target.value)}
                  className="h-9 text-xs"
                />
                <p className="text-[10px] text-slate-400">Leave blank to make effective immediately upon creation.</p>
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold text-slate-700">Version Reason *</label>
                <Input
                  required
                  placeholder="e.g. Initial tier launch"
                  value={reason}
                  onChange={(e) => setReason(e.target.value)}
                  className="h-9 text-xs"
                />
                <p className="text-[10px] text-slate-400">Audit trail reason for the initial version.</p>
              </div>
            </div>
          </div>

          {/* Feature Configuration */}
          <div className="space-y-3 pt-2 border-t border-slate-100">
            <div className="flex items-center justify-between">
              <h4 className="text-xs font-bold uppercase tracking-wider text-slate-400">3. Included Features</h4>
              <span className="text-[11px] text-slate-500 font-medium">
                {Object.values(features).filter(Boolean).length} of {KNOWN_FEATURES.length} enabled
              </span>
            </div>

            <div className="space-y-2 max-h-64 overflow-y-auto pr-1">
              {KNOWN_FEATURES.map((feat) => {
                const checked = Boolean(features[feat.key]);
                return (
                  <div
                    key={feat.key}
                    onClick={() => handleFeatureToggle(feat.key, !checked)}
                    className={`flex items-center justify-between p-2.5 rounded-xl border transition-colors cursor-pointer ${
                      checked
                        ? 'border-emerald-200 bg-emerald-50/40'
                        : 'border-slate-100 bg-slate-50/50 hover:bg-slate-50'
                    }`}
                  >
                    <div className="space-y-0.5 pr-2">
                      <div className="flex items-center gap-1.5">
                        <span className="text-xs font-semibold text-slate-900">{feat.name}</span>
                        <code className="text-[10px] px-1 py-0.2 rounded bg-slate-100 text-slate-500 font-mono">
                          {feat.key}
                        </code>
                      </div>
                      <p className="text-[11px] text-slate-500">{feat.description}</p>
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

          {/* Publication status */}
          <div className="p-3 rounded-xl border border-slate-200/80 bg-slate-50/60 flex items-center justify-between">
            <div>
              <p className="text-xs font-semibold text-slate-900">Publish Immediately</p>
              <p className="text-[11px] text-slate-500">
                If enabled, the plan is immediately visible in the public catalog. Default is Draft.
              </p>
            </div>
            <Switch checked={isPublic} onCheckedChange={setIsPublic} />
          </div>

          {/* Footer Submit */}
          <div className="pt-4 border-t border-slate-100 flex items-center justify-end gap-2">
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
              className="bg-emerald-600 hover:bg-emerald-700 text-white font-medium"
            >
              {mutation.isPending && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
              Create Plan
            </Button>
          </div>
        </form>
      </SheetContent>
    </Sheet>
  );
}
