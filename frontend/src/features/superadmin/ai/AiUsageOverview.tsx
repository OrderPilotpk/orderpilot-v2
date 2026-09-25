import { AlertTriangle, Building2, DollarSign, RefreshCw, ServerCog, TrendingUp } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { AdminStatCard } from '../components/AdminStatCard';
import { adminAiApi } from './api/adminAiApi';
import { AiSectionHeading } from './AiUsageUi';
import { displayMoney } from './api/adminAiViewModels';

export function AiUsageOverview() {
  const query = useQuery({ queryKey: ['admin-ai-overview'], queryFn: adminAiApi.getOverview });
  if (query.isLoading) return <State label="Loading AI overview…" />;
  if (query.isError || !query.data) return <State label="Unable to load the AI overview." error onRetry={() => query.refetch()} />;
  const data = query.data;
  return <div className="space-y-5">
    <div className="grid grid-cols-2 gap-3 xl:grid-cols-6">
      <AdminStatCard title="AI businesses" value={String(data.businesses.ai_enabled)} subtitle="Enabled across the platform" icon={Building2} iconColor="text-emerald-600" />
      <AdminStatCard title="Managed businesses" value={String(data.businesses.managed)} subtitle="Current provider mode" icon={ServerCog} iconColor="text-emerald-600" />
      <AdminStatCard title="Business API configured" value={String(data.businesses.business_api_configured)} subtitle="Credential metadata only" icon={ServerCog} iconColor="text-blue-600" />
      <AdminStatCard title="Provider cost" value={displayMoney(data.financial.provider_cost_pkr)} subtitle="Recorded provider usage" icon={DollarSign} iconColor="text-emerald-600" />
      <AdminStatCard title="Managed service fee" value={displayMoney(data.financial.managed_service_fee_pkr)} subtitle="Recorded platform fee" icon={DollarSign} iconColor="text-emerald-600" />
      <AdminStatCard title="Billable AI total" value={displayMoney(data.financial.billable_ai_total_pkr)} subtitle="Recorded billable amount" icon={DollarSign} iconColor="text-emerald-600" />
    </div>
    <div className="grid gap-5 xl:grid-cols-2">
      <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs"><AiSectionHeading icon={TrendingUp} title="Provider health" description="Current provider activity and status." /><div className="mt-4 space-y-3">{Object.entries(data.provider_health).map(([name, health]) => <div key={name} className="flex items-center justify-between rounded-xl border border-brand-border/70 p-3 text-xs"><span className="font-semibold capitalize text-brand-navy">{name}</span><span className="text-brand-muted">{health.calls.toLocaleString()} calls</span><span className="rounded-full bg-emerald-50 px-2 py-1 font-bold text-emerald-700">{health.status}</span></div>)}</div></section>
      <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs"><AiSectionHeading icon={AlertTriangle} title="Usage trend" description="Historical trend visibility for this account." /><div className="mt-4 flex items-center gap-3 rounded-xl border border-brand-border bg-brand-bg/40 p-4 text-xs text-brand-muted"><AlertTriangle className="h-4 w-4 shrink-0 text-amber-600" /><span>Historical time-series data is not available for this view yet.</span></div><div className="mt-3 text-xs text-brand-muted">{data.financial_unresolved_calls.toLocaleString()} provider calls need financial resolution.</div></section>
    </div>
    <button type="button" onClick={() => query.refetch()} className="inline-flex items-center gap-2 rounded-lg border border-brand-border bg-white px-3 py-2 text-xs font-semibold text-brand-navy"><RefreshCw className="h-3.5 w-3.5" /> Refresh</button>
  </div>;
}

function State({ label, error = false, onRetry }: { label: string; error?: boolean; onRetry?: () => void }) { return <div className={`rounded-2xl border p-8 text-center text-sm ${error ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-brand-border bg-white text-brand-muted'}`}><p>{label}</p>{onRetry && <button type="button" onClick={onRetry} className="mt-3 rounded-lg border border-current px-3 py-1.5 text-xs font-semibold">Retry</button>}</div>; }
