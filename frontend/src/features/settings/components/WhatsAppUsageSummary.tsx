import { MessageSquare } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { useWhatsAppConnection } from '../../../hooks/useWhatsAppConnection';
import { effectiveUsageMode, useCurrentWhatsAppUsage, useNumberLabel, usageMode, usageModeNotice } from './BillingWhatsAppUsage';
import { utcMonthKey } from '../api/whatsappUsageApi';

/**
 * A compact WhatsApp-usage entry on the Wallet & Billing dashboard: one line per Meta number (never added up into a shared quota),
 * or an honest "unavailable" when messages are not being counted, with a link to the full report.
 */
export function WhatsAppUsageSummary({ onOpen }: { onOpen: () => void }) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const { connection } = useWhatsAppConnection();
  const usage = useCurrentWhatsAppUsage(workspaceId);
  const numberLabel = useNumberLabel();
  const data = usage.data;
  const mode = data ? effectiveUsageMode(usageMode(data.evidence_coverage), data.numbers, true) : 'unavailable';
  const key = data ? utcMonthKey(data.period.start) : null;
  const month = data ? new Intl.DateTimeFormat('en-PK', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(data.period.start)) : '';
  const onMeta = connection?.transport === 'meta_cloud' && connection?.status === 'connected';

  return (
    <Card className="p-4 sm:p-5 flex flex-wrap items-center justify-between gap-3" data-testid="whatsapp-usage-summary" aria-label="WhatsApp message usage">
      <div className="min-w-0 flex-1 basis-full sm:basis-0 space-y-1">
        <h2 className="text-sm font-semibold text-ink flex flex-wrap items-center gap-x-2 gap-y-1">
          <span className="rounded-xl bg-accent-soft text-accent border border-accent/30 p-2" aria-hidden="true"><MessageSquare className="w-4 h-4" /></span>
          WhatsApp messages{month ? <span className="text-xs font-medium text-ink-muted basis-full sm:basis-auto">{month} (UTC)</span> : null}
        </h2>
        {usage.isLoading && <p className="text-sm text-ink-muted">Loading usage…</p>}
        {usage.isError && <p className="text-sm text-warning" role="status" data-testid="usage-summary-error">Usage could not be loaded right now.</p>}
        {data && mode === 'unavailable' && <p className="text-sm text-warning" role="status" data-testid="usage-summary-unavailable">Usage unavailable. OrderPilot is not counting WhatsApp messages right now, so no figure is shown.</p>}
        {data && mode === 'none_recorded' && <p className="text-sm text-warning" role="status" data-testid="usage-summary-none">{usageModeNotice('none_recorded', 'this month')}</p>}
        {data && (mode === 'provisional' || mode === 'incomplete' || mode === 'complete') && data.numbers.length === 0 && (
          <p className="text-sm text-ink-muted" data-testid="usage-summary-none">No WhatsApp messages delivered so far this month{mode === 'complete' ? '' : ' (not a final zero)'}.</p>
        )}
        {data && (mode === 'provisional' || mode === 'incomplete' || mode === 'complete') && data.numbers.length > 0 && onMeta && (
          <ul className="space-y-0.5" data-testid="usage-summary-numbers" data-mode={mode}>
            {data.numbers.map((n) => {
              const allowance = key ? n.free_service_allowance[key] : undefined;
              return (
                <li key={n.phone_number_id} className="text-sm text-ink break-words" data-testid="usage-summary-number">
                  <span className="font-medium text-ink">{numberLabel(n.phone_number_id).primary}</span>
                  {': '}
                  {allowance
                    ? `${allowance.allowance_used.toLocaleString('en-PK')} of ${allowance.allowance_limit.toLocaleString('en-PK')} free service messages used`
                    : `${n.delivered.toLocaleString('en-PK')} messages delivered`}
                  {n.billable > 0 ? `, ${n.billable.toLocaleString('en-PK')} billed by Meta` : ''}
                  {mode === 'incomplete' ? ' (counting started this month)' : ''}
                  {allowance && allowance.allowance_limit > 0 && (
                    <span className="block h-1.5 mt-1.5 rounded-full bg-counter overflow-hidden max-w-md" aria-hidden="true">
                      <span
                        className={`block h-full rounded-full ${allowance.allowance_remaining / allowance.allowance_limit <= 0.1 ? 'bg-danger' : allowance.allowance_remaining / allowance.allowance_limit <= 0.2 ? 'bg-warning' : 'bg-accent'}`}
                        style={{ width: `${Math.max(Math.min(100, Math.round((allowance.allowance_used / allowance.allowance_limit) * 100)), allowance.allowance_used > 0 ? 2 : 0)}%` }}
                      />
                    </span>
                  )}
                </li>
              );
            })}
          </ul>
        )}
        {data && (mode === 'provisional' || mode === 'incomplete' || mode === 'complete') && data.numbers.length > 0 && !onMeta && (
          <p className="text-sm text-ink-muted" data-testid="usage-summary-baileys">
            {connection?.transport === 'baileys' && connection?.status === 'connected'
              ? `${data.numbers.reduce((sum, n) => sum + n.delivered, 0).toLocaleString('en-PK')} messages delivered through WhatsApp Web (QR connection). Meta does not charge per message on this connection.`
              : 'Connect your WhatsApp number to see usage details.'}
          </p>
        )}
        {onMeta && <p className="text-sm text-ink-muted">Meta&apos;s charges for messages are separate from your OrderPilot wallet.</p>}
      </div>
      <Button variant="outline" size="sm" onClick={onOpen} data-testid="open-whatsapp-usage">View usage</Button>
    </Card>
  );
}
