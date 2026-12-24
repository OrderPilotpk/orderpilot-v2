import { Fragment, useEffect, useMemo, useRef, useState, type ChangeEvent, type DragEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertCircle, Check, CheckCircle2, ChevronDown, ImagePlus, Loader2, Lock, Trash2, X } from 'lucide-react';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Switch } from '../../components/ui/switch';
import { ModuleLockNotice } from '../../components/shared/ModuleLockNotice';
import { useFeatureAvailable } from '../../hooks/useFeatureLock';
import { useCatalog } from '../../hooks/useCatalog';
import { catalogApi } from '../../api/catalog.api';
import { menuImageImportApi, isImportRunning, type MenuImageImportItem, type MenuImageImportRun } from '../../api/menuImageImport.api';
import { selectCurrentAccess, useWorkspaceStore } from '../../store/workspace.store';
import { isMonthlyAccess } from '../../lib/monthlyShell';
import { cn, formatPKR } from '../../lib/utils';
import { ACCEPTED_TYPES, downscaleImage } from './imageImport/downscaleImage';
import { blocksAdding, idempotencyKeyFor, newReviewSession, rowIssues, toBulkItems, toReviewRows, type ReviewDetails, type ReviewRow } from './imageImport/reviewRows';
import { DetailsEditor } from './imageImport/DetailsEditor';

const MAX_IMAGES = 5;
const POLL_MS = 1000;

interface Picked {
  id: string;
  file: File;
  url: string;
}

type Step = 'pick' | 'reading' | 'review' | 'done';

export function usePrefersReducedMotion(): boolean {
  const query = '(prefers-reduced-motion: reduce)';
  const [reduced, setReduced] = useState(() => typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia(query).matches);
  useEffect(() => {
    if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return;
    const mq = window.matchMedia(query);
    const onChange = () => setReduced(mq.matches);
    mq.addEventListener?.('change', onChange);
    return () => mq.removeEventListener?.('change', onChange);
  }, []);
  return reduced;
}

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

export function liveLine(run: MenuImageImportRun | undefined, uploading: boolean): string {
  if (uploading || !run) return 'Uploading your photos…';
  if (run.status === 'queued') return 'Getting ready to read your menu…';
  if (run.status === 'reading') {
    return run.items_count > 0
      ? `Reading your menu… found ${plural(run.categories_count, 'category', 'categories')}, ${plural(run.items_count, 'item', 'items')}`
      : 'Reading your menu…';
  }
  if (run.status === 'done' || run.status === 'enriching') return `Found ${plural(run.items_count, 'item', 'items')} in ${plural(run.categories_count, 'category', 'categories')}`;
  return run.message || "We couldn't read this menu.";
}

/** The second stage: real progress from the run (items with details so far, of those sent to the AI). */
export function enrichLine(run: MenuImageImportRun | undefined): string | null {
  if (!run || run.status !== 'enriching') return null;
  const total = run.enrich_total ?? 0;
  return total > 0 ? `Adding details for the assistant… ${Math.min(run.enriched_count ?? 0, total)} of ${total}` : 'Adding details for the assistant…';
}

function groupByCategory(items: MenuImageImportItem[]): Array<[string, MenuImageImportItem[]]> {
  const groups = new Map<string, MenuImageImportItem[]>();
  for (const item of items) {
    const list = groups.get(item.category) ?? [];
    list.push(item);
    groups.set(item.category, list);
  }
  return Array.from(groups.entries());
}

const newUrl = (file: File) => (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function' ? URL.createObjectURL(file) : '');
const dropUrl = (url: string) => {
  if (url && typeof URL.revokeObjectURL === 'function') URL.revokeObjectURL(url);
};

export function MenuImageImportDialog({ isOpen, onClose }: { isOpen: boolean; onClose: () => void }) {
  const available = useFeatureAvailable('menu_image_import');
  const monthly = isMonthlyAccess(useWorkspaceStore(selectCurrentAccess));
  const { items: catalogItems } = useCatalog();
  const queryClient = useQueryClient();
  const reducedMotion = usePrefersReducedMotion();
  const fileInput = useRef<HTMLInputElement | null>(null);

  const [step, setStep] = useState<Step>('pick');
  const [picked, setPicked] = useState<Picked[]>([]);
  const [preparing, setPreparing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [importId, setImportId] = useState<string | null>(null);
  // One id per run of the dialog, so a new session never replays an earlier one's add (see idempotencyKeyFor).
  const [reviewSession, setReviewSession] = useState(newReviewSession);
  const [firstRun, setFirstRun] = useState<MenuImageImportRun | undefined>(undefined);
  const [uploading, setUploading] = useState(false);
  const [rows, setRows] = useState<ReviewRow[]>([]);
  const [adding, setAdding] = useState(false);
  const [result, setResult] = useState<{ added: number; skipped: number } | null>(null);
  const [includeAi, setIncludeAi] = useState(true);
  const [expanded, setExpanded] = useState<Set<string>>(() => new Set());

  const pickedRef = useRef(picked);
  pickedRef.current = picked;
  useEffect(() => () => pickedRef.current.forEach((p) => dropUrl(p.url)), []);

  // Real progress: the run is polled while the server reports it running, and never once it is done, failed or the dialog closed.
  const runQuery = useQuery({
    queryKey: ['menu-image-import', importId],
    queryFn: () => menuImageImportApi.get(importId as string),
    enabled: isOpen && step === 'reading' && importId !== null && isImportRunning(firstRun?.status),
    initialData: firstRun,
    refetchInterval: (query) => (isImportRunning(query.state.data?.status) ? POLL_MS : false),
    refetchIntervalInBackground: true,
    gcTime: 0,
    retry: 2,
  });
  const run = runQuery.data ?? firstRun;

  useEffect(() => {
    if (step === 'reading' && run?.status === 'done') {
      setRows(toReviewRows(run.items, catalogItems || []));
      setStep('review');
    }
  }, [step, run, catalogItems]);

  const handleFiles = async (list: FileList | File[]) => {
    setError(null);
    const files = Array.from(list);
    const room = MAX_IMAGES - picked.length;
    if (room <= 0) {
      setError(`You can add up to ${MAX_IMAGES} photos.`);
      return;
    }
    if (files.length > room) setError(`Only ${MAX_IMAGES} photos can be read at a time; the first ${room} were added.`);
    setPreparing(true);
    const ready: Picked[] = [];
    for (const file of files.slice(0, room)) {
      if (!ACCEPTED_TYPES.includes(file.type)) {
        setError('Only JPG, PNG and WebP pictures can be read.');
        continue;
      }
      try {
        const small = await downscaleImage(file);
        ready.push({ id: `${file.name}-${file.size}-${Math.random().toString(36).slice(2, 8)}`, file: small, url: newUrl(small) });
      } catch (e) {
        setError(e instanceof Error ? e.message : 'This picture could not be prepared.');
      }
    }
    setPicked((prev) => [...prev, ...ready]);
    setPreparing(false);
  };

  const removePicked = (id: string) => {
    setPicked((prev) => {
      const gone = prev.find((p) => p.id === id);
      if (gone) dropUrl(gone.url);
      return prev.filter((p) => p.id !== id);
    });
  };

  const startReading = async () => {
    setError(null);
    setStep('reading');
    setUploading(true);
    try {
      const { run: started } = await menuImageImportApi.start(picked.map((p) => p.file));
      setFirstRun(started);
      setImportId(started.id);
      setReviewSession(newReviewSession());
    } catch (e) {
      setStep('pick');
      setError(e instanceof Error ? e.message : 'The photos could not be uploaded. Please try again.');
    } finally {
      setUploading(false);
    }
  };

  const updateRow = (key: string, patch: Partial<ReviewRow>) => setRows((prev) => prev.map((r) => (r.key === key ? { ...r, ...patch } : r)));
  const updateDetails = (key: string, patch: Partial<ReviewDetails>) =>
    setRows((prev) => prev.map((r) => (r.key === key && r.details ? { ...r, details: { ...r.details, ...patch } } : r)));
  const toggleExpanded = (key: string) =>
    setExpanded((prev) => {
      const next = new Set(prev);
      if (next.has(key)) next.delete(key);
      else next.add(key);
      return next;
    });
  const updateVariant = (key: string, index: number, price: string) =>
    setRows((prev) => prev.map((r) => (r.key === key ? { ...r, variants: r.variants.map((v, i) => (i === index ? { ...v, price } : v)) } : r)));

  const selected = rows.filter((r) => r.selected);
  const blocked = selected.filter(blocksAdding);
  const duplicates = rows.filter((r) => r.existingCategory !== null).length;
  const toCheck = rows.filter((r) => rowIssues(r).length > 0).length;
  const withDetails = rows.some((r) => r.details !== null);

  const addToMenu = async () => {
    if (!importId || selected.length === 0 || blocked.length > 0) return;
    setError(null);
    setAdding(true);
    try {
      const items = toBulkItems(rows, includeAi);
      const created = await catalogApi.bulkImportItems(items as any, idempotencyKeyFor(importId, items, reviewSession));
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['menu-items'] }),
        queryClient.invalidateQueries({ queryKey: ['menu-categories'] }),
      ]);
      setResult({ added: created.length, skipped: Math.max(0, items.length - created.length) });
      setStep('done');
    } catch (e) {
      setError(e instanceof Error ? e.message : 'The items could not be added. Nothing was changed; please try again.');
    } finally {
      setAdding(false);
    }
  };

  const startOver = () => {
    setStep('pick');
    setImportId(null);
    setFirstRun(undefined);
    setRows([]);
    setError(null);
    setExpanded(new Set());
    setIncludeAi(true);
  };

  const close = () => {
    picked.forEach((p) => dropUrl(p.url));
    setPicked([]);
    startOver();
    setResult(null);
    onClose();
  };

  // Polling that keeps failing (network, or the plan changed meanwhile) ends the wait with the server's message.
  const pollError = step === 'reading' && runQuery.isError ? (runQuery.error instanceof Error ? runQuery.error.message : "We couldn't check on your menu.") : null;
  const running = step === 'reading' && !pollError && (uploading || isImportRunning(run?.status));
  const enriching = running && run?.status === 'enriching';
  const scanning = running && !enriching;
  const failed = step === 'reading' && !uploading && (run?.status === 'failed' || pollError !== null);
  const grouped = useMemo(() => groupByCategory(run?.items ?? []), [run?.items]);

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && close()}>
      <DialogContent className="max-w-3xl p-5 sm:p-6 rounded-2xl" data-testid="menu-image-import">
        <DialogHeader className="pb-3 border-b border-line">
          <DialogTitle className="text-lg font-semibold text-ink">Import menu from photos</DialogTitle>
          <p className="text-sm text-ink-muted">
            {step === 'review' ? 'Check the items, fix anything that looks wrong, then add them. Nothing is saved until you do.' : 'AI reads the items and prices from your menu. You review everything before it is added.'}
          </p>
        </DialogHeader>

        {!available ? (
          <div className="space-y-3 py-2" data-testid="menu-image-import-locked">
            <ModuleLockNotice feature="menu_image_import" />
            {!monthly && (
              <p className="flex items-start gap-2 rounded-xl border border-line bg-counter p-4 text-sm text-ink">
                <Lock className="mt-0.5 h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true" />
                Menu import from image is not available for this restaurant. You can still add items one by one or import a CSV file.
              </p>
            )}
            <div className="flex justify-end">
              <Button variant="outline" onClick={close}>Close</Button>
            </div>
          </div>
        ) : (
          <>
            {error && (
              <div role="alert" className="flex items-start gap-2 rounded-xl border border-danger/30 bg-danger-soft p-3 text-sm text-danger">
                <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                <span>{error}</span>
              </div>
            )}

            {step === 'pick' && (
              <div className="space-y-4">
                <input
                  ref={fileInput}
                  type="file"
                  multiple
                  accept={ACCEPTED_TYPES.join(',')}
                  className="hidden"
                  data-testid="menu-image-input"
                  onChange={(e: ChangeEvent<HTMLInputElement>) => {
                    if (e.target.files) void handleFiles(e.target.files);
                    e.target.value = '';
                  }}
                />
                <button
                  type="button"
                  onClick={() => fileInput.current?.click()}
                  onDragOver={(e: DragEvent) => e.preventDefault()}
                  onDrop={(e: DragEvent) => {
                    e.preventDefault();
                    if (e.dataTransfer.files?.length) void handleFiles(e.dataTransfer.files);
                  }}
                  disabled={picked.length >= MAX_IMAGES || preparing}
                  className="flex w-full flex-col items-center gap-2 rounded-xl border border-dashed border-line-strong bg-counter px-4 py-8 text-center hover:bg-paper disabled:opacity-60"
                >
                  <ImagePlus className="h-6 w-6 text-ink-muted" aria-hidden="true" />
                  <span className="text-sm font-semibold text-ink">Add photos of your menu, banner or flyer</span>
                  <span className="text-xs text-ink-muted">Up to {MAX_IMAGES} photos · JPG, PNG or WebP · sharp, well lit, the whole menu in frame</span>
                </button>

                {preparing && (
                  <p className="flex items-center gap-2 text-sm text-ink-muted" role="status">
                    <Loader2 className="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" /> Preparing photos…
                  </p>
                )}

                {picked.length > 0 && (
                  <ul className="grid grid-cols-3 gap-2 sm:grid-cols-5" aria-label="Selected photos">
                    {picked.map((p, i) => (
                      <li key={p.id} className="relative overflow-hidden rounded-lg border border-line bg-counter aspect-[3/4]">
                        {p.url && <img src={p.url} alt={`Menu photo ${i + 1}`} className="h-full w-full object-cover" />}
                        <button
                          type="button"
                          onClick={() => removePicked(p.id)}
                          aria-label={`Remove photo ${i + 1}`}
                          data-compact
                          className="absolute right-1 top-1 inline-flex h-7 w-7 items-center justify-center rounded-md border border-line bg-paper text-ink-muted hover:text-ink"
                        >
                          <X className="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                      </li>
                    ))}
                  </ul>
                )}

                <p className="text-xs text-ink-muted">Photos are made smaller on your device before upload and deleted from our servers once they have been read.</p>

                <div className="flex justify-end gap-2 border-t border-line pt-3">
                  <Button variant="outline" onClick={close}>Cancel</Button>
                  <Button onClick={startReading} disabled={picked.length === 0 || preparing} data-testid="menu-image-start">
                    Read menu
                  </Button>
                </div>
              </div>
            )}

            {step === 'reading' && (
              <div className="grid gap-4 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]" data-reduced-motion={reducedMotion ? 'true' : 'false'}>
                <ul className="grid grid-cols-3 gap-2 sm:grid-cols-2 content-start" aria-label="Photos being read">
                  {picked.map((p, i) => (
                    <li key={p.id} className="relative overflow-hidden rounded-lg border border-line bg-counter aspect-[3/4]">
                      {p.url && <img src={p.url} alt={`Menu photo ${i + 1}`} className={cn('h-full w-full object-cover', running && 'opacity-90')} />}
                      {scanning && !reducedMotion && <span className="menu-import-scan" aria-hidden="true" data-testid="menu-import-scan" />}
                    </li>
                  ))}
                </ul>

                <div className="min-w-0 space-y-3">
                  <p role="status" aria-live="polite" className={cn('flex items-center gap-2 text-sm font-medium', failed ? 'text-danger' : 'text-ink')} data-testid="menu-import-live">
                    {scanning && <Loader2 className="h-4 w-4 shrink-0 animate-spin motion-reduce:animate-none text-ink-muted" aria-hidden="true" />}
                    {enriching && <Check className="h-4 w-4 shrink-0 text-accent" aria-hidden="true" />}
                    {failed && <AlertCircle className="h-4 w-4 shrink-0" aria-hidden="true" />}
                    {pollError ?? liveLine(run, uploading)}
                  </p>
                  {enriching && (
                    <p role="status" aria-live="polite" className="flex items-center gap-2 text-sm font-medium text-ink" data-testid="menu-import-enrich-live">
                      <Loader2 className="h-4 w-4 shrink-0 animate-spin motion-reduce:animate-none text-ink-muted" aria-hidden="true" />
                      {enrichLine(run)}
                    </p>
                  )}

                  {grouped.length > 0 && (
                    <div className="max-h-80 space-y-3 overflow-y-auto rounded-xl border border-line bg-paper p-3" data-testid="menu-import-found">
                      {grouped.map(([category, items]) => (
                        <section key={category} aria-label={category}>
                          <h4 className="text-xs font-semibold text-ink-muted">{category}</h4>
                          <ul className="mt-1 divide-y divide-line">
                            {items.map((item) => (
                              <li key={item.id} className={cn('flex items-baseline justify-between gap-3 py-1.5 text-sm', !reducedMotion && 'menu-import-item-in')}>
                                <span className="min-w-0 truncate text-ink">{item.name}</span>
                                {item.details && (
                                  <span className={cn('ml-auto inline-flex shrink-0 items-center gap-1 text-xs text-ink-muted', !reducedMotion && 'menu-import-item-in')} data-testid={`details-added-${item.id}`}>
                                    <Check className="h-3 w-3 text-accent" aria-hidden="true" /> Details added
                                  </span>
                                )}
                                <span className="shrink-0 tabular-nums text-ink-muted">
                                  {item.variants.length > 0 ? item.variants.map((v) => `${v.name} ${v.price}`).join(' · ') : item.price !== null ? formatPKR(item.price) : 'No price'}
                                </span>
                              </li>
                            ))}
                          </ul>
                        </section>
                      ))}
                    </div>
                  )}

                  {failed && (
                    <div className="flex gap-2">
                      <Button onClick={startOver}>Back to photos</Button>
                      <Button variant="outline" onClick={close}>Close</Button>
                    </div>
                  )}
                  {running && <p className="text-xs text-ink-muted">This usually takes a few seconds. You can close this window; nothing is added to your menu without you.</p>}
                </div>
              </div>
            )}

            {step === 'review' && (
              <div className="space-y-3">
                {[run?.message, run?.enrich_message].filter(Boolean).map((notice) => (
                  <p key={notice as string} className="flex items-start gap-2 rounded-xl border border-warning/30 bg-warning-soft p-3 text-sm text-ink" data-testid="menu-review-notice">
                    <AlertCircle className="mt-0.5 h-4 w-4 shrink-0 text-warning" aria-hidden="true" />
                    {notice}
                  </p>
                ))}
                {withDetails && (
                  <div className="flex items-center justify-between gap-3 rounded-xl border border-line bg-counter px-3 py-2">
                    <div className="min-w-0">
                      <label htmlFor="menu-import-include-ai" className="text-sm font-medium text-ink">Include AI details</label>
                      <p className="text-xs text-ink-muted">Other names, typical ingredients, spice, serving and prep time for the assistant. AI suggested, please check.</p>
                    </div>
                    <Switch id="menu-import-include-ai" checked={includeAi} onCheckedChange={setIncludeAi} data-testid="menu-import-include-ai" />
                  </div>
                )}
                <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                  <p className="text-ink-muted" data-testid="menu-review-summary">
                    {plural(rows.length, 'item', 'items')} found
                    {duplicates > 0 && ` · ${duplicates} already in your menu`}
                    {toCheck > 0 && ` · ${toCheck} to check`}
                  </p>
                  <button type="button" className="text-sm font-medium text-accent-strong hover:underline" data-compact
                    onClick={() => {
                      const all = rows.every((r) => r.selected || r.existingCategory !== null);
                      setRows((prev) => prev.map((r) => ({ ...r, selected: r.existingCategory === null && !all })));
                    }}>
                    {rows.every((r) => r.selected || r.existingCategory !== null) ? 'Untick all' : 'Tick all new'}
                  </button>
                </div>

                <div className="max-h-[52vh] overflow-y-auto rounded-xl border border-line">
                  <table className="w-full text-sm">
                    <thead className="sticky top-0 z-10 bg-counter text-left text-xs font-semibold text-ink-muted">
                      <tr>
                        <th className="w-10 px-3 py-2"><span className="sr-only">Add</span></th>
                        <th className="px-2 py-2">Item</th>
                        <th className="hidden px-2 py-2 sm:table-cell">Category</th>
                        <th className="px-2 py-2 text-right">Price</th>
                        <th className="w-10 px-2 py-2"><span className="sr-only">Remove</span></th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-line">
                      {rows.map((row) => {
                        const issues = rowIssues(row);
                        const priceProblem = issues.includes('missing_price') || issues.includes('invalid_price') || issues.includes('zero_price');
                        const flagged = issues.length > 0;
                        const open = includeAi && row.details !== null && expanded.has(row.key);
                        return (
                          <Fragment key={row.key}>
                          <tr data-testid={`review-row-${row.key}`} data-flagged={flagged ? 'true' : 'false'}
                            className={cn('align-top', flagged && 'bg-warning-soft/40', !row.selected && 'text-ink-muted')}>
                            <td className={cn('px-3 py-2.5', flagged && 'border-l-2 border-warning')}>
                              <input type="checkbox" checked={row.selected} onChange={(e) => updateRow(row.key, { selected: e.target.checked })}
                                aria-label={`Add ${row.name || 'this item'}`} className="mt-2 h-4 w-4" />
                            </td>
                            <td className="px-2 py-2 min-w-0">
                              <input value={row.name} onChange={(e) => updateRow(row.key, { name: e.target.value })} aria-label="Item name" dir="auto"
                                className="w-full rounded-md border border-line bg-paper px-2 py-1.5 text-sm text-ink focus-visible:border-accent" />
                              <input value={row.category} onChange={(e) => updateRow(row.key, { category: e.target.value })} aria-label="Category" dir="auto"
                                className="mt-1 w-full rounded-md border border-line bg-paper px-2 py-1 text-xs text-ink sm:hidden" />
                              <div className="mt-1 flex flex-wrap gap-1.5 text-xs">
                                {row.existingCategory !== null && (
                                  <span className="rounded-md border border-line bg-counter px-1.5 py-0.5 text-ink-muted">
                                    {row.existingAddon ? 'Already an add-on item (see More → Add-ons)' : 'Already in your menu'}{!row.existingAddon && row.existingCategory && row.existingCategory.toLowerCase() !== row.category.trim().toLowerCase() ? ` (${row.existingCategory})` : ''}
                                  </span>
                                )}
                                {issues.includes('low_confidence') && <span className="rounded-md border border-warning/30 bg-warning-soft px-1.5 py-0.5 text-warning">Check this</span>}
                                {issues.includes('unusual_price') && <span className="rounded-md border border-warning/30 bg-warning-soft px-1.5 py-0.5 text-warning">Unusual price</span>}
                                {row.note && <span className="text-ink-muted">{row.note}</span>}
                              </div>
                              {includeAi && row.details && (
                                <button type="button" onClick={() => toggleExpanded(row.key)} aria-expanded={open} aria-controls={`details-${row.key}`} data-compact
                                  className="mt-1 inline-flex items-center gap-1 text-xs font-medium text-accent-strong hover:underline">
                                  <ChevronDown className={cn('h-3.5 w-3.5 motion-safe:transition-transform', open && 'rotate-180')} aria-hidden="true" />
                                  Details for the assistant
                                </button>
                              )}
                            </td>
                            <td className="hidden px-2 py-2 sm:table-cell">
                              <input value={row.category} onChange={(e) => updateRow(row.key, { category: e.target.value })} aria-label="Category" dir="auto"
                                className="w-full rounded-md border border-line bg-paper px-2 py-1.5 text-sm text-ink focus-visible:border-accent" />
                            </td>
                            <td className="px-2 py-2 text-right">
                              {row.variants.length > 0 ? (
                                <div className="space-y-1">
                                  {row.variants.map((v, i) => (
                                    <label key={`${row.key}-${i}`} className="flex items-center justify-end gap-1.5 text-xs text-ink-muted">
                                      <span className="truncate">{v.name}</span>
                                      <input value={v.price} inputMode="decimal" onChange={(e) => updateVariant(row.key, i, e.target.value)} aria-label={`${v.name} price`}
                                        className={cn('w-20 rounded-md border bg-paper px-2 py-1 text-right text-sm tabular-nums text-ink', priceProblem && v.price.trim() === '' ? 'border-danger' : 'border-line')} />
                                    </label>
                                  ))}
                                </div>
                              ) : (
                                <input value={row.price} inputMode="decimal" placeholder="Price" onChange={(e) => updateRow(row.key, { price: e.target.value })} aria-label="Price"
                                  aria-invalid={priceProblem ? 'true' : undefined}
                                  className={cn('w-24 rounded-md border bg-paper px-2 py-1.5 text-right text-sm tabular-nums text-ink', priceProblem ? 'border-danger' : 'border-line')} />
                              )}
                              {priceProblem && <p className="mt-1 text-xs text-danger">{issues.includes('zero_price') ? 'Price is 0' : 'Add a price'}</p>}
                            </td>
                            <td className="px-2 py-2">
                              <button type="button" onClick={() => setRows((prev) => prev.filter((r) => r.key !== row.key))} aria-label={`Delete ${row.name || 'this item'}`}
                                data-compact className="inline-flex h-8 w-8 items-center justify-center rounded-md text-ink-muted hover:bg-counter hover:text-danger">
                                <Trash2 className="h-4 w-4" aria-hidden="true" />
                              </button>
                            </td>
                          </tr>
                          {open && (
                            <tr id={`details-${row.key}`} className={cn(!row.selected && 'text-ink-muted')}>
                              <td className="px-3 pb-3 pt-0" />
                              <td colSpan={4} className="px-2 pb-3 pt-0">
                                <DetailsEditor row={row} rows={rows} onChange={(patch) => updateDetails(row.key, patch)} />
                              </td>
                            </tr>
                          )}
                          </Fragment>
                        );
                      })}
                    </tbody>
                  </table>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3">
                  <p className="text-xs text-ink-muted" data-testid="menu-review-hint">
                    {blocked.length > 0 ? `Add a name and price to ${plural(blocked.length, 'ticked item', 'ticked items')}, or untick ${blocked.length === 1 ? 'it' : 'them'}.` : 'Items keep the category you see; new categories are created for you.'}
                  </p>
                  <div className="flex gap-2">
                    <Button variant="outline" onClick={startOver} disabled={adding}>Start over</Button>
                    <Button onClick={addToMenu} disabled={adding || selected.length === 0 || blocked.length > 0} data-testid="menu-review-add">
                      {adding && <Loader2 className="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />}
                      {adding ? 'Adding…' : `Add ${plural(selected.length, 'item', 'items')} to menu`}
                    </Button>
                  </div>
                </div>
              </div>
            )}

            {step === 'done' && result && (
              <div className="space-y-4 py-4 text-center" data-testid="menu-import-done">
                <CheckCircle2 className="mx-auto h-8 w-8 text-accent" aria-hidden="true" />
                <div>
                  <p className="text-base font-semibold text-ink">Added {plural(result.added, 'item', 'items')} to your menu</p>
                  {result.skipped > 0 && (
                    <p className="mt-1 text-sm text-ink-muted">{plural(result.skipped, 'item was', 'items were')} skipped because an item with the same name already exists.</p>
                  )}
                </div>
                <Button onClick={close} className="min-w-40">Done</Button>
              </div>
            )}
          </>
        )}
      </DialogContent>
    </Dialog>
  );
}
