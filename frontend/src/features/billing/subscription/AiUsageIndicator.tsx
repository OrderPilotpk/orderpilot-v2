import { Link } from 'react-router-dom';
import { useMonthlyShellSubscription } from '../../../components/layout/MonthlySubscriptionShell';
import { aiUsageSummary } from '../../../lib/monthlyShell';

/**
 * A compact "AI replies used today" line where the owner looks at the AI status (Settings, AI). Shown only to a monthly restaurant
 * whose plan really has a daily limit; nothing at all otherwise (no limit, PAYG, not yet loaded).
 */
export function AiUsageIndicator() {
  const { overview, timezone } = useMonthlyShellSubscription();
  const summary = aiUsageSummary(overview?.ai_usage, timezone);
  if (!summary || !overview?.ai_usage) return null;
  const usage = overview.ai_usage;
  const used = Math.max(0, usage.used_today ?? 0);
  return (
    <div className="space-y-1.5 border-t border-line pt-3" data-testid="ai-usage-indicator">
      <p className="flex flex-wrap items-center justify-between gap-2 text-sm text-ink">
        <span><span className="font-semibold tabular-nums">{summary.text}</span>{summary.reached ? ' — today’s limit is reached' : ''}</span>
        <Link to="/billing" className="text-sm font-semibold text-accent-strong underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent">Billing</Link>
      </p>
      <div
        role="progressbar" aria-label="AI replies used today" aria-valuemin={0} aria-valuemax={usage.limit ?? 0} aria-valuenow={Math.min(used, usage.limit ?? used)}
        aria-valuetext={summary.text} className="h-1.5 w-full overflow-hidden rounded-full bg-line"
      >
        <div className={`h-full ${summary.reached ? 'bg-danger' : 'bg-accent'}`} style={{ width: `${Math.min(100, Math.round((used / (usage.limit || 1)) * 100))}%` }} />
      </div>
      {summary.resets && <p className="text-xs text-ink-muted">{summary.resets}.</p>}
    </div>
  );
}
