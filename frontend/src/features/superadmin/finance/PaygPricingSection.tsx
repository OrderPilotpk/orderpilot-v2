import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Calendar, Info, Percent, Save, Wallet } from 'lucide-react';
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

  const query = useQuery({ queryKey: ['commercial-setup-payg-pricing'], queryFn: () => commercialBillingAdminApi.paygPricing() });
  const current: PaygTerms | undefined = query.data?.current;

  const proposed = useMemo(() => {
    const bp = commission.trim() === '' ? (current ? current.commission_basis_points : null) : percentToBasisPoints(commission);
    const capMinor = cap.trim() === '' ? (current ? current.max_fee_minor : null) : parseDecimalToMinor(cap);
    const minMinor = minimum.trim() === '' ? (current ? current.minimum_topup_minor : null) : parseDecimalToMinor(minimum);
    return { bp, capMinor, minMinor };
  }, [commission, cap, minimum, current]);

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
    (proposed.bp !== current.commission_basis_points || proposed.capMinor !== current.max_fee_minor || proposed.minMinor !== current.minimum_topup_minor);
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
        ...(confirmed === undefined ? {} : { confirmed_affected_restaurants: confirmed }),
      }),
    onSuccess: () => {
      setImpact(null);
      toast.success('PAYG pricing saved as a new version.');
      setCommission(''); setCap(''); setMinimum(''); setEffective(''); setReason('');
      void queryClient.invalidateQueries({ queryKey: ['commercial-setup-payg-pricing'] });
      void queryClient.invalidateQueries({ queryKey: ['commercial-setup-audit'] });
    },
    onError: (error: unknown) => {
      const details = error instanceof ApiError ? (error.details as { impact?: PaygPricingImpact } | undefined) : undefined;
      if (error instanceof ApiError && error.code === 'PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED' && details?.impact) {
        setImpact(details.impact);
        return;
      }
      toast.error(error instanceof Error ? error.message : 'Could not save the PAYG pricing.');
    },
  });

  if (query.isLoading) {
    return <Skeleton className="h-64 w-full" />;
  }
  if (query.isError || !query.data || !current) {
    return (
      <Card>
        <CardContent className="flex items-center justify-between gap-3 py-6 text-sm text-red-700">
          <span>Could not load the PAYG pricing. Try again shortly.</span>
          <Button type="button" variant="outline" size="sm" onClick={() => query.refetch()}>Retry</Button>
        </CardContent>
      </Card>
    );
  }
  const view = query.data;

  const rows: { label: string; now: string; next: string }[] = [
    { label: 'Commission per completed WhatsApp AI order', now: `${current.commission_percent}%`, next: proposed.bp === null ? '—' : `${basisPointsToPercentString(proposed.bp)}%` },
    { label: 'Most one order can cost', now: capLabel(current.max_fee_minor), next: cap.trim() === '' ? capLabel(current.max_fee_minor) : proposed.capMinor === null ? '—' : pkr(proposed.capMinor) },
    { label: 'Smallest wallet top-up', now: pkr(current.minimum_topup_minor), next: proposed.minMinor === null ? '—' : pkr(proposed.minMinor) },
    { label: 'Takes effect', now: current.effective_from ? `Since ${formatWhen(current.effective_from)}` : 'Launch default', next: effective && localToIso(effective) ? formatWhen(localToIso(effective)) : 'As soon as it is saved' },
  ];

  return (
    <div className="space-y-5" data-testid="payg-pricing-section">
    <Card className="border-slate-200/80" data-testid="payg-terms-now">
      <CardHeader>
        <div className="flex items-center justify-between gap-3">
          <div className="flex items-center gap-2">
            <Wallet className="h-4 w-4 text-brand-primary" />
            <CardTitle className="text-base">Commission terms in force now</CardTitle>
          </div>
          <Badge variant="outline" className={view.prepaid_billing_enabled ? 'border-emerald-300 text-emerald-700' : 'border-amber-300 text-amber-700'}>
            {view.prepaid_billing_enabled ? 'Prepaid billing is ON' : 'Prepaid billing is OFF'}
          </Badge>
        </div>
        <CardDescription>
          The platform terms for pay-as-you-go restaurants. {!view.prepaid_billing_enabled && ' Prepaid billing is switched off, so no restaurant is billed from these terms yet; weekly billing is unaffected.'}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-5">
        <div className="grid gap-3 sm:grid-cols-3">
          <div className="rounded-lg border border-slate-200 p-3">
            <div className="flex items-center gap-1.5 text-xs text-slate-500"><Percent className="h-3.5 w-3.5" /> Commission now</div>
            <div className="mt-1 text-lg font-semibold" data-testid="payg-current-commission">{current.commission_percent}%</div>
          </div>
          <div className="rounded-lg border border-slate-200 p-3">
            <div className="text-xs text-slate-500">Most one order can cost</div>
            <div className="mt-1 text-lg font-semibold" data-testid="payg-current-cap">{capLabel(current.max_fee_minor)}</div>
          </div>
          <div className="rounded-lg border border-slate-200 p-3">
            <div className="text-xs text-slate-500">Smallest wallet top-up</div>
            <div className="mt-1 text-lg font-semibold" data-testid="payg-current-minimum">{pkr(current.minimum_topup_minor)}</div>
          </div>
        </div>
        <p className="text-xs text-slate-500">
          In force since {formatWhen(current.effective_from)} (version {current.version === 0 ? 'launch default' : current.version}).{' '}
          <span data-testid="payg-current-basis">{basisLabel(current.eligible_value_components)}.</span>
        </p>

        {view.scheduled && (
          <div className="flex items-start gap-2 rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900" data-testid="payg-scheduled">
            <Calendar className="mt-0.5 h-4 w-4" />
            <span>
              Scheduled for {formatWhen(view.scheduled.effective_from)}: {view.scheduled.commission_percent}%, {view.scheduled.max_fee_minor === null ? 'no per-order maximum' : `up to ${pkr(view.scheduled.max_fee_minor)} per order`}, minimum top-up {pkr(view.scheduled.minimum_topup_minor)}.
            </span>
          </div>
        )}

        <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-600" data-testid="payg-override-note">
          Terms agreed for one restaurant (for example a special rate or per-order maximum) are managed on that restaurant&apos;s profile under Restaurants.
          Changing the platform terms here never overwrites them.
        </p>
      </CardContent>
    </Card>

    <Card className="border-slate-200/80" data-testid="payg-terms-change">
      <CardHeader>
        <CardTitle className="text-base">Set new terms</CardTitle>
        <CardDescription>
          Every change is saved as a new version with a reason and a start time. Earlier versions, wallet entries and orders already accepted never change.
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-5">
        <div className="grid gap-3 sm:grid-cols-3">
          <label className="space-y-1 text-xs font-medium text-slate-700">
            New commission (%)
            <Input aria-label="New commission percent" inputMode="decimal" placeholder={current.commission_percent} value={commission} onChange={(e) => setCommission(e.target.value)} />
          </label>
          <label className="space-y-1 text-xs font-medium text-slate-700">
            New maximum per order (PKR)
            <Input aria-label="New maximum per order" inputMode="decimal" placeholder={current.max_fee_minor === null ? 'No maximum' : `${current.max_fee_minor / 100}`} value={cap} onChange={(e) => setCap(e.target.value)} />
          </label>
          <label className="space-y-1 text-xs font-medium text-slate-700">
            New minimum top-up (PKR)
            <Input aria-label="New minimum top-up" inputMode="decimal" placeholder={`${current.minimum_topup_minor / 100}`} value={minimum} onChange={(e) => setMinimum(e.target.value)} />
          </label>
        </div>
        <label className="block space-y-1 text-xs font-medium text-slate-700">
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

        <div className="flex items-start gap-2 rounded-lg bg-slate-50 p-3 text-xs text-slate-600">
          <Info className="mt-0.5 h-4 w-4 shrink-0" />
          <ul className="list-disc space-y-1 pl-4">
            <li>The free trial stays at 0%. Only completed WhatsApp AI orders are charged; QR and web ordering stay free.</li>
            <li>A restaurant moves to the new terms at its first order accepted after the start time. An order accepted earlier keeps its original rate.</li>
            <li>A price set by hand for one restaurant is never overwritten.</li>
            <li>A changed minimum top-up applies to claims submitted after it starts; claims already submitted are unchanged.</li>
          </ul>
        </div>

        {errors.map((message) => (
          <p key={message} role="alert" className="text-xs text-red-700">{message}</p>
        ))}

        <div className="space-y-2">
          <Input aria-label="Reason for this change" placeholder="Reason for change (required, 3-500 characters)" value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} />
          <Button type="button" disabled={!canSave || save.isPending} onClick={() => { setImpact(null); save.mutate(undefined); }}>
            <Save className="mr-1.5 h-4 w-4" /> {save.isPending ? 'Saving…' : 'Save as a new version'}
          </Button>
        </div>

        {impact && (
          <div role="alert" className="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" data-testid="payg-impact">
            <p className="font-semibold">This change affects restaurants that already have a price.</p>
            <p>
              At their next order, {impact.affected_restaurants} restaurant(s) would move:
              {impact.basis_change > 0 && ` ${impact.basis_change} to a different commission basis (${impact.new_eligible_value_components.includes('delivery') ? 'items and delivery' : 'items only, delivery not charged'})`}
              {impact.basis_change > 0 && impact.cap_removed > 0 && ' and'}
              {impact.cap_removed > 0 && ` ${impact.cap_removed} to no per-order maximum`}.
              Orders already placed keep their price.
            </p>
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

    <Card className="border-slate-200/80" data-testid="payg-terms-history">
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
