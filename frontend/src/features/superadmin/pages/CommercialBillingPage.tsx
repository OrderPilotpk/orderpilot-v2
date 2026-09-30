import { useQuery } from '@tanstack/react-query';
import { ArrowUpRight, Building2, CircleDollarSign, Landmark, Receipt, WalletCards } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { commercialBillingAdminApi, CommercialKpis } from '../api/commercialBillingAdminApi';
import { AiStatusBadge } from '../ai/AiUsageUi';

function Metric({ label, value, icon: Icon, tone = 'blue' }: { label: string; value: string | number; icon: typeof Receipt; tone?: 'blue' | 'green' | 'purple' | 'orange' | 'red' }) {
  const tones = { blue: 'bg-blue-50 text-blue-600', green: 'bg-emerald-50 text-emerald-600', purple: 'bg-violet-50 text-violet-600', orange: 'bg-orange-50 text-orange-600', red: 'bg-rose-50 text-rose-600' };
  return <div className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs"><div className="flex items-start justify-between"><div className={`flex h-9 w-9 items-center justify-center rounded-xl ${tones[tone]}`}><Icon className="h-5 w-5" /></div><span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted">Current ledger</span></div><div className="mt-4 text-xs font-semibold text-brand-muted">{label}</div><div className="mt-1 text-2xl font-bold tracking-tight text-brand-navy">{value}</div></div>;
}

export function CommercialBillingPage() {
  const navigate = useNavigate();
  const overview = useQuery({ queryKey: ['admin-commercial-overview'], queryFn: commercialBillingAdminApi.overview });
  const businesses = useQuery({ queryKey: ['admin-commercial-businesses'], queryFn: () => commercialBillingAdminApi.businesses() });
  const kpis = overview.data as CommercialKpis | undefined;
  const money = (value?: { formatted: string }) => value?.formatted ?? 'Not configured';

  if (overview.isLoading || businesses.isLoading) return <div className="rounded-2xl border border-brand-border bg-white p-10 text-sm text-brand-muted">Loading commercial billing…</div>;
  if (overview.isError || businesses.isError || !kpis) return <div className="rounded-2xl border border-rose-200 bg-rose-50 p-6 text-sm text-rose-700">Commercial billing data could not be loaded. No fallback values are shown.</div>;

  return <div className="space-y-6">
    <header><div className="flex flex-wrap items-start justify-between gap-4"><div><p className="text-xs font-bold uppercase tracking-[0.18em] text-brand-primary">Platform finance</p><h1 className="mt-1 text-2xl font-bold tracking-tight text-brand-navy">Commercial Billing</h1><p className="mt-1 max-w-3xl text-sm text-brand-muted">What restaurants owe OrderPilot from eligible orders. Internal AI and platform costs are tracked separately.</p></div><div className="rounded-xl border border-brand-border bg-white px-4 py-3 text-xs text-brand-muted shadow-xs"><span className="font-semibold text-brand-navy">Source of truth</span><br />Commercial order ledger</div></div></header>
    <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
      <Metric label="Active Billed Businesses" value={kpis.active_billed_businesses} icon={Building2} tone="blue" />
      <Metric label="Billable Orders" value={kpis.billable_orders.toLocaleString()} icon={Receipt} tone="green" />
      <Metric label="Eligible Order Value" value={money(kpis.eligible_order_value)} icon={CircleDollarSign} tone="purple" />
       <Metric label="Gross OrderPilot Revenue" value={money(kpis.gross_revenue)} icon={WalletCards} tone="orange" />
      <Metric label="Adjustments" value={money(kpis.adjustments)} icon={Landmark} tone="blue" />
      <Metric label="Net Revenue" value={money(kpis.net_revenue)} icon={WalletCards} tone="green" />
      <Metric label="Collected" value={money(kpis.collected)} icon={CircleDollarSign} tone="blue" />
      <Metric label="Outstanding" value={money(kpis.outstanding)} icon={Receipt} tone="red" />
    </div>
    <section className="overflow-hidden rounded-2xl border border-brand-border/80 bg-white shadow-xs"><div className="flex flex-wrap items-center justify-between gap-3 border-b border-brand-border/60 p-5"><div><h2 className="text-base font-bold text-brand-navy">Business commercial billing</h2><p className="mt-1 text-xs text-brand-muted">Per-business status, pricing, ledger totals and collection state.</p></div><span className="rounded-lg bg-brand-bg px-3 py-2 text-xs font-semibold text-brand-muted">{businesses.data?.meta.total ?? 0} businesses</span></div><div className="overflow-x-auto"><table className="w-full min-w-[1040px] text-left text-xs"><thead className="bg-brand-bg/60 text-[10px] font-bold uppercase tracking-wider text-brand-muted"><tr>{['Business','Status','Current rate','Billable orders','Eligible value','Estimated / open','Finalized payable','Collected','Outstanding','Action'].map((label) => <th key={label} className="px-4 py-3">{label}</th>)}</tr></thead><tbody className="divide-y divide-brand-border/60">{businesses.data?.data.map((business) => <tr key={business.id} className="transition-colors hover:bg-brand-bg/30"><td className="px-4 py-3"><div className="font-bold text-brand-navy">{business.name}</div><div className="mt-0.5 text-[11px] text-brand-muted">{business.slug}</div></td><td className="px-4 py-3"><AiStatusBadge status={business.billing_status} /></td><td className="px-4 py-3 font-semibold text-brand-navy">{business.current_rate?.percent ?? 'Not configured'}</td><td className="px-4 py-3">{business.billable_orders.toLocaleString()}</td><td className="px-4 py-3">{business.eligible_order_value.formatted}</td><td className="px-4 py-3">{business.estimated_open_charges.formatted}</td><td className="px-4 py-3">{business.finalized_payable.formatted}</td><td className="px-4 py-3 text-emerald-700">{business.collected.formatted}</td><td className="px-4 py-3 font-semibold text-brand-navy">{business.outstanding.formatted}</td><td className="px-4 py-3 text-right"><button className="inline-flex items-center gap-1.5 rounded-lg border border-brand-border px-3 py-2 font-semibold text-brand-navy transition hover:border-brand-primary hover:text-brand-primary" onClick={() => navigate(`/admin/businesses/${business.id}?tab=commercial_billing`)}>Business 360 <ArrowUpRight className="h-3.5 w-3.5" /></button></td></tr>)}</tbody></table></div>{businesses.data?.data.length === 0 && <div className="p-10 text-center text-sm text-brand-muted">No commercial businesses found.</div>}</section>
    <div className="grid gap-4 md:grid-cols-2"><InfoCard title="About commercial billing" text="Commercial charges are calculated from the authoritative order ledger and configured pricing versions. Historical pricing remains immutable." /><InfoCard title="Separate from AI & Platform Costs" text="Provider usage, infrastructure and internal AI cost are monitored separately and are not used as restaurant commercial fees." tone="green" /></div>
  </div>;
}

function InfoCard({ title, text, tone = 'blue' }: { title: string; text: string; tone?: 'blue' | 'green' }) { return <div className={`rounded-2xl border p-5 ${tone === 'green' ? 'border-emerald-200/70 bg-emerald-50/40' : 'border-blue-200/70 bg-blue-50/40'}`}><h3 className="text-sm font-bold text-brand-navy">{title}</h3><p className="mt-2 text-xs leading-relaxed text-brand-muted">{text}</p></div>; }
