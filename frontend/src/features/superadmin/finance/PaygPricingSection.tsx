import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, Calendar, Info, Percent, Save, Wallet } from 'lucide-react';
import { toast } from 'sonner';
import { ApiError } from '../../../api/http';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Skeleton } from '../../../components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import {
  basisPointsToPercentString,
  commercialBillingAdminApi,
  formatAccountLimitMoney,
  parseDecimalToMinor,
  percentToBasisPoints,
  type PaygChannelKey,
  type PaygChannelOption,
  type PaygDiscountBasis,
  type PaygDiscountBasisOption,
  type PaygHistoryRow,
  type PaygPricingImpact,
  type PaygTerms,
} from '../api/commercialBillingAdminApi';

const STATUS_LABEL: Record<PaygHistoryRow['status'], string> = {
  current: 'In force',
  scheduled: 'Scheduled',
  superseded: 'Replaced by a later version',
  replaced: 'Replaced before it started',
};

function pkr(minor: number): string {
  return formatAccountLimitMoney(minor, 'PKR');
}

/** A per-order maximum, or the plain words for "none" (Phase 3 terms have no maximum). */
function capLabel(minor: number | null): string {
  return minor === null ? 'No maximum' : pkr(minor);
}

/** What the commission is a percentage of, in plain words. */
function basisLabel(components: string[] | undefined): string {
  const parts = components && components.length > 0 ? components : ['items', 'delivery'];
  return parts.includes('delivery') ? 'Charged on items and delivery, after discount' : 'Charged on items after discount (delivery is not charged)';
}

const FALLBACK_CHANNELS: PaygChannelOption[] = [
  { key: 'whatsapp_ai', label: 'WhatsApp', help: 'Orders taken by the AI assistant on WhatsApp.' },
  { key: 'web', label: 'Web menu', help: "Orders placed on the restaurant's web menu." },
  { key: 'table_qr', label: 'Dine-in (table QR)', help: 'Orders placed from a table QR code.' },
];
const FALLBACK_BASES: PaygDiscountBasisOption[] = [
  { key: 'after_discount', label: 'After deals and discounts (recommended)', sentence: 'Commission is calculated on the price the customer pays, after deals and discounts.' },
  { key: 'before_discount', label: 'Before deals and discounts', sentence: 'Commission is calculated on the full menu price, before deals and discounts.' },
];

/** The channel labels in a sentence, e.g. "WhatsApp, Dine-in (table QR)"; "None" when nothing is charged. */
function channelsText(keys: string[] | undefined, options: PaygChannelOption[]): string {
  if (!keys) return '—';
  if (keys.length === 0) return 'None';
  return options.filter((o) => keys.includes(o.key)).map((o) => o.label).join(', ') || keys.join(', ');
}

function basisShort(basis: PaygDiscountBasis | undefined): string {
  return basis === 'before_discount' ? 'before deals and discounts' : basis === 'after_discount' ? 'after deals and discounts' : '—';
}

function restaurantsText(n: number): string {
  return `${n} restaurant${n === 1 ? '' : 's'}`;
}

/** Plain sentences for what a change would do to restaurants on the standard terms (all counts are the server's). */
export function impactSentences(impact: PaygPricingImpact, options: PaygChannelOption[]): string[] {
  const label = (key: string) => options.find((o) => o.key === key)?.label ?? key;
  const who = restaurantsText(impact.affected_restaurants);
  const lines: string[] = [];
  for (const key of impact.newly_charged_channels ?? []) lines.push(`${label(key)} will start being charged for ${who} on the standard terms.`);
  for (const key of impact.newly_free_channels ?? []) lines.push(`${label(key)} will become free for ${who} on the standard terms.`);
  if ((impact.discount_basis_change ?? 0) > 0 && impact.new_discount_basis) {
    lines.push(`Commission will be calculated ${basisShort(impact.new_discount_basis)} for ${who} on the standard terms.`);
  }
  return lines;
}

/** Messages the server attached to one field, e.g. details.discount_basis or details['billable_channels.1']. */
function fieldMessages(details: Record<string, unknown>, field: string): string[] {
  return Object.entries(details)
    .filter(([key]) => key === field || key.startsWith(`${field}.`))
    .flatMap(([, value]) => (Array.isArray(value) ? value : [value]).filter((m): m is string => typeof m === 'string'));
}

function formatWhen(iso: string | null): string {
  if (!iso) return 'Launch default';
  const date = new Date(iso);
  return Number.isNaN(date.getTime())
    ? iso
    : date.toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

/** A "datetime-local" value (the SuperAdmin's local time) as an ISO string, or null when empty or invalid. */
function localToIso(value: string): string | null {
  if (!value) return null;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

/**
 * Finance > Setup > prepaid PAYG pricing: commission, the most one order can cost, the smallest wallet top-up, and when a
 * change starts. Every save is a new version with a reason; earlier versions, wallet entries and accepted orders never change.
 */
export function PaygPricingSection() {
  const queryClient = useQueryClient();
  const [commission, setCommission] = useState('');
  const [cap, setCap] = useState('');
  const [minimum, setMinimum] = useState('');
  const [effective, setEffective] = useState('');
  const [reason, setReason] = useState('');
  // null: untouched, so the terms in force are kept.
  const [channelsDraft, setChannelsDraft] = useState<PaygChannelKey[] | null>(null);
  const [basisDraft, setBasisDraft] = useState<PaygDiscountBasis | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, unknown>>({});
  const [preview, setPreview] = useState<PaygPricingImpact | null>(null);

  const query = useQuery({ queryKey: ['commercial-setup-payg-pricing'], queryFn: () => commercialBillingAdminApi.paygPricing() });
  const current: PaygTerms | undefined = query.data?.current;

  const proposed = useMemo(() => {
    const bp = commission.trim() === '' ? (current ? current.commission_basis_points : null) : percentToBasisPoints(commission);
    const capMinor = cap.trim() === '' ? (current ? current.max_fee_minor : null) : parseDecimalToMinor(cap);
    const minMinor = minimum.trim() === '' ? (current ? current.minimum_topup_minor : null) : parseDecimalToMinor(minimum);
    return { bp, capMinor, minMinor };
  }, [commission, cap, minimum, current]);

  const channelOptions = query.data?.fixed_rules.available_channels ?? FALLBACK_CHANNELS;
  const basisOptions = query.data?.fixed_rules.discount_bases ?? FALLBACK_BASES;
  const channels: PaygChannelKey[] | undefined = channelsDraft ?? current?.billable_channels;
  const basis: PaygDiscountBasis | undefined = basisDraft ?? current?.discount_basis;
  const channelsChanged = !!current?.billable_channels && !!channels
    && (channels.length !== current.billable_channels.length || channels.some((k) => !current.billable_channels?.includes(k)));
  const basisChanged = !!current?.discount_basis && !!basis && basis !== current.discount_basis;
  const toggleChannel = (key: PaygChannelKey, on: boolean) => {
    const base = channels ?? [];
    const next = on ? [...base.filter((k) => k !== key), key] : base.filter((k) => k !== key);
    setChannelsDraft(channelOptions.map((o) => o.key).filter((k) => next.includes(k)));
    setPreview(null);
  };

  const limits = query.data?.limits;
  const errors: string[] = [];
  if (commission.trim() !== '' && proposed.bp === null) errors.push('Commission must be a percentage from 0 to 100 with at most two decimals.');
  if (cap.trim() !== '' && (proposed.capMinor === null || proposed.capMinor < 1 || (limits && proposed.capMinor > limits.max_fee_minor[1]))) errors.push('The per-order maximum must be a positive PKR amount.');
  if (minimum.trim() !== '' && (proposed.minMinor === null || (limits && (proposed.minMinor < limits.minimum_topup_minor[0] || proposed.minMinor > limits.minimum_topup_minor[1])))) {
    errors.push('The minimum top-up must be at least PKR 1.');
  }
  if (effective && localToIso(effective) === null) errors.push('The effective time is not a valid date.');

  // A blank cap keeps the current one, which may be "no maximum" (null); a typed cap must be a valid amount (checked above).
  const capReady = cap.trim() === '' || proposed.capMinor !== null;
  const changed =
    !!current &&
    proposed.bp !== null && capReady && proposed.minMinor !== null &&
    (proposed.bp !== current.commission_basis_points || proposed.capMinor !== current.max_fee_minor || proposed.minMinor !== current.minimum_topup_minor || channelsChanged || basisChanged);
  const reasonOk = reason.trim().length >= 3 && reason.trim().length <= 500;
  const canSave = changed && reasonOk && errors.length === 0;

  // Set when the server refused the save because it would move existing restaurants (see PaygPricingImpact).
  const [impact, setImpact] = useState<PaygPricingImpact | null>(null);

  const save = useMutation({
    mutationFn: (confirmed?: number) =>
      commercialBillingAdminApi.updatePaygPricing({
        reason: reason.trim(),
        commission_basis_points: proposed.bp as number,
        max_fee_minor: proposed.capMinor,
        minimum_topup_minor: proposed.minMinor as number,
        effective_from: localToIso(effective),
        ...(channels ? { billable_channels: channels } : {}),
        ...(basis ? { discount_basis: basis } : {}),
        ...(confirmed === undefined ? {} : { confirmed_affected_restaurants: confirmed }),
      }),
    onSuccess: () => {
      setImpact(null); setPreview(null); setFieldErrors({});
      toast.success('PAYG pricing saved as a new version.');
      setCommission(''); setCap(''); setMinimum(''); setEffective(''); setReason(''); setChannelsDraft(null); setBasisDraft(null);
      void queryClient.invalidateQueries({ queryKey: ['commercial-setup-payg-pricing'] });
      void queryClient.invalidateQueries({ queryKey: ['commercial-setup-audit'] });
    },
    onError: (error: unknown) => {
      const details = error instanceof ApiError ? (error.details as { impact?: PaygPricingImpact } | undefined) : undefined;
      if (error instanceof ApiError && error.code === 'PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED' && details?.impact) {
        setImpact(details.impact);
        return;
      }
      if (error instanceof ApiError && error.status === 422 && error.details && typeof error.details === 'object') {
        setFieldErrors(error.details as Record<string, unknown>);
      }
      toast.error(error instanceof Error ? error.message : 'Could not save the PAYG pricing.');
      // The save changed nothing, but the server may already hold newer terms (for example "already the terms in force"): re-read them
      // so the page never keeps showing an old version as in force.
      void queryClient.invalidateQueries({ queryKey: ['commercial-setup-payg-pricing'] });
    },
  });

  const previewMutation = useMutation({
    mutationFn: () =>
      commercialBillingAdminApi.paygPricingImpact({
        max_fee_minor: proposed.capMinor,
        effective_from: localToIso(effective),
        ...(channels ? { billable_channels: channels } : {}),
        ...(basis ? { discount_basis: basis } : {}),
      }),
    onSuccess: (data) => { setPreview(data); setFieldErrors({}); },
    onError: (error: unknown) => {
      if (error instanceof ApiError && error.status === 422 && error.details && typeof error.details === 'object') setFieldErrors(error.details as Record<string, unknown>);
      toast.error(error instanceof Error ? error.message : 'Could not preview the effect of this change.');
    },
  });

  if (query.isLoading) {
    return <Skeleton className="h-64 w-full" />;
  }
  if (query.isError || !query.data || !current) {
    return (
      <Card>
        <CardContent className="flex items-center justify-between gap-3 py-6 text-sm text-danger">
          <span>Could not load the PAYG pricing. Try again shortly.</span>
          <Button type="button" variant="outline" size="sm" onClick={() => query.refetch()}>Retry</Button>
        </CardContent>
      </Card>
    );
  }
  const view = query.data;

  const rows: { label: string; now: string; next: string }[] = [
    { label: 'Commission per completed charged order', now: `${current.commission_percent}%`, next: proposed.bp === null ? '—' : `${basisPointsToPercentString(proposed.bp)}%` },
    ...(current.billable_channels ? [{ label: 'Charged on', now: channelsText(current.billable_channels, channelOptions), next: channelsText(channels, channelOptions) }] : []),
    ...(current.discount_basis ? [{ label: 'Commission is calculated', now: basisShort(current.discount_basis), next: basisShort(basis) }] : []),
    { label: 'Most one order can cost', now: capLabel(current.max_fee_minor), next: cap.trim() === '' ? capLabel(current.max_fee_minor) : proposed.capMinor === null ? '—' : pkr(proposed.capMinor) },
    { label: 'Smallest wallet top-up', now: pkr(current.minimum_topup_minor), next: proposed.minMinor === null ? '—' : pkr(proposed.minMinor) },
    { label: 'Takes effect', now: current.effective_from ? `Since ${formatWhen(current.effective_from)}` : 'Launch default', next: effective && localToIso(effective) ? formatWhen(localToIso(effective)) : 'As soon as it is saved' },
  ];

  return (
    <div className="space-y-5" data-testid="payg-pricing-section">
    <Card className="border-line" data-testid="payg-terms-now">
      <CardHeader>
        <div className="flex items-center justify-between gap-3">
          <div className="flex items-center gap-2">
            <Wallet className="h-4 w-4 text-brand-primary" />
            <CardTitle className="text-base">Commission terms in force now</CardTitle>
          </div>
          <Badge variant="outline" className={view.prepaid_billing_enabled ? 'border-accent/30 text-accent-strong' : 'border-warning/30 text-warning'}>
            {view.prepaid_billing_enabled ? 'Prepaid billing is ON' : 'Prepaid billing is OFF'}
          </Badge>
        </div>
        <CardDescription>
          The platform terms for pay-as-you-go restaurants. {!view.prepaid_billing_enabled && ' Prepaid billing is switched off, so no restaurant is billed from these terms yet; weekly billing is unaffected.'}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-5">
        <div className="grid gap-3 sm:grid-cols-3">
          <div className="rounded-lg border border-line p-3">
            <div className="flex items-center gap-1.5 text-xs text-ink-muted"><Percent className="h-3.5 w-3.5" /> Commission now</div>
            <div className="mt-1 text-lg font-semibold" data-testid="payg-current-commission">{current.commission_percent}%</div>
          </div>
          <div className="rounded-lg border border-line p-3">
            <div className="text-xs text-ink-muted">Most one order can cost</div>
            <div className="mt-1 text-lg font-semibold" data-testid="payg-current-cap">{capLabel(current.max_fee_minor)}</div>
          </div>
          <div className="rounded-lg border border-line p-3">
            <div className="text-xs text-ink-muted">Smallest wallet top-up</div>
            <div className="mt-1 text-lg font-semibold" data-testid="payg-current-minimum">{pkr(current.minimum_topup_minor)}</div>
          </div>
        </div>
        <p className="text-xs text-ink-muted">
          In force since {formatWhen(current.effective_from)} (version {current.version === 0 ? 'launch default' : current.version}).{' '}
          <span data-testid="payg-current-basis">{basisLabel(current.eligible_value_components)}.</span>
        </p>
        {current.billable_channels && (
          <p className="text-xs text-ink-muted" data-testid="payg-current-channels">
            Charged on: {channelsText(current.billable_channels, channelOptions)}.{current.discount_basis && ` Commission is calculated ${basisShort(current.discount_basis)}.`}
          </p>
        )}

        {view.scheduled && (
          <div className="flex items-start gap-2 rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900" data-testid="payg-scheduled">
            <Calendar className="mt-0.5 h-4 w-4" />
            <span>
              Scheduled for {formatWhen(view.scheduled.effective_from)}: {view.scheduled.commission_percent}%, {view.scheduled.max_fee_minor === null ? 'no per-order maximum' : `up to ${pkr(view.scheduled.max_fee_minor)} per order`}, minimum top-up {pkr(view.scheduled.minimum_topup_minor)}.
              {view.scheduled.billable_channels && ` Charged on: ${channelsText(view.scheduled.billable_channels, channelOptions)}.`}
              {view.scheduled.discount_basis && ` Commission is calculated ${basisShort(view.scheduled.discount_basis)}.`}
            </span>
          </div>
        )}

        <p className="rounded-lg border border-line bg-counter p-3 text-xs text-ink-muted" data-testid="payg-override-note">
          Terms agreed for one restaurant (for example a special rate or per-order maximum) are managed on that restaurant&apos;s profile under Restaurants.
          Changing the platform terms here never overwrites them.
        </p>
      </CardContent>
    </Card>

    <Card className="border-line" data-testid="payg-terms-change">
      <CardHeader>
        <CardTitle className="text-base">Set new terms</CardTitle>
        <CardDescription>
          Every change is saved as a new version with a reason and a start time. Earlier versions, wallet entries and orders already accepted never change.
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-5">
        <div className="grid gap-3 sm:grid-cols-3">
          <label className="space-y-1 text-xs font-medium text-ink">
            New commission (%)
            <Input aria-label="New commission percent" inputMode="decimal" placeholder={current.commission_percent} value={commission} onChange={(e) => setCommission(e.target.value)} />
          </label>
          <label className="space-y-1 text-xs font-medium text-ink">
            New maximum per order (PKR)
            <Input aria-label="New maximum per order" inputMode="decimal" placeholder={current.max_fee_minor === null ? 'No maximum' : `${current.max_fee_minor / 100}`} value={cap} onChange={(e) => setCap(e.target.value)} />
          </label>
          <label className="space-y-1 text-xs font-medium text-ink">
            New minimum top-up (PKR)
            <Input aria-label="New minimum top-up" inputMode="decimal" placeholder={`${current.minimum_topup_minor / 100}`} value={minimum} onChange={(e) => setMinimum(e.target.value)} />
          </label>
        </div>
        {current.billable_channels && channels && (
          <fieldset className="space-y-2 rounded-lg border border-line p-3" data-testid="payg-channels">
            <legend className="px-1 text-xs font-semibold text-ink">Channels</legend>
            <p className="text-xs text-ink-muted">Commission is charged only on the channels switched on here.</p>
            {channelOptions.map((option) => (
              <label key={option.key} className="flex items-start gap-3 text-sm text-ink" data-testid={`payg-channel-${option.key}`}>
                <input
                  type="checkbox" role="switch" className="mt-1 h-4 w-4"
                  aria-label={`Charge commission on ${option.label}`}
                  checked={channels.includes(option.key)}
                  onChange={(e) => toggleChannel(option.key, e.target.checked)}
                />
                <span>
                  <span className="font-medium">{option.label}</span>
                  <span className="block text-xs text-ink-muted">{option.help}</span>
                </span>
              </label>
            ))}
            {fieldMessages(fieldErrors, 'billable_channels').map((m) => (
              <p key={m} role="alert" className="text-xs text-danger" data-testid="payg-channels-error">{m}</p>
            ))}
            {channels.length === 0 && (
              <p className="flex items-start gap-2 rounded-md bg-warning-soft p-2 text-xs text-warning" role="status" data-testid="payg-warn-all-off">
                <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" /> No commission will be charged on any channel.
              </p>
            )}
            {!channels.includes('whatsapp_ai') && (
              <p className="flex items-start gap-2 rounded-md bg-warning-soft p-2 text-xs text-warning" role="status" data-testid="payg-warn-whatsapp-off">
                <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" /> WhatsApp orders will no longer be charged.
              </p>
            )}
          </fieldset>
        )}
        {current.discount_basis && basis && (
          <fieldset className="space-y-2 rounded-lg border border-line p-3" data-testid="payg-discount-basis">
            <legend className="px-1 text-xs font-semibold text-ink">Commission is calculated…</legend>
            {basisOptions.map((option) => (
              <label key={option.key} className="flex items-start gap-3 text-sm text-ink">
                <input
                  type="radio" name="payg-discount-basis" className="mt-1 h-4 w-4"
                  checked={basis === option.key}
                  onChange={() => { setBasisDraft(option.key); setPreview(null); }}
                />
                <span>
                  <span className="font-medium">{option.label}</span>
                  <span className="block text-xs text-ink-muted">{option.sentence}</span>
                </span>
              </label>
            ))}
            {fieldMessages(fieldErrors, 'discount_basis').map((m) => (
              <p key={m} role="alert" className="text-xs text-danger" data-testid="payg-basis-error">{m}</p>
            ))}
          </fieldset>
        )}

        <label className="block space-y-1 text-xs font-medium text-ink">
          Takes effect (leave empty for now)
          <Input aria-label="Effective time" type="datetime-local" value={effective} onChange={(e) => setEffective(e.target.value)} />
        </label>

        <Table>
          <TableHeader>
            <TableRow>
              <TableHead className="text-xs">Setting</TableHead>
              <TableHead className="text-xs">In force now</TableHead>
              <TableHead className="text-xs">After this change</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((row) => (
              <TableRow key={row.label}>
                <TableCell className="text-xs">{row.label}</TableCell>
                <TableCell className="text-xs">{row.now}</TableCell>
                <TableCell className={`text-xs ${row.now !== row.next ? 'font-semibold text-brand-primary' : ''}`}>{row.next}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>

        <div className="flex items-start gap-2 rounded-lg bg-counter p-3 text-xs text-ink-muted">
          <Info className="mt-0.5 h-4 w-4 shrink-0" />
          <ul className="list-disc space-y-1 pl-4">
            <li>The free trial stays at 0%. After the trial, commission is charged only on the channels switched on above, when an order is completed. Dine-in orders are charged as each order is served.</li>
            <li>A restaurant moves to the new terms at its first order accepted after the start time. An order accepted earlier keeps its original rate.</li>
            <li>A price set by hand for one restaurant is never overwritten.</li>
            <li>A changed minimum top-up applies to claims submitted after it starts; claims already submitted are unchanged.</li>
          </ul>
        </div>

        {errors.map((message) => (
          <p key={message} role="alert" className="text-xs text-danger">{message}</p>
        ))}

        <div className="space-y-2">
          <Input aria-label="Reason for this change" placeholder="Reason for change (required, 3-500 characters)" value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} />
          <Button type="button" disabled={!canSave || save.isPending} onClick={() => { setImpact(null); save.mutate(undefined); }}>
            <Save className="mr-1.5 h-4 w-4" /> {save.isPending ? 'Saving…' : 'Save as a new version'}
          </Button>
          <Button type="button" variant="outline" className="ml-2" disabled={!changed || errors.length > 0 || previewMutation.isPending} onClick={() => previewMutation.mutate()}>
            {previewMutation.isPending ? 'Checking…' : 'Preview the effect'}
          </Button>
        </div>

        {preview && !impact && (
          <div className="space-y-1 rounded-lg border border-line bg-counter p-3 text-sm text-ink" data-testid="payg-preview">
            <p className="font-semibold">What this change would do</p>
            {preview.affected_restaurants === 0
              ? <p>No restaurant on the standard terms would be affected.</p>
              : <p>It would affect {restaurantsText(preview.affected_restaurants)} on the standard terms, at their next order.</p>}
            <ul className="list-disc pl-5">
              {impactSentences(preview, channelOptions).map((line) => <li key={line}>{line}</li>)}
            </ul>
          </div>
        )}

        {impact && (
          <div role="alert" className="space-y-2 rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="payg-impact">
            <p className="font-semibold">This change affects restaurants that already have a price.</p>
            <p>
              At their next order, {impact.affected_restaurants} restaurant(s) {impact.basis_change > 0 || impact.cap_removed > 0 ? 'would move:' : 'would be affected.'}
              {impact.basis_change > 0 && ` ${impact.basis_change} to a different commission basis (${impact.new_eligible_value_components.includes('delivery') ? 'items and delivery' : 'items only, delivery not charged'})`}
              {impact.basis_change > 0 && impact.cap_removed > 0 && ' and'}
              {impact.cap_removed > 0 && ` ${impact.cap_removed} to no per-order maximum`}
              {(impact.basis_change > 0 || impact.cap_removed > 0) && '.'}
              {' '}Orders already placed keep their price.
            </p>
            <ul className="list-disc pl-5" data-testid="payg-impact-sentences">
              {impactSentences(impact, channelOptions).map((line) => <li key={line}>{line}</li>)}
            </ul>
            <div className="flex gap-2">
              <Button type="button" variant="destructive" disabled={save.isPending} data-testid="payg-impact-confirm" onClick={() => save.mutate(impact.affected_restaurants)}>
                Confirm and save for {impact.affected_restaurants} restaurant(s)
              </Button>
              <Button type="button" variant="outline" onClick={() => setImpact(null)}>Cancel</Button>
            </div>
          </div>
        )}

      </CardContent>
    </Card>

    <Card className="border-line" data-testid="payg-terms-history">
      <CardHeader>
        <CardTitle className="text-base">Version history</CardTitle>
        <CardDescription>Newest first. Orders keep the terms they were accepted under.</CardDescription>
      </CardHeader>
      <CardContent>
        <div>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="text-xs">Version</TableHead>
                <TableHead className="text-xs">Commission</TableHead>
                <TableHead className="text-xs">Max / order</TableHead>
                <TableHead className="text-xs">Min top-up</TableHead>
                <TableHead className="text-xs">Charged on</TableHead>
                <TableHead className="text-xs">Starts</TableHead>
                <TableHead className="text-xs">Status</TableHead>
                <TableHead className="text-xs">Reason</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {view.history.map((row) => (
                <TableRow key={`${row.version}-${row.id ?? 'default'}`} data-testid="payg-history-row">
                  <TableCell className="text-xs">{row.version === 0 ? 'Launch default' : `v${row.version}`}</TableCell>
                  <TableCell className="text-xs">{row.commission_percent}%</TableCell>
                  <TableCell className="text-xs">{capLabel(row.max_fee_minor)}</TableCell>
                  <TableCell className="text-xs">{pkr(row.minimum_topup_minor)}</TableCell>
                  <TableCell className="text-xs" data-testid="payg-history-channels">
                    {channelsText(row.billable_channels, channelOptions)}
                    {row.discount_basis && <span className="block text-ink-muted">{basisShort(row.discount_basis)}</span>}
                  </TableCell>
                  <TableCell className="text-xs">{formatWhen(row.effective_from)}</TableCell>
                  <TableCell className="text-xs">{STATUS_LABEL[row.status]}</TableCell>
                  <TableCell className="text-xs">{row.reason}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>
    </div>
  );
}
