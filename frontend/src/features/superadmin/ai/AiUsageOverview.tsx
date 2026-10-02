import React from 'react';
import {
  AlertTriangle,
  BarChart3,
  Clock3,
  DollarSign,
  RefreshCw,
  ServerCog,
  ShieldAlert,
  Zap,
} from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { adminAiApi } from './api/adminAiApi';
import { AiSectionHeading } from './AiUsageUi';
import { displayMoney } from './api/adminAiViewModels';
import { Skeleton } from '../../../components/ui/skeleton';
import { Button } from '../../../components/ui/button';

export function AiUsageOverview() {
  const query = useQuery({
    queryKey: ['admin-ai-overview'],
    queryFn: () => adminAiApi.getOverview(),
  });

  if (query.isLoading) {
    return (
      <div className="space-y-5">
        <Skeleton className="h-44 rounded-2xl" />
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          {[1, 2, 3, 4, 5, 6, 7, 8].map((i) => (
            <Skeleton key={i} className="h-28 rounded-2xl" />
          ))}
        </div>
      </div>
    );
  }

  if (query.isError || !query.data) {
    return (
      <div className="rounded-2xl border border-rose-200 bg-rose-50/60 p-8 text-center">
        <ShieldAlert className="mx-auto h-7 w-7 text-rose-600" />
        <h3 className="mt-2 text-sm font-bold text-rose-800">Unable to load internal provider telemetry</h3>
        <p className="mt-1 text-xs text-rose-600">No fallback data is rendered to prevent misleading cost calculations.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => query.refetch()}
          className="mt-3 rounded-xl border-rose-300 text-rose-700 hover:bg-rose-100 text-xs"
        >
          <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
        </Button>
      </div>
    );
  }

  const d = query.data;
  const period = `${new Date(d.period.start).toLocaleDateString()} – ${new Date(d.period.end).toLocaleDateString()}`;

  const metrics = [
    {
      label: 'Provider Calls',
      value: d.calls.total.toLocaleString(),
      helper: `${d.calls.successful.toLocaleString()} successful · ${d.calls.failed.toLocaleString()} failed`,
      icon: ServerCog,
    },
    {
      label: 'Input Tokens',
      value: d.tokens.input.toLocaleString(),
      helper: `${d.tokens.cached.toLocaleString()} cached tokens`,
      icon: BarChart3,
    },
    {
      label: 'Output Tokens',
      value: d.tokens.output.toLocaleString(),
      helper: `${d.tokens.thinking.toLocaleString()} thinking tokens`,
      icon: Zap,
    },
    {
      label: 'Total Metered Provider Cost (PKR)',
      value: displayMoney(d.provider_costs?.total.pkr ?? d.internal_provider_cost.pkr),
      helper: `USD equivalent: ${displayMoney(d.provider_costs?.total.usd ?? d.internal_provider_cost.usd)} · Total Internal Provider Cost (PKR) telemetry`,
      icon: DollarSign,
    },
    {
      label: 'Latency (P50 / P95)',
      value: d.latency_ms.p50 === null ? 'Not available' : `${d.latency_ms.p50} / ${d.latency_ms.p95 ?? '—'} ms`,
      helper: 'Recorded finalized LLM attempts',
      icon: Clock3,
    },
    {
      label: 'Unresolved Cost Calls',
      value: d.unresolved_cost_calls.toLocaleString(),
      helper: `${d.calls.incomplete_metering.toLocaleString()} incomplete metering`,
      icon: AlertTriangle,
      alert: d.unresolved_cost_calls > 0,
    },
    {
      label: 'Fallback Attempts',
      value: d.calls.fallbacks.toLocaleString(),
      helper: 'Attempt index > 1 (failover occurred)',
      icon: RefreshCw,
      alert: d.calls.fallbacks > 0,
    },
    {
      label: 'Success Rate',
      value: d.calls.total > 0 ? `${((d.calls.successful / d.calls.total) * 100).toFixed(1)}%` : '—',
      helper: 'Successful over total provider calls',
      icon: ServerCog,
    },
  ];

  return (
    <div className="space-y-6">
      {/* Overview Card */}
      <section className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs">
        <AiSectionHeading
          icon={ServerCog}
          title="Internal Infrastructure Spend & Telemetry"
          description={`Authoritative Gemini provider usage and cost metrics for ${period}.`}
        />

        <div className="mt-5 grid grid-cols-2 gap-3.5 xl:grid-cols-4">
          {metrics.map((m) => (
            <div
              key={m.label}
              className={`rounded-xl border p-4 shadow-2xs transition-shadow ${
                m.alert
                  ? 'border-amber-300/80 bg-amber-50/30'
                  : 'border-slate-200/80 bg-slate-50/40 hover:bg-white'
              }`}
            >
              <div className="flex items-center justify-between">
                <m.icon className="h-4 w-4 text-[#16A34A]" />
                {m.alert && (
                  <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[9px] font-bold uppercase text-amber-700">
                    Review
                  </span>
                )}
              </div>
              <div className="mt-3 text-[11px] font-semibold uppercase text-slate-500">{m.label}</div>
              <div className="mt-1 text-lg sm:text-xl font-bold tracking-tight text-slate-900">{m.value}</div>
              <p className="mt-1 text-[11px] text-slate-400">{m.helper}</p>
            </div>
          ))}
        </div>
      </section>

      {/* Internal cost policy notice */}
      <section className="rounded-2xl border border-emerald-200/80 bg-emerald-50/40 p-5">
        <h3 className="text-xs font-bold uppercase tracking-wider text-slate-900">
          Internal Telemetry Notice
        </h3>
        <p className="mt-1 text-xs text-slate-600 leading-relaxed">
          AI &amp; Platform Costs reflect OrderPilot internal operational infrastructure usage from Google Gemini.
          Customer charges are determined strictly via versioned commercial order pricing (managed under Commercial Billing) and are never calculated from raw Gemini token meters.
        </p>
      </section>
    </div>
  );
}
