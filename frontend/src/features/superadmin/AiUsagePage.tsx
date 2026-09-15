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
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              AI Engine & Quota Monitor
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary-hover">
              Google Gemini LLM
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Monitor Google Gemini API usage, active model configuration, and automated quota fallback strategy.
          </p>
        </div>

        <button
          onClick={() => refetch()}
          className="inline-flex items-center gap-2 px-4 py-2 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl transition-all border border-brand-border shadow-xs shrink-0"
        >
          <RefreshCw className="w-3.5 h-3.5 text-brand-primary" />
          Refresh Stats
        </button>
      </div>

      {isLoading ? (
        <Card className="flex items-center justify-center py-12">
          <Loader2 className="w-6 h-6 animate-spin text-brand-primary" />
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
              iconColor="text-brand-primary"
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
          <Card className="p-5 space-y-4">
            <h2 className="text-base font-bold text-brand-navy">API Quota & Automatic Model Fallback Architecture</h2>
            
            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div className="p-4 rounded-xl bg-brand-bg border border-brand-border/60 space-y-3">
                <div className="flex items-center gap-2">
                  <Layers className="w-4 h-4 text-brand-primary" />
                  <h3 className="text-xs font-bold uppercase tracking-wider text-brand-navy">Model Fallback Pipeline</h3>
                </div>
                <p className="text-xs text-brand-muted leading-relaxed">
                  If the primary model hits HTTP 429 rate limit or HTTP 404 deprecation errors, the backend automatically falls back across candidate models:
                </p>
                <div className="space-y-1.5 font-mono text-xs">
                  {(aiStats?.fallback_models || ['gemini-3.6-flash', 'gemini-2.5-flash']).map((m, idx) => (
                    <div key={m} className="flex items-center gap-2 px-3 py-1.5 rounded-lg bg-white border border-brand-border">
                      <span className="text-brand-primary font-bold">{idx + 1}.</span>
                      <span className="font-semibold text-brand-navy">{m}</span>
                      {idx === 0 && (
                        <span className="ml-auto text-[10px] font-sans font-bold px-2 py-0.5 rounded bg-brand-primary-light text-brand-primary-hover">
                          PRIMARY
                        </span>
                      )}
                    </div>
                  ))}
                </div>
              </div>

              <div className="p-4 rounded-xl bg-brand-bg border border-brand-border/60 space-y-3">
                <div className="flex items-center gap-2">
                  <ShieldCheck className="w-4 h-4 text-emerald-600" />
                  <h3 className="text-xs font-bold uppercase tracking-wider text-brand-navy">Safety & Quota Protections</h3>
                </div>
                <ul className="text-xs text-brand-muted space-y-2 list-disc list-inside">
                  <li><strong>Duplicate Flyer Suppression:</strong> Prevents sending menu flyers repeatedly on every turn.</li>
                  <li><strong>Human Takeover Lock:</strong> Instantly halts AI auto-replies when a staff member takes over.</li>
                  <li><strong>Waiter Notepad Persona:</strong> Enforces human waiter phrasing and prohibits e-commerce jargon.</li>
                </ul>
              </div>
            </div>
          </Card>
        </>
      )}
    </div>
  );
}
