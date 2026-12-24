import { Link, useLocation } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, Ban, CalendarClock, Info, ShieldAlert } from 'lucide-react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useAccessStatus } from '../../hooks/useAccessStatus';
import { subscriptionBillingApi } from '../../features/billing/subscription/subscriptionBillingApi';
import { isMonthlyAccess, monthlyBannerView, monthlyChipView, type ShellTone } from '../../lib/monthlyShell';
import { cn } from '../../lib/utils';

/**
 * The monthly subscription read the app shell uses. It shares its query key with the Billing page, so the two never disagree and
 * opening Billing costs no second request. Only a monthly restaurant's owner or manager asks (the server refuses anyone else), and
 * a pay-as-you-go restaurant never makes this call.
 */
export function useMonthlyShellSubscription() {
  const { access } = useAccessStatus();
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const timezone = useWorkspaceStore((s) => s.currentWorkspace.timezone) || 'Asia/Karachi';
  const role = String(useWorkspaceStore((s) => s.currentUser?.role) || '').toLowerCase();
  const enabled = isMonthlyAccess(access) && Boolean(workspaceId) && (role === 'owner' || role === 'manager');
  const overview = useQuery({
    queryKey: ['subscription-overview', workspaceId],
    queryFn: subscriptionBillingApi.getOverview,
    enabled,
    staleTime: 60_000,
    refetchInterval: enabled ? 300_000 : false,
    retry: false,
  });
  return { enabled, overview: overview.data ?? null, subscription: overview.data?.subscription ?? null, timezone };
}

const BANNER_TONE: Record<ShellTone, string> = {
  info: 'border-line bg-counter',
  warning: 'border-warning/30 bg-warning-soft',
  danger: 'border-danger/30 bg-danger-soft',
};

const BANNER_ICON = { info: Info, warning: AlertTriangle, danger: ShieldAlert } as const;
const ICON_TONE: Record<ShellTone, string> = { info: 'text-accent-strong', warning: 'text-warning', danger: 'text-danger' };

/** The one call to action in a banner: the same accent button as everywhere else. */
const bannerAction = 'inline-flex min-h-[44px] shrink-0 items-center rounded-lg bg-accent px-3 text-sm font-semibold text-accent-on transition-colors hover:bg-accent-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 sm:min-h-[36px]';

/** The calm call to action of an informational banner: an outlined button, so a trial or a renewal reminder does not shout. */
const bannerActionQuiet = 'inline-flex min-h-[44px] shrink-0 items-center rounded-lg border border-line-strong bg-paper px-3 text-sm font-semibold text-ink transition-colors hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 sm:min-h-[36px]';

/**
 * The subscription banner of a monthly restaurant: one slim line that names what continues and what stops, with a link to Billing.
 * Reminders (trial, renewal) are quiet (paper background, outlined button); only a payment problem is tinted and gets the solid button.
 */
export function MonthlySubscriptionBanner() {
  const { subscription, timezone } = useMonthlyShellSubscription();
  const onBilling = useLocation().pathname === '/billing';
  const view = monthlyBannerView(subscription, timezone);
  // The Billing page carries the full status itself, so a banner above it would only say the same thing twice.
  if (!view || onBilling) return null;
  const Icon = view.key === 'cancelled' ? Ban : BANNER_ICON[view.tone];
  return (
    <div
      role="status"
      data-testid="monthly-subscription-banner"
      data-state={view.key}
      className={cn('flex items-center justify-between gap-3 border-b px-4 py-2 text-sm text-ink', BANNER_TONE[view.tone])}
    >
      <div className="flex min-w-0 items-start gap-2">
        <Icon className={cn('mt-0.5 h-4 w-4 shrink-0', ICON_TONE[view.tone])} aria-hidden="true" />
        <p className="min-w-0">
          <strong className="font-semibold">{view.headline}</strong>{' '}
          <span className="hidden font-normal text-ink-muted md:inline">{view.detail}</span>
        </p>
      </div>
      <Link to="/billing" className={view.tone === 'info' ? bannerActionQuiet : bannerAction} data-testid="monthly-banner-cta">{view.cta}</Link>
    </div>
  );
}

const CHIP_TONE: Record<ShellTone, string> = {
  info: 'border-line bg-paper text-ink',
  warning: 'border-warning/40 bg-warning-soft text-ink',
  danger: 'border-danger/40 bg-danger-soft text-ink',
};

/** The compact validity chip in the top bar. Text and an icon carry the state; colour only reinforces it. */
export function MonthlyValidityChip() {
  const { subscription, timezone } = useMonthlyShellSubscription();
  const view = monthlyChipView(subscription, timezone);
  // One statement of the same fact: while the banner under the header is showing, the chip stays out of the way.
  if (!view || monthlyBannerView(subscription, timezone)) return null;
  const Icon = view.tone === 'info' ? CalendarClock : view.tone === 'warning' ? AlertTriangle : ShieldAlert;
  return (
    <Link
      to="/billing"
      data-testid="monthly-validity-chip"
      aria-label={view.label}
      title={view.label}
      className={cn('inline-flex min-h-11 items-center gap-1.5 rounded-lg border px-2.5 text-xs font-semibold transition-colors hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9', CHIP_TONE[view.tone])}
    >
      <Icon className={cn('h-3.5 w-3.5 shrink-0', ICON_TONE[view.tone])} aria-hidden="true" />
      <span className="hidden sm:inline">{view.text}</span>
    </Link>
  );
}
