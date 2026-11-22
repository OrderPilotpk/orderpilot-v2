import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Loader2, X } from 'lucide-react';
import { superAdminApi } from '../../../api/superadmin.api';
import { Input } from '../../../components/ui/input';

/** Payment methods a wallet top-up can use (the platform default list; the server accepts any string and filters exactly). */
export const TOPUP_METHODS = ['bank_transfer', 'jazzcash', 'easypaisa'] as const;

/**
 * Restaurant filter for the top-up queue. It searches by name through the existing SuperAdmin business search, which returns one
 * bounded page (20), so no unbounded restaurant list is ever loaded. Choosing a restaurant sets the `business_id` filter exactly.
 */
export function TopUpRestaurantPicker({ selectedId, selectedName, onPick }: { selectedId?: string; selectedName?: string; onPick: (id: string | undefined) => void }) {
  const [text, setText] = useState('');
  const [debounced, setDebounced] = useState('');
  const [pickedName, setPickedName] = useState<string | undefined>();
  useEffect(() => {
    const timer = setTimeout(() => setDebounced(text.trim()), 300);
    return () => clearTimeout(timer);
  }, [text]);
  const enabled = debounced.length >= 2;
  const q = useQuery({ queryKey: ['topup-restaurant-lookup', debounced], queryFn: () => superAdminApi.getBusinesses({ search: debounced }), enabled, staleTime: 30_000 });

  if (selectedId) {
    return (
      <div className="flex items-center gap-1 rounded-xl border bg-slate-50 px-3 py-1.5 text-sm" data-testid="topups-picked-restaurant">
        <span className="max-w-48 truncate" title={selectedId}>{selectedName ?? pickedName ?? 'Selected restaurant'}</span>
        <button type="button" aria-label="Clear restaurant filter" onClick={() => onPick(undefined)} className="rounded p-0.5 text-slate-500 hover:bg-slate-200"><X className="h-3.5 w-3.5" /></button>
      </div>
    );
  }
  const results = q.data?.data ?? [];
  return (
    <div className="relative min-w-44">
      <Input aria-label="Filter by restaurant" value={text} onChange={(event) => setText(event.target.value)} placeholder="Restaurant…" autoComplete="off" />
      {enabled && (
        <ul className="absolute z-20 mt-1 max-h-60 w-64 max-w-[85vw] overflow-auto rounded-xl border bg-white p-1 text-sm shadow-lg" role="listbox" aria-label="Matching restaurants" data-testid="topups-restaurant-results">
          {q.isLoading || debounced !== text.trim() ? <li className="flex items-center gap-2 p-2 text-slate-500"><Loader2 className="h-4 w-4 animate-spin" /> Searching…</li>
            : q.isError ? <li className="p-2 text-rose-700">Restaurants could not be searched.</li>
              : results.length === 0 ? <li className="p-2 text-slate-500">No restaurant matches.</li>
                : results.map((b) => (
                  <li key={b.id} role="option" aria-selected={false}>
                    <button type="button" className="w-full rounded-lg px-2 py-1.5 text-left hover:bg-slate-100" onClick={() => { setPickedName(b.name); onPick(b.id); setText(''); setDebounced(''); }}>{b.name}</button>
                  </li>
                ))}
        </ul>
      )}
    </div>
  );
}
