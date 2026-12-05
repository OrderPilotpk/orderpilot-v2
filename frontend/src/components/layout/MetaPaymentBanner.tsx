import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, ExternalLink } from 'lucide-react';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { useWorkspaceStore } from '../../store/workspace.store';
import { META_BILLING_HUB_URL } from '../../lib/billingDisplay';
import { paymentUrgency } from '../../features/settings/components/BillingWhatsAppUsage';
import { utcMonthKey, whatsappUsageApi } from '../../features/settings/api/whatsappUsageApi';

/**
 * Shown on every dashboard page when a restaurant connected through Meta is close to (or past) its monthly free service messages.
 * Meta stops delivering replies once the free messages are used up and no payment method is on file, so this must not hide on the
 * Billing page. OrderPilot cannot see whether a card is already added, so the wording only says what is certain: the free messages
 * are running out or used up. Same thresholds as the Billing page card (20% left, none left). Hidden when OrderPilot pays Meta.
 */
export function MetaPaymentBanner() {
  const { connection } = useWhatsAppConnection();
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const onMeta = connection?.transport === 'meta_cloud' && connection?.status === 'connected';
  const usage = useQuery({
    queryKey: ['whatsapp-usage', workspaceId, 'payment-banner'],
    queryFn: () => whatsappUsageApi.get(),
    enabled: Boolean(workspaceId) && onMeta,
    staleTime: 5 * 60_000,
    refetchOnWindowFocus: false,
  });
  const data = usage.data;
  if (!onMeta || !data || data.numbers.length === 0) return null;
  if (data.numbers.every((n) => n.meta_bills === 'orderpilot')) return null;

  const monthKey = utcMonthKey(data.period.start);
  const urgency = paymentUrgency(data.numbers.map((n) => n.free_service_allowance[monthKey]).filter((a): a is NonNullable<typeof a> => Boolean(a)));
  if (urgency === 'calm') return null;

  const out = urgency === 'out';
  return (
    <div role="alert" data-testid="meta-payment-banner" data-urgency={urgency}
      className={`border-b px-4 py-3 sm:px-6 ${out ? 'border-danger/30 bg-danger-soft text-danger' : 'border-warning/30 bg-warning-soft text-ink'}`}>
      <div className="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3">
        <div className="flex items-start gap-2.5">
          <AlertTriangle className={`mt-0.5 h-4 w-4 shrink-0 ${out ? 'text-danger' : 'text-warning'}`} aria-hidden="true" />
          <p className="text-sm font-semibold">
            {out
              ? 'Your free WhatsApp messages for this month are used up. Without a payment method on Meta, your replies and order updates may stop reaching customers.'
              : 'Your free WhatsApp messages are running out. Add a payment method on Meta so your replies and order updates keep reaching customers.'}
          </p>
        </div>
        <a href={META_BILLING_HUB_URL} target="_blank" rel="noopener noreferrer" data-testid="meta-payment-banner-link"
          className="inline-flex items-center gap-2 rounded-lg bg-accent px-3.5 py-2 text-xs font-bold text-accent-on hover:bg-accent-strong">
          Add payment method <ExternalLink className="h-3.5 w-3.5" aria-hidden="true" />
        </a>
      </div>
    </div>
  );
}
