import { useEffect, useRef, useState } from 'react';
import { Loader2, Maximize, RefreshCw, Volume2, VolumeX } from 'lucide-react';
import { ApiError } from '../../api/http';
import { kdsApi, type KdsOrder, type KdsSession } from '../../api/kds.api';
import { Button } from '../../components/ui/button';
import { AGE_TONE_EDGE, AGE_TONE_TEXT, AGE_TONE_WORD, fulfillmentLabel, ticketAgeLabel, ticketAgeMinutes, ticketAgeTone, ticketNextAction } from '../kitchen/kitchenTicketUi';

type Screen = 'loading' | 'pairing' | 'error' | 'board';

const lanes = [
  { status: 'confirmed', title: 'To prepare', empty: 'Confirmed orders appear here.' },
  { status: 'preparing', title: 'Preparing', empty: 'Nothing on the line.' },
  { status: 'ready', title: 'Ready', empty: 'No food waiting.' },
] as const;

export function KdsPage() {
  const [screen, setScreen] = useState<Screen>('loading');
  const [session, setSession] = useState<KdsSession | null>(null);
  const [orders, setOrders] = useState<KdsOrder[]>([]);
  const [lastSync, setLastSync] = useState<Date | null>(null);
  const [error, setError] = useState('');
  const [pairingCode, setPairingCode] = useState('');
  const [isPairing, setIsPairing] = useState(false);
  const [isUpdating, setIsUpdating] = useState<string | null>(null);
  const seenConfirmedIds = useRef(new Set<string>());
  const hasBaseline = useRef(false);
  const [newTicketIds, setNewTicketIds] = useState<Set<string>>(new Set());
  const [soundEnabled, setSoundEnabled] = useState(() => typeof window !== 'undefined' && typeof window.localStorage?.getItem === 'function' && window.localStorage.getItem('orderpilot_kds_sound') === 'on');

  const load = async () => {
    try {
      const activeSession = await kdsApi.session();
      const tickets = await kdsApi.orders();
      const confirmedIds = tickets.filter((ticket) => ticket.status === 'confirmed').map((ticket) => ticket.id);
      if (!hasBaseline.current) { confirmedIds.forEach((id) => seenConfirmedIds.current.add(id)); hasBaseline.current = true; }
      else {
        const newIds = confirmedIds.filter((id) => !seenConfirmedIds.current.has(id));
        newIds.forEach((id) => seenConfirmedIds.current.add(id));
        if (newIds.length) {
          setNewTicketIds((current) => new Set([...current, ...newIds]));
          window.setTimeout(() => setNewTicketIds((current) => { const next = new Set(current); newIds.forEach((id) => next.delete(id)); return next; }), 8000);
          if (soundEnabled && typeof AudioContext !== 'undefined') { const audio = new AudioContext(); const oscillator = audio.createOscillator(); oscillator.connect(audio.destination); oscillator.start(); oscillator.stop(audio.currentTime + 0.12); }
        }
      }
      setSession(activeSession); setOrders(tickets); setLastSync(new Date()); setScreen('board'); setError('');
    } catch (err) {
      if ((err instanceof ApiError || typeof err === 'object') && (err as { status?: number }).status === 401) { setSession(null); setScreen('pairing'); return; }
      setError('The kitchen display cannot reach OrderPilot. Check the internet connection, then try again.');
      setScreen((current) => current === 'board' ? 'board' : 'error');
    }
  };

  useEffect(() => { load(); }, []);
  useEffect(() => {
    if (screen !== 'board') return;
    const interval = window.setInterval(() => { if (document.visibilityState === 'visible') load(); }, 3000);
    const onVisible = () => { if (document.visibilityState === 'visible') load(); };
    document.addEventListener('visibilitychange', onVisible);
    return () => { window.clearInterval(interval); document.removeEventListener('visibilitychange', onVisible); };
  }, [screen, soundEnabled]);

  const submitPairing = async (event: React.FormEvent) => {
    event.preventDefault(); setIsPairing(true); setError('');
    try { await kdsApi.pair(pairingCode.toUpperCase().replace(/[^A-Z0-9]/g, '')); await load(); }
    catch { setError('That code did not work. Check it in Settings, Kitchen displays, and try again.'); }
    finally { setIsPairing(false); }
  };
  const advance = async (order: KdsOrder) => {
    setIsUpdating(order.id);
    try { order.status === 'confirmed' ? await kdsApi.startPreparing(order.id) : await kdsApi.markReady(order.id); await load(); }
    catch (err) { if (err instanceof ApiError && err.status === 401) setScreen('pairing'); else { setError('The ticket could not be updated. The board shows the latest state, so it is safe to try again.'); await load(); } }
    finally { setIsUpdating(null); }
  };
  const lastSyncLabel = lastSync ? `${Math.max(0, Math.floor((Date.now() - lastSync.getTime()) / 1000))} s ago` : 'not yet';
  // A signed-in owner who opens /kds on their own device gets a 401 from the kitchen-display session: the display has its
  // own pairing code and does not use the owner's login. Say so instead of leaving only a console error.
  const ownerSignedIn = typeof window !== 'undefined' && typeof window.localStorage?.getItem === 'function' && Boolean(window.localStorage.getItem('orderpilot_session_active'));
  const toggleSound = () => {
    const next = !soundEnabled;
    setSoundEnabled(next);
    if (typeof window.localStorage?.setItem === 'function') window.localStorage.setItem('orderpilot_kds_sound', next ? 'on' : 'off');
  };

  if (screen === 'loading') {
    return (
      <main className="grid min-h-screen place-items-center bg-counter p-6 text-ink">
        <p role="status" className="flex items-center gap-2 text-lg text-ink-muted"><Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />Opening the kitchen display…</p>
      </main>
    );
  }

  if (screen === 'pairing') {
    return (
      <main className="grid min-h-screen place-items-center bg-counter p-6 text-ink">
        <form onSubmit={submitPairing} className="w-full max-w-md rounded-xl border border-line bg-paper p-6 sm:p-8" aria-labelledby="kds-pair-title">
          <img src="/brand/logo.png" alt="OrderPilot" className="h-9 w-auto object-contain" />
          <h1 id="kds-pair-title" className="mt-6 text-2xl font-semibold">Connect this kitchen display</h1>
          <p className="mt-1.5 text-base text-ink-muted">Enter the pairing code shown in Settings, Kitchen displays, on the owner&apos;s dashboard.</p>
          {ownerSignedIn && (
            <p className="mt-4 rounded-lg border border-line bg-counter p-3 text-sm text-ink" data-testid="kds-owner-note">
              You are logged in as the restaurant owner on this device. A kitchen display does not use your login: it has its own pairing code, so this screen asks for one.
            </p>
          )}
          <label htmlFor="kds-pairing-code" className="mt-6 block text-sm font-medium">Pairing code</label>
          <input
            id="kds-pairing-code"
            value={pairingCode}
            onChange={(e) => setPairingCode(e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))}
            maxLength={8}
            autoComplete="one-time-code"
            aria-describedby={error ? 'kds-pair-error' : undefined}
            aria-invalid={error ? true : undefined}
            className="mt-1.5 h-14 w-full rounded-lg border border-line-strong bg-paper px-4 text-center text-2xl font-semibold tracking-[0.3em] text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25"
          />
          {error && <p id="kds-pair-error" className="mt-2 text-sm text-danger">{error}</p>}
          <Button className="mt-6 h-12 w-full text-base sm:h-12" disabled={isPairing || pairingCode.length < 6}>{isPairing ? 'Connecting…' : 'Connect display'}</Button>
        </form>
      </main>
    );
  }

  if (screen === 'error') {
    return (
      <main className="grid min-h-screen place-items-center bg-counter p-6 text-center text-ink">
        <div className="max-w-md">
          <h1 className="text-2xl font-semibold">The kitchen display is offline</h1>
          <p role="alert" className="mt-2 text-base text-ink-muted">{error}</p>
          <Button className="mt-5 h-12 px-6 text-base sm:h-12" onClick={load}>Try again</Button>
        </div>
      </main>
    );
  }

  const iconButton = 'inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-line bg-paper text-ink hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent';

  return (
    <main className="min-h-screen bg-counter p-3 text-ink sm:p-5">
      <header className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-paper px-4 py-3">
        <div className="min-w-0">
          <h1 className="text-xl font-semibold">{session?.business.name}</h1>
          <p className="text-base text-ink-muted">{session?.station.name}</p>
        </div>
        <div className="flex items-center gap-2">
          <p className={`mr-1 text-sm ${error ? 'text-warning' : 'text-ink-muted'}`} role="status">
            {error ? 'Reconnecting' : 'Connected'} · updated {lastSyncLabel}
          </p>
          <button type="button" className={iconButton} aria-label={soundEnabled ? 'Turn new-ticket sound off' : 'Turn new-ticket sound on'} aria-pressed={soundEnabled} onClick={toggleSound}>
            {soundEnabled ? <Volume2 className="h-5 w-5" aria-hidden="true" /> : <VolumeX className="h-5 w-5" aria-hidden="true" />}
          </button>
          <button type="button" className={iconButton} aria-label="Enter full screen" onClick={() => document.documentElement.requestFullscreen?.()}>
            <Maximize className="h-5 w-5" aria-hidden="true" />
          </button>
          <button type="button" className={iconButton} aria-label="Refresh tickets" onClick={load}>
            <RefreshCw className="h-5 w-5" aria-hidden="true" />
          </button>
        </div>
      </header>
      {error && <p role="alert" className="mb-4 rounded-lg border border-warning/40 bg-warning-soft p-3 text-base text-ink">{error}</p>}
      <section className="grid grid-cols-1 gap-4 md:grid-cols-3" aria-label="Kitchen tickets">
        {lanes.map((lane) => {
          const laneOrders = orders.filter((o) => o.status === lane.status);
          return (
            <div key={lane.status} className="rounded-xl border border-line bg-paper/60 p-3" aria-label={`${lane.title}, ${laneOrders.length} ticket${laneOrders.length === 1 ? '' : 's'}`} role="region">
              <h2 className="mb-3 flex items-baseline justify-between border-b border-line px-1 pb-2 text-xl font-semibold">
                <span>{lane.title}</span>
                <span className="tabular-nums text-ink-muted">{laneOrders.length}</span>
              </h2>
              <div className="space-y-3">
                {laneOrders.length === 0 && <p className="px-1 py-6 text-center text-base text-ink-muted">{lane.empty}</p>}
                {laneOrders.map((order) => <KdsCard key={order.id} order={order} pending={isUpdating === order.id} onAdvance={advance} isNew={newTicketIds.has(order.id)} />)}
              </div>
            </div>
          );
        })}
      </section>
    </main>
  );
}

const SOURCE_LABEL: Record<string, string> = { qr_menu: 'QR menu', web: 'Web menu', whatsapp: 'WhatsApp', manual: 'Manual' };

function KdsCard({ order, pending, onAdvance, isNew }: { order: KdsOrder; pending: boolean; onAdvance: (order: KdsOrder) => void; isNew: boolean }) {
  const minutes = ticketAgeMinutes(order.placedAt || order.createdAt);
  const tone = ticketAgeTone(minutes, order.status);
  const next = ticketNextAction(order.status);
  const readyLabel = order.fulfillmentType === 'dine_in' ? 'Waiting for service' : order.fulfillmentType === 'pickup' ? 'Waiting for pickup' : 'Waiting for dispatch';
  return (
    <article className={`rounded-xl border-y border-r border-l-4 bg-paper p-4 ${AGE_TONE_EDGE[tone]} ${isNew ? 'border-y-accent border-r-accent ring-2 ring-accent' : 'border-y-line border-r-line'}`} aria-label={`Ticket ${order.orderNumber}`}>
      <header className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="text-2xl font-semibold tabular-nums">{order.orderNumber}</p>
          <p className="text-lg font-medium">{fulfillmentLabel(order.fulfillmentType, order.tableNumber)}</p>
          <p className="text-sm text-ink-muted">{SOURCE_LABEL[order.source] ?? 'Manual'}{isNew ? ' · New' : ''}</p>
        </div>
        <p className={`shrink-0 text-right text-lg font-semibold tabular-nums ${AGE_TONE_TEXT[tone]}`}>
          {ticketAgeLabel(minutes)}
          {AGE_TONE_WORD[tone] && <span className="block text-sm">{AGE_TONE_WORD[tone]}</span>}
        </p>
      </header>
      <ul className="mt-3 divide-y divide-line border-y border-line">
        {order.items.map((item) => (
          <li key={item.id} className="py-2 text-lg">
            <span className="inline-block min-w-[2.25rem] font-semibold tabular-nums">{item.quantity}×</span>
            {item.name}
            {item.variant ? ` · ${item.variant}` : ''}
            {item.addOns?.length ? <p className="pl-9 text-base text-ink-muted">+ {item.addOns.map((a) => typeof a === 'string' ? a : a.name).filter(Boolean).join(', ')}</p> : null}
            {item.dealComponents?.length ? <p className="pl-9 text-base text-ink-muted">Includes: {item.dealComponents.map((component) => `${component.quantity || 1}× ${component.name || 'Item'}`).join(', ')}</p> : null}
            {item.specialInstructions && <p className="ml-9 mt-1 rounded-lg border border-warning/40 bg-warning-soft px-2.5 py-1.5 text-base font-semibold">{item.specialInstructions}</p>}
          </li>
        ))}
      </ul>
      {order.orderNote && <p className="mt-3 rounded-lg border border-warning/40 bg-warning-soft px-3 py-2 text-base font-semibold">{order.orderNote}</p>}
      {order.status === 'ready' || !next
        ? <p className="mt-4 text-base font-medium text-success">{readyLabel}</p>
        : <Button className="mt-4 h-12 w-full text-base sm:h-12" disabled={pending} onClick={() => onAdvance(order)}>{pending ? 'Updating…' : next.label}</Button>}
    </article>
  );
}
