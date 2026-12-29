import { Link, useNavigate } from 'react-router-dom';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useOrders } from '../../hooks/useOrders';
import { useInbox } from '../../hooks/useInbox';
import { useAnalytics } from '../../hooks/useAnalytics';
import { ordersApi } from '../../api/orders.api';
import { conversationsApi } from '../../api/conversations.api';
import { useUIStore } from '../../store/ui.store';
import { useInAppShell } from '../../components/layout/appShellContext';
import { Button } from '../../components/ui/button';
import { cn, formatPKR, timeAgo } from '../../lib/utils';
import { StatusLabel } from '../orders/orderStatusUi';
import { buildHomeActions, changeNote } from './homeModel';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { dismissChatKeys, useDismissedChats } from '../alerts/dismissedChats';
import { GoLiveChecklist } from './GoLiveChecklist';
import { StoreLinkCard } from './StoreLinkCard';
import { BillingNoticeBanner } from './BillingNoticeBanner';
import { useGoLive } from './useGoLive';
import { ModuleLockNotice } from '../../components/shared/ModuleLockNotice';
import { useFeatureAvailable, useWhatsAppInPlan } from '../../hooks/useFeatureLock';

function Section({ title, aside, children, testId }: { title: string; aside?: ReactNode; children: ReactNode; testId?: string }) {
  return (
    <section className="border-t border-line pt-4" data-testid={testId} aria-label={title}>
      <div className="mb-2.5 flex items-baseline justify-between gap-3">
        <h2 className="text-lg font-semibold text-ink">{title}</h2>
        {aside}
      </div>
      {children}
    </section>
  );
}

const MoreLink = ({ to, children }: { to: string; children: ReactNode }) => (
  <Link to={to} className="inline-flex min-h-11 items-center text-sm font-semibold text-accent-strong underline-offset-4 hover:underline">{children}</Link>
);

function Figure({ label, value, note, testId, lead = false }: { label: string; value: ReactNode; note?: string | null; testId: string; lead?: boolean }) {
  return (
    <div className="min-w-0 px-0 py-3 first:pt-0 sm:px-6 sm:py-0 sm:first:pl-0 sm:last:pr-0">
      <dt className="text-sm text-ink-muted">{label}</dt>
      <dd className={cn('mt-1 font-bold tabular-nums text-ink', lead ? 'text-3xl' : 'text-2xl')} data-testid={testId}>{value}</dd>
      {note && <dd className="mt-1 text-sm text-ink-muted" data-testid={`${testId}-note`}>{note}</dd>}
    </div>
  );
}

export function RestaurantDashboard() {
  const navigate = useNavigate();
  const inAppShell = useInAppShell();
  const { currentUser, currentWorkspace } = useWorkspaceStore();
  const openOrderDetail = useUIStore((s) => s.openOrderDetail);

  const waInPlan = useWhatsAppInPlan();   // WhatsApp widgets, chats and warnings exist only when the plan has WhatsApp
  const storefrontInPlan = useFeatureAvailable('public_storefront');
  const analyticsInPlan = useFeatureAvailable('analytics');
  const isOwnerOrManager = ['owner', 'manager'].includes(String(currentUser?.role || '').toLowerCase());

  // Same query key as the alert strip, which polls it: this reads the shared cache with no interval of its own.
  const { orders, isLoading: ordersLoading, error: ordersError } = useOrders({ limit: 100, pollingInterval: false });
  const { conversations: inboxConversations } = useInbox({ perPage: 50 });
  const { data: analytics, isLoading: analyticsLoading, error: analyticsError, refetch: refetchAnalytics, roleForbidden } = useAnalytics({ preset: 'today' }, { pollingInterval: 30000, enabled: analyticsInPlan });

  // Staff roles cannot read analytics (403): the page then shows the operational counts only.
  const isAnalyticsForbidden = roleForbidden || Boolean(
    analyticsError &&
    ((analyticsError as any)?.status === 403 ||
      (analyticsError as any)?.response?.status === 403 ||
      (analyticsError as any)?.message?.includes('403') ||
      (analyticsError as any)?.message?.toLowerCase()?.includes('unauthorized') ||
      (analyticsError as any)?.message?.toLowerCase()?.includes('forbidden'))
  );

  const { data: activeOrdersCount } = useQuery({
    queryKey: ['active-orders-count', currentWorkspace?.id],
    queryFn: ordersApi.getActiveOrdersCount,
    enabled: Boolean(currentWorkspace?.id && (!isOwnerOrManager || isAnalyticsForbidden || !analyticsInPlan)),
    refetchInterval: 15000,
  });

  const { data: recentConversations = [], isLoading: conversationsLoading, error: conversationsError } = useQuery({
    queryKey: ['recent-conversations-summary', currentWorkspace?.id],
    queryFn: () => conversationsApi.getConversations({ page: 1, per_page: 5 }),
    enabled: Boolean(currentWorkspace?.id),
    staleTime: 30000,
  });

  const goLive = useGoLive({
    businessId: currentWorkspace?.id,
    enabled: isOwnerOrManager,
    whatsappConnected: Boolean(currentWorkspace?.whatsappConnected),
    whatsappInPlan: waInPlan,
    storefrontInPlan,
    dineInEnabled: currentWorkspace?.dineInEnabled === true,
    orderCount: ordersLoading || ordersError ? null : orders.length,
    ordersLoading,
  });

  const firstName = currentUser?.name ? currentUser.name.split(' ')[0] : '';
  const today = new Date().toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' });

  // "Still with you for 15 minutes" appears with time passing, so the list is looked at again every 30 seconds.
  const [minuteTick, setMinuteTick] = useState(0);
  useEffect(() => {
    const timer = setInterval(() => setMinuteTick((n) => n + 1), 30_000);

    return () => clearInterval(timer);
  }, []);

  const dismissedChats = useDismissedChats();
  const { everConnected: waEverConnected } = useWhatsAppConnection();
  const actions = useMemo(() => {
    const raw = buildHomeActions(orders, waInPlan ? inboxConversations as unknown[] : [], waInPlan ? Boolean(currentWorkspace?.whatsappConnected) : true, Date.now(), dismissedChats, waEverConnected !== false);
    // Inside AppShell, if the setup checklist's current step is already "Connect WhatsApp", don't repeat a second WhatsApp CTA right below it.
    if (inAppShell && goLive.visible && goLive.summary.next?.id === 'whatsapp') {
      return raw.filter((action) => action.id !== 'whatsapp');
    }
    return raw;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [orders, inboxConversations, waInPlan, dismissedChats, currentWorkspace?.whatsappConnected, waEverConnected, inAppShell, goLive.visible, goLive.summary.next?.id, minuteTick]);

  const ordersToday = analytics?.orders_today?.count ?? analytics?.ordersTodayData?.count ?? analytics?.ordersToday ?? 0;
  const ordersChange = analytics?.orders_today?.change_pct ?? analytics?.ordersTodayData?.changePct ?? analytics?.ordersChangePct ?? null;
  const ordersState = analytics?.orders_today?.state ?? analytics?.ordersTodayData?.state ?? analytics?.ordersState;
  const revenueToday = analytics?.revenue_today?.amount ?? analytics?.revenueTodayData?.amount ?? analytics?.revenueToday ?? 0;
  const revenueChange = analytics?.revenue_today?.change_pct ?? analytics?.revenueTodayData?.changePct ?? analytics?.revenueChangePct ?? null;
  const revenueState = analytics?.revenue_today?.state ?? analytics?.revenueTodayData?.state ?? analytics?.revenueState;
  const customersToday = analytics?.customers_today?.count ?? analytics?.customersTodayData?.count ?? analytics?.customersToday ?? 0;
  const customersChange = analytics?.customers_today?.change_pct ?? analytics?.customersTodayData?.changePct ?? analytics?.customersChangePct ?? null;
  const customersState = analytics?.customers_today?.state ?? analytics?.customersTodayData?.state ?? analytics?.customersState;

  const hasAnalyticsPending = typeof analytics?.pending_orders_count === 'number' || typeof analytics?.pendingOrdersCount === 'number';
  const inProgress = hasAnalyticsPending && !isAnalyticsForbidden
    ? (analytics?.pending_orders_count ?? analytics?.pendingOrdersCount)
    : typeof activeOrdersCount === 'number'
      ? activeOrdersCount
      : null;

  const recentOrders = orders.slice(0, 5);
  const todayKey = new Date().toDateString();
  const ordersPlacedToday = orders.filter((o) => o.createdAt && new Date(o.createdAt).toDateString() === todayKey).length;

  const recentChats = recentConversations.slice(0, 5).map((c) => {
    const staff = Boolean(c.isTakeoverActive || c.handlingMode === 'human' || c.handlingMode === 'ai_paused');
    const ai = Boolean(c.isAiHandled || c.handlingMode === 'ai');
    const who = c.customerName || 'Customer';
    const handled = c.isTakeoverActive ? `Staff took over from the assistant` : staff ? 'Handled by staff' : ai ? 'Handled by the assistant' : 'Conversation';

    return { id: c.id, who, handled, text: c.lastMessage || 'Active WhatsApp conversation', time: c.lastMessageTime || 'Recently' };
  });

  const analyticsOk = !analyticsLoading && !analyticsError;

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6'} data-testid="home">
      {!inAppShell && (
        <header>
          <h1 className="text-2xl font-bold text-ink sm:text-3xl">Assalam-o-Alaikum{firstName ? `, ${firstName}` : ''}</h1>
          <p className="mt-1 text-sm text-ink-muted">{currentWorkspace?.name ? `${currentWorkspace.name} · ` : ''}{today}</p>
        </header>
      )}

      {/* The billing notice that applies right now (owners and managers); earlier ones live on Wallet & Billing and in the bell. */}
      {isOwnerOrManager && <BillingNoticeBanner />}

      {/* 0. A new restaurant's set-up steps, until they are done or the owner hides them. */}
      {goLive.visible && <GoLiveChecklist summary={goLive.summary} onHide={goLive.hide} />}

      {/* Until the set-up card knows whether it shows, the rest waits under one placeholder: the card can then never push the page down. */}
      {goLive.pending && <div className="h-64 animate-pulse rounded-xl bg-counter" aria-busy="true" data-testid="home-loading" />}
      <div className={cn(inAppShell ? 'space-y-4' : 'space-y-6', goLive.pending && 'hidden')}>
        {/* 1. What needs doing now: only real items, each with the one button that deals with it. */}
        <section aria-label="What needs your action" data-testid="home-actions">
          <h2 className="mb-2 text-lg font-semibold text-ink">What needs your action</h2>
          {actions.length === 0 ? (
            <p className="rounded-xl border border-line bg-paper p-4 text-sm text-ink-muted" data-testid="home-actions-empty">
              Nothing is waiting for you. New orders, payments to verify and customers who need a person will appear here.
            </p>
          ) : (
            <ul className="divide-y divide-line overflow-hidden rounded-xl border border-line bg-paper">
              {actions.map((action, index) => (
                <li key={action.id} className="flex flex-wrap items-center justify-between gap-3 p-4" data-testid={`home-action-${action.id}`}>
                  <div className="flex min-w-0 items-start gap-3">
                    <span className={cn('mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full', action.tone === 'danger' ? 'bg-danger' : 'bg-warning')} aria-hidden="true" />
                    <div className="min-w-0">
                      <p className="font-semibold text-ink">{action.label}</p>
                      <p className="text-sm text-ink-muted">{action.detail}</p>
                    </div>
                  </div>
                  <div className="flex shrink-0 gap-2">
                    {action.dismissKeys && action.dismissKeys.length > 0 && (
                      <Button variant="ghost" onClick={() => dismissChatKeys(action.dismissKeys ?? [])}>Dismiss</Button>
                    )}
                    <Button variant={index === 0 ? 'default' : 'outline'} onClick={() => navigate(action.to)}>{action.cta}</Button>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>

        {/* The public store link, to copy or send. Shown only when the server has one. */}
        {isOwnerOrManager && <StoreLinkCard businessId={currentWorkspace?.id} storeName={currentWorkspace?.name ?? ''} />}

        {/* 2. Today, in one calm group. A comparison appears only when the server sent a real, non-zero percentage. */}
        <Section title="Today" testId="home-today">
          {!analyticsInPlan ? (
            <div className="space-y-3" data-testid="home-today-locked">
              {/* Operating counts never depend on the Analytics module: they come from the orders themselves. */}
              <dl className="grid grid-cols-1 divide-y divide-line sm:grid-cols-2 sm:divide-x sm:divide-y-0">
                <Figure lead label="Orders today" testId="home-orders" value={ordersLoading ? <span className="block h-9 w-12 animate-pulse rounded bg-counter" /> : ordersPlacedToday} />
                <Figure lead label="In progress" testId="home-in-progress" value={typeof inProgress === 'number' ? inProgress : '—'} />
              </dl>
              <p className="text-sm text-ink-muted" data-testid="home-sales-reports-note">Sales and customer reports are part of Analytics, which is not in your plan. <Link to="/billing?changePlan=1" className="font-semibold text-accent-strong underline-offset-2 hover:underline">Compare plans</Link></p>
            </div>
          ) : isAnalyticsForbidden ? (
            <p className="text-sm text-ink-muted">Sales and customer figures are visible to owners and managers. {typeof inProgress === 'number' ? `${inProgress} ${inProgress === 1 ? 'order is' : 'orders are'} in progress.` : ''}</p>
          ) : analyticsError ? (
            <div className="flex flex-wrap items-center gap-3" role="alert">
              <p className="text-sm text-danger">Today's figures could not be loaded. Check your connection.</p>
              <Button variant="outline" size="sm" onClick={() => refetchAnalytics()}>Try again</Button>
            </div>
          ) : (
            <dl className="grid grid-cols-1 divide-y divide-line sm:grid-cols-3 sm:divide-x sm:divide-y-0">
              <Figure lead label="Sales" testId="home-sales" value={analyticsLoading ? <span className="block h-9 w-32 animate-pulse rounded bg-counter" /> : formatPKR(revenueToday)} note={analyticsOk ? changeNote(revenueChange, revenueState) : null} />
              <Figure label="Orders" testId="home-orders" value={analyticsLoading ? <span className="block h-8 w-12 animate-pulse rounded bg-counter" /> : ordersToday} note={analyticsOk ? (changeNote(ordersChange, ordersState) ?? (typeof inProgress === 'number' ? `${inProgress} in progress` : null)) : null} />
              <Figure label="Customers" testId="home-customers" value={analyticsLoading ? <span className="block h-8 w-12 animate-pulse rounded bg-counter" /> : customersToday} note={analyticsOk ? changeNote(customersChange, customersState) : null} />
            </dl>
          )}
        </Section>

        {/* 3 & 4. Recent orders + Recent WhatsApp activity side-by-side on desktop */}
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
          <Section title="Recent orders" aside={<MoreLink to="/orders">All orders</MoreLink>} testId="home-recent-orders">
            {ordersLoading ? (
              <div className="space-y-3" aria-busy="true">{[0, 1, 2].map((i) => <div key={i} className="h-12 animate-pulse rounded-lg bg-counter" />)}</div>
            ) : ordersError ? (
              <p className="text-sm text-danger" role="alert">Recent orders could not be loaded. They refresh on their own; check your connection if this stays.</p>
            ) : recentOrders.length === 0 ? (
              <p className="text-sm text-ink-muted">No orders yet. Orders from WhatsApp, your web menu, table QR codes and the New order button appear here.</p>
            ) : (
              <ul className="divide-y divide-line rounded-xl border border-line bg-paper">
                {recentOrders.map((order) => (
                  <li key={order.id}>
                    <button type="button" onClick={() => openOrderDetail(order.id)} className="flex min-h-14 w-full items-center justify-between gap-3 px-4 py-2.5 text-left hover:bg-counter" aria-label={`Open order ${order.orderNumber}, ${order.customerName || 'customer'}`}>
                      <span className="min-w-0">
                        <span className="block font-semibold tabular-nums text-ink">{order.orderNumber} <span className="font-normal text-ink-muted">· {order.customerName || 'Customer'}</span></span>
                        <span className="block truncate text-sm text-ink-muted">{order.area || order.deliveryAddress || 'No area'} · {timeAgo(order.createdAt)}</span>
                      </span>
                      <span className="flex shrink-0 flex-col items-end gap-0.5">
                        <span className="font-semibold tabular-nums text-ink">{formatPKR(order.total)}</span>
                        <StatusLabel status={order.status} fulfillmentType={order.fulfillmentType} />
                      </span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </Section>

          {waInPlan && <Section title="Recent WhatsApp chats" aside={<MoreLink to="/inbox">Open inbox</MoreLink>} testId="home-recent-chats">
            {conversationsLoading ? (
              <div className="space-y-3" aria-busy="true">{[0, 1, 2].map((i) => <div key={i} className="h-12 animate-pulse rounded-lg bg-counter" />)}</div>
            ) : conversationsError ? (
              <p className="text-sm text-danger" role="alert">Recent chats could not be loaded. Check your connection or your permissions.</p>
            ) : recentChats.length === 0 ? (
              <p className="text-sm text-ink-muted">No chats yet. Customer conversations appear here as soon as someone messages your WhatsApp number.</p>
            ) : (
              <ul className="divide-y divide-line rounded-xl border border-line bg-paper">
                {recentChats.map((chat) => (
                  <li key={chat.id}>
                    <button type="button" onClick={() => navigate('/inbox')} className="flex min-h-14 w-full items-start justify-between gap-3 px-4 py-2.5 text-left hover:bg-counter" aria-label={`Open chat with ${chat.who}`}>
                      <span className="min-w-0">
                        <span className="block font-semibold text-ink">{chat.who} <span className="font-normal text-ink-muted">· {chat.handled}</span></span>
                        <span className="block truncate text-sm text-ink-muted">{chat.text}</span>
                      </span>
                      <span className="shrink-0 pt-0.5 text-sm text-ink-muted">{chat.time}</span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </Section>}
        </div>
      </div>
    </div>
  );
}
