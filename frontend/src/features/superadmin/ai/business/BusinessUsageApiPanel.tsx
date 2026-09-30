import { CheckCircle2, RefreshCw } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { adminAiApi, BusinessAiUsageDetail } from '../api/adminAiApi';
import { formatDate, formatTokens } from '../../../settings/api/aiUsageApi';
import { AiSectionHeading, AiStatusBadge } from '../AiUsageUi';
import { labelize } from '../api/adminAiViewModels';

function displayMoney(value: { amount: string; currency: string } | null) {
  if (!value) return '—';
  return `${value.currency === 'PKR' ? 'Rs' : value.currency} ${value.amount}`;
}

export function BusinessUsageApiPanel({ businessId, businessName }: { businessId: string; businessName: string }) {
  const detail = useQuery({
    queryKey: ['admin-ai-business-usage', businessId],
    queryFn: () => adminAiApi.getBusinessUsage(businessId),
  });

  if (detail.isLoading) return <State label="Loading internal AI usage..." />;
  if (detail.isError || !detail.data) return <State label="Unable to load internal AI usage." error onRetry={() => detail.refetch()} />;

  const data = detail.data;
  const account = data.billing.accounting;

  return (
    <div className="space-y-5">
      <header className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="text-base font-bold text-brand-navy">AI &amp; Platform Costs</h2>
          <p className="text-xs text-brand-muted">Internal provider usage and cost telemetry for {businessName}. Configuration mutations are disabled.</p>
        </div>
        <button type="button" onClick={() => detail.refetch()} className="inline-flex items-center gap-2 rounded-lg border border-brand-border px-3 py-2 text-xs font-semibold">
          <RefreshCw className="h-3.5 w-3.5" /> Refresh
        </button>
      </header>

      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        {[
          ['AI status', data.ai.enabled ? 'Enabled' : 'Disabled'],
          ['Provider mode', labelize(data.ai.provider.provider_mode)],
          ['Selected model', data.ai.provider.selected_model?.display_name || 'No model selected'],
          ['Historical billing mode', labelize(data.billing.billing_type)],
        ].map(([label, value]) => (
          <div key={label} className="rounded-xl border border-brand-border/70 bg-white p-4">
            <div className="text-[10px] uppercase tracking-wide text-brand-muted">{label}</div>
            <div className="mt-1 text-sm font-bold text-brand-navy">{value}</div>
          </div>
        ))}
      </div>

      <ReadOnlyAccounting data={data} account={account} />
      <Calls data={data} />
    </div>
  );
}

function ReadOnlyAccounting({ data, account }: { data: BusinessAiUsageDetail; account: BusinessAiUsageDetail['billing']['accounting'] }) {
  const prepaid = data.billing.billing_type === 'prepaid';
  const rows = prepaid
    ? [['Allocated budget', account.allocated_budget], ['Consumed', account.consumed], ['Remaining', account.remaining_balance], ['Limit action', account.hard_stop_enabled ? 'Stop enabled' : 'Notify only']]
    : [['Historical accrued charges', account.current_accrued_charges], ['Historical spend limit', account.spend_limit || 'No spend limit'], ['Historical remaining limit', account.remaining_spend_limit || 'No spend limit'], ['Historical limit policy', account.hard_stop_enabled ? 'Stop enabled' : 'Notify only']];

  return (
    <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs">
      <AiSectionHeading icon={CheckCircle2} title="Internal AI accounting snapshot" description="Historical provider accounting remains available for internal monitoring only." />
      <div className="mt-4 grid grid-cols-2 gap-3 md:grid-cols-4">
        {rows.map(([label, value]) => (
          <div key={label} className="rounded-xl border border-brand-border/70 p-3">
            <div className="text-[10px] uppercase text-brand-muted">{label}</div>
            <div className="mt-1 text-sm font-bold text-brand-navy">{label === 'Limit action' || label === 'Historical limit policy' || String(value).includes('limit') ? value : displayMoney({ amount: String(value), currency: 'PKR' })}</div>
          </div>
        ))}
      </div>
    </section>
  );
}

function Calls({ data }: { data: BusinessAiUsageDetail }) {
  return (
    <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs">
      <AiSectionHeading icon={CheckCircle2} title="Recent provider calls" description="Latest recorded calls and financial status." />
      {data.recent_provider_calls.data.length === 0 ? (
        <p className="mt-4 rounded-xl border border-dashed border-brand-border p-6 text-center text-xs text-brand-muted">No provider calls are available for this business.</p>
      ) : (
        <div className="mt-4 overflow-x-auto">
          <table className="w-full min-w-[900px] text-left text-xs">
            <thead className="border-b text-[10px] uppercase text-brand-muted">
              <tr>{['Time', 'Status', 'Mode', 'Requested', 'Actual', 'Tokens', 'Provider cost', 'Fee', 'Billable', 'Financial'].map((x) => <th key={x} className="px-2 py-2">{x}</th>)}</tr>
            </thead>
            <tbody className="divide-y">
              {data.recent_provider_calls.data.map((call) => (
                <tr key={call.id}>
                  <td className="px-2 py-2 text-brand-muted">{formatDate(call.timestamp)}</td>
                  <td className="px-2 py-2"><AiStatusBadge status={labelize(call.status)} /></td>
                  <td className="px-2 py-2">{labelize(call.provider_mode)}</td>
                  <td className="px-2 py-2">{call.requested_model || '—'}</td>
                  <td className="px-2 py-2">{call.actual_model || '—'}</td>
                  <td className="px-2 py-2">{formatTokens((call.token_summary.input || 0) + (call.token_summary.output || 0))}</td>
                  <td className="px-2 py-2">{displayMoney(call.provider_cost_pkr)}</td>
                  <td className="px-2 py-2">{displayMoney(call.managed_service_fee_pkr)}</td>
                  <td className="px-2 py-2">{displayMoney(call.billable_ai_total_pkr)}</td>
                  <td className="px-2 py-2"><AiStatusBadge status={labelize(call.financial_status)} /></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

function State({ label, error = false, onRetry }: { label: string; error?: boolean; onRetry?: () => void }) {
  return <div className={`rounded-2xl border p-8 text-center text-sm ${error ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-brand-border bg-white text-brand-muted'}`}><p>{label}</p>{onRetry && <button type="button" onClick={onRetry} className="mt-3 rounded border px-3 py-1.5 text-xs">Retry</button>}</div>;
}
