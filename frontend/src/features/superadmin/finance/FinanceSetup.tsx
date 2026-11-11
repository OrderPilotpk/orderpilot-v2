import { Fragment, useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import {
  AlertCircle,
  ArrowRight,
  Bell,
  Calendar,
  CheckCircle2,
  ChevronDown,
  ChevronUp,
  FileText,
  History,
  Info,
  Percent,
  RefreshCw,
  Save,
  Shield,
  Sliders,
  Wallet,
} from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Skeleton } from '../../../components/ui/skeleton';
import { Switch } from '../../../components/ui/switch';
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '../../../components/ui/table';
import {
  basisPointsToPercentString,
  commercialBillingAdminApi,
  percentToBasisPoints,
  type CommercialPlatformPolicy,
  type CommercialPolicyAuditRow,
  type UpdateCommercialPlatformPolicyPayload,
} from '../api/commercialBillingAdminApi';
import { PaygPricingSection } from './PaygPricingSection';
import { ReceivingAccountsSection } from './ReceivingAccountsSection';

const BILLABLE_SOURCE_OPTIONS = [
  { id: 'whatsapp_ai', label: 'WhatsApp AI', description: 'Orders received and processed via WhatsApp AI bot' },
  { id: 'table_qr', label: 'Table QR', description: 'Orders placed by dine-in customers via table QR codes' },
  { id: 'web', label: 'Web / Storefront', description: 'Orders placed via direct online storefront' },
] as const;

const ELIGIBLE_COMPONENT_OPTIONS = [
  { id: 'items', label: 'Items', description: 'Food and beverage line items subtotal' },
  { id: 'delivery', label: 'Delivery', description: 'Delivery fees paid by customer' },
  { id: 'total', label: 'Order Total', description: 'Entire order total (cannot combine with Items or Delivery)' },
] as const;

function translateAuditAction(action: string): string {
  switch (action) {
    case 'policy_updated':
      return 'Billing policy updated';
    case 'payg_pricing_changed':
      return 'PAYG pricing updated';
    case 'receiving_account_created':
      return 'Receiving account added';
    case 'receiving_account_updated':
      return 'Receiving account updated';
    case 'receiving_account_deactivated':
      return 'Receiving account disabled';
    case 'receiving_account_reactivated':
      return 'Receiving account enabled';
    default:
      return action.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
  }
}

function formatAuditTimestamp(isoString: string): string {
  try {
    const date = new Date(isoString);
    if (isNaN(date.getTime())) return isoString;
    return date.toLocaleString('en-US', {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    });
  } catch {
    return isoString;
  }
}

/** A short heading that groups the Setup cards by the billing type they apply to. */
function SetupGroupHeading({ title, description, testId }: { title: string; description: string; testId: string }) {
  return (
    <div className="border-b border-slate-200 pb-2 pt-2" data-testid={testId}>
      <h3 className="text-sm font-bold uppercase tracking-wider text-slate-700">{title}</h3>
      <p className="mt-0.5 text-xs text-slate-500">{description}</p>
    </div>
  );
}

export function FinanceSetup() {
  const [, setSearchParams] = useSearchParams();
  const queryClient = useQueryClient();

  const [auditPage, setAuditPage] = useState(1);
  const [expandedAuditId, setExpandedAuditId] = useState<string | null>(null);

  // Form State
  const [ratePercentInput, setRatePercentInput] = useState<string>('');
  const [billableSources, setBillableSources] = useState<string[]>([]);
  const [eligibleComponents, setEligibleComponents] = useState<string[]>([]);
  const [discountTreatment, setDiscountTreatment] = useState<'before_discount' | 'after_discount' | null>(null);
  const [paymentTermsDays, setPaymentTermsDays] = useState<number>(7);
  const [pdfGenerationEnabled, setPdfGenerationEnabled] = useState<boolean>(false);
  const [remindersEnabled, setRemindersEnabled] = useState<boolean>(true);
  const [changeReason, setChangeReason] = useState<string>('');
  const [formInitialized, setFormInitialized] = useState<boolean>(false);

  // Queries
  const policyQuery = useQuery({
    queryKey: ['commercial-setup-policy'],
    queryFn: () => commercialBillingAdminApi.setupPolicy(),
  });

  const auditQuery = useQuery({
    queryKey: ['commercial-setup-audit', auditPage],
    queryFn: () => commercialBillingAdminApi.setupAudit({ page: auditPage, per_page: 15 }),
  });

  // Sync form state when policy loads
  const syncFormWithPolicy = (policy: CommercialPlatformPolicy) => {
    const template = policy.pricing_template;
    setRatePercentInput(
      template.rate_percent
        ? template.rate_percent.replace('%', '')
        : basisPointsToPercentString(template.rate_basis_points)
    );
    setBillableSources(template.billable_sources ?? []);
    setEligibleComponents(template.eligible_components ?? []);
    setDiscountTreatment(template.discount_treatment ?? null);
    setPaymentTermsDays(policy.payment_terms_days ?? 7);
    setPdfGenerationEnabled(Boolean(policy.pdf_generation_enabled));
    setRemindersEnabled(policy.automatic_reminders?.enabled ?? true);
    setFormInitialized(true);
  };

  useEffect(() => {
    if (policyQuery.data && !formInitialized) {
      syncFormWithPolicy(policyQuery.data);
    }
  }, [policyQuery.data, formInitialized]);

  // Compute dirty state & validation
  const currentBasisPoints = useMemo(() => percentToBasisPoints(ratePercentInput), [ratePercentInput]);

  const changes = useMemo(() => {
    if (!policyQuery.data) return null;
    const policy = policyQuery.data;
    const template = policy.pricing_template;

    const payload: Partial<UpdateCommercialPlatformPolicyPayload> = {};

    // Rate comparison
    const initialRateString = template.rate_percent
      ? template.rate_percent.replace('%', '')
      : basisPointsToPercentString(template.rate_basis_points);
    const isRateDirty = ratePercentInput.trim() !== initialRateString.trim();
    if (isRateDirty) {
      payload.default_rate_basis_points = currentBasisPoints;
    }

    // Billable sources comparison
    const initialSources = [...(template.billable_sources || [])].sort();
    const currentSources = [...billableSources].sort();
    const isSourcesDirty = JSON.stringify(initialSources) !== JSON.stringify(currentSources);
    if (isSourcesDirty) {
      payload.default_billable_sources = billableSources;
    }

    // Eligible components comparison
    const initialComponents = [...(template.eligible_components || [])].sort();
    const currentComponents = [...eligibleComponents].sort();
    const isComponentsDirty = JSON.stringify(initialComponents) !== JSON.stringify(currentComponents);
    if (isComponentsDirty) {
      payload.default_eligible_components = eligibleComponents;
    }

    // Discount treatment comparison
    const initialDiscount = template.discount_treatment ?? null;
    const isDiscountDirty = discountTreatment !== initialDiscount;
    if (isDiscountDirty && discountTreatment !== null) {
      payload.default_discount_treatment = discountTreatment;
    }

    // Payment terms comparison
    const initialPaymentTerms = policy.payment_terms_days ?? 7;
    const isPaymentTermsDirty = paymentTermsDays !== initialPaymentTerms;
    if (isPaymentTermsDirty) {
      payload.payment_terms_days = paymentTermsDays;
    }

    // PDF generation comparison
    const initialPdf = Boolean(policy.pdf_generation_enabled);
    const isPdfDirty = pdfGenerationEnabled !== initialPdf;
    if (isPdfDirty) {
      payload.pdf_generation_enabled = pdfGenerationEnabled;
    }

    // Reminders comparison
    const initialReminders = policy.automatic_reminders?.enabled ?? true;
    const isRemindersDirty = remindersEnabled !== initialReminders;
    if (isRemindersDirty) {
      payload.reminders_enabled = remindersEnabled;
    }

    // Validate only mutated fields
    const isRateValid = !isRateDirty || (currentBasisPoints !== null && currentBasisPoints >= 0 && currentBasisPoints <= 10000);
    const isSourcesValid = !isSourcesDirty || billableSources.length >= 1;
    const isComponentsValid =
      !isComponentsDirty ||
      (eligibleComponents.length >= 1 &&
        !(eligibleComponents.includes('total') && eligibleComponents.length > 1));
    const isDiscountValid =
      !isDiscountDirty ||
      discountTreatment === 'before_discount' ||
      discountTreatment === 'after_discount';
    const isPaymentTermsValid =
      !isPaymentTermsDirty || (Number.isInteger(paymentTermsDays) && paymentTermsDays >= 1 && paymentTermsDays <= 30);

    const isDirty = Object.keys(payload).length > 0;
    return {
      isDirty,
      payload,
      isRateDirty,
      isSourcesDirty,
      isComponentsDirty,
      isDiscountDirty,
      isPaymentTermsDirty,
      isRateValid,
      isSourcesValid,
      isComponentsValid,
      isDiscountValid,
      isPaymentTermsValid,
    };
  }, [
    policyQuery.data,
    ratePercentInput,
    currentBasisPoints,
    billableSources,
    eligibleComponents,
    discountTreatment,
    paymentTermsDays,
    pdfGenerationEnabled,
    remindersEnabled,
  ]);

  const isReasonValid = changeReason.trim().length >= 3 && changeReason.trim().length <= 500;

  const canSave = Boolean(
    changes?.isDirty &&
      changes.isRateValid &&
      changes.isSourcesValid &&
      changes.isComponentsValid &&
      changes.isDiscountValid &&
      changes.isPaymentTermsValid &&
      isReasonValid
  );

  // Mutation
  const mutation = useMutation({
    mutationFn: async () => {
      if (!changes?.payload || !changes.isDirty) {
        throw new Error('No policy changes detected.');
      }
      const payload: UpdateCommercialPlatformPolicyPayload = {
        reason: changeReason.trim(),
        ...changes.payload,
      };
      return commercialBillingAdminApi.updateSetupPolicy(payload);
    },
    onSuccess: (updatedPolicy) => {
      toast.success('Platform billing policy updated successfully');
      setChangeReason('');
      queryClient.setQueryData(['commercial-setup-policy'], updatedPolicy);
      syncFormWithPolicy(updatedPolicy);
      queryClient.invalidateQueries({ queryKey: ['commercial-setup-audit'] });
    },
    onError: (err: Error) => {
      toast.error(err.message || 'Failed to update platform policy');
    },
  });

  const handleSourceToggle = (sourceId: string) => {
    setBillableSources((prev) => {
      if (prev.includes(sourceId)) {
        return prev.filter((s) => s !== sourceId);
      } else {
        return [...prev, sourceId];
      }
    });
  };

  const handleComponentToggle = (componentId: string) => {
    setEligibleComponents((prev) => {
      if (componentId === 'total') {
        return ['total'];
      }
      const filtered = prev.filter((c) => c !== 'total');
      if (filtered.includes(componentId)) {
        return filtered.filter((c) => c !== componentId);
      } else {
        return [...filtered, componentId];
      }
    });
  };

  const handleReset = () => {
    if (policyQuery.data) {
      syncFormWithPolicy(policyQuery.data);
      setChangeReason('');
    }
  };

  const handleRefresh = async () => {
    const isDirty = Boolean(changes?.isDirty);
    if (isDirty) {
      await auditQuery.refetch();
      toast.info('Unsaved policy changes were preserved.');
    } else {
      const [policyRes] = await Promise.all([
        policyQuery.refetch(),
        auditQuery.refetch(),
      ]);
      if (policyRes.data) {
        syncFormWithPolicy(policyRes.data);
      }
    }
  };

  const navigateToRestaurants = () => {
    setSearchParams({ section: 'restaurants' });
  };

  if (policyQuery.isLoading) {
    return (
      <div className="space-y-6" data-testid="finance-setup-loading">
        <div className="flex items-center justify-between">
          <div className="space-y-1">
            <Skeleton className="h-7 w-64" />
            <Skeleton className="h-4 w-96" />
          </div>
          <Skeleton className="h-9 w-24" />
        </div>
        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
          <Skeleton className="h-80 w-full rounded-xl" />
          <Skeleton className="h-80 w-full rounded-xl" />
        </div>
        <Skeleton className="h-64 w-full rounded-xl" />
      </div>
    );
  }

  if (policyQuery.isError) {
    return (
      <Card className="border-rose-200 bg-rose-50/50" data-testid="finance-setup-error">
        <CardContent className="flex flex-col items-center justify-center p-8 text-center">
          <AlertCircle className="h-10 w-10 text-rose-600 mb-3" />
          <CardTitle className="text-lg font-semibold text-rose-900 mb-1">Failed to Load Platform Policy</CardTitle>
          <CardDescription className="text-sm text-rose-700 max-w-md mb-4">
            {(policyQuery.error as Error)?.message || 'An unexpected error occurred while loading commercial billing settings.'}
          </CardDescription>
          <Button
            variant="outline"
            className="border-rose-300 bg-white text-rose-700 hover:bg-rose-50"
            onClick={() => policyQuery.refetch()}
          >
            <RefreshCw className="mr-2 h-4 w-4" /> Retry
          </Button>
        </CardContent>
      </Card>
    );
  }

  const policy = policyQuery.data;
  if (!policy) return null;

  return (
    <div className="space-y-6" data-testid="finance-setup-container">
      {/* Header */}
      <div className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h2 className="text-xl font-bold tracking-tight text-slate-900">Commercial Billing Setup</h2>
          <p className="text-sm text-slate-500">
            Settings for both ways restaurants pay OrderPilot: legacy weekly billing (fee template, weekly bills, payment terms,
            reminders) and prepaid PAYG wallets (commission, maximum fee, minimum top-up). Receiving accounts and policy history are shared.
          </p>
        </div>
        <div className="flex items-center gap-2">
          <Button
            variant="outline"
            size="sm"
            onClick={handleRefresh}
            disabled={policyQuery.isFetching || auditQuery.isFetching}
            className="text-xs"
          >
            <RefreshCw className={`mr-1.5 h-3.5 w-3.5 ${(policyQuery.isFetching || auditQuery.isFetching) ? 'animate-spin' : ''}`} />
            Refresh
          </Button>
        </div>
      </div>

      <SetupGroupHeading
        testId="setup-group-weekly"
        title="Legacy Weekly Billing"
        description="Applies to restaurants billed by weekly bills. Prepaid PAYG restaurants never receive weekly bills, and new prepaid restaurants are priced from the PAYG terms below instead of this template."
      />

      {/* Main Grid: Policy Configuration */}
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
        {/* SECTION A: Commercial Billing Rules */}
        <Card className="border-slate-200/80 shadow-xs">
          <CardHeader className="pb-4">
            <div className="flex items-center justify-between">
              <div className="flex items-center gap-2">
                <Percent className="h-5 w-5 text-indigo-600" />
                <CardTitle className="text-base font-semibold text-slate-900">Commercial Billing Rules</CardTitle>
              </div>
              {!policy.pricing_template.configured ? (
                <Badge variant="outline" className="border-amber-300 bg-amber-50 text-xs font-medium text-amber-800" data-testid="pricing-unconfigured-badge">
                  Pricing template not configured
                </Badge>
              ) : (
                <Badge variant="outline" className="border-indigo-200 bg-indigo-50/50 text-xs font-medium text-indigo-700">
                  Default Pricing Template
                </Badge>
              )}
            </div>
            <CardDescription className="text-xs text-slate-500 mt-1">
              Used when provisioning pricing for weekly-billed restaurants. Existing restaurant pricing versions are not changed automatically.
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-5 text-sm">
            {/* Default Fee Rate */}
            <div className="space-y-1.5">
              <div className="flex items-center justify-between">
                <label htmlFor="default-fee-rate" className="text-xs font-semibold text-slate-700 uppercase tracking-wider">
                  Default Fee Rate (%)
                </label>
                {currentBasisPoints !== null && (
                  <span className="text-xs font-mono text-slate-500">
                    {currentBasisPoints} basis points
                  </span>
                )}
              </div>
              <div className="relative max-w-xs">
                <Input
                  id="default-fee-rate"
                  type="text"
                  value={ratePercentInput}
                  onChange={(e) => setRatePercentInput(e.target.value)}
                  placeholder="e.g. 10.0"
                  className={`pr-8 font-medium ${changes?.isRateDirty && !changes.isRateValid ? 'border-rose-400 focus-visible:ring-rose-400' : ''}`}
                />
                <span className="absolute right-3 top-2.5 text-xs font-semibold text-slate-400">%</span>
              </div>
              {changes?.isRateDirty && !changes.isRateValid ? (
                <p className="text-xs text-rose-600 font-medium">Enter a valid percentage between 0 and 100% (max 2 decimal places).</p>
              ) : (
                <p className="text-xs text-slate-500">Standard percentage commission applied to eligible order volume.</p>
              )}
            </div>

            {/* Billable Order Sources */}
            <div className="space-y-2">
              <label className="text-xs font-semibold text-slate-700 uppercase tracking-wider">
                Billable Order Sources
              </label>
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                {BILLABLE_SOURCE_OPTIONS.map((source) => {
                  const checked = billableSources.includes(source.id);
                  return (
                    <button
                      type="button"
                      key={source.id}
                      onClick={() => handleSourceToggle(source.id)}
                      className={`flex flex-col items-start p-2.5 rounded-lg border text-left transition-all ${
                        checked
                          ? 'border-indigo-300 bg-indigo-50/40 text-indigo-900 ring-1 ring-indigo-300'
                          : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                      }`}
                    >
                      <div className="flex items-center justify-between w-full mb-1">
                        <span className="text-xs font-semibold">{source.label}</span>
                        <div
                          className={`h-4 w-4 rounded-sm border flex items-center justify-center ${
                            checked ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-slate-300 bg-white'
                          }`}
                        >
                          {checked && <CheckCircle2 className="h-3 w-3" />}
                        </div>
                      </div>
                      <span className="text-[11px] text-slate-500 leading-snug">{source.description}</span>
                    </button>
                  );
                })}
              </div>
              {changes?.isSourcesDirty && !changes.isSourcesValid && (
                <p className="text-xs text-rose-600 font-medium">At least one billable source must remain selected.</p>
              )}
            </div>

            {/* Eligible Components */}
            <div className="space-y-2">
              <label className="text-xs font-semibold text-slate-700 uppercase tracking-wider">
                Fee Applies To
              </label>
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                {ELIGIBLE_COMPONENT_OPTIONS.map((comp) => {
                  const checked = eligibleComponents.includes(comp.id);
                  return (
                    <button
                      type="button"
                      key={comp.id}
                      onClick={() => handleComponentToggle(comp.id)}
                      className={`flex flex-col items-start p-2.5 rounded-lg border text-left transition-all ${
                        checked
                          ? 'border-indigo-300 bg-indigo-50/40 text-indigo-900 ring-1 ring-indigo-300'
                          : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                      }`}
                    >
                      <div className="flex items-center justify-between w-full mb-1">
                        <span className="text-xs font-semibold">{comp.label}</span>
                        <div
                          className={`h-4 w-4 rounded-sm border flex items-center justify-center ${
                            checked ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-slate-300 bg-white'
                          }`}
                        >
                          {checked && <CheckCircle2 className="h-3 w-3" />}
                        </div>
                      </div>
                      <span className="text-[11px] text-slate-500 leading-snug">{comp.description}</span>
                    </button>
                  );
                })}
              </div>
              <p className="text-[11px] text-slate-500">
                Rule: Order Total cannot be combined with Items or Delivery.
              </p>
              {changes?.isComponentsDirty && !changes.isComponentsValid && (
                <p className="text-xs text-rose-600 font-medium">Select either Order Total OR combination of Items/Delivery.</p>
              )}
            </div>

            {/* Discount Treatment */}
            <div className="space-y-2">
              <label className="text-xs font-semibold text-slate-700 uppercase tracking-wider">
                Discount Treatment
              </label>
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <button
                  type="button"
                  onClick={() => setDiscountTreatment('before_discount')}
                  className={`p-2.5 rounded-lg border text-left transition-all ${
                    discountTreatment === 'before_discount'
                      ? 'border-indigo-300 bg-indigo-50/40 text-indigo-900 ring-1 ring-indigo-300'
                      : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                  }`}
                >
                  <div className="flex items-center justify-between mb-1">
                    <span className="text-xs font-semibold">Before Discount</span>
                    {discountTreatment === 'before_discount' && <CheckCircle2 className="h-4 w-4 text-indigo-600" />}
                  </div>
                  <span className="text-[11px] text-slate-500 leading-snug">
                    Calculates fee on menu items price before merchant discounts.
                  </span>
                </button>
                <button
                  type="button"
                  onClick={() => setDiscountTreatment('after_discount')}
                  className={`p-2.5 rounded-lg border text-left transition-all ${
                    discountTreatment === 'after_discount'
                      ? 'border-indigo-300 bg-indigo-50/40 text-indigo-900 ring-1 ring-indigo-300'
                      : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                  }`}
                >
                  <div className="flex items-center justify-between mb-1">
                    <span className="text-xs font-semibold">After Discount</span>
                    {discountTreatment === 'after_discount' && <CheckCircle2 className="h-4 w-4 text-indigo-600" />}
                  </div>
                  <span className="text-[11px] text-slate-500 leading-snug">
                    Calculates fee on the final discounted amount paid by customer.
                  </span>
                </button>
              </div>
            </div>
          </CardContent>
        </Card>

        {/* SECTION B: Bills & Payment Terms + SECTION C: Reminders */}
        <div className="space-y-6">
          {/* SECTION B: Bills & Payment Terms */}
          <Card className="border-slate-200/80 shadow-xs">
            <CardHeader className="pb-4">
              <div className="flex items-center gap-2">
                <Calendar className="h-5 w-5 text-emerald-600" />
                <CardTitle className="text-base font-semibold text-slate-900">Bills & Payment Terms</CardTitle>
              </div>
              <CardDescription className="text-xs text-slate-500 mt-1">
                Weekly cadence rules, settlement grace periods, and statement generation.
              </CardDescription>
            </CardHeader>
            <CardContent className="space-y-5 text-sm">
              {/* Cadence Invariants (Read Only) */}
              <div className="grid grid-cols-2 gap-3 rounded-lg border border-slate-100 bg-slate-50/60 p-3">
                <div>
                  <span className="text-[11px] font-medium text-slate-500 uppercase tracking-wider block">Billing Frequency</span>
                  <div className="flex items-center gap-1.5 mt-0.5">
                    <span className="text-sm font-semibold text-slate-900 capitalize">{policy.billing_schedule.frequency}</span>
                    <Badge variant="secondary" className="text-[10px] px-1.5 py-0">Standard</Badge>
                  </div>
                </div>
                <div>
                  <span className="text-[11px] font-medium text-slate-500 uppercase tracking-wider block">Week Starts</span>
                  <div className="flex items-center gap-1.5 mt-0.5">
                    <span className="text-sm font-semibold text-slate-900 capitalize">{policy.billing_schedule.week_start}</span>
                    <Badge variant="secondary" className="text-[10px] px-1.5 py-0">00:00</Badge>
                  </div>
                </div>
                <div className="col-span-2 pt-1 border-t border-slate-200/60">
                  <span className="text-[11px] text-slate-500 flex items-center gap-1">
                    <Info className="h-3 w-3 text-slate-400" />
                    Weekly bills use the restaurant's local business week.
                  </span>
                </div>
              </div>

              {/* Payment Due Days */}
              <div className="space-y-1.5">
                <div className="flex items-center justify-between">
                  <label htmlFor="payment-terms-days" className="text-xs font-semibold text-slate-700 uppercase tracking-wider">
                    Payment Due Window
                  </label>
                  <span className="text-xs font-medium text-slate-500">{paymentTermsDays} calendar days</span>
                </div>
                <div className="flex items-center gap-3">
                  <Input
                    id="payment-terms-days"
                    type="number"
                    min={1}
                    max={30}
                    value={paymentTermsDays}
                    onChange={(e) => setPaymentTermsDays(parseInt(e.target.value, 10) || 1)}
                    className="max-w-[120px]"
                  />
                  <span className="text-xs text-slate-500">
                    Days after weekly finalization before bill is marked overdue (1–30 days).
                  </span>
                </div>
                {changes?.isPaymentTermsDirty && !changes.isPaymentTermsValid && (
                  <p className="text-xs text-rose-600 font-medium">Payment terms must be between 1 and 30 calendar days.</p>
                )}
              </div>

              {/* PDF Generation Toggle */}
              <div className="flex items-start justify-between gap-4 rounded-lg border border-slate-200 p-3.5">
                <div className="space-y-0.5">
                  <label htmlFor="pdf-toggle" className="text-xs font-semibold text-slate-900 cursor-pointer">
                    Generate PDF for finalized weekly bills
                  </label>
                  <p className="text-xs text-slate-500">
                    Generates official PDF statements when weekly billing is finalized. Affects future finalized statements.
                  </p>
                </div>
                <Switch
                  id="pdf-toggle"
                  checked={pdfGenerationEnabled}
                  onCheckedChange={setPdfGenerationEnabled}
                />
              </div>
            </CardContent>
          </Card>

          {/* SECTION C: Automatic Reminders */}
          <Card className="border-slate-200/80 shadow-xs">
            <CardHeader className="pb-4">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <Bell className="h-5 w-5 text-amber-600" />
                  <CardTitle className="text-base font-semibold text-slate-900">Automatic Reminders</CardTitle>
                </div>
                <Badge variant="outline" className="border-slate-200 text-xs font-medium text-slate-600">
                  Read-only Cadence
                </Badge>
              </div>
              <CardDescription className="text-xs text-slate-500 mt-1">
                Automated payment notifications dispatched to restaurants for pending and overdue bills.
              </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4 text-sm">
              {/* Master Switch */}
              <div className="flex items-start justify-between gap-4 rounded-lg border border-slate-200 p-3.5">
                <div className="space-y-0.5">
                  <label htmlFor="reminders-toggle" className="text-xs font-semibold text-slate-900 cursor-pointer">
                    Automatic payment reminders
                  </label>
                  <p className="text-xs text-slate-500">
                    Enable or pause background reminder dispatches across the platform.
                  </p>
                </div>
                <Switch
                  id="reminders-toggle"
                  checked={remindersEnabled}
                  onCheckedChange={setRemindersEnabled}
                />
              </div>

              {/* Cadence Visual Timeline */}
              <div className="space-y-2">
                <span className="text-xs font-semibold text-slate-700 uppercase tracking-wider block">
                  Reminder Cadence
                </span>
                <div className="flex flex-wrap items-center gap-2 p-3 rounded-lg bg-slate-50 border border-slate-100 text-xs font-medium text-slate-700">
                  <span className="flex items-center gap-1 bg-white px-2.5 py-1 rounded-md border border-slate-200 text-slate-800 shadow-2xs">
                    Bill Ready
                  </span>
                  <span className="text-slate-400">→</span>
                  <span className="flex items-center gap-1 bg-white px-2.5 py-1 rounded-md border border-slate-200 text-slate-800 shadow-2xs">
                    2 days before due
                  </span>
                  <span className="text-slate-400">→</span>
                  <span className="flex items-center gap-1 bg-white px-2.5 py-1 rounded-md border border-slate-200 text-slate-800 shadow-2xs">
                    Due Date
                  </span>
                  <span className="text-slate-400">→</span>
                  <span className="flex items-center gap-1 bg-amber-50 px-2.5 py-1 rounded-md border border-amber-200 text-amber-800 shadow-2xs">
                    3 days overdue
                  </span>
                  <span className="text-slate-400">→</span>
                  <span className="flex items-center gap-1 bg-rose-50 px-2.5 py-1 rounded-md border border-rose-200 text-rose-800 shadow-2xs">
                    7 days overdue
                  </span>
                </div>
                <p className="text-[11px] text-slate-500">
                  Cadence intervals are standard system invariants and cannot be individually modified.
                </p>
              </div>
            </CardContent>
          </Card>
        </div>
      </div>

      {/* Save / Mutation Action Bar */}
      <Card className={`border transition-all ${changes?.isDirty ? 'border-indigo-300 bg-indigo-50/20 shadow-sm' : 'border-slate-200 bg-white'}`}>
        <CardContent className="p-4 sm:p-5">
          <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div className="flex-1 space-y-1">
              <div className="flex items-center gap-2">
                <Sliders className="h-4 w-4 text-slate-600" />
                <span className="text-sm font-semibold text-slate-900">
                  {changes?.isDirty ? 'Unsaved Platform Policy Changes' : 'Platform Billing Policy Synchronized'}
                </span>
                {changes?.isDirty && (
                  <Badge className="bg-amber-500 text-white text-[10px] font-semibold">Unsaved</Badge>
                )}
              </div>
              <p className="text-xs text-slate-500">
                A non-empty audit reason (3–500 characters) is required to record changes to platform billing defaults.
              </p>
            </div>

            <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
              <div className="relative min-w-[260px] sm:min-w-[320px]">
                <Input
                  id="policy-change-reason"
                  type="text"
                  placeholder="Reason for change (required, 3-500 chars)..."
                  value={changeReason}
                  onChange={(e) => setChangeReason(e.target.value)}
                  maxLength={500}
                  disabled={!changes?.isDirty || mutation.isPending}
                  className="text-xs pr-12"
                />
                <span className="absolute right-2.5 top-2.5 text-[10px] font-mono text-slate-400">
                  {changeReason.length}/500
                </span>
              </div>

              <div className="flex items-center gap-2">
                {changes?.isDirty && (
                  <Button
                    variant="outline"
                    size="sm"
                    onClick={handleReset}
                    disabled={mutation.isPending}
                    className="text-xs"
                  >
                    Reset
                  </Button>
                )}
                <Button
                  size="sm"
                  onClick={() => mutation.mutate()}
                  disabled={!canSave || mutation.isPending}
                  className="bg-indigo-600 text-white hover:bg-indigo-700 text-xs font-medium"
                >
                  {mutation.isPending ? (
                    <>
                      <RefreshCw className="mr-1.5 h-3.5 w-3.5 animate-spin" /> Saving...
                    </>
                  ) : (
                    <>
                      <Save className="mr-1.5 h-3.5 w-3.5" /> Save Changes
                    </>
                  )}
                </Button>
              </div>
            </div>
          </div>
        </CardContent>
      </Card>

      <SetupGroupHeading
        testId="setup-group-prepaid"
        title="Prepaid PAYG Billing"
        description="Applies to prepaid restaurants: fees are charged to their wallet as orders complete. Wallet top-ups are restaurant funds, not OrderPilot revenue."
      />

      {/* SECTION: Prepaid PAYG pricing and minimum top-up (versioned) */}
      <PaygPricingSection />

      <SetupGroupHeading
        testId="setup-group-shared"
        title="Shared by Both Billing Types"
        description="Receiving accounts, account protection and the policy history serve weekly and prepaid restaurants alike."
      />

      {/* SECTION: OrderPilot Receiving Accounts */}
      <ReceivingAccountsSection />

      {/* Account Limits Informational Card */}
      <Card className="border-slate-200/80 bg-slate-50/40">
        <CardHeader className="pb-3">
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-2">
              <Shield className="h-5 w-5 text-slate-700" />
              <CardTitle className="text-sm font-semibold text-slate-900">Account Limits & Collection Protection</CardTitle>
            </div>
            <Badge variant="outline" className="text-[11px] text-slate-600">Per-Restaurant</Badge>
          </div>
          <CardDescription className="text-xs text-slate-500 mt-1">
            Account exposure limits and ordering restriction thresholds are configured per restaurant from Restaurant Billing.
            Exposure counts weekly-billing debt only (unpaid weekly bills and fees not yet on a bill); fees already collected from a prepaid wallet are never exposure.
          </CardDescription>
        </CardHeader>
        <CardContent className="pt-0">
          <Button
            variant="outline"
            size="sm"
            onClick={navigateToRestaurants}
            className="text-xs font-medium text-slate-800 bg-white hover:bg-slate-100"
          >
            Open Restaurant Billing
            <ArrowRight className="ml-1.5 h-3.5 w-3.5" />
          </Button>
        </CardContent>
      </Card>

      {/* SECTION D: Policy History */}
      <Card className="border-slate-200/80 shadow-xs" data-testid="finance-setup-audit-section">
        <CardHeader className="pb-4">
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-2">
              <History className="h-5 w-5 text-slate-700" />
              <CardTitle className="text-base font-semibold text-slate-900">Policy History</CardTitle>
            </div>
            <Badge variant="outline" className="text-xs font-mono">
              {auditQuery.data?.meta?.total ?? 0} {auditQuery.data?.meta?.total === 1 ? 'record' : 'records'}
            </Badge>
          </div>
          <CardDescription className="text-xs text-slate-500 mt-1">
            Immutable audit trail of changes made to platform billing settings, prepaid PAYG pricing and receiving accounts.
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          {auditQuery.isLoading ? (
            <div className="space-y-2 py-4">
              <Skeleton className="h-8 w-full" />
              <Skeleton className="h-8 w-full" />
              <Skeleton className="h-8 w-full" />
            </div>
          ) : auditQuery.isError ? (
            <div className="rounded-lg border border-rose-200 bg-rose-50/40 p-4 text-center">
              <p className="text-xs text-rose-700 font-medium mb-2">Failed to load policy history.</p>
              <Button
                variant="outline"
                size="sm"
                onClick={() => auditQuery.refetch()}
                className="text-xs border-rose-300 text-rose-700"
              >
                Retry
              </Button>
            </div>
          ) : (auditQuery.data?.data?.length ?? 0) === 0 ? (
            <div className="py-8 text-center rounded-lg border border-dashed border-slate-200">
              <FileText className="mx-auto h-8 w-8 text-slate-300 mb-2" />
              <p className="text-sm font-medium text-slate-700">No policy history recorded yet</p>
              <p className="text-xs text-slate-500 mt-0.5">Modifications to platform settings will appear here automatically.</p>
            </div>
          ) : (
            <div className="overflow-x-auto rounded-lg border border-slate-200/80">
              <Table>
                <TableHeader className="bg-slate-50/80">
                  <TableRow>
                    <TableHead className="w-[180px] text-xs font-semibold text-slate-700">Action</TableHead>
                    <TableHead className="w-[180px] text-xs font-semibold text-slate-700">Changed By</TableHead>
                    <TableHead className="text-xs font-semibold text-slate-700">Reason</TableHead>
                    <TableHead className="w-[160px] text-xs font-semibold text-slate-700">When</TableHead>
                    <TableHead className="w-[80px] text-xs font-semibold text-slate-700 text-right">Details</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {auditQuery.data?.data?.map((row: CommercialPolicyAuditRow) => {
                    const isExpanded = expandedAuditId === row.id;
                    const actorDisplay = row.actor?.name || row.actor?.email || 'System / unavailable';

                    return (
                      <Fragment key={row.id}>
                        <TableRow className="hover:bg-slate-50/50">
                          <TableCell className="text-xs font-semibold text-slate-900">
                            <Badge variant="outline" className="text-[11px] font-medium bg-slate-50 text-slate-800 border-slate-200">
                              {translateAuditAction(row.action)}
                            </Badge>
                          </TableCell>
                          <TableCell className="text-xs text-slate-700">
                            <span className="font-medium text-slate-900">{actorDisplay}</span>
                            {row.actor?.email && row.actor.name && (
                              <span className="block text-[11px] text-slate-400 font-mono">{row.actor.email}</span>
                            )}
                          </TableCell>
                          <TableCell className="text-xs text-slate-600 max-w-md">
                            <span className="line-clamp-2">{row.reason || '—'}</span>
                          </TableCell>
                          <TableCell className="text-xs text-slate-500 font-mono">
                            {formatAuditTimestamp(row.created_at)}
                          </TableCell>
                          <TableCell className="text-right">
                            {(row.before || row.after) ? (
                              <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => setExpandedAuditId(isExpanded ? null : row.id)}
                                className="h-7 w-7 p-0 text-slate-500 hover:text-slate-900"
                              >
                                {isExpanded ? <ChevronUp className="h-4 w-4" /> : <ChevronDown className="h-4 w-4" />}
                              </Button>
                            ) : (
                              <span className="text-slate-300 text-xs">—</span>
                            )}
                          </TableCell>
                        </TableRow>
                        {isExpanded && (
                          <TableRow className="bg-slate-50/70 border-t-0">
                            <TableCell colSpan={5} className="p-3">
                              <div className="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs bg-white rounded-lg border border-slate-200 p-3">
                                <div>
                                  <span className="text-[10px] font-semibold text-slate-500 uppercase tracking-wider block mb-1">
                                    Previous State (Before)
                                  </span>
                                  {row.before ? (
                                    <pre className="p-2 rounded bg-slate-50 font-mono text-[11px] text-slate-700 overflow-x-auto">
                                      {JSON.stringify(row.before, null, 2)}
                                    </pre>
                                  ) : (
                                    <span className="text-slate-400 italic">None</span>
                                  )}
                                </div>
                                <div>
                                  <span className="text-[10px] font-semibold text-slate-500 uppercase tracking-wider block mb-1">
                                    New State (After)
                                  </span>
                                  {row.after ? (
                                    <pre className="p-2 rounded bg-slate-50 font-mono text-[11px] text-slate-700 overflow-x-auto">
                                      {JSON.stringify(row.after, null, 2)}
                                    </pre>
                                  ) : (
                                    <span className="text-slate-400 italic">None</span>
                                  )}
                                </div>
                              </div>
                            </TableCell>
                          </TableRow>
                        )}
                      </Fragment>
                    );
                  })}
                </TableBody>
              </Table>
            </div>
          )}

          {/* Pagination */}
          {auditQuery.data?.meta && auditQuery.data.meta.last_page > 1 && (
            <div className="flex items-center justify-between pt-2">
              <span className="text-xs text-slate-500">
                Page {auditQuery.data.meta.current_page} of {auditQuery.data.meta.last_page} ({auditQuery.data.meta.total} total)
              </span>
              <div className="flex items-center gap-2">
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => setAuditPage((p) => Math.max(1, p - 1))}
                  disabled={auditPage <= 1 || auditQuery.isFetching}
                  className="text-xs"
                >
                  Previous
                </Button>
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => setAuditPage((p) => Math.min(auditQuery.data?.meta?.last_page || 1, p + 1))}
                  disabled={auditPage >= (auditQuery.data?.meta?.last_page || 1) || auditQuery.isFetching}
                  className="text-xs"
                >
                  Next
                </Button>
              </div>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
