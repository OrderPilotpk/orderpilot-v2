import { MessageSquare } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { useCurrentWhatsAppUsage, useNumberLabel, usageMode, usageModeNotice } from './BillingWhatsAppUsage';
import { utcMonthKey } from '../api/whatsappUsageApi';

/**
 * A compact WhatsApp-usage entry on the Wallet & Billing dashboard: one line per Meta number (never added up into an invented shared
 * quota), or an honest "unavailable or incomplete" when delivery evidence is not captured, with a link to the full report.
 */
export function WhatsAppUsageSummary({ onOpen }: { onOpen: () => void }) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const usage = useCurrentWhatsAppUsage(workspaceId);
  const numberLabel = useNumberLabel();
  const data = usage.data;
  const mode = data ? usageMode(data.evidence_coverage) : 'unavailable';
  const key = data ? utcMonthKey(data.period.start) : null;
  const month = data ? new Intl.DateTimeFormat('en-PK', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(data.period.start)) : '';

  return (
    <Card className="p-4 sm:p-5 flex flex-wrap items-center justify-between gap-3" data-testid="whatsapp-usage-summary" aria-label="WhatsApp message usage">
      <div className="min-w-0 flex-1 basis-full sm:basis-0 space-y-1">
        <h2 className="text-sm font-semibold text-slate-900 flex flex-wrap items-center gap-x-2 gap-y-1">
          <span className="rounded-xl bg-emerald-50 text-[#16A34A] border border-emerald-200/60 p-2" aria-hidden="true"><MessageSquare className="w-4 h-4" /></span>
          WhatsApp messages{month ? <span className="text-xs font-medium text-slate-500 basis-full sm:basis-auto">{month} (UTC)</span> : null}
        </h2>
        {usage.isLoading && <p className="text-xs text-slate-500">Loading usage…</p>}
        {usage.isError && <p className="text-xs text-amber-900" role="status" data-testid="usage-summary-error">Usage could not be loaded right now.</p>}
        {data && mode === 'unavailable' && <p className="text-xs text-amber-900" role="status" data-testid="usage-summary-unavailable">Usage unavailable. OrderPilot is not recording Meta&apos;s delivery reports right now, so no figure is shown.</p>}
        {data && mode === 'none_recorded' && <p className="text-xs text-amber-900" role="status" data-testid="usage-summary-none">{usageModeNotice('none_recorded', 'this month')}</p>}
        {data && (mode === 'provisional' || mode === 'incomplete' || mode === 'complete') && data.numbers.length === 0 && (
          <p className="text-xs text-slate-600" data-testid="usage-summary-none">No delivered WhatsApp messages observed so far this month{mode === 'complete' ? '' : ' (not a final zero)'}.</p>
        )}
        {data && (mode === 'provisional' || mode === 'incomplete' || mode === 'complete') && data.numbers.length > 0 && (
          <ul className="space-y-0.5" data-testid="usage-summary-numbers" data-mode={mode}>
            {data.numbers.map((n) => {
              const count = key ? n.free_service_allowance[key]?.service_delivered : undefined;
              return (
                <li key={n.phone_number_id} className="text-xs text-slate-700 break-words" data-testid="usage-summary-number">
                  <span className="font-medium text-slate-900">{numberLabel(n.phone_number_id).primary}</span>
                  {': '}{typeof count === 'number' ? `${count.toLocaleString('en-PK')} service messages ${mode === 'complete' ? 'counted' : 'counted so far'}` : `${n.delivered.toLocaleString('en-PK')} delivered`}
                  {mode === 'provisional' ? ' (provisional)' : mode === 'incomplete' ? ' (observed only, incomplete)' : ''}
                </li>
              );
            })}
          </ul>
        )}
        <p className="text-[11px] text-slate-500">Meta&apos;s charges for messages are separate from your OrderPilot wallet.</p>
      </div>
      <Button variant="outline" size="sm" onClick={onOpen} data-testid="open-whatsapp-usage">View usage</Button>
    </Card>
  );
}
