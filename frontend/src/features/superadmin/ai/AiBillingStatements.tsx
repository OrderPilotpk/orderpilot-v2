import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { adminAiApi } from './api/adminAiApi';
import { formatDate, formatPeriod } from '../../settings/api/aiUsageApi';
import { toast } from 'sonner';
import { AiSectionHeading, AiStatusBadge } from './AiUsageUi';
import { displayMoney, labelize } from './api/adminAiViewModels';
import { FileText } from 'lucide-react';

export function AiBillingStatements() {
  const client = useQueryClient();
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const list = useQuery({ queryKey: ['admin-ai-statements'], queryFn: () => adminAiApi.getStatements({ per_page: 20 }) });
  const detail = useQuery({ queryKey: ['admin-ai-statement', selectedId], queryFn: () => adminAiApi.getStatement(selectedId!), enabled: Boolean(selectedId) });
  const refresh = () => { client.invalidateQueries({ queryKey: ['admin-ai-statements'] }); if (selectedId) client.invalidateQueries({ queryKey: ['admin-ai-statement', selectedId] }); };
  if (list.isLoading) return <State label="Loading statements…" />;
  if (list.isError || !list.data) return <State label="Unable to load statements." error />;
  const selected = detail.data;
  return <div className="space-y-5"><section className="overflow-hidden rounded-2xl border border-brand-border/80 bg-white shadow-xs"><div className="border-b border-brand-border/60 p-5"><AiSectionHeading icon={FileText} title="Billing & statements" description="Usage summaries, billing periods, and collection status." /></div>{list.data.data.length === 0 ? <div className="p-12 text-center"><FileText className="mx-auto h-8 w-8 text-brand-muted" /><h3 className="mt-3 text-sm font-bold text-brand-navy">No statements available</h3><p className="mt-1 text-xs text-brand-muted">Statements will appear here when a billing period is finalized.</p></div> : <div className="overflow-x-auto"><table className="w-full min-w-[1000px] text-left text-xs"><thead className="border-b border-brand-border bg-brand-bg/60 text-[10px] font-bold uppercase tracking-wider text-brand-muted"><tr>{['Statement','Business','Period','Type','Status','Collection','Provider cost','Billable total','Outstanding','Action'].map((x) => <th key={x} className="px-3 py-3">{x}</th>)}</tr></thead><tbody className="divide-y divide-brand-border/50">{list.data.data.map((statement) => <tr key={statement.id} className="hover:bg-brand-bg/30"><td className="px-3 py-3 font-bold text-brand-navy">{statement.statement_number}</td><td className="px-3 py-3">{statement.business?.name || '—'}</td><td className="px-3 py-3 text-brand-muted">{formatPeriod(statement.period.start, statement.period.end)}</td><td className="px-3 py-3 font-medium">{statement.billing_type === 'prepaid' ? 'Usage Summary' : 'Billing Statement'}</td><td className="px-3 py-3"><AiStatusBadge status={labelize(statement.statement_status)} /></td><td className="px-3 py-3"><AiStatusBadge status={labelize(statement.collection_status)} /></td><td className="px-3 py-3">{displayMoney(statement.provider_cost_pkr)}</td><td className="px-3 py-3 font-semibold">{displayMoney(statement.billable_ai_total_pkr)}</td><td className="px-3 py-3">{displayMoney(statement.outstanding_amount)}</td><td className="px-3 py-3 text-right"><button onClick={() => setSelectedId(statement.id)} className="rounded-lg border border-brand-border px-2.5 py-1.5 font-semibold">View</button></td></tr>)}</tbody></table></div>}</section>{selected && <StatementDetail statement={selected} onRefresh={refresh} />}</div>;
}

function StatementDetail({ statement, onRefresh }: { statement: any; onRefresh: () => void }) {
  const businessId = statement.business?.id;
  const [busy, setBusy] = useState(false);
  const action = async (kind: 'collect' | 'reverse' | 'waive' | 'void') => {
    if (!businessId || !window.confirm(`Confirm ${kind}?`)) return;
    const reason = window.prompt(kind === 'collect' ? 'Notes (optional)' : 'Reason required') || '';
    if (kind !== 'collect' && !reason.trim()) return;
    setBusy(true);
    try {
      if (kind === 'collect') {
        const amount = window.prompt('Amount in minor units (e.g. 5000 for 50.00 PKR)') || '';
        if (!amount || isNaN(Number(amount)) || Number(amount) <= 0) {
          toast.error('Valid positive collection amount is required.');
          return;
        }
        const refInput = window.prompt('Payment Reference / Receipt ID (required, min 3 chars)') || '';
        const trimmedRef = refInput.trim();
        if (!trimmedRef || trimmedRef.length < 3 || trimmedRef.length > 255) {
          toast.error('Payment reference is required (3 to 255 characters).');
          return;
        }
        await adminAiApi.recordCollection(businessId, statement.id, { amount_minor: Number(amount), reference: trimmedRef, notes: reason });
      }
      else if (kind === 'waive') await adminAiApi.waive(businessId, statement.id, reason);
      else if (kind === 'void') await adminAiApi.voidStatement(businessId, statement.id, reason);
      else { const collection = statement.collections?.find((item: { status: string }) => item.status === 'recorded'); if (collection) await adminAiApi.reverseCollection(businessId, statement.id, collection.id, reason); }
      toast.success('Statement updated'); onRefresh();
    } catch (error) { toast.error(error instanceof Error ? error.message : 'Statement action failed'); } finally { setBusy(false); }
  };
  return <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs"><div className="flex flex-wrap items-start justify-between gap-3"><div><h2 className="text-sm font-bold text-brand-navy">{statement.statement_number}</h2><p className="mt-1 text-xs text-brand-muted">{statement.business?.name} · {formatDate(statement.finalized_at)}</p></div><div className="flex flex-wrap gap-2">{statement.billing_type === 'postpaid' && statement.collection_status !== 'paid' && statement.collection_status !== 'waived' && <button disabled={busy} onClick={() => action('collect')} className="rounded-lg bg-brand-primary px-3 py-2 text-xs font-semibold text-white">Record Collection</button>}{statement.collections?.some((item: { status: string }) => item.status === 'recorded') && <button disabled={busy} onClick={() => action('reverse')} className="rounded-lg border px-3 py-2 text-xs font-semibold">Reverse Collection</button>}{statement.billing_type === 'postpaid' && statement.collection_status !== 'paid' && statement.collection_status !== 'waived' && <button disabled={busy} onClick={() => action('waive')} className="rounded-lg border px-3 py-2 text-xs font-semibold">Waive Outstanding</button>}{statement.statement_status !== 'void' && <button disabled={busy} onClick={() => action('void')} className="rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700">Void</button>}</div></div><div className="mt-4 grid grid-cols-2 gap-3 md:grid-cols-5">{[['Provider cost', displayMoney(statement.provider_cost_pkr)], ['Service fee', displayMoney(statement.managed_service_fee_pkr)], ['Billable total', displayMoney(statement.billable_ai_total_pkr)], ['Settled', displayMoney(statement.settled_amount)], ['Outstanding', displayMoney(statement.outstanding_amount)]].map(([label, value]) => <div key={label} className="rounded-xl border border-brand-border/70 p-3"><div className="text-[10px] uppercase text-brand-muted">{label}</div><div className="mt-1 text-sm font-bold text-brand-navy">{value}</div></div>)}</div><p className="mt-4 text-xs text-brand-muted">{statement.billing_type === 'prepaid' ? 'Usage Summary — not an unpaid receivable.' : `Billing Statement · ${formatPeriod(statement.period.start, statement.period.end)}`}</p></section>;
}
function State({ label, error = false }: { label: string; error?: boolean }) { return <div className={`rounded-2xl border p-8 text-center text-sm ${error ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-brand-border bg-white text-brand-muted'}`}>{label}</div>; }
