import { useEffect, useRef, useState } from 'react';
import { ChefHat, Maximize, RefreshCw, Volume2, VolumeX } from 'lucide-react';
import { ApiError } from '../../api/http';
import { kdsApi, type KdsOrder, type KdsSession } from '../../api/kds.api';
import { Button } from '../../components/ui/button';
import { timeAgo } from '../../lib/utils';

type Screen = 'loading' | 'pairing' | 'error' | 'board';

const lanes = [
  { status: 'confirmed', title: 'TO PREPARE' },
  { status: 'preparing', title: 'PREPARING' },
  { status: 'ready', title: 'READY' },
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
      setError('Kitchen display is unavailable. Check the connection and retry.');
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
    catch { setError('Unable to pair this kitchen display. Check the code and try again.'); }
    finally { setIsPairing(false); }
  };
  const advance = async (order: KdsOrder) => {
    setIsUpdating(order.id);
    try { order.status === 'confirmed' ? await kdsApi.startPreparing(order.id) : await kdsApi.markReady(order.id); await load(); }
    catch (err) { if (err instanceof ApiError && err.status === 401) setScreen('pairing'); else { setError('Could not update ticket. Retrying from the latest kitchen state is safe.'); await load(); } }
    finally { setIsUpdating(null); }
  };
  const lastSyncLabel = lastSync ? `${Math.max(0, Math.floor((Date.now() - lastSync.getTime()) / 1000))}s ago` : '—';

  if (screen === 'loading') return <div className="min-h-screen bg-slate-950 text-white grid place-items-center">Loading kitchen display…</div>;
  if (screen === 'pairing') return <main className="min-h-screen grid place-items-center bg-slate-950 p-6"><form onSubmit={submitPairing} className="w-full max-w-md rounded-3xl bg-white p-8 shadow-2xl"><ChefHat className="h-10 w-10 text-[#16A34A]" /><h1 className="mt-5 text-2xl font-bold">OrderPilot Kitchen</h1><p className="mt-2 text-slate-500">Connect this Kitchen Display</p><label className="mt-8 block text-sm font-semibold">Pairing Code<input value={pairingCode} onChange={(e) => setPairingCode(e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))} maxLength={8} autoComplete="one-time-code" className="mt-2 h-14 w-full rounded-xl border px-4 text-center text-2xl font-bold tracking-[0.35em]" /></label>{error && <p className="mt-3 text-sm text-rose-600">{error}</p>}<Button className="mt-6 h-12 w-full" disabled={isPairing || pairingCode.length < 6}>{isPairing ? 'Connecting…' : 'Connect Display'}</Button></form></main>;
  if (screen === 'error') return <main className="min-h-screen grid place-items-center bg-slate-950 p-6 text-center text-white"><div><p>{error}</p><Button className="mt-4" onClick={load}>Retry</Button></div></main>;
  return <main className="min-h-screen bg-slate-950 p-4 text-slate-900 sm:p-6"><header className="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white px-5 py-4"><div><h1 className="text-xl font-bold">OrderPilot Kitchen</h1><p className="text-sm text-slate-500">{session?.business.name} · {session?.station.name}</p></div><div className="flex items-center gap-3 text-sm text-slate-600"><span>{error ? 'Reconnecting' : 'Connected'} · Last sync {lastSyncLabel}</span><button aria-label="Toggle sound" onClick={() => { const next = !soundEnabled; setSoundEnabled(next); if (typeof window.localStorage?.setItem === 'function') window.localStorage.setItem('orderpilot_kds_sound', next ? 'on' : 'off'); }}>{soundEnabled ? <Volume2 className="h-5 w-5" /> : <VolumeX className="h-5 w-5" />}</button><button aria-label="Enter fullscreen" onClick={() => document.documentElement.requestFullscreen?.()}><Maximize className="h-5 w-5" /></button><button aria-label="Refresh tickets" onClick={load}><RefreshCw className="h-5 w-5" /></button></div></header>{error && <p className="mb-4 rounded-xl bg-amber-100 p-3 text-sm text-amber-900">{error}</p>}<section className="flex gap-4 overflow-x-auto pb-4">{lanes.map((lane) => <div key={lane.status} className="min-w-[290px] flex-1 rounded-2xl bg-slate-100 p-3"><h2 className="mb-3 text-sm font-bold tracking-wide">{lane.title} <span className="rounded-full bg-white px-2 py-1">{orders.filter((o) => o.status === lane.status).length}</span></h2><div className="space-y-3">{orders.filter((o) => o.status === lane.status).map((order) => <KdsCard key={order.id} order={order} pending={isUpdating === order.id} onAdvance={advance} isNew={newTicketIds.has(order.id)} />)}</div></div>)}</section></main>;
}

function KdsCard({ order, pending, onAdvance, isNew }: { order: KdsOrder; pending: boolean; onAdvance: (order: KdsOrder) => void; isNew: boolean }) {
  const fulfillment = order.fulfillmentType === 'dine_in' ? `Dine-In · Table ${order.tableNumber || '—'}` : order.fulfillmentType === 'pickup' ? 'Pickup' : 'Delivery';
  const readyLabel = order.fulfillmentType === 'dine_in' ? 'Waiting for service' : order.fulfillmentType === 'pickup' ? 'Waiting for pickup' : 'Waiting for dispatch';
  return <article className={`rounded-xl bg-white p-4 shadow-sm ${isNew ? 'ring-2 ring-emerald-500' : ''}`}><div className="flex justify-between gap-3"><strong className="text-lg">{order.orderNumber}</strong><span className="text-xs text-slate-500">{timeAgo(order.placedAt || order.createdAt)}</span></div><p className="mt-1 font-semibold text-emerald-700">{fulfillment}</p><span className="mt-2 inline-block rounded bg-slate-100 px-2 py-1 text-xs">{order.source === 'qr_menu' ? 'QR Menu' : order.source === 'web' ? 'Web Storefront' : order.source === 'whatsapp' ? 'WhatsApp' : 'Manual'}</span><ul className="mt-3 space-y-2 text-sm">{order.items.map((item) => <li key={item.id}><b>{item.quantity}×</b> {item.name}{item.variant ? ` · ${item.variant}` : ''}{item.addOns?.length ? ` + ${item.addOns.map((a) => typeof a === 'string' ? a : a.name).filter(Boolean).join(', ')}` : ''}{item.dealComponents?.length ? <p className="mt-1 text-xs text-slate-600">Includes: {item.dealComponents.map((component) => `${component.quantity || 1}× ${component.name || 'Item'}`).join(', ')}</p> : null}{item.specialInstructions && <p className="mt-1 rounded bg-amber-100 p-2 text-xs font-semibold">{item.specialInstructions}</p>}</li>)}</ul>{order.orderNote && <p className="mt-3 rounded bg-amber-100 p-2 text-sm font-semibold">{order.orderNote}</p>}{order.status === 'ready' ? <p className="mt-4 text-sm font-semibold text-slate-600">{readyLabel}</p> : <Button className="mt-4 w-full" disabled={pending} onClick={() => onAdvance(order)}>{pending ? 'Updating…' : order.status === 'confirmed' ? 'Start Preparing' : 'Mark Ready'}</Button>}</article>;
}
