import { Cpu, RefreshCw, Loader2, Bot, Layers, ShieldCheck, Zap } from 'lucide-react';
import { useSuperAdminAiStats } from '../../hooks/useSuperAdmin';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card } from '../../components/ui/card';

export function AiUsagePage() {
  const { data: aiStats, isLoading, refetch } = useSuperAdminAiStats();

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              AI Engine & Quota Monitor
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              Google Gemini LLM
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Monitor Google Gemini API usage, active model configuration, and automated quota fallback strategy.
          </p>
        </div>

        <button
          onClick={() => refetch()}
          className="inline-flex items-center gap-2 px-4 py-2.5 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 rounded-xl transition-all border border-slate-200 shadow-xs shrink-0"
        >
          <RefreshCw className="w-3.5 h-3.5 text-[#16A34A]" />
          Refresh Stats
        </button>
      </div>

      {isLoading ? (
        <Card className="flex items-center justify-center py-12 rounded-2xl border border-slate-200/80 bg-white">
          <Loader2 className="w-6 h-6 animate-spin text-[#16A34A]" />
        </Card>
      ) : (
        <>
          {/* AI KPI Cards */}
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <KPIStatCard
              title="Active Model"
              value={aiStats?.active_model || 'gemini-3.6-flash'}
              subtitle="Google Gemini v1beta Endpoint"
              icon={Cpu}
              iconColor="text-[#16A34A]"
            />

            <KPIStatCard
              title="AI Messages Today"
              value={(aiStats?.today_ai_messages || 0).toLocaleString()}
              subtitle="Generated AI bot responses"
              icon={Bot}
              iconColor="text-blue-600"
            />

            <KPIStatCard
              title="Total AI Messages"
              value={(aiStats?.total_ai_messages || 0).toLocaleString()}
              subtitle="Lifetime automated replies"
              icon={Zap}
              iconColor="text-emerald-600"
            />
          </div>

          {/* Fallback & Engine Architecture Panel */}
          <Card className="p-6 sm:p-7 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-5">
            <h2 className="text-base font-bold text-slate-900">API Quota & Automatic Model Fallback Architecture</h2>
            
            <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
              <div className="p-5 rounded-2xl bg-slate-50/70 border border-slate-100 space-y-3.5">
                <div className="flex items-center gap-2">
                  <Layers className="w-4 h-4 text-[#16A34A]" />
                  <h3 className="text-[11px] font-bold uppercase tracking-wider text-slate-700">Model Fallback Pipeline</h3>
                </div>
                <p className="text-xs text-slate-500 leading-relaxed">
                  If the primary model hits HTTP 429 rate limit or HTTP 404 deprecation errors, the backend automatically falls back across candidate models:
                </p>
                <div className="space-y-2 font-mono text-xs">
                  {(aiStats?.fallback_models || ['gemini-3.6-flash', 'gemini-2.5-flash']).map((m, idx) => (
                    <div key={m} className="flex items-center gap-2 px-3.5 py-2 rounded-xl bg-white border border-slate-200/80 shadow-xs">
                      <span className="text-[#16A34A] font-bold">{idx + 1}.</span>
                      <span className="font-semibold text-slate-900">{m}</span>
                      {idx === 0 && (
                        <span className="ml-auto text-[10px] font-sans font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
                          PRIMARY
                        </span>
                      )}
                    </div>
                  ))}
                </div>
              </div>

              <div className="p-5 rounded-2xl bg-slate-50/70 border border-slate-100 space-y-3.5">
                <div className="flex items-center gap-2">
                  <ShieldCheck className="w-4 h-4 text-[#16A34A]" />
                  <h3 className="text-[11px] font-bold uppercase tracking-wider text-slate-700">Safety & Quota Protections</h3>
                </div>
                <ul className="text-xs text-slate-500 space-y-2.5 leading-relaxed">
                  <li className="flex items-start gap-2">
                    <span className="w-1.5 h-1.5 rounded-full bg-[#16A34A] mt-1.5 shrink-0" />
                    <span><strong className="text-slate-800">Duplicate Flyer Suppression:</strong> Prevents sending menu flyers repeatedly on every turn.</span>
                  </li>
                  <li className="flex items-start gap-2">
                    <span className="w-1.5 h-1.5 rounded-full bg-[#16A34A] mt-1.5 shrink-0" />
                    <span><strong className="text-slate-800">Human Takeover Lock:</strong> Instantly halts AI auto-replies when a staff member takes over.</span>
                  </li>
                  <li className="flex items-start gap-2">
                    <span className="w-1.5 h-1.5 rounded-full bg-[#16A34A] mt-1.5 shrink-0" />
                    <span><strong className="text-slate-800">Waiter Notepad Persona:</strong> Enforces human waiter phrasing and prohibits e-commerce jargon.</span>
                  </li>
                </ul>
              </div>
            </div>
          </Card>
        </>
      )}
    </div>
  );
}
