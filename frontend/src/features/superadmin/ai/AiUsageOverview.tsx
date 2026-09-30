import { AlertTriangle, BarChart3, Clock3, DollarSign, RefreshCw, ServerCog } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { adminAiApi } from './api/adminAiApi';
import { AiSectionHeading } from './AiUsageUi';
import { displayMoney } from './api/adminAiViewModels';

export function AiUsageOverview() {
  const query = useQuery({ queryKey: ['admin-ai-overview'], queryFn: adminAiApi.getOverview });
  if (query.isLoading) return <State label="Loading AI & Platform Costs…" />;
  if (query.isError || !query.data) return <State label="Unable to load internal provider cost data." error onRetry={() => query.refetch()} />;
  const d = query.data;
  const period = `${new Date(d.period.start).toLocaleDateString()} – ${new Date(d.period.end).toLocaleDateString()}`;
  const metrics = [
    ['Provider calls', d.calls.total.toLocaleString(), `${d.calls.successful} successful · ${d.calls.failed} failed`, ServerCog],
    ['Input tokens', d.tokens.input.toLocaleString(), `${d.tokens.cached.toLocaleString()} cached`, BarChart3],
    ['Output tokens', d.tokens.output.toLocaleString(), `${d.tokens.thinking.toLocaleString()} thinking`, BarChart3],
    ['Provider cost PKR', displayMoney(d.internal_provider_cost.pkr), displayMoney(d.internal_provider_cost.usd), DollarSign],
    ['Latency p50 / p95', d.latency_ms.p50 === null ? 'Not available' : `${d.latency_ms.p50} / ${d.latency_ms.p95 ?? 'N/A'} ms`, 'Recorded finalized attempts', Clock3],
    ['Unresolved costs', d.unresolved_cost_calls.toLocaleString(), `${d.calls.incomplete_metering} incomplete metering`, AlertTriangle],
    ['Fallback attempts', d.calls.fallbacks.toLocaleString(), 'Attempt index greater than one', RefreshCw],
  ] as const;
  return <div className="space-y-5"><section className="rounded-2xl border border-brand-border bg-white p-5 shadow-xs"><AiSectionHeading icon={ServerCog} title="Internal infrastructure cost" description={`Real Gemini telemetry for ${period}. This is separate from customer commercial billing.`} action={<button type="button" onClick={() => query.refetch()} className="inline-flex items-center gap-2 rounded-lg border border-brand-border px-3 py-2 text-xs font-semibold"><RefreshCw className="h-3.5 w-3.5" /> Refresh</button>} /><div className="mt-5 grid grid-cols-2 gap-3 xl:grid-cols-4">{metrics.map(([label, value, helper, Icon]) => <div key={label} className="rounded-xl border border-brand-border bg-brand-bg/20 p-4"><Icon className="h-4 w-4 text-brand-primary" /><div className="mt-3 text-[10px] font-semibold uppercase text-brand-muted">{label}</div><div className="mt-1 text-lg font-bold text-brand-navy">{value}</div><p className="mt-1 text-[10px] text-brand-muted">{helper}</p></div>)}</div></section><section className="rounded-2xl border border-emerald-200 bg-emerald-50/40 p-5"><h2 className="text-sm font-bold text-brand-navy">Internal cost, not customer revenue</h2><p className="mt-1 text-xs text-brand-muted">Provider costs describe OrderPilot operating spend. Restaurant charges come only from versioned commercial order pricing.</p></section></div>;
}
function State({ label, error = false, onRetry }: { label: string; error?: boolean; onRetry?: () => void }) { return <div className={`rounded-2xl border p-8 text-center text-sm ${error ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-brand-border bg-white text-brand-muted'}`}><p>{label}</p>{onRetry && <button type="button" onClick={onRetry} className="mt-3 rounded border px-3 py-1.5 text-xs">Retry</button>}</div>; }
