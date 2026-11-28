import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { Bell, ChevronDown, ChevronUp, CreditCard, Loader2, MessageCircle, ShoppingBag, Volume2, VolumeX } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { useOrders } from '../../hooks/useOrders';
import { useInbox } from '../../hooks/useInbox';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { soundAlertService } from '../../services/soundAlert.service';
import { AlertItem, ChatAlert, OrderAlert, alertPhrase, deriveAlerts, loudestKind, needsStaff } from './alertState';

/** The chime repeats this often while something is waiting for the owner. */
export const ALERT_REPEAT_MS = 5_000;
/** "Silence" mutes the sound for this long; the strip stays. */
export const ALERT_SILENCE_MS = 2 * 60_000;
const COLLAPSED_COUNT = 3;
const DISMISSED_KEY = 'orderpilot_dismissed_chat_alerts';
/** Orders and payments the owner has opened with "View": they stop alerting until their state changes. */
const VIEWED_KEY = 'orderpilot_viewed_order_alerts';

const ORDER_REJECT_REASONS = ['Item not available', 'Too busy right now', 'Restaurant is closed', 'Other'];
const PAYMENT_REJECT_REASONS = ['Receipt is unclear', 'Amount does not match', 'Payment not received'];

function loadKeys(storageKey: string): Set<string> {
  try {
    return new Set<string>(JSON.parse(sessionStorage.getItem(storageKey) || '[]'));
  } catch {
    return new Set<string>();
  }
}

function money(amount: number): string {
  return `Rs ${Number(amount || 0).toLocaleString()}`;
}

/** One short line about the newest alert, for the collapsed strip. */
function headline(alert: AlertItem | undefined): string {
  if (!alert) return '';
  if (alert.kind === 'chat') return `${alert.customerName} is waiting for a reply`;

  return `${alert.kind === 'payment' ? 'Verify payment' : 'New order'} ${alert.order.orderNumber} · ${money(alert.order.total)}`;
}

/**
 * A strip at the top of the page for everything that needs the owner: new orders, payments to verify and customers waiting
 * for staff. It sits IN the page (it never floats over content, never covers a button, never intercepts a tap), shows one line
 * with the count until the owner opens it, and stays until the owner acts. The sound repeats meanwhile and the tab title shows
 * the count, so a busy or away owner cannot miss an order.
 */
export function OrderAlertCenter() {
  const navigate = useNavigate();
  const { pathname } = useLocation();
  const vertical = useWorkspaceStore((s) => s.currentWorkspace?.vertical);
  // On the restaurant Home page the "What needs your action" list already shows these items with their actions, so the strip keeps
  // only its one-line count and the sound controls there (no second list of the same things). Alerting, sound and dismissal are unchanged.
  const summaryOnly = pathname === '/dashboard' && vertical === 'restaurant';
  const openOrderDetail = useUIStore((s) => s.openOrderDetail);
  const { orders, confirmOrderAsync, cancelOrderAsync, verifyPaymentAsync, rejectPaymentAsync } = useOrders({ limit: 100, pollingInterval: 5000, pollInBackground: true });
  const { conversations } = useInbox({ polling: true, perPage: 50, pollInBackground: true });

  const [dismissedChats, setDismissedChats] = useState<Set<string>>(() => loadKeys(DISMISSED_KEY));
  const [viewedKeys, setViewedKeys] = useState<Set<string>>(() => loadKeys(VIEWED_KEY));
  const [mutedUntil, setMutedUntil] = useState(0);
  const [clock, setClock] = useState(() => Date.now());
  const [open, setOpen] = useState(false);
  const [showAll, setShowAll] = useState(false);
  const [soundBlocked, setSoundBlocked] = useState(false);

  // A dismissed chat is forgotten once it no longer needs staff, so it alerts again if it is flagged later.
  useEffect(() => {
    const stillFlagged = new Set((conversations as any[]).filter(needsStaff).map((c) => String(c.id)));
    setDismissedChats((current) => {
      const next = new Set([...current].filter((id) => stillFlagged.has(id)));

      return next.size === current.size ? current : next;
    });
  }, [conversations]);

  useEffect(() => {
    try {
      sessionStorage.setItem(DISMISSED_KEY, JSON.stringify([...dismissedChats]));
    } catch {
      // ignore
    }
  }, [dismissedChats]);

  // Everything that needs the owner, then without what the owner has already opened with "View".
  const pending = useMemo(() => deriveAlerts(orders, conversations as any[], dismissedChats), [orders, conversations, dismissedChats]);
  const alerts = useMemo(() => pending.filter((a) => !viewedKeys.has(a.key)), [pending, viewedKeys]);

  // A viewed alert is forgotten once it is no longer pending (the order was handled), so a later one of the same
  // kind is not hidden by mistake. An order that moves on (new order, then payment to verify) has a new key and
  // alerts again.
  useEffect(() => {
    const pendingKeys = new Set(pending.map((a) => a.key));
    setViewedKeys((current) => {
      const next = new Set([...current].filter((key) => pendingKeys.has(key)));

      return next.size === current.size ? current : next;
    });
  }, [pending]);

  useEffect(() => {
    try {
      sessionStorage.setItem(VIEWED_KEY, JSON.stringify([...viewedKeys]));
    } catch {
      // ignore
    }
  }, [viewedKeys]);

  const kind = loudestKind(alerts);
  const keys = alerts.map((a) => a.key).join('|');
  const muted = mutedUntil > clock;

  useEffect(() => {
    if (!muted) return;
    const timer = setTimeout(() => setClock(Date.now()), Math.max(50, mutedUntil - Date.now() + 50));

    return () => clearTimeout(timer);
  }, [muted, mutedUntil]);

  const ring = useCallback(
    async (speak: boolean, phrase?: string) => {
      if (!kind) return;
      const result = await soundAlertService.playAlert(kind, { speak, phrase });
      setSoundBlocked(result === 'blocked');
    },
    [kind]
  );

  // Ring at once when something new arrives.
  const knownKeys = useRef<Set<string>>(new Set());
  useEffect(() => {
    const current = keys === '' ? [] : keys.split('|');
    const fresh = current.filter((k) => !knownKeys.current.has(k));
    knownKeys.current = new Set(current);
    if (fresh.length > 0 && !muted) void ring(true, alertPhrase(alerts.filter((a) => fresh.includes(a.key))));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [keys]);

  // ...and keep ringing while anything is still waiting.
  useEffect(() => {
    if (!kind || muted) return;
    const timer = setInterval(() => void ring(false), ALERT_REPEAT_MS);

    return () => clearInterval(timer);
  }, [kind, muted, ring]);

  // In a background tab the title shows how many things are waiting, e.g. "(2) OrderPilot".
  useEffect(() => {
    const strip = (title: string) => title.replace(/^\(\d+\)\s*/, '');
    const apply = () => {
      const base = strip(document.title);
      document.title = alerts.length > 0 && document.hidden ? `(${alerts.length}) ${base}` : base;
    };
    apply();
    document.addEventListener('visibilitychange', apply);

    return () => {
      document.removeEventListener('visibilitychange', apply);
      document.title = strip(document.title);
    };
  }, [alerts.length]);

  // Browsers start sound only after a tap: the first touch anywhere turns it on.
  useEffect(() => {
    if (!soundBlocked) return;
    const unlock = () => {
      void soundAlertService.unlock().then((ok) => {
        if (ok) {
          setSoundBlocked(false);
          void ring(false);
        }
      });
    };
    document.addEventListener('pointerdown', unlock, { once: true });
    document.addEventListener('keydown', unlock, { once: true });

    return () => {
      document.removeEventListener('pointerdown', unlock);
      document.removeEventListener('keydown', unlock);
    };
  }, [soundBlocked, ring]);

  if (alerts.length === 0) return null;

  const soundOn = soundAlertService.isEnabled();
  const shown = showAll ? alerts : alerts.slice(0, COLLAPSED_COUNT);
  const hidden = alerts.length - shown.length;

  const dismissChat = (id: string) => setDismissedChats((current) => new Set(current).add(id));
  const markViewed = (key: string) => setViewedKeys((current) => new Set(current).add(key));

  return (
    <section className="mb-4 overflow-hidden rounded-xl border border-warning/30 bg-warning-soft" aria-label="Needs your action" data-testid="order-alert-center">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2">
        <Bell className="h-4 w-4 shrink-0 text-warning" aria-hidden="true" />
        <p className="min-w-[13rem] flex-1 text-sm font-semibold text-ink" role="status" aria-live="polite" data-testid="order-alert-summary">
          {alerts.length} {alerts.length === 1 ? 'thing needs' : 'things need'} your action
          {summaryOnly ? (
            <span className="font-normal text-ink-muted"> · listed below</span>
          ) : (
            <span className="hidden font-normal text-ink-muted sm:inline"> · {headline(alerts[0])}</span>
          )}
        </p>
        {soundOn && (
          <button
            type="button"
            onClick={() => setMutedUntil(muted ? 0 : Date.now() + ALERT_SILENCE_MS)}
            className="inline-flex h-11 min-w-[44px] items-center justify-center gap-1.5 rounded-lg px-2 text-sm font-medium text-ink-muted hover:bg-paper/70 sm:h-9"
            // The name starts with the words on the button, so what people read and what a screen reader says match.
            aria-label={muted ? 'Sound on. Turn the alert sound back on' : 'Silence 2 min. Silence the alert sound for 2 minutes'}
          >
            {muted ? <VolumeX className="h-4 w-4" aria-hidden="true" /> : <Volume2 className="h-4 w-4" aria-hidden="true" />}
            <span className="hidden sm:inline">{muted ? 'Sound on' : 'Silence 2 min'}</span>
          </button>
        )}
        {!summaryOnly && (
        <button
          type="button"
          onClick={() => setOpen((v) => !v)}
          aria-expanded={open}
          aria-controls="order-alert-list"
          data-testid="order-alert-toggle"
          className="inline-flex h-11 items-center gap-1 rounded-lg border border-line-strong bg-paper px-3 text-sm font-semibold text-ink hover:bg-counter sm:h-9"
        >
          {open ? 'Hide' : 'Review'}
          {open ? <ChevronUp className="h-4 w-4" aria-hidden="true" /> : <ChevronDown className="h-4 w-4" aria-hidden="true" />}
        </button>
        )}
      </div>

      {soundBlocked && soundOn && (
        <button
          type="button"
          onClick={() =>
            void soundAlertService.unlock().then((ok) => {
              if (ok) {
                setSoundBlocked(false);
                void ring(false);
              }
            })
          }
          className="w-full border-t border-warning/20 px-3 py-2 text-left text-sm font-medium text-warning"
        >
          Your browser is blocking the alert sound. Tap here to turn it on.
        </button>
      )}

      {open && !summaryOnly && (
        <div id="order-alert-list" className="border-t border-warning/20 bg-paper">
          <ul className="divide-y divide-line">
            {shown.map((alert) => (
              <li key={alert.key} className="p-3">
                {alert.kind === 'chat' ? (
                  <ChatCard
                    alert={alert}
                    onOpen={() => {
                      dismissChat(alert.conversationId);
                      navigate(`/inbox?conversation=${alert.conversationId}`);
                    }}
                    onDismiss={() => dismissChat(alert.conversationId)}
                  />
                ) : (
                  <OrderCard
                    alert={alert}
                    onView={() => {
                      markViewed(alert.key);
                      openOrderDetail(alert.order.id);
                    }}
                    onConfirm={() => confirmOrderAsync(alert.order.id)}
                    onReject={(reason) => cancelOrderAsync({ id: alert.order.id, reason })}
                    onVerify={() => verifyPaymentAsync(alert.order.id)}
                    onRejectPayment={(reason) => rejectPaymentAsync({ id: alert.order.id, reason })}
                  />
                )}
              </li>
            ))}
          </ul>

          {(hidden > 0 || showAll) && alerts.length > COLLAPSED_COUNT && (
            <button
              type="button"
              onClick={() => setShowAll((v) => !v)}
              className="flex h-11 w-full items-center justify-center gap-1 border-t border-line text-sm font-semibold text-ink-muted hover:bg-counter"
            >
              {showAll ? (
                <>
                  <ChevronUp className="h-4 w-4" aria-hidden="true" /> Show fewer
                </>
              ) : (
                <>
                  <ChevronDown className="h-4 w-4" aria-hidden="true" /> Show {hidden} more
                </>
              )}
            </button>
          )}
        </div>
      )}
    </section>
  );
}

function OrderCard({
  alert,
  onView,
  onConfirm,
  onReject,
  onVerify,
  onRejectPayment,
}: {
  alert: OrderAlert;
  onView: () => void;
  onConfirm: () => Promise<unknown>;
  onReject: (reason: string) => Promise<unknown>;
  onVerify: () => Promise<unknown>;
  onRejectPayment: (reason: string) => Promise<unknown>;
}) {
  const { order } = alert;
  const isPayment = alert.kind === 'payment';
  const [busy, setBusy] = useState(false);
  const [rejecting, setRejecting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const run = async (action: () => Promise<unknown>) => {
    setBusy(true);
    setError(null);
    try {
      await action();
      setRejecting(false);
    } catch (e: any) {
      setError(e?.message || 'That did not work. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  const fulfilment = order.tableNumber ? `Table ${order.tableNumber}` : order.fulfillmentType === 'dine_in' ? 'Dine in' : order.fulfillmentType === 'pickup' ? 'Pickup' : 'Delivery';
  const itemSummary = order.items.slice(0, 2).map((i) => `${i.quantity} x ${i.name}`).join(', ') + (order.items.length > 2 ? ` +${order.items.length - 2} more` : '');
  const reasons = isPayment ? PAYMENT_REJECT_REASONS : ORDER_REJECT_REASONS;

  return (
    <div className="space-y-2.5" data-testid={`alert-${alert.key}`}>
      <div className="flex items-start gap-2.5">
        <span className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-counter text-ink-muted">
          {isPayment ? <CreditCard className="h-4 w-4" aria-hidden="true" /> : <ShoppingBag className="h-4 w-4" aria-hidden="true" />}
        </span>
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold text-ink">
            {isPayment ? 'Verify payment' : 'New order'} {order.orderNumber}
          </p>
          <p className="truncate text-sm text-ink-muted">
            {order.customerName} · {money(order.total)} · {fulfilment}
          </p>
          {itemSummary && <p className="truncate text-sm text-ink-muted">{itemSummary}</p>}
        </div>
      </div>

      {rejecting ? (
        <div className="space-y-2">
          <p className="text-sm font-medium text-ink-muted">{isPayment ? 'Why is the payment rejected?' : 'Why are you rejecting this order?'}</p>
          <div className="flex flex-wrap gap-2">
            {reasons.map((reason) => (
              <Button key={reason} type="button" variant="outline" size="sm" disabled={busy} onClick={() => run(() => (isPayment ? onRejectPayment(reason) : onReject(reason)))} className="border-danger/40 text-danger hover:bg-danger-soft">
                {reason}
              </Button>
            ))}
            <Button type="button" variant="ghost" size="sm" onClick={() => setRejecting(false)}>
              Back
            </Button>
          </div>
        </div>
      ) : (
        <div className="flex flex-wrap gap-2">
          <Button type="button" disabled={busy} onClick={() => run(isPayment ? onVerify : onConfirm)} className="flex-1">
            {busy && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
            {isPayment ? 'Verify' : 'Confirm'}
          </Button>
          <Button type="button" variant="outline" disabled={busy} onClick={() => setRejecting(true)} className="flex-1 border-danger/40 text-danger hover:bg-danger-soft">
            Reject
          </Button>
          <Button type="button" variant="ghost" disabled={busy} onClick={onView}>
            View
          </Button>
        </div>
      )}
      {error && <p className="text-sm font-medium text-danger">{error}</p>}
    </div>
  );
}

function ChatCard({ alert, onOpen, onDismiss }: { alert: ChatAlert; onOpen: () => void; onDismiss: () => void }) {
  return (
    <div className="space-y-2.5" data-testid={`alert-${alert.key}`}>
      <div className="flex items-start gap-2.5">
        <span className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-counter text-ink-muted">
          <MessageCircle className="h-4 w-4" aria-hidden="true" />
        </span>
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold text-ink">Customer needs attention</p>
          <p className="truncate text-sm text-ink-muted">{alert.customerName} is waiting for a reply from your team</p>
        </div>
      </div>
      <div className="flex flex-wrap gap-2">
        <Button type="button" onClick={onOpen} className="flex-1">
          Open chat
        </Button>
        <Button type="button" variant="ghost" onClick={onDismiss}>
          Dismiss
        </Button>
      </div>
    </div>
  );
}
