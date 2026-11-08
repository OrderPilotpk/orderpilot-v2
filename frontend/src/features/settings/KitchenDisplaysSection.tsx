import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { kitchenStationsApi } from '../../api/kitchenStations.api';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { timeAgo } from '../../lib/utils';
import { toast } from 'sonner';

type PairingCode = { stationId: string; name: string; code: string; expires?: string | null };

function expiryLabel(value: string): string {
  const minutes = Math.max(0, Math.ceil((new Date(value).getTime() - Date.now()) / 60000));
  return minutes <= 1 ? 'in less than a minute' : `in ${minutes} minutes`;
}

export function KitchenDisplaysSection() {
  const queryClient = useQueryClient();
  const stations = useQuery({
    queryKey: ['kitchen-stations'],
    queryFn: kitchenStationsApi.list,
    // The display is paired on the kitchen's own device, so this screen cannot see it happen. Look often while a code
    // is waiting to be used, and again whenever the owner comes back to this tab.
    refetchInterval: (query) => (query.state.data?.some((station) => station.pairingExpiresAt && !station.revokedAt) ? 3000 : 20000),
    refetchOnWindowFocus: true,
  });
  const [createOpen, setCreateOpen] = useState(false);
  const [name, setName] = useState('');
  const [pairingCode, setPairingCode] = useState<PairingCode | null>(null);
  const [revokeId, setRevokeId] = useState<string | null>(null);
  const [pairingId, setPairingId] = useState<string | null>(null);
  const [pairErrorId, setPairErrorId] = useState<string | null>(null);
  const [clipboardError, setClipboardError] = useState('');
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['kitchen-stations'] });

  const create = useMutation({
    mutationFn: () => kitchenStationsApi.create(name.trim()),
    onSuccess: () => { setName(''); setCreateOpen(false); refresh(); toast.success('Kitchen display added'); },
  });
  const pair = useMutation({
    mutationFn: kitchenStationsApi.pair,
    onSuccess: ({ station, pairingCode: code }) => {
      setPairingCode({ stationId: station.id, name: station.name, code, expires: station.pairingExpiresAt });
      setPairingId(null);
      setPairErrorId(null);
      refresh();
    },
    onError: (_error, id) => { setPairErrorId(id); setPairingId(null); },
  });
  const revoke = useMutation({
    mutationFn: kitchenStationsApi.revoke,
    onSuccess: () => { setRevokeId(null); setPairingCode(null); refresh(); toast.success('Kitchen display revoked'); },
  });

  const closeCreate = () => { setCreateOpen(false); setName(''); create.reset(); };
  const closePairing = () => { setPairingCode(null); setClipboardError(''); pair.reset(); };
  const generateCode = (id: string) => { setPairErrorId(null); setPairingId(id); pair.mutate(id); };
  const copyCode = async () => {
    if (!pairingCode) return;
    try { await navigator.clipboard.writeText(pairingCode.code); setClipboardError(''); toast.success('Pairing code copied'); }
    catch { setClipboardError('Could not copy the code. Please copy it manually.'); }
  };
  const revokeStation = stations.data?.find((station) => station.id === revokeId);

  // When the kitchen device uses the code, close the code window and say so (instead of showing a used code).
  const sawCodeActive = useRef(false);
  const shownCodeId = pairingCode?.stationId ?? null;
  useEffect(() => { sawCodeActive.current = false; }, [shownCodeId, pairingCode?.code]);
  useEffect(() => {
    if (!pairingCode) return;
    const station = stations.data?.find((candidate) => candidate.id === pairingCode.stationId);
    if (!station) return;
    const sameCode = Boolean(station.pairingExpiresAt && pairingCode.expires && new Date(station.pairingExpiresAt).getTime() === new Date(pairingCode.expires).getTime());
    // Only a list that has shown this code as waiting can later show it as used (an older answer must not close it).
    if (sameCode) { sawCodeActive.current = true; return; }
    if (sawCodeActive.current && !station.pairingExpiresAt && station.pairedAt && !station.revokedAt) {
      setPairingCode(null);
      setClipboardError('');
      toast.success(`"${station.name}" is now paired`);
    }
  }, [stations.data, pairingCode]);

  if (stations.isLoading) return <div className="rounded-2xl border border-slate-200 bg-white p-6 text-sm text-slate-500">Loading kitchen displays…</div>;
  if (stations.isError) return <div className="rounded-2xl border border-rose-200 bg-rose-50 p-5"><p className="text-sm text-rose-700">Kitchen displays could not be loaded.</p><Button className="mt-3" variant="outline" onClick={() => stations.refetch()}>Retry</Button></div>;

  return <div className="space-y-4">
    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"><div><h2 className="text-lg font-bold">Kitchen Displays</h2><p className="text-sm text-slate-500">Connect a dedicated kitchen screen so staff can prepare orders without access to the full dashboard.</p></div><Button className="shrink-0" onClick={() => setCreateOpen(true)}>+ Add Kitchen Display</Button></div>
    {!stations.data?.length && <div className="rounded-2xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">No kitchen displays added yet.</div>}
    {stations.data?.map((station) => <div key={station.id} className="rounded-xl border p-4">
      <b className="block break-words">{station.name}</b>
      <p className="text-sm">{station.revokedAt ? 'Revoked' : station.pairingExpiresAt ? 'Pairing code active' : station.pairedAt ? 'Paired' : 'Not paired'}{station.lastSeenAt ? ` · Last active ${timeAgo(station.lastSeenAt)}` : ''}</p>
      <div className="mt-3 flex flex-wrap gap-2"><Button disabled={pair.isPending} onClick={() => generateCode(station.id)}>{pair.isPending && pairingId === station.id ? 'Generating…' : station.revokedAt ? 'Re-pair Display' : station.pairedAt ? 'Generate New Code' : 'Pair Display'}</Button>{!station.revokedAt && station.pairedAt && <Button variant="outline" onClick={() => setRevokeId(station.id)}>Revoke</Button>}</div>
      {pair.isError && pairErrorId === station.id && <p className="mt-2 text-sm text-rose-600">Could not generate a pairing code. Please try again.</p>}
    </div>)}

    <Dialog open={createOpen} onOpenChange={(open) => open ? setCreateOpen(true) : closeCreate()}><DialogContent className="max-w-md"><DialogHeader><DialogTitle>Add Kitchen Display</DialogTitle><DialogDescription>Name the screen staff will recognize.</DialogDescription></DialogHeader><label className="text-sm font-medium">Display name<Input className="mt-2" value={name} maxLength={120} onChange={(event) => setName(event.target.value)} /></label>{create.isError && <p className="text-sm text-rose-600">The display could not be created. Check the name and try again.</p>}<DialogFooter><Button variant="outline" onClick={closeCreate}>Cancel</Button><Button disabled={!name.trim() || create.isPending} onClick={() => create.mutate()}>{create.isPending ? 'Creating…' : 'Create Display'}</Button></DialogFooter></DialogContent></Dialog>

    <Dialog open={Boolean(pairingCode)} onOpenChange={(open) => !open && closePairing()}><DialogContent className="max-w-md"><DialogHeader><DialogTitle className="break-words">Connect &quot;{pairingCode?.name}&quot;</DialogTitle><DialogDescription>Open on kitchen device:</DialogDescription></DialogHeader><p className="break-all rounded-lg bg-slate-50 p-3 text-sm">{window.location.origin}/kds</p><div className="min-w-0 text-center"><p className="text-xs font-semibold uppercase text-slate-500">Pairing Code</p><strong className="mt-2 block break-all text-2xl tracking-[0.15em] sm:text-3xl sm:tracking-[0.2em]">{pairingCode?.code}</strong>{pairingCode?.expires && <p className="mt-2 text-xs text-slate-500">Expires {expiryLabel(pairingCode.expires)}</p>}</div>{clipboardError && <p className="text-sm text-rose-600">{clipboardError}</p>}<DialogFooter><Button variant="outline" onClick={copyCode}>Copy Code</Button><Button onClick={closePairing}>Done</Button></DialogFooter></DialogContent></Dialog>

    <Dialog open={Boolean(revokeId)} onOpenChange={(open) => !open && setRevokeId(null)}><DialogContent className="max-w-md"><DialogHeader><DialogTitle className="break-words">Revoke &quot;{revokeStation?.name}&quot;?</DialogTitle><DialogDescription>Revoking this display immediately removes its Kitchen access. It must be paired again before reuse.</DialogDescription></DialogHeader>{revoke.isError && <p className="text-sm text-rose-600">The display could not be revoked. Please try again.</p>}<DialogFooter><Button variant="outline" disabled={revoke.isPending} onClick={() => setRevokeId(null)}>Cancel</Button><Button variant="destructive" disabled={revoke.isPending} onClick={() => revokeId && revoke.mutate(revokeId)}>{revoke.isPending ? 'Revoking…' : 'Revoke Display'}</Button></DialogFooter></DialogContent></Dialog>
  </div>;
}
