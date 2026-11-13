import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Info, Loader2, MessageSquare } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { utcMonth, whatsappUsageApi } from '../api/whatsappUsageApi';
import { formatEstimate, metaBillsLabel } from '../../../lib/billingDisplay';

const CATEGORY: Record<string, string> = {
  service: 'Service (customer replies)', utility: 'Utility templates', marketing: 'Marketing templates',
  authentication: 'Authentication templates', authentication_international: 'Authentication (international)', unknown: 'Not reported by Meta',
};

export const whatsappUsageKey = (workspaceId: string | undefined, monthKey: string) => ['whatsapp-usage', workspaceId, monthKey];

/**
 * Phase 8 — WhatsApp usage (plan §9.1 section 3, §6.4; contract M-2…M-10): per business number, the free service-message
 * allowance of the calendar month (UTC, as Meta counts it), delivered and billable messages, ESTIMATED Meta charges and who Meta
 * bills. Estimates come from Meta's published rates and delivery reports; Meta's invoice is final; nothing is charged to the
 * OrderPilot wallet. Incomplete data is said so, never shown as zero.
 */
export function BillingWhatsAppUsage() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const [offset, setOffset] = useState(0);
  const month = useMemo(() => utcMonth(new Date(), offset), [offset]);
  const usage = useQuery({
    queryKey: whatsappUsageKey(workspaceId, month.key),
    queryFn: () => whatsappUsageApi.get(month.start, month.end),
    enabled: Boolean(workspaceId),
    staleTime: 60_000,
  });
  const label = new Intl.DateTimeFormat('en-PK', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(month.start));
  const data = usage.data;

  return (
    <div className="space-y-4" data-testid="billing-whatsapp-usage">
      <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <p className="text-sm font-semibold text-slate-900 flex items-center gap-2"><MessageSquare className="w-4 h-4 text-[#16A34A]" aria-hidden="true" /> WhatsApp usage — {label}</p>
            <p className="text-xs text-slate-500">Calendar month in UTC, as Meta counts it. Only Meta (WhatsApp Cloud) numbers are metered.</p>
          </div>
          <div className="flex gap-2" role="group" aria-label="Choose month">
            <Button variant={offset === 0 ? 'default' : 'outline'} size="sm" aria-pressed={offset === 0} onClick={() => setOffset(0)}>This month</Button>
            <Button variant={offset === 1 ? 'default' : 'outline'} size="sm" aria-pressed={offset === 1} onClick={() => setOffset(1)}>Last month</Button>
          </div>
        </div>
        <p className="text-xs rounded-xl border border-sky-200 bg-sky-50/60 text-sky-900 p-3 flex gap-2" data-testid="usage-disclaimer">
          <Info className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
          <span>Meta charges are estimates from Meta&apos;s published rates and delivery reports; Meta&apos;s own invoice is the final amount. Nothing here is charged to your OrderPilot wallet.</span>
        </p>
        {usage.isLoading && <p className="text-xs text-slate-500 flex items-center gap-2"><Loader2 className="w-3.5 h-3.5 animate-spin" aria-hidden="true" /> Loading usage…</p>}
        {usage.isError && (
          <div role="status" className="flex flex-wrap items-center gap-2 text-xs text-red-700" data-testid="usage-error">
            <span>Your WhatsApp usage could not be loaded.</span>
            <Button variant="outline" size="sm" onClick={() => usage.refetch()}>Retry usage</Button>
          </div>
        )}
        {data && !data.evidence_coverage.complete && (
          <p className="text-xs rounded-xl border border-amber-200 bg-amber-50 text-amber-900 p-3" role="status" data-testid="usage-coverage">
            These figures may be incomplete{data.evidence_coverage.status === 'period_in_progress' ? ': the month is still in progress' : ''}. {data.evidence_coverage.note ?? ''}
          </p>
        )}
        {data && data.numbers.length === 0 && (
          <p className="text-xs text-slate-500" data-testid="usage-empty">No Meta WhatsApp messages were recorded for your numbers in {label}.</p>
        )}
      </Card>

      {data?.numbers.map((n) => {
        const allowance = n.free_service_allowance[month.key];
        const estimate = formatEstimate(n.estimated_meta_charges);
        const undetermined = n.unknown_pricing + n.conflicting_pricing;
        return (
          <Card key={n.phone_number_id} className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3" data-testid="usage-number" data-number={n.phone_number_id}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="text-sm font-semibold text-slate-900">WhatsApp number <span className="font-mono text-xs text-slate-600">{n.phone_number_id}</span></p>
              <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-slate-100 text-slate-700" data-testid="meta-bills">{metaBillsLabel(n.meta_bills)}</span>
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
              <div className="rounded-xl bg-slate-50 p-3">
                <p className="text-slate-500">Free service messages</p>
                <p className="text-base font-bold text-slate-900" data-testid="allowance">{allowance ? `${allowance.allowance_used.toLocaleString('en-PK')} / ${allowance.allowance_limit.toLocaleString('en-PK')}` : '—'}</p>
                {allowance && <p className="text-slate-500">{allowance.allowance_remaining.toLocaleString('en-PK')} free left</p>}
              </div>
              <div className="rounded-xl bg-slate-50 p-3">
                <p className="text-slate-500">Delivered</p>
                <p className="text-base font-bold text-slate-900">{n.delivered.toLocaleString('en-PK')}</p>
              </div>
              <div className="rounded-xl bg-slate-50 p-3">
                <p className="text-slate-500">Billable by Meta</p>
                <p className="text-base font-bold text-slate-900" data-testid="billable">{n.billable.toLocaleString('en-PK')}</p>
              </div>
              <div className="rounded-xl bg-slate-50 p-3">
                <p className="text-slate-500">Estimated Meta charge</p>
                <p className="text-base font-bold text-slate-900" data-testid="estimate">{estimate ? `≈ ${estimate}` : n.billable > 0 ? 'Not priced yet' : 'None'}</p>
                <p className="text-slate-500">{n.estimated_complete ? 'Estimate' : 'Estimate — incomplete'}</p>
              </div>
            </div>
            {Object.keys(n.billable_by_category).length > 0 && (
              <ul className="text-xs text-slate-600 space-y-0.5" aria-label="Billable messages by category">
                {Object.entries(n.billable_by_category).map(([category, count]) => (
                  <li key={category}>{CATEGORY[category] ?? category}: {count.toLocaleString('en-PK')} billable</li>
                ))}
              </ul>
            )}
            {undetermined > 0 && <p className="text-xs text-amber-800">{undetermined} delivered message{undetermined === 1 ? '' : 's'} without clear pricing from Meta (not counted as free or billable).</p>}
            {allowance && !allowance.evidence_complete && <p className="text-xs text-amber-800">The free-allowance count for this month is based on incomplete delivery reports.</p>}
            <p className="text-[11px] text-slate-500">
              {n.meta_bills === 'you_directly'
                ? 'Meta bills you directly for this number. OrderPilot does not charge you for these messages.'
                : n.meta_bills === 'orderpilot'
                  ? 'Meta bills OrderPilot for this number. No WhatsApp charge is passed on to your wallet.'
                  : 'Who Meta bills for this number is not confirmed yet. Nothing is charged to your wallet.'}
            </p>
          </Card>
        );
      })}
    </div>
  );
}
