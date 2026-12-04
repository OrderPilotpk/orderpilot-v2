import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { Bell, ChevronDown, ChevronUp, CreditCard, Loader2, MessageCircle, ShoppingBag, Volume2, VolumeX } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { useOrders } from '../../hooks/useOrders';
import { useInbox } from '../../hooks/useInbox';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { soundAlertService } from '../../services/soundAlert.service';
import { AlertItem, ChatAlert, IDLE_RETURN_MINUTES, OrderAlert, alertPhrase, customerReplied, deriveAlerts, idleDismissKey, loudestKind, needsStaff, replyAlertKey, staffHasChat } from './alertState';

/** The chime repeats this often while something is waiting for the owner. */
export const ALERT_REPEAT_MS = 5_000;
/** "Silence" mutes the sound for this long; the strip stays. */
export const ALERT_SILENCE_MS = 2 * 60_000;
const COLLAPSED_COUNT = 3;
const DISMISSED_KEY = 'orderpilot_dismissed_chat_alerts';
/** Orders and payments the owner has opened with "View": they stop alerting until their state changes. */
const VIEWED_KEY = 'orderpilot_viewed_order_alerts';

/**
 * A message in the corner of the desktop (like WhatsApp Web) when a customer needs the team while OrderPilot is not the tab on screen.
 * Only a chat alert triggers it. Needs the browser's permission, asked once on the first click or key press.
 */
export function showDesktopChatNotification(alert: ChatAlert): boolean {
  if (typeof Notification === 'undefined' || Notification.permission !== 'granted' || !document.hidden) return false;
  try {
    const body = alert.reason === 'reply' ? `${alert.customerName} replied in the chat you took over` : `${alert.customerName} is waiting for a reply`;
    const note = new Notification('OrderPilot', { body, tag: `orderpilot-${alert.key}` });
    note.onclick = () => {
      window.focus();
      window.location.assign(`/inbox?conversation=${alert.conversationId}`);
    };
    return true;
  } catch {
    return false;
  }
}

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
  if (alert.kind === 'chat') return alert.reason === 'reply' ? `${alert.customerName} replied` : `${alert.customerName} is waiting for a reply`;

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
  // The chat open on screen in the inbox: an alert about it is not shown on top of it.
  const openInboxChatId = useUIStore((s) => s.openInboxChatId);
  // "Quiet for 15 minutes" appears with time passing, not only when the server data changes, so look again every 30 seconds.
  const [minuteTick, setMinuteTick] = useState(0);
  useEffect(() => {
    const timer = setInterval(() => setMinuteTick((n) => n + 1), 30_000);

    return () => clearInterval(timer);
  }, []);

  // A dismissal is forgotten once it no longer applies (the chat is not waiting any more / not the team's any more), so it alerts
  // again if the same thing happens later.
  useEffect(() => {
    const waiting = new Set((conversations as any[]).filter(needsStaff).map((c) => String(c.id)));
    const withStaff = new Set((conversations as any[]).filter((c) => staffHasChat(c) && !needsStaff(c)).map((c) => idleDismissKey(String(c.id))));
    const replies = new Set((conversations as any[]).filter(customerReplied).map(replyAlertKey));
    setDismissedChats((current) => {
      const next = new Set([...current].filter((key) => waiting.has(key) || withStaff.has(key) || replies.has(key)));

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
  const pending = useMemo(
    () => deriveAlerts(orders, conversations as any[], dismissedChats, Date.now()),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [orders, conversations, dismissedChats, minuteTick]
  );
  const alerts = useMemo(
    () => pending.filter((a) => !viewedKeys.has(a.key) && !(a.kind === 'chat' && openInboxChatId !== '' && a.conversationId === openInboxChatId)),
    [pending, viewedKeys, openInboxChatId]
  );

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
    for (const a of alerts) if (a.kind === 'chat' && fresh.includes(a.key)) showDesktopChatNotification(a);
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

  // Ask once for permission to show desktop notifications (browsers only allow the question after a click or key press).
  useEffect(() => {
    if (typeof Notification === 'undefined' || Notification.permission !== 'default') return;
    const ask = () => void Notification.requestPermission().catch(() => undefined);
    document.addEventListener('pointerdown', ask, { once: true });
    document.addEventListener('keydown', ask, { once: true });

    return () => {
      document.removeEventListener('pointerdown', ask);
      document.removeEventListener('keydown', ask);
    };
  }, []);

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

  const dismissChat = (alert: ChatAlert) =>
    setDismissedChats((current) => new Set(current).add(alert.reason === 'idle' ? idleDismissKey(alert.conversationId) : alert.reason === 'reply' ? alert.key : alert.conversationId));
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
                      // A waiting chat is "seen" once opened. A quiet one is not: it stays until the team replies or hands it back.
                      // A customer's reply clears itself once the chat is read (opening it marks it read).
                      if (alert.reason === 'waiting') dismissChat(alert);
                      navigate(`/inbox?conversation=${alert.conversationId}`);
                    }}
                    onDismiss={() => dismissChat(alert)}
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
          {alert.reason === 'reply' ? (
            <>
              <p className="text-sm font-semibold text-ink">{alert.customerName} replied</p>
              <p className="text-sm text-ink-muted">You have this chat, so the assistant will not answer. Open it to read and reply.</p>
            </>
          ) : alert.reason === 'idle' ? (
            <>
              <p className="text-sm font-semibold text-ink">This chat is still with you</p>
              <p className="text-sm text-ink-muted">
                You took over {alert.customerName}'s chat and have not replied for {alert.idleMinutes} minutes. Reply, or hand it back to the
                assistant. After {IDLE_RETURN_MINUTES} minutes the assistant takes it back by itself.
              </p>
            </>
          ) : (
            <>
              <p className="text-sm font-semibold text-ink">Customer needs attention</p>
              <p className="truncate text-sm text-ink-muted">{alert.customerName} is waiting for a reply from your team</p>
            </>
          )}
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
