import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link, useNavigate } from 'react-router-dom';
import { LineChart, Line, XAxis, YAxis, CartesianGrid, Tooltip, ResponsiveContainer } from 'recharts';
import { AdminHeader } from '../components/AdminHeader';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { BusinessType } from '../mock/mockAdminData';
import { useSuperAdminOverview, useSuperAdminHealth } from '../../../hooks/useSuperAdmin';
import { commercialBillingAdminApi } from '../api/commercialBillingAdminApi';
import { useAdminNotifications } from '../../../hooks/useAdminNotifications';
import { TrialAlertItem } from '../../../api/superadmin.api';

const TYPE_LABEL: Record<string, string> = {
  restaurant: 'Restaurant',
  salon: 'Salon',
  clinic: 'Clinic',
  ecommerce: 'Ecommerce',
  agency: 'Agency',
  other: 'Other',
};

const actionButton =
  'inline-flex min-h-11 shrink-0 items-center justify-center rounded-lg border border-line-strong bg-paper px-4 text-sm font-semibold text-ink hover:bg-counter sm:min-h-10';
const primaryButton =
  'inline-flex min-h-11 shrink-0 items-center justify-center rounded-lg bg-accent px-4 text-sm font-semibold text-accent-on hover:bg-accent-strong sm:min-h-10';

function plural(n: number, one: string, many: string) {
  return `${n} ${n === 1 ? one : many}`;
}

/**
 * The SuperAdmin's first screen. It answers "what needs me across the platform?" first, as a plain list where every item is
 * real and has one action; then the platform's figures as plain numbers. Nothing is invented: a chart or a breakdown only
 * appears when the server sent its data.
 */
export function DashboardPage() {
  const navigate = useNavigate();
  const { pendingWalletTopUpCount, pendingWalletTopUps, pendingSubscriptionPaymentCount, pendingSubscriptionPayments, pendingUpgradeRequestCount, pendingUpgradeRequests, openIssueCount } = useAdminNotifications();
  const [growthTimeframe, setGrowthTimeframe] = useState<'7d' | '14d' | '30d'>('30d');

  const { data: overviewData } = useSuperAdminOverview();
  // Kept: the health check still runs for the platform status elsewhere.
  useSuperAdminHealth();
  const { data: commercialOverview } = useQuery({ queryKey: ['admin-commercial-overview'], queryFn: () => commercialBillingAdminApi.overview() });

  const kpis = overviewData?.kpis;
  const typeCounts = overviewData?.businesses_by_type;
  const growthTrend = overviewData?.growth_trend;
  const platformActivity = overviewData?.platform_activity;
  const trialAlerts = useMemo<TrialAlertItem[]>(() => overviewData?.trial_alerts ?? [], [overviewData]);

  const recentBusinesses = useMemo(
    () =>
      (overviewData?.recent_businesses ?? []).map((b: any) => ({
        id: b.id,
        name: b.name,
        type: (b.type || 'restaurant') as BusinessType,
        ownerName: b.owner_name || 'N/A',
        plan: b.plan || 'Unassigned',
        whatsappStatus: (b.whatsapp_status || 'disconnected') as string,
        status: (b.status || (b.is_active ? 'active' : 'suspended')) as string,
        joinedAt: b.created_at ? new Date(b.created_at).toLocaleDateString() : 'N/A',
      })),
    [overviewData],
  );

  const total = kpis?.total_businesses ?? 0;
  const active = kpis?.active_businesses ?? 0;
  const trial = kpis?.trial_active_businesses ?? 0;
  const suspended = kpis?.suspended_businesses ?? 0;
  const expired = kpis?.trial_expired_businesses ?? 0;
  const pendingApproval = kpis?.pending_businesses ?? 0;

  const growthData = useMemo(() => {
    if (!growthTrend || growthTrend.length === 0) return [];
    const days = growthTimeframe === '7d' ? 7 : growthTimeframe === '14d' ? 14 : 30;
    return growthTrend.slice(-days).map((item) => ({ date: item.date, businesses: item.businesses }));
  }, [growthTrend, growthTimeframe]);

  // Only the types the server counted, largest first. No invented split when it sent none.
  const typeRows = useMemo(
    () =>
      Object.entries(typeCounts ?? {})
        .filter(([, n]) => typeof n === 'number')
        .sort((a, b) => b[1] - a[1]),
    [typeCounts],
  );

  const attentionCount = (pendingWalletTopUpCount > 0 ? 1 : 0) + (pendingSubscriptionPaymentCount > 0 ? 1 : 0) + (pendingUpgradeRequestCount > 0 ? 1 : 0) + (trialAlerts.length > 0 ? 1 : 0) + (openIssueCount > 0 ? 1 : 0) + (pendingApproval > 0 ? 1 : 0);

  return (
    <div className="space-y-8">
      <AdminHeader title="Platform overview" subtitle="What needs your attention across every business, then how the platform is doing." />

      <section aria-labelledby="attention-heading" className="space-y-3">
        <h2 id="attention-heading" className="text-lg font-semibold text-ink">Needs attention</h2>

        {attentionCount === 0 ? (
          <p className="rounded-xl border border-line bg-paper px-4 py-5 text-sm text-ink-muted" data-testid="admin-attention-empty">
            Nothing needs your attention right now. New top-ups, expired trials, approvals and business issues will appear here.
          </p>
        ) : (
          <ul className="divide-y divide-line overflow-hidden rounded-xl border border-line bg-paper" data-testid="admin-attention-list">
            {pendingWalletTopUpCount > 0 && (
              <li className="space-y-3 px-4 py-4" data-testid="pending-wallet-topups-panel">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                  <div>
                    <p className="font-semibold text-ink">
                      Wallet top-ups to verify <span className="ml-1 font-normal text-warning">{pendingWalletTopUpCount} waiting</span>
                    </p>
                    <p className="text-sm text-ink-muted">Restaurants sent money to their wallet and are waiting for you to confirm it arrived.</p>
                  </div>
                  <button type="button" onClick={() => navigate('/admin/finance?section=wallets')} className={primaryButton}>
                    Review top-ups
                  </button>
                </div>
                <ul className="space-y-1.5 text-sm">
                  {pendingWalletTopUps.map((topUp) => (
                    <li key={topUp.id} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                      <span className="font-medium text-ink">
                        {topUp.business_name} sent {topUp.amount_formatted}
                      </span>
                      <span className="text-xs text-ink-muted">
                        {topUp.payment_method.replace('_', ' ')}
                        {topUp.reference ? ` · Ref ${topUp.reference}` : ''}
                        {topUp.submitted_at ? ` · ${new Date(topUp.submitted_at).toLocaleString()}` : ''}
                      </span>
                    </li>
                  ))}
                </ul>
                {pendingWalletTopUpCount > pendingWalletTopUps.length && (
                  <p className="text-xs text-ink-muted">and {pendingWalletTopUpCount - pendingWalletTopUps.length} more waiting</p>
                )}
              </li>
            )}

            {pendingSubscriptionPaymentCount > 0 && (
              <li className="space-y-3 px-4 py-4" data-testid="admin-attention-subscription-payments">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                  <div>
                    <p className="font-semibold text-ink">
                      Subscription payments to verify <span className="ml-1 font-normal text-warning">{pendingSubscriptionPaymentCount} waiting</span>
                    </p>
                    <p className="text-sm text-ink-muted">Monthly plan payments submitted by restaurants. A different SuperAdmin than the one who submitted must verify each.</p>
                  </div>
                  <button type="button" onClick={() => navigate('/admin/finance?section=subscriptions')} className={primaryButton} data-testid="admin-attention-subscription-payments-review">
                    Review payments
                  </button>
                </div>
                <ul className="space-y-1.5 text-sm">
                  {pendingSubscriptionPayments.map((p) => (
                    <li key={p.id} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                      <span className="font-medium text-ink">{p.business_name}</span>
                      <span className="text-xs text-ink-muted">{p.amount_formatted}{p.submitted_at ? ` · ${new Date(p.submitted_at).toLocaleString()}` : ''}</span>
                    </li>
                  ))}
                </ul>
                {pendingSubscriptionPaymentCount > pendingSubscriptionPayments.length && (
                  <p className="text-xs text-ink-muted">and {pendingSubscriptionPaymentCount - pendingSubscriptionPayments.length} more waiting</p>
                )}
              </li>
            )}

            {pendingUpgradeRequestCount > 0 && (
              <li className="space-y-3 px-4 py-4" data-testid="admin-attention-upgrades">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                  <div>
                    <p className="font-semibold text-ink">
                      Upgrade requests <span className="ml-1 font-normal text-warning">{pendingUpgradeRequestCount} waiting</span>
                    </p>
                    <p className="text-sm text-ink-muted">Restaurants asked for a plan that unlocks a feature, or sent an older plan change request. Plan changes are now self-service, so this list only shows requests still waiting.</p>
                  </div>
                  <button type="button" onClick={() => navigate('/admin/finance?section=subscriptions&view=upgrades')} className={primaryButton} data-testid="admin-attention-upgrades-review">
                    Review requests
                  </button>
                </div>
                <ul className="space-y-1.5 text-sm">
                  {pendingUpgradeRequests.map((req) => (
                    <li key={req.id} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                      <span className="font-medium text-ink">{req.business_name}</span>
                      <span className="text-xs text-ink-muted">
                        {req.feature === 'plan_change' ? 'Older plan change request' : `Needs ${req.feature.replace(/_/g, ' ')}`}
                        {req.created_at ? ` · ${new Date(req.created_at).toLocaleString()}` : ''}
                      </span>
                    </li>
                  ))}
                </ul>
                {pendingUpgradeRequestCount > pendingUpgradeRequests.length && (
                  <p className="text-xs text-ink-muted">and {pendingUpgradeRequestCount - pendingUpgradeRequests.length} more waiting</p>
                )}
              </li>
            )}

            {pendingApproval > 0 && (
              <li className="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between" data-testid="admin-attention-approvals">
                <div>
                  <p className="font-semibold text-ink">{plural(pendingApproval, 'business is', 'businesses are')} waiting for approval</p>
                  <p className="text-sm text-ink-muted">They signed up and cannot start until you approve them.</p>
                </div>
                <button type="button" onClick={() => navigate('/admin/businesses?status=pending')} className={actionButton}>
                  Review sign-ups
                </button>
              </li>
            )}

            {openIssueCount > 0 && (
              <li className="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between" data-testid="admin-attention-issues">
                <div>
                  <p className="font-semibold text-ink">{plural(openIssueCount, 'open business issue', 'open business issues')}</p>
                  <p className="text-sm text-ink-muted">Problems a business cannot fix on its own, such as a broken WhatsApp connection.</p>
                </div>
                <button type="button" onClick={() => navigate('/admin/issues')} className={actionButton}>
                  Open issues
                </button>
              </li>
            )}

            {trialAlerts.length > 0 && (
              <li className="space-y-3 px-4 py-4" data-testid="admin-attention-trials">
                <div className="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between">
                  <p className="font-semibold text-ink">{plural(trialAlerts.length, 'trial has', 'trials have')} ended</p>
                  <Link to="/admin/businesses?status=expired" className="inline-flex min-h-11 items-center text-sm font-medium text-accent hover:underline sm:min-h-0">
                    View all expired trials
                  </Link>
                </div>
                <ul className="divide-y divide-line rounded-lg border border-line">
                  {trialAlerts.map((alert) => (
                    <li key={alert.business_id} className="flex flex-col gap-2 px-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                      <div>
                        <p className="font-medium text-ink">{alert.business_name}</p>
                        <p className="text-xs text-ink-muted">
                          Trial ended {alert.trial_ends_at ? new Date(alert.trial_ends_at).toLocaleDateString() : 'recently'} · Owner: {alert.owner_name}
                        </p>
                      </div>
                      <button type="button" onClick={() => navigate(`/admin/businesses/${alert.business_id}`)} className={actionButton}>
                        View business
                      </button>
                    </li>
                  ))}
                </ul>
              </li>
            )}
          </ul>
        )}
      </section>

      <section aria-labelledby="platform-heading" className="space-y-3">
        <h2 id="platform-heading" className="text-lg font-semibold text-ink">The platform</h2>
        <dl className="grid grid-cols-1 divide-y divide-line overflow-hidden rounded-xl border border-line bg-paper sm:grid-cols-2 sm:divide-y-0 lg:grid-cols-3">
          <div className="p-4 sm:border-b sm:border-r sm:border-line">
            <dt className="text-sm text-ink-muted">Businesses</dt>
            <dd className="mt-1 text-2xl font-semibold tabular-nums text-ink">{total}</dd>
            <dd className="mt-1 flex flex-wrap gap-x-3 text-sm" data-testid="admin-business-breakdown">
              <Link className="inline-flex min-h-11 items-center text-ink hover:text-accent hover:underline sm:min-h-0" to="/admin/businesses?status=active">{active} active</Link>
              <Link className="inline-flex min-h-11 items-center text-ink hover:text-accent hover:underline sm:min-h-0" to="/admin/businesses?status=trial">{trial} in trial</Link>
              <Link className="inline-flex min-h-11 items-center text-ink hover:text-accent hover:underline sm:min-h-0" to="/admin/businesses?status=suspended">{suspended} suspended</Link>
              <Link className="inline-flex min-h-11 items-center text-ink hover:text-accent hover:underline sm:min-h-0" to="/admin/businesses?status=expired">{expired} trial expired</Link>
            </dd>
          </div>
          <div className="p-4 sm:border-b sm:border-line lg:border-r">
            <dt className="text-sm text-ink-muted">Users</dt>
            <dd className="mt-1 text-2xl font-semibold tabular-nums text-ink">{(kpis?.total_users ?? 0).toLocaleString()}</dd>
            <dd className="mt-1 text-xs text-ink-muted">Owner and staff accounts on every business</dd>
          </div>
          <div className="p-4 sm:border-b sm:border-r sm:border-line lg:border-r-0">
            <dt className="text-sm text-ink-muted">Orders and requests</dt>
            <dd className="mt-1 text-2xl font-semibold tabular-nums text-ink">{(kpis?.total_orders ?? 0).toLocaleString()}</dd>
            <dd className="mt-1 text-xs text-ink-muted">Orders, bookings, appointments and inquiries</dd>
          </div>
          <div className="p-4 sm:border-line lg:border-r">
            <dt className="text-sm text-ink-muted">Commercial revenue</dt>
            <dd className="mt-1 text-2xl font-semibold tabular-nums text-ink">{commercialOverview?.net_revenue?.formatted ?? 'Not configured'}</dd>
            <dd className="mt-1 text-xs">
              <Link className="inline-flex min-h-11 items-center text-sm text-accent hover:underline sm:min-h-0 sm:text-xs" to="/admin/finance?section=overview">Open Finance</Link>
            </dd>
          </div>
          <div className="p-4 sm:border-r sm:border-line">
            <dt className="text-sm text-ink-muted">WhatsApp connected</dt>
            <dd className="mt-1 text-2xl font-semibold tabular-nums text-ink">
              {kpis?.whatsapp_connected ?? 0} <span className="text-base font-normal text-ink-muted">of {total}</span>
            </dd>
            <dd className="mt-1 text-xs">
              <Link className="inline-flex min-h-11 items-center text-sm text-accent hover:underline sm:min-h-0 sm:text-xs" to="/admin/whatsapp">Open WhatsApp</Link>
            </dd>
          </div>
          <div className="p-4">
            <dt className="text-sm text-ink-muted">AI conversations this month</dt>
            <dd className="mt-1 text-2xl font-semibold tabular-nums text-ink">{(kpis?.ai_conversations ?? 0).toLocaleString()}</dd>
            <dd className="mt-1 text-xs">
              <Link className="inline-flex min-h-11 items-center text-sm text-accent hover:underline sm:min-h-0 sm:text-xs" to="/admin/ai-monitoring">Open AI Monitoring</Link>
            </dd>
          </div>
        </dl>
      </section>

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <section aria-labelledby="growth-heading" className="space-y-3 rounded-xl border border-line bg-paper p-4 lg:col-span-2">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h2 id="growth-heading" className="text-base font-semibold text-ink">New businesses</h2>
              <p className="text-sm text-ink-muted">Sign-ups per day</p>
            </div>
            {growthData.length > 0 && (
              <div role="group" aria-label="Chart period" className="flex rounded-lg border border-line p-0.5">
                {(['7d', '14d', '30d'] as const).map((tf) => (
                  <button
                    key={tf}
                    type="button"
                    aria-pressed={growthTimeframe === tf}
                    onClick={() => setGrowthTimeframe(tf)}
                    className={`min-h-11 rounded-lg px-3 text-sm font-medium sm:min-h-9 ${growthTimeframe === tf ? 'bg-ink text-white' : 'text-ink-muted hover:text-ink'}`}
                  >
                    {tf === '7d' ? '7 days' : tf === '14d' ? '14 days' : '30 days'}
                  </button>
                ))}
              </div>
            )}
          </div>
          {growthData.length > 0 ? (
            <div className="h-64 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <LineChart data={growthData} margin={{ top: 10, right: 10, left: 0, bottom: 0 }}>
                  <CartesianGrid stroke="var(--line)" vertical={false} />
                  <XAxis dataKey="date" tick={{ fontSize: 12, fill: 'var(--ink-muted)' }} />
                  <YAxis allowDecimals={false} tick={{ fontSize: 12, fill: 'var(--ink-muted)' }} />
                  <Tooltip contentStyle={{ borderRadius: 8, border: '1px solid var(--line)', fontSize: 13 }} />
                  <Line type="monotone" dataKey="businesses" name="Businesses" stroke="var(--accent)" strokeWidth={2} dot={false} />
                </LineChart>
              </ResponsiveContainer>
            </div>
          ) : (
            <p className="py-8 text-center text-sm text-ink-muted">No sign-up history was sent for this period.</p>
          )}
        </section>

        <section aria-labelledby="types-heading" className="space-y-3 rounded-xl border border-line bg-paper p-4">
          <div>
            <h2 id="types-heading" className="text-base font-semibold text-ink">Businesses by type</h2>
            <p className="text-sm text-ink-muted">How many of each kind are on the platform</p>
          </div>
          {typeRows.length > 0 ? (
            <ul className="divide-y divide-line text-sm">
              {typeRows.map(([type, count]) => (
                <li key={type} className="flex items-center justify-between py-2">
                  <span className="text-ink">{TYPE_LABEL[type] ?? type}</span>
                  <span className="font-semibold tabular-nums text-ink">{count}</span>
                </li>
              ))}
            </ul>
          ) : (
            <p className="py-6 text-center text-sm text-ink-muted">No breakdown by type was sent.</p>
          )}
        </section>
      </div>

      {platformActivity && platformActivity.length > 0 && (
        <section aria-labelledby="activity-heading" className="space-y-3">
          <div>
            <h2 id="activity-heading" className="text-base font-semibold text-ink">This week on the platform</h2>
            <p className="text-sm text-ink-muted">Daily totals across every business</p>
          </div>
          <AdminDataTable
            columns={[
              { key: 'day', label: 'Day' },
              { key: 'ai', label: 'AI conversations', align: 'right' },
              { key: 'wa', label: 'WhatsApp messages', align: 'right' },
              { key: 'tx', label: 'Orders and requests', align: 'right' },
            ]}
          >
            {platformActivity.map((row) => (
              <tr key={row.day}>
                <td className="px-4 py-2.5 font-medium">{row.day}</td>
                <td className="px-4 py-2.5 text-right tabular-nums">{row.aiConversations.toLocaleString()}</td>
                <td className="px-4 py-2.5 text-right tabular-nums">{row.whatsappMessages.toLocaleString()}</td>
                <td className="px-4 py-2.5 text-right tabular-nums">{row.transactions.toLocaleString()}</td>
              </tr>
            ))}
          </AdminDataTable>
        </section>
      )}

      <section aria-labelledby="recent-heading" className="space-y-3">
        <div className="flex flex-wrap items-baseline justify-between gap-2">
          <h2 id="recent-heading" className="text-base font-semibold text-ink">Recent businesses</h2>
          <Link to="/admin/businesses" className="inline-flex min-h-11 items-center text-sm font-medium text-accent hover:underline sm:min-h-0">
            All businesses
          </Link>
        </div>
        <AdminDataTable
          isEmpty={recentBusinesses.length === 0}
          emptyMessage="No business has signed up yet."
          columns={[
            { key: 'name', label: 'Business' },
            { key: 'type', label: 'Type' },
            { key: 'owner', label: 'Owner' },
            { key: 'plan', label: 'Plan' },
            { key: 'wa', label: 'WhatsApp' },
            { key: 'status', label: 'Status' },
            { key: 'joined', label: 'Joined', align: 'right' },
          ]}
        >
          {recentBusinesses.map((b) => (
            <tr key={b.id} onClick={() => navigate(`/admin/businesses/${b.id}`)} className="cursor-pointer hover:bg-counter">
              <td className="px-4 py-3">
                <Link to={`/admin/businesses/${b.id}`} onClick={(e) => e.stopPropagation()} className="inline-flex min-h-11 items-center font-medium text-ink hover:text-accent hover:underline sm:min-h-0">
                  {b.name}
                </Link>
              </td>
              <td className="px-4 py-3"><BusinessTypeBadge type={b.type} /></td>
              <td className="px-4 py-3">{b.ownerName}</td>
              <td className="px-4 py-3">{b.plan}</td>
              <td className="px-4 py-3"><StatusBadge status={b.whatsappStatus} /></td>
              <td className="px-4 py-3"><StatusBadge status={b.status} /></td>
              <td className="px-4 py-3 text-right text-ink-muted">{b.joinedAt}</td>
            </tr>
          ))}
        </AdminDataTable>
      </section>
    </div>
  );
}
