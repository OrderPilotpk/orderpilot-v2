import type { ReactNode } from 'react';
import { useAnalytics } from '../../hooks/useAnalytics';
import { Button } from '../../components/ui/button';
import { formatPKR, cn } from '../../lib/utils';
import { Loader2, RefreshCw } from 'lucide-react';
import { useInAppShell } from '../../components/layout/appShellContext';
import { ResponsiveContainer, BarChart, Bar, XAxis, YAxis, Tooltip, CartesianGrid } from 'recharts';
import {
  assistantSentence,
  assistantShare,
  averageOrder,
  comparisonNote,
  periodPhrase,
  periodTitle,
  smallSampleNote,
} from './analyticsModel';

/**
 * How the restaurant is doing in the chosen period. Plain figures that say what they count, one chart (orders over time), and
 * ranked lists for channels and dishes. A rate or comparison appears only when there is something real behind it.
 */
export function RestaurantAnalytics() {
  const inAppShell = useInAppShell();
  const { data, isLoading, error, refetch, filter, roleForbidden } = useAnalytics(undefined, { pollingInterval: 30000 });

  if (isLoading) {
    return (
      <div className="flex h-80 items-center justify-center gap-2 text-sm text-ink-muted" role="status" data-testid="analytics-loading">
        <Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />
        Loading analytics
      </div>
    );
  }

  const isForbidden = roleForbidden || Boolean(
    error &&
    ((error as any)?.status === 403 ||
     (error as any)?.response?.status === 403 ||
     (error as any)?.message?.includes('403') ||
     (error as any)?.message?.toLowerCase()?.includes('unauthorized') ||
     (error as any)?.message?.toLowerCase()?.includes('forbidden'))
  );

  if (isForbidden) {
    return (
      <div className="mx-auto my-12 max-w-xl space-y-2 rounded-xl border border-line bg-paper p-8 text-center" data-testid="analytics-forbidden">
        <h1 className="text-lg font-semibold text-ink">You cannot see analytics</h1>
        <p className="text-sm text-ink-muted">Your role does not include sales and performance figures. Ask the restaurant owner for access.</p>
      </div>
    );
  }

  if (error || !data) {
    return (
      <div className="mx-auto my-12 max-w-xl space-y-3 rounded-xl border border-danger/30 bg-paper p-8 text-center" role="alert" data-testid="analytics-error">
        <h1 className="text-lg font-semibold text-ink">Analytics could not be loaded</h1>
        <p className="text-sm text-ink-muted">Check your connection, then try again.</p>
        <Button onClick={() => refetch()} variant="outline">
          <RefreshCw className="h-4 w-4" aria-hidden="true" />
          Try again
        </Button>
      </div>
    );
  }

  const preset = filter?.preset || 'today';
  const period = periodPhrase(preset);
  const ordersCount = data.ordersToday ?? 0;
  const revenueAmount = data.revenueToday ?? 0;
  const settledCount = data.settledOrdersCount ?? data.settled_orders_count ?? 0;
  const completed = data.deliveredToday ?? data.completedToday ?? null;
  const inProgress = data.activeOrders ?? null;
  const avgOrder = averageOrder(revenueAmount, settledCount);

  const salesNote = comparisonNote(
    data.revenueChangePct ?? data.revenue_today?.change_pct,
    data.revenueState ?? data.revenue_today?.state,
    preset,
    { up: 'higher', down: 'lower' },
  );
  const ordersNote = comparisonNote(
    data.ordersChangePct ?? data.orders_today?.change_pct,
    data.ordersState ?? data.orders_today?.state,
    preset,
  );

  const share = assistantShare(data.aiHandledPercentage, data.humanTakeoverPercentage);
  const timeline = Array.isArray(data.ordersOverTime) ? data.ordersOverTime : [];
  const hasTimelineActivity = timeline.some((t) => t.orders > 0 || t.revenue > 0);
  const channels = Array.isArray(data.channelSplit)
    ? [...data.channelSplit].filter((c) => (c.count ?? 0) > 0 || c.percentage > 0).sort((a, b) => (b.count ?? b.percentage) - (a.count ?? a.percentage))
    : [];
  const topItems = Array.isArray(data.topItems) ? data.topItems.filter((i) => i.count > 0) : [];
  const hourly = preset === 'today' || preset === 'yesterday';

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6'} data-testid="analytics-page">
      {!inAppShell && (
        <div>
          <h1 className="text-2xl font-bold text-ink sm:text-3xl">Analytics</h1>
          <p className="mt-1 text-sm text-ink-muted">
            {periodTitle(preset)}. Change the period with the date control at the top of the page.
          </p>
        </div>
      )}

      {/* The figures, each saying what it counts */}
      <section aria-label="Summary" className="rounded-xl border border-line bg-paper p-4 sm:p-6" data-testid="analytics-summary">
        <dl className="grid grid-cols-1 divide-y divide-line sm:grid-cols-3 sm:divide-x sm:divide-y-0">
          <Figure
            lead
            label="Sales"
            value={formatPKR(revenueAmount)}
            note={salesNote ? `${salesNote}. Settled orders only.` : `From settled orders ${period}.`}
            testId="analytics-sales"
          />
          <Figure
            label="Orders"
            value={ordersCount}
            note={
              [
                ordersNote,
                typeof completed === 'number' ? `${completed} completed` : null,
                typeof inProgress === 'number' ? `${inProgress} in progress now` : null,
              ].filter(Boolean).join(' · ') || null
            }
            testId="analytics-orders"
          />
          <Figure
            label="Average order"
            value={avgOrder !== null ? formatPKR(avgOrder) : '—'}
            note={avgOrder !== null ? `Across ${settledCount} settled ${settledCount === 1 ? 'order' : 'orders'}.` : 'No settled orders yet, so there is no average.'}
            testId="analytics-average"
          />
        </dl>
        {typeof data.avgFulfillmentMinutes === 'number' && (
          <p className="mt-4 border-t border-line pt-3 text-sm text-ink-muted" data-testid="analytics-kitchen-time">
            Orders took <span className="font-semibold tabular-nums text-ink">{data.avgFulfillmentMinutes} minutes</span> on average from being placed to being completed.
          </p>
        )}
      </section>

      {/* The one chart: orders over time */}
      <Panel
        title={hourly ? 'Orders by hour' : 'Orders by day'}
        description={hasTimelineActivity ? `How many orders came in ${period}. Hover or tap a bar for its sales.` : `How many orders came in ${period}.`}
        testId="analytics-orders-chart"
      >
        {!hasTimelineActivity ? (
          <Empty testId="analytics-orders-empty">
            No orders {period}. Orders from WhatsApp, the web menu and table QR appear here as they come in. Try a longer period with the date control.
          </Empty>
        ) : (
          <div className="h-72 w-full">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={timeline} margin={{ top: 8, right: 8, bottom: 0, left: -16 }}>
                <CartesianGrid vertical={false} stroke="var(--line)" />
                <XAxis dataKey="time" stroke="var(--ink-subtle)" fontSize={12} tickLine={false} axisLine={{ stroke: 'var(--line)' }} />
                <YAxis allowDecimals={false} stroke="var(--ink-subtle)" fontSize={12} tickLine={false} axisLine={false} />
                <Tooltip
                  cursor={{ fill: 'var(--counter)' }}
                  contentStyle={{ backgroundColor: 'var(--paper)', borderRadius: 8, border: '1px solid var(--line)', fontSize: 14 }}
                  formatter={(value: any, _name: string, item: any) => [
                    `${value} ${Number(value) === 1 ? 'order' : 'orders'} · ${formatPKR(Number(item?.payload?.revenue ?? 0))}`,
                    'Orders',
                  ]}
                />
                <Bar dataKey="orders" fill="var(--accent)" radius={[4, 4, 0, 0]} maxBarSize={40} isAnimationActive={false} />
              </BarChart>
            </ResponsiveContainer>
          </div>
        )}
      </Panel>

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
        {/* Where orders came from: a ranked list, not a donut */}
        <Panel title="Where orders came from" description={`Share of orders ${period}, by channel.`} testId="analytics-channels">
          {channels.length === 0 ? (
            <Empty testId="analytics-channels-empty">No orders {period}, so there is nothing to split by channel yet.</Empty>
          ) : (
            <ul className="space-y-3">
              {channels.map((ch) => (
                <li key={ch.channel}>
                  <div className="flex items-baseline justify-between gap-3 text-sm">
                    <span className="font-medium text-ink">{ch.channel}</span>
                    <span className="tabular-nums text-ink-muted">
                      {typeof ch.count === 'number' && <span className="font-semibold text-ink">{ch.count}</span>}
                      {typeof ch.count === 'number' ? ` · ${ch.percentage}%` : `${ch.percentage}%`}
                    </span>
                  </div>
                  <div className="mt-1.5 h-2 rounded-full bg-counter" aria-hidden="true">
                    <div className="h-2 rounded-full bg-accent" style={{ width: `${Math.max(0, Math.min(100, ch.percentage))}%` }} />
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Panel>

        {/* Who answered WhatsApp: one honest sentence, one bar */}
        <Panel title="WhatsApp replies" description={`Who answered customers ${period}.`} testId="analytics-assistant">
          <p className="text-sm text-ink" data-testid="analytics-assistant-sentence">
            {assistantSentence(share, data.totalConversations, preset)}
          </p>
          {share && (
            <>
              <div className="mt-3 flex h-2 overflow-hidden rounded-full bg-counter" aria-hidden="true" data-testid="analytics-assistant-bar">
                <div className="h-2 bg-accent" style={{ width: `${share.assistant}%` }} />
                <div className="h-2 bg-ink-subtle" style={{ width: `${share.staff}%` }} />
              </div>
              <dl className="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-sm">
                <div className="flex items-center gap-2"><dt className="flex items-center gap-2 text-ink-muted"><span className="h-2.5 w-2.5 rounded-full bg-accent" aria-hidden="true" />Assistant alone</dt><dd className="font-semibold tabular-nums text-ink">{share.assistant}%</dd></div>
                <div className="flex items-center gap-2"><dt className="flex items-center gap-2 text-ink-muted"><span className="h-2.5 w-2.5 rounded-full bg-ink-subtle" aria-hidden="true" />Staff replied</dt><dd className="font-semibold tabular-nums text-ink">{share.staff}%</dd></div>
              </dl>
              {smallSampleNote(data.totalConversations) && (
                <p className="mt-2 text-sm text-ink-muted" data-testid="analytics-small-sample">{smallSampleNote(data.totalConversations)}</p>
              )}
            </>
          )}
        </Panel>
      </div>

      {/* Best-selling dishes: a ranked list with their numbers */}
      <Panel title="Best-selling dishes" description={`Units sold and sales ${period}.`} testId="analytics-top-items">
        {topItems.length === 0 ? (
          <Empty testId="analytics-top-items-empty">No dishes sold {period}. Once orders come in, your best sellers are listed here.</Empty>
        ) : (
          <ol className="divide-y divide-line">
            {topItems.map((item, index) => (
              <li key={item.name} className="flex items-baseline gap-3 py-2.5 text-sm">
                <span className="w-6 shrink-0 tabular-nums text-ink-subtle">{index + 1}</span>
                <span className="min-w-0 flex-1 break-words font-medium text-ink">{item.name}</span>
                <span className="whitespace-nowrap tabular-nums text-ink-muted">{item.count} sold</span>
                <span className="w-28 whitespace-nowrap text-right font-semibold tabular-nums text-ink">{formatPKR(item.revenue)}</span>
              </li>
            ))}
          </ol>
        )}
      </Panel>
    </div>
  );
}

function Panel({ title, description, children, testId }: { title: string; description: string; children: ReactNode; testId: string }) {
  return (
    <section className="rounded-xl border border-line bg-paper p-4 sm:p-6" aria-label={title} data-testid={testId}>
      <h2 className="text-lg font-semibold text-ink">{title}</h2>
      <p className="mb-4 mt-0.5 text-sm text-ink-muted">{description}</p>
      {children}
    </section>
  );
}

function Figure({ label, value, note, testId, lead = false }: { label: string; value: ReactNode; note?: string | null; testId: string; lead?: boolean }) {
  return (
    <div className="min-w-0 px-0 py-3 first:pt-0 sm:px-6 sm:py-0 sm:first:pl-0 sm:last:pr-0">
      <dt className="text-sm text-ink-muted">{label}</dt>
      <dd className={cn('mt-1 font-bold tabular-nums text-ink', lead ? 'text-3xl' : 'text-2xl')} data-testid={testId}>{value}</dd>
      {note && <dd className="mt-1 text-sm text-ink-muted" data-testid={`${testId}-note`}>{note}</dd>}
    </div>
  );
}

function Empty({ children, testId }: { children: ReactNode; testId: string }) {
  return (
    <p className="rounded-lg border border-dashed border-line-strong px-4 py-8 text-center text-sm text-ink-muted" data-testid={testId}>
      {children}
    </p>
  );
}
