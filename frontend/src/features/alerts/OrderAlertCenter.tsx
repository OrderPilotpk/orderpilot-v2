import { useCallback, useEffect, useMemo, useRef, useState, type MouseEvent as ReactMouseEvent, type PointerEvent as ReactPointerEvent } from 'react';
import { useNavigate } from 'react-router-dom';
import { Bell, ChevronDown, ChevronUp, CreditCard, GripVertical, Loader2, MessageCircle, ShoppingBag, Volume2, VolumeX } from 'lucide-react';
import { useOrders } from '../../hooks/useOrders';
import { useInbox } from '../../hooks/useInbox';
import { useUIStore } from '../../store/ui.store';
import { soundAlertService } from '../../services/soundAlert.service';
import { AlertItem, ChatAlert, OrderAlert, alertPhrase, deriveAlerts, loudestKind, needsStaff } from './alertState';

/** The chime repeats this often while something is waiting for the owner. */
export const ALERT_REPEAT_MS = 5_000;
/** "Silence" mutes the sound for this long; the popup stays. */
export const ALERT_SILENCE_MS = 2 * 60_000;
const COLLAPSED_COUNT = 3;
const DISMISSED_KEY = 'orderpilot_dismissed_chat_alerts';
/** Orders and payments the owner has opened with "View": they stop alerting until their state changes. */
const VIEWED_KEY = 'orderpilot_viewed_order_alerts';
/** Where the owner left the popup on this device (distance from the right and bottom edge, in px). */
const POSITION_KEY = 'orderpilot_alert_position';
/** From this width the popup is a floating card that can be moved; below it, it is a fixed bottom sheet. */
const MOVABLE_FROM_PX = 640;

const ORDER_REJECT_REASONS = ['Item not available', 'Too busy right now', 'Restaurant is closed', 'Other'];
const PAYMENT_REJECT_REASONS = ['Receipt is unclear', 'Amount does not match', 'Payment not received'];

function loadKeys(storageKey: string): Set<string> {
  try {
    return new Set<string>(JSON.parse(sessionStorage.getItem(storageKey) || '[]'));
  } catch {
    return new Set<string>();
  }
}

interface PopupPosition {
  right: number;
  bottom: number;
}

function loadPosition(): PopupPosition | null {
  try {
    const stored = JSON.parse(localStorage.getItem(POSITION_KEY) || 'null');

    return stored && Number.isFinite(stored.right) && Number.isFinite(stored.bottom) ? { right: stored.right, bottom: stored.bottom } : null;
  } catch {
    return null;
  }
}

function savePosition(position: PopupPosition | null): void {
  try {
    if (position) localStorage.setItem(POSITION_KEY, JSON.stringify(position));
    else localStorage.removeItem(POSITION_KEY);
  } catch {
    // ignore
  }
}

/** Keeps the popup fully on screen, whatever the window size is now. */
function clampPosition(position: PopupPosition, width: number, height: number): PopupPosition {
  const maxRight = Math.max(0, window.innerWidth - width);
  const maxBottom = Math.max(0, window.innerHeight - height);

  return { right: Math.min(Math.max(0, position.right), maxRight), bottom: Math.min(Math.max(0, position.bottom), maxBottom) };
}

function money(amount: number): string {
  return `Rs ${Number(amount || 0).toLocaleString()}`;
}

/**
 * Bottom-right popup (full width on phones) for everything that needs the owner: new orders, payments to
 * verify and customers waiting for staff. It stays until the owner acts, and the alert sound repeats every
 * 15 seconds meanwhile, so a busy or away owner cannot miss an order.
 */
export function OrderAlertCenter() {
  const navigate = useNavigate();
  const openOrderDetail = useUIStore((s) => s.openOrderDetail);
  const { orders, confirmOrderAsync, cancelOrderAsync, verifyPaymentAsync, rejectPaymentAsync } = useOrders({ limit: 100, pollingInterval: 5000, pollInBackground: true });
  const { conversations } = useInbox({ polling: true, perPage: 50, pollInBackground: true });

  const [dismissedChats, setDismissedChats] = useState<Set<string>>(() => loadKeys(DISMISSED_KEY));
  const [viewedKeys, setViewedKeys] = useState<Set<string>>(() => loadKeys(VIEWED_KEY));
  const [position, setPosition] = useState<PopupPosition | null>(loadPosition);
  const [isMovable, setIsMovable] = useState(() => window.innerWidth >= MOVABLE_FROM_PX);
  const [isDragging, setIsDragging] = useState(false);
  const popupRef = useRef<HTMLDivElement>(null);
  const dragStart = useRef<{ x: number; y: number; right: number; bottom: number; width: number; height: number } | null>(null);
  const [mutedUntil, setMutedUntil] = useState(0);
  const [clock, setClock] = useState(() => Date.now());
  const [expanded, setExpanded] = useState(false);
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

  // The card is only movable on a wide screen, and a saved position never leaves the screen after a resize.
  useEffect(() => {
    const onResize = () => {
      setIsMovable(window.innerWidth >= MOVABLE_FROM_PX);
      const rect = popupRef.current?.getBoundingClientRect();
      setPosition((current) => (current && rect ? clampPosition(current, rect.width, rect.height) : current));
    };
    window.addEventListener('resize', onResize);

    return () => window.removeEventListener('resize', onResize);
  }, []);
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
  const shown = expanded ? alerts : alerts.slice(0, COLLAPSED_COUNT);
  const hidden = alerts.length - shown.length;

  const dismissChat = (id: string) => setDismissedChats((current) => new Set(current).add(id));
  const markViewed = (key: string) => setViewedKeys((current) => new Set(current).add(key));

  const startDrag = (event: ReactPointerEvent<HTMLElement>) => {
    if (!isMovable || event.button !== 0 || (event.target as HTMLElement).closest('button')) return;
    const rect = popupRef.current?.getBoundingClientRect();
    if (!rect) return;
    dragStart.current = {
      x: event.clientX,
      y: event.clientY,
      right: window.innerWidth - rect.right,
      bottom: window.innerHeight - rect.bottom,
      width: rect.width,
      height: rect.height,
    };
    event.currentTarget.setPointerCapture?.(event.pointerId);
    setIsDragging(true);
  };

  const moveDrag = (event: ReactPointerEvent<HTMLElement>) => {
    const start = dragStart.current;
    if (!start) return;
    setPosition(clampPosition({ right: start.right - (event.clientX - start.x), bottom: start.bottom - (event.clientY - start.y) }, start.width, start.height));
  };

  const endDrag = () => {
    if (!dragStart.current) return;
    dragStart.current = null;
    setIsDragging(false);
    setPosition((current) => {
      savePosition(current);

      return current;
    });
  };

  const resetPosition = (event: ReactMouseEvent<HTMLElement>) => {
    if ((event.target as HTMLElement).closest('button')) return;
    setPosition(null);
    savePosition(null);
  };

  return (
    <div
      className="pointer-events-none fixed inset-x-0 bottom-0 z-[60] p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:inset-x-auto sm:bottom-6 sm:right-6 sm:w-[400px] sm:p-0"
      role="alert"
      aria-live="assertive"
      data-testid="order-alert-center"
      ref={popupRef}
      style={isMovable && position ? { right: position.right, bottom: position.bottom } : undefined}
    >
      <div className="pointer-events-auto max-h-[70vh] overflow-y-auto rounded-2xl border border-slate-200 bg-white shadow-2xl">
        <div
          data-testid="order-alert-handle"
          onPointerDown={startDrag}
          onPointerMove={moveDrag}
          onPointerUp={endDrag}
          onPointerCancel={endDrag}
          onDoubleClick={resetPosition}
          title="Drag to move. Double-click to put it back."
          className={`sticky top-0 z-10 flex select-none items-center justify-between gap-2 border-b border-slate-100 bg-white px-3 py-2.5 sm:touch-none ${isDragging ? 'sm:cursor-grabbing' : 'sm:cursor-grab'}`}
        >
          <div className="flex min-w-0 items-center gap-2">
            <GripVertical className="hidden h-4 w-4 shrink-0 text-slate-300 sm:block" aria-hidden="true" />
            <Bell className="h-4 w-4 shrink-0 text-amber-600 motion-safe:animate-bounce" />
            <span className="truncate text-sm font-bold text-slate-900">
              {alerts.length} {alerts.length === 1 ? 'thing needs' : 'things need'} your action
            </span>
          </div>
          <div className="flex shrink-0 items-center gap-1">
            {soundOn && (
              <button
                type="button"
                onClick={() => setMutedUntil(muted ? 0 : Date.now() + ALERT_SILENCE_MS)}
                className="flex h-9 items-center gap-1 rounded-lg px-2 text-xs font-semibold text-slate-600 hover:bg-slate-100"
                aria-label={muted ? 'Turn the alert sound back on' : 'Silence the alert sound for 2 minutes'}
              >
                {muted ? <VolumeX className="h-4 w-4" /> : <Volume2 className="h-4 w-4" />}
                {muted ? 'Sound on' : 'Silence 2 min'}
              </button>
            )}
          </div>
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
            className="w-full bg-amber-50 px-3 py-2 text-left text-xs font-semibold text-amber-800"
          >
            Your browser is blocking the alert sound. Tap here to turn it on.
          </button>
        )}

        <ul className="divide-y divide-slate-100">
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

        {(hidden > 0 || expanded) && alerts.length > COLLAPSED_COUNT && (
          <button
            type="button"
            onClick={() => setExpanded((v) => !v)}
            className="flex w-full items-center justify-center gap-1 border-t border-slate-100 py-2.5 text-xs font-semibold text-slate-600 hover:bg-slate-50"
          >
            {expanded ? (
              <>
                <ChevronUp className="h-4 w-4" /> Show fewer
              </>
            ) : (
              <>
                <ChevronDown className="h-4 w-4" /> Show {hidden} more
              </>
            )}
          </button>
        )}
      </div>
    </div>
  );
}

const primaryButton = 'inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-xl px-3 text-sm font-bold text-white disabled:opacity-60 sm:min-h-[40px]';
const quietButton = 'inline-flex min-h-[44px] items-center justify-center rounded-xl border border-slate-200 bg-white px-3 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-60 sm:min-h-[40px]';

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
        <span className={`mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full ${isPayment ? 'bg-violet-100 text-violet-700' : 'bg-emerald-100 text-emerald-700'}`}>
          {isPayment ? <CreditCard className="h-4 w-4" /> : <ShoppingBag className="h-4 w-4" />}
        </span>
        <div className="min-w-0 flex-1">
          <p className="text-sm font-bold text-slate-900">
            {isPayment ? 'Verify payment' : 'New order'} {order.orderNumber}
          </p>
          <p className="truncate text-xs text-slate-600">
            {order.customerName} · {money(order.total)} · {fulfilment}
          </p>
          {itemSummary && <p className="truncate text-xs text-slate-500">{itemSummary}</p>}
        </div>
      </div>

      {rejecting ? (
        <div className="space-y-2">
          <p className="text-xs font-semibold text-slate-600">{isPayment ? 'Why is the payment rejected?' : 'Why are you rejecting this order?'}</p>
          <div className="flex flex-wrap gap-2">
            {reasons.map((reason) => (
              <button
                key={reason}
                type="button"
                disabled={busy}
                onClick={() => run(() => (isPayment ? onRejectPayment(reason) : onReject(reason)))}
                className="min-h-[40px] rounded-lg border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-60"
              >
                {reason}
              </button>
            ))}
            <button type="button" onClick={() => setRejecting(false)} className="min-h-[40px] rounded-lg px-3 text-xs font-semibold text-slate-500">
              Back
            </button>
          </div>
        </div>
      ) : (
        <div className="flex flex-wrap gap-2">
          <button type="button" disabled={busy} onClick={() => run(isPayment ? onVerify : onConfirm)} className={`${primaryButton} bg-emerald-600 hover:bg-emerald-700`}>
            {busy && <Loader2 className="h-4 w-4 animate-spin" />}
            {isPayment ? 'Verify' : 'Confirm'}
          </button>
          <button type="button" disabled={busy} onClick={() => setRejecting(true)} className={`${primaryButton} bg-rose-600 hover:bg-rose-700`}>
            Reject
          </button>
          <button type="button" disabled={busy} onClick={onView} className={quietButton}>
            View
          </button>
        </div>
      )}
      {error && <p className="text-xs font-medium text-rose-600">{error}</p>}
    </div>
  );
}

function ChatCard({ alert, onOpen, onDismiss }: { alert: ChatAlert; onOpen: () => void; onDismiss: () => void }) {
  return (
    <div className="space-y-2.5" data-testid={`alert-${alert.key}`}>
      <div className="flex items-start gap-2.5">
        <span className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-700">
          <MessageCircle className="h-4 w-4" />
        </span>
        <div className="min-w-0 flex-1">
          <p className="text-sm font-bold text-slate-900">Customer needs attention</p>
          <p className="truncate text-xs text-slate-600">{alert.customerName} is waiting for a reply from your team</p>
        </div>
      </div>
      <div className="flex flex-wrap gap-2">
        <button type="button" onClick={onOpen} className={`${primaryButton} bg-amber-600 hover:bg-amber-700`}>
          Open chat
        </button>
        <button type="button" onClick={onDismiss} className={quietButton}>
          Dismiss
        </button>
      </div>
    </div>
  );
}
