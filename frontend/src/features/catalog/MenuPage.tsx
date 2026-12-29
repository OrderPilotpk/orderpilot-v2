import { useState, useEffect, useMemo, useId } from 'react';
import { toast } from 'sonner';
import * as DropdownMenu from '@radix-ui/react-dropdown-menu';
import { useCatalog } from '../../hooks/useCatalog';
import { MenuItemForm } from './MenuItemForm';
import { CSVImportDialog } from './CSVImportDialog';
import { MenuImageImportDialog } from './MenuImageImportDialog';
import { useFeatureAvailable } from '../../hooks/useFeatureLock';
import { MenuFlyerUploader } from './MenuFlyerUploader';
import { CategoryFormModal } from './CategoryFormModal';
import { AddOnsManagementModal } from './AddOnsManagementModal';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import { Switch } from '../../components/ui/switch';
import { TouchCheckbox } from '../../components/ui/touch-checkbox';
import { formatPKR, cn } from '../../lib/utils';
import { DealsManagementSection } from './DealsManagementSection';
import { Plus, Pencil, Trash2, Loader2, MoreHorizontal, AlertTriangle, FolderTree, ListPlus, Upload, FileText, UtensilsCrossed, ImagePlus, Lock } from 'lucide-react';
import { MenuItem } from '../../types';
import { ListPagination } from '../../components/shared/ListPagination';
import { ConfirmModal } from '../../components/ui/confirm-modal';
import { useInAppShell } from '../../components/layout/appShellContext';

function MenuItemThumb({ src }: { src: string }) {
  const [failed, setFailed] = useState(false);
  if (failed) {
    return (
      <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-line bg-counter text-ink-subtle sm:h-12 sm:w-12" aria-hidden="true">
        <UtensilsCrossed className="h-4 w-4 stroke-[1.75]" />
      </div>
    );
  }
  return (
    <img
      src={src}
      alt=""
      loading="lazy"
      decoding="async"
      onError={() => setFailed(true)}
      className="h-10 w-10 shrink-0 rounded-lg border border-line object-cover sm:h-12 sm:w-12"
    />
  );
}

type SortKey = 'name' | 'category' | 'price' | 'stock';
type SortDir = 'asc' | 'desc';

/** Dishes shown per page: a long menu is shown ten at a time so the page stays quick. */
export const MENU_PAGE_SIZE = 10;

/** Sort choices, in the words an owner uses. `newest` sorts by the date a dish was added, newest on top. */
const SORT_OPTIONS: Array<{ value: string; label: string; key: SortKey | null; dir: SortDir }> = [
  { value: 'newest', label: 'Newest first', key: null, dir: 'desc' },
  { value: 'name-asc', label: 'Name A to Z', key: 'name', dir: 'asc' },
  { value: 'name-desc', label: 'Name Z to A', key: 'name', dir: 'desc' },
  { value: 'category-asc', label: 'Category', key: 'category', dir: 'asc' },
  { value: 'price-asc', label: 'Price, low to high', key: 'price', dir: 'asc' },
  { value: 'price-desc', label: 'Price, high to low', key: 'price', dir: 'desc' },
  { value: 'stock-asc', label: 'Sold out first', key: 'stock', dir: 'asc' },
  { value: 'stock-desc', label: 'Available first', key: 'stock', dir: 'desc' },
];

const variantPrices = (item: MenuItem): number[] =>
  (item.aiDetails?.variants ?? [])
    .map((v: any) => Number(v.price_override ?? v.price))
    .filter((n) => Number.isFinite(n) && n > 0);

const addOnCount = (item: MenuItem): number =>
  (item.addOns ?? (item as any).add_ons ?? item.aiDetails?.addOns ?? []).length;

/** One quiet line under the dish name: what the owner needs to know at a glance, never a row of pills. */
export function itemMetaLine(item: MenuItem, showCategory: boolean): string {
  const parts: string[] = [];
  if (showCategory && item.categoryName) parts.push(item.categoryName);
  const sizes = (item.aiDetails?.variants ?? []).length;
  if (sizes > 0) parts.push(`${sizes} ${sizes === 1 ? 'size' : 'sizes'}`);
  const addOns = addOnCount(item);
  if (addOns > 0) parts.push(`${addOns} ${addOns === 1 ? 'add-on' : 'add-ons'}`);
  if (item.aiDetails?.spiceLevel && item.aiDetails.spiceLevel !== 'none') parts.push(String(item.aiDetails.spiceLevel).replace(/^\w/, (c) => c.toUpperCase()));
  if (item.aiDetails?.prepTimeMinutes) parts.push(`${item.aiDetails.prepTimeMinutes} min`);
  return parts.join(' · ');
}

/** The price shown on a row: the dish price, or "From" the cheapest size when the dish is only sold by size. */
export function itemPriceText(item: MenuItem): string {
  const base = Number(item.price);
  if (base > 0) return formatPKR(base);
  const sizes = variantPrices(item);
  if (sizes.length > 0) return `From ${formatPKR(Math.min(...sizes))}`;
  return 'No price';
}

const menuItemClass =
  'flex min-h-11 w-full cursor-pointer items-center gap-2 rounded-lg px-3 text-left text-sm text-ink outline-none hover:bg-counter focus:bg-counter sm:min-h-10';

export function MenuPage() {
  const inAppShell = useInAppShell();
  const {
    items,
    categories,
    isLoading,
    isError,
    error,
    refetch,
    toggleAvailability,
    deleteItemAsync,
    bulkDeleteItems,
    bulkDeleteCategories,
  } = useCatalog();
  const ids = useId();

  // A dish with no price (and no priced option) cannot be sold: the order would be free.
  const unpricedItems = items.filter(
    (i) => !i.is_addon && Number(i.price) <= 0 && !(i.aiDetails?.variants ?? []).some((v) => Number(v.price_override ?? v.price) > 0)
  );
  const [activeView, setActiveView] = useState<'menu' | 'deals'>('menu');
  const [dealCreateSignal, setDealCreateSignal] = useState(0);
  const [selectedCategory, setSelectedCategory] = useState<string>('cat_all');
  const [searchQuery, setSearchQuery] = useState('');
  const [showFlyerSection, setShowFlyerSection] = useState(false);

  const [formOpen, setFormOpen] = useState(false);
  const [editingItem, setEditingItem] = useState<MenuItem | null>(null);
  const [csvOpen, setCsvOpen] = useState(false);
  const [photoImportOpen, setPhotoImportOpen] = useState(false);
  const photoImportAvailable = useFeatureAvailable('menu_image_import');
  const [categoryModalOpen, setCategoryModalOpen] = useState(false);
  const [addOnsModalOpen, setAddOnsModalOpen] = useState(false);

  // Sort state. Default: newest first (null = by the date the dish was added, newest on top)
  const [sortKey, setSortKey] = useState<SortKey | null>(null);
  const [sortDir, setSortDir] = useState<SortDir>('desc');
  const sortValue = SORT_OPTIONS.find((o) => o.key === sortKey && (o.key === null || o.dir === sortDir))?.value ?? 'newest';
  const chooseSort = (value: string) => {
    const option = SORT_OPTIONS.find((o) => o.value === value) ?? SORT_OPTIONS[0];
    setSortKey(option.key);
    setSortDir(option.dir);
  };

  // Deletion and selection
  const [selectedItemIds, setSelectedItemIds] = useState<string[]>([]);
  const [hiddenItemIds, setHiddenItemIds] = useState<Set<string>>(new Set());
  const [deletingItemId, setDeletingItemId] = useState<string | null>(null);
  const [isBulkDeleting, setIsBulkDeleting] = useState(false);
  // What the warning asks about: one dish, or the selected dishes. Nothing is deleted until the owner confirms.
  const [pendingDelete, setPendingDelete] = useState<{ kind: 'one'; item: MenuItem } | { kind: 'many'; ids: string[] } | null>(null);

  const showToast = (message: string, type: 'success' | 'error' = 'success') => {
    if (type === 'success') toast.success(message);
    else toast.error(message);
  };

  const dishes = items.filter((item) => !item.is_addon && !hiddenItemIds.has(item.id));
  const realCategories = categories.filter((c) => c.id !== 'cat_all');
  const inCategory = (item: MenuItem, categoryId: string) =>
    item.categoryId === categoryId ||
    item.categoryName?.toLowerCase() === categories.find((c) => c.id === categoryId)?.name?.toLowerCase();
  const categoryCounts = useMemo(() => {
    const counts = new Map<string, number>();
    realCategories.forEach((c) => counts.set(c.id, dishes.filter((d) => inCategory(d, c.id)).length));
    return counts;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [items, categories, hiddenItemIds]);
  const soldOutCount = dishes.filter((d) => !d.isAvailable).length;
  // Categories holding no item at all (add-on items count: the server refuses to delete a category that has any).
  const emptyCategories = realCategories.filter((c) => !items.some((i) => inCategory(i, c.id)));
  const removeEmptyCategories = async () => {
    try {
      await bulkDeleteCategories(emptyCategories.map((c) => c.id));
      setSelectedCategory('cat_all');
      showToast(`Removed ${emptyCategories.length} empty ${emptyCategories.length === 1 ? 'category' : 'categories'}.`);
    } catch {
      showToast('Some categories could not be removed. Open Categories to remove them one by one.', 'error');
    }
  };

  const filteredItems = dishes.filter((item) => {
    if (selectedCategory !== 'cat_all' && !inCategory(item, selectedCategory)) return false;
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      item.name.toLowerCase().includes(q) ||
      item.description.toLowerCase().includes(q) ||
      item.aiDetails?.aliases.some((a) => a.toLowerCase().includes(q))
    );
  });

  // Sort. "Newest first" sorts by when the dish was added: the API lists dishes by position and name, not by date, so a new dish
  // used to land in the alphabet. Ties (dishes added together, as in an import) go by name, so the order never jumps.
  const byName = (a: MenuItem, b: MenuItem) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });
  const addedAt = (item: MenuItem) => {
    const t = item.created_at ? Date.parse(item.created_at) : NaN;
    return Number.isFinite(t) ? t : 0;
  };
  // The price a row shows: the dish price, or its cheapest size when it is sold by size only (so "From Rs 900" is not sorted as 0).
  const sortPrice = (item: MenuItem) => {
    const base = Number(item.price);
    if (base > 0) return base;
    const sizes = variantPrices(item);
    return sizes.length > 0 ? Math.min(...sizes) : 0;
  };
  const compare = (a: MenuItem, b: MenuItem): number => {
    const dir = sortDir === 'asc' ? 1 : -1;
    if (sortKey === null) return addedAt(b) - addedAt(a); // ties (added together, or no date) keep the API order: the sort is stable
    if (sortKey === 'name') return dir * byName(a, b);
    if (sortKey === 'category') return dir * (a.categoryName || '').localeCompare(b.categoryName || '', undefined, { sensitivity: 'base' }) || byName(a, b);
    if (sortKey === 'price') return dir * (sortPrice(a) - sortPrice(b)) || byName(a, b);
    return dir * ((a.isAvailable ? 1 : 0) - (b.isAvailable ? 1 : 0)) || byName(a, b);
  };
  const sortedItems = [...filteredItems].sort(compare);

  // Only the current page is drawn. Back to page 1 when the filter, search or sort changes; and never past the last page
  // (for example after the last dish of a page was deleted).
  const [page, setPage] = useState(1);
  const lastPage = Math.max(1, Math.ceil(sortedItems.length / MENU_PAGE_SIZE));
  const currentPage = Math.min(page, lastPage);
  const pageItems = sortedItems.slice((currentPage - 1) * MENU_PAGE_SIZE, currentPage * MENU_PAGE_SIZE);
  useEffect(() => {
    setPage(1);
  }, [selectedCategory, searchQuery, sortKey, sortDir]);

  const handleEdit = (item: MenuItem) => {
    setEditingItem(item);
    setFormOpen(true);
  };

  const handleNew = () => {
    setEditingItem(null);
    setFormOpen(true);
  };

  // Deleting asks first, then deletes at once: it used to wait ten seconds for an undo, and a page refresh in those seconds cancelled it.
  const handleDeleteSingle = (item: MenuItem) => setPendingDelete({ kind: 'one', item });

  const hide = (ids: string[]) => setHiddenItemIds((prev) => new Set([...prev, ...ids]));
  const unhide = (ids: string[]) =>
    setHiddenItemIds((prev) => {
      const next = new Set(prev);
      ids.forEach((id) => next.delete(id));
      return next;
    });

  const confirmDelete = async () => {
    if (!pendingDelete) return;
    if (pendingDelete.kind === 'one') {
      const { item } = pendingDelete;
      setDeletingItemId(item.id);
      try {
        await deleteItemAsync(item.id);
        hide([item.id]);
        setSelectedItemIds((prev) => prev.filter((id) => id !== item.id));
        showToast(`Deleted "${item.name}".`);
      } catch (err: any) {
        unhide([item.id]);
        showToast(err?.response?.data?.message || err?.message || `Failed to delete "${item.name}". Please try again.`, 'error');
      } finally {
        setDeletingItemId(null);
        setPendingDelete(null);
      }
      return;
    }
    const { ids } = pendingDelete;
    setIsBulkDeleting(true);
    try {
      await bulkDeleteItems(ids);
      hide(ids);
      setSelectedItemIds([]);
      showToast(`Deleted ${ids.length} ${ids.length === 1 ? 'item' : 'items'}.`);
    } catch (err: any) {
      showToast(err?.response?.data?.message || err?.message || 'Failed to delete the selected items.', 'error');
    } finally {
      setIsBulkDeleting(false);
      setPendingDelete(null);
    }
  };

  // Visible item IDs based on active filter
  const visibleItemIds = sortedItems.map((item) => item.id);
  const pageItemIds = pageItems.map((item) => item.id);

  // Clear selection whenever category or search filter changes
  useEffect(() => {
    setSelectedItemIds([]);
  }, [selectedCategory, searchQuery]);

  const handleBulkDelete = () => {
    const idsToDelete = selectedItemIds.filter((id) => visibleItemIds.includes(id));
    if (idsToDelete.length > 0) setPendingDelete({ kind: 'many', ids: idsToDelete });
  };

  const toggleSelectItem = (id: string) => {
    setSelectedItemIds((prev) => (prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id]));
  };

  // The checkbox selects the dishes on this page; the selection bar then offers every dish in the list (all pages).
  const allVisibleSelected = visibleItemIds.length > 0 && visibleItemIds.every((id) => selectedItemIds.includes(id));
  const allFilteredSelected = pageItemIds.length > 0 && pageItemIds.every((id) => selectedItemIds.includes(id));

  const toggleSelectAll = () => {
    if (allFilteredSelected) {
      setSelectedItemIds((prev) => prev.filter((id) => !pageItemIds.includes(id)));
    } else {
      setSelectedItemIds((prev) => Array.from(new Set([...prev, ...pageItemIds])));
    }
  };

  const selectedCategoryName = categories.find((c) => c.id === selectedCategory)?.name;
  const emptyText =
    dishes.length === 0
      ? null
      : searchQuery
        ? `No dish matches "${searchQuery}".`
        : selectedCategory !== 'cat_all'
          ? `No dishes in ${selectedCategoryName ?? 'this category'} yet.`
          : 'No dishes to show.';

  const segment =
    'flex min-h-11 items-center justify-center rounded-lg px-4 text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9';

  return (
    <div className={cn('relative', inAppShell ? 'space-y-3' : 'space-y-5')}>
      {/* Header: what this page is, one primary action, everything else in one menu */}
      <header className="flex flex-wrap items-center justify-between gap-2.5">
        {!inAppShell ? (
          <div className="min-w-0">
            <h1 className="text-2xl font-bold text-ink sm:text-3xl">Menu</h1>
            {activeView === 'menu' && !isLoading && dishes.length > 0 && (
              <p className="mt-1 text-sm text-ink-muted" data-testid="menu-summary">
                {dishes.length} {dishes.length === 1 ? 'dish' : 'dishes'} in {realCategories.length} {realCategories.length === 1 ? 'category' : 'categories'}
                {soldOutCount > 0 ? ` · ${soldOutCount} sold out` : ''}
              </p>
            )}
          </div>
        ) : (
          <div role="tablist" aria-label="Menu views" className="inline-flex gap-1 rounded-xl border border-line bg-counter p-1">
            {(['menu', 'deals'] as const).map((view) => (
              <button
                key={view}
                type="button"
                role="tab"
                aria-selected={activeView === view}
                onClick={() => setActiveView(view)}
                className={cn(segment, activeView === view ? 'bg-paper text-ink ring-1 ring-line-strong' : 'text-ink-muted hover:text-ink')}
              >
                {view === 'menu' ? 'Dishes' : 'Deals'}
              </button>
            ))}
          </div>
        )}

        <div className="flex items-center gap-2">
          <DropdownMenu.Root>
            <DropdownMenu.Trigger asChild>
              <Button variant="outline" aria-label="More menu tools" data-testid="menu-more">
                <MoreHorizontal className="h-4 w-4" aria-hidden="true" />
                <span className="hidden sm:inline">More</span>
              </Button>
            </DropdownMenu.Trigger>
            <DropdownMenu.Portal>
              <DropdownMenu.Content
                align="end"
                sideOffset={6}
                className="z-50 w-60 rounded-xl border border-line bg-paper p-1 shadow-raised"
                data-testid="menu-more-list"
              >
                <DropdownMenu.Item className={menuItemClass} onSelect={() => setCategoryModalOpen(true)}>
                  <FolderTree className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                  Categories
                </DropdownMenu.Item>
                {emptyCategories.length > 0 && (
                  <DropdownMenu.Item className={menuItemClass} onSelect={() => void removeEmptyCategories()} data-testid="menu-remove-empty-categories">
                    <Trash2 className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                    Remove {emptyCategories.length} empty {emptyCategories.length === 1 ? 'category' : 'categories'}
                  </DropdownMenu.Item>
                )}
                <DropdownMenu.Item className={menuItemClass} onSelect={() => setAddOnsModalOpen(true)}>
                  <ListPlus className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                  Add-ons
                </DropdownMenu.Item>
                <DropdownMenu.Separator className="my-1 h-px bg-line" />
                <DropdownMenu.Item className={menuItemClass} onSelect={() => setPhotoImportOpen(true)} data-testid="menu-import-photos">
                  <ImagePlus className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                  Import from photos
                  {!photoImportAvailable && <Lock className="ml-auto h-3.5 w-3.5 text-ink-muted" aria-label="Not in your plan" />}
                </DropdownMenu.Item>
                <DropdownMenu.Item className={menuItemClass} onSelect={() => setCsvOpen(true)}>
                  <Upload className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                  Import from CSV
                </DropdownMenu.Item>
                <DropdownMenu.Item className={menuItemClass} onSelect={() => setShowFlyerSection((open) => !open)}>
                  <FileText className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                  {showFlyerSection ? 'Hide menu flyer' : 'Upload a menu flyer'}
                </DropdownMenu.Item>
              </DropdownMenu.Content>
            </DropdownMenu.Portal>
          </DropdownMenu.Root>

          {activeView === 'menu' ? (
            <Button onClick={handleNew} data-testid="menu-add-item">
              <Plus className="h-4 w-4" aria-hidden="true" />
              Add item
            </Button>
          ) : inAppShell ? (
            <Button onClick={() => setDealCreateSignal((n) => n + 1)} data-testid="deal-new">
              <Plus className="h-4 w-4" aria-hidden="true" />
              New deal
            </Button>
          ) : null}
        </div>
      </header>

      {/* Standalone mode keeps Dishes / Deals below the page heading */}
      {!inAppShell && (
        <div role="tablist" aria-label="Menu views" className="inline-flex gap-1 rounded-xl border border-line bg-counter p-1">
          {(['menu', 'deals'] as const).map((view) => (
            <button
              key={view}
              type="button"
              role="tab"
              aria-selected={activeView === view}
              onClick={() => setActiveView(view)}
              className={cn(segment, activeView === view ? 'bg-paper text-ink ring-1 ring-line-strong' : 'text-ink-muted hover:text-ink')}
            >
              {view === 'menu' ? 'Dishes' : 'Deals'}
            </button>
          ))}
        </div>
      )}

      {unpricedItems.length > 0 && (
        <div role="alert" className="flex items-start gap-3 rounded-xl border border-warning/30 bg-warning-soft px-4 py-3 text-sm text-ink">
          <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-warning" aria-hidden="true" />
          <div>
            <p className="font-semibold">
              {unpricedItems.length} {unpricedItems.length === 1 ? 'item has' : 'items have'} no price
            </p>
            <p className="text-ink-muted">
              The assistant and the storefront will not sell {unpricedItems.length === 1 ? 'it' : 'them'} until a price is set: {unpricedItems.slice(0, 5).map((i) => i.name).join(', ')}
              {unpricedItems.length > 5 ? ` and ${unpricedItems.length - 5} more` : ''}.
            </p>
          </div>
        </div>
      )}

      {showFlyerSection && <MenuFlyerUploader onClose={() => setShowFlyerSection(false)} />}

      {isError && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-danger/30 bg-danger-soft px-4 py-3 text-sm text-ink" role="status">
          <p>
            The menu could not be loaded. {error instanceof Error ? error.message : 'Check your connection and try again.'}
          </p>
          <Button size="sm" variant="outline" onClick={() => refetch()}>
            Try again
          </Button>
        </div>
      )}

      {/* Only the view that is open is mounted, so a hidden editor never sits behind another one. */}
      {activeView === 'deals' ? (
        <DealsManagementSection
          onBackToMenu={() => setActiveView('menu')}
          openNewSignal={inAppShell ? dealCreateSignal : undefined}
        />
      ) : (
        <section aria-label="Dishes" className="space-y-3">
          {/* Category dropdown on left, search and sort aligned right */}
          <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
            <select
              value={selectedCategory}
              onChange={(e) => setSelectedCategory(e.target.value)}
              disabled={isLoading && categories.length === 0}
              className="control mt-0 w-full shrink-0 sm:w-44"
              aria-label="Filter category"
              data-testid="menu-category-select"
            >
              {categories.map((cat) => {
                // "All categories" counts the categories; a category counts its dishes. The dish total is under the list.
                const count = categoryCounts.get(cat.id) ?? 0;
                return (
                  <option key={cat.id} value={cat.id}>
                    {cat.id === 'cat_all' ? `All categories (${realCategories.length})` : `${cat.name} (${count})`}
                  </option>
                );
              })}
            </select>

            <div className="flex flex-col gap-2 sm:ml-auto sm:flex-row sm:items-center">
              <div className="w-full min-w-0 sm:w-64">
                <SearchInput
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  placeholder="Search items or aliases..."
                  aria-label="Search dishes"
                />
              </div>

              <label className="flex shrink-0 items-center gap-2 text-sm text-ink-muted">
                <span className="sr-only sm:not-sr-only shrink-0">Sort</span>
                <select
                  value={sortValue}
                  onChange={(e) => chooseSort(e.target.value)}
                  className="control mt-0 w-full sm:w-44"
                  aria-label="Sort dishes"
                  data-testid="menu-sort"
                >
                  {SORT_OPTIONS.map((o) => (
                    <option key={o.value} value={o.value}>{o.label}</option>
                  ))}
                </select>
              </label>
            </div>
          </div>

          {/* Selection bar: appears only when something is selected */}
          {selectedItemIds.length > 0 && (
            <div className="sticky top-2 z-20 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line-strong bg-paper px-4 py-2 shadow-raised" data-testid="menu-selection-bar">
              <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <p className="text-sm font-semibold text-ink">
                  {selectedItemIds.length} {selectedItemIds.length === 1 ? 'item' : 'items'} selected
                </p>
                {!allVisibleSelected && visibleItemIds.length > pageItemIds.length && (
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => setSelectedItemIds(visibleItemIds)}
                    disabled={isBulkDeleting}
                    data-testid="menu-select-all-pages"
                  >
                    Select all {visibleItemIds.length} {selectedCategory === 'cat_all' && !searchQuery ? 'dishes' : 'dishes in this list'}
                  </Button>
                )}
              </div>
              <div className="flex items-center gap-2">
                <Button size="sm" variant="ghost" onClick={() => setSelectedItemIds([])} disabled={isBulkDeleting}>
                  Clear selection
                </Button>
                <Button size="sm" variant="destructive" onClick={handleBulkDelete} disabled={isBulkDeleting}>
                  {isBulkDeleting ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Trash2 className="h-4 w-4" aria-hidden="true" />}
                  Delete selected ({selectedItemIds.length})
                </Button>
              </div>
            </div>
          )}

          {/* Dishes: one ruled list on every screen size (never a wide table) */}
          <div className="overflow-hidden rounded-xl border border-line bg-paper" data-testid="menu-list">
            {pageItems.length > 0 && (
              <div className="flex min-h-11 items-center gap-3 border-b border-line bg-counter px-4 text-sm text-ink-muted">
                <label className="flex min-h-11 cursor-pointer items-center gap-1">
                  <TouchCheckbox
                    checked={allFilteredSelected}
                    onChange={toggleSelectAll}
                    aria-label="Select all dishes on this page"
                  />
                  <span>Select all on this page</span>
                </label>
              </div>
            )}

            {isLoading ? (
              <ul className="divide-y divide-line" aria-busy="true" aria-label="Loading dishes">
                {Array.from({ length: 5 }).map((_, idx) => (
                  <li key={idx} className="flex items-center gap-3 px-4 py-4">
                    <div className="h-5 w-5 rounded bg-counter" />
                    <div className="flex-1 space-y-2">
                      <div className="h-4 w-40 rounded bg-counter" />
                      <div className="h-3 w-56 rounded bg-counter" />
                    </div>
                    <div className="h-4 w-16 rounded bg-counter" />
                  </li>
                ))}
              </ul>
            ) : dishes.length === 0 && !isError ? (
              <div className="flex flex-col items-start gap-3 px-5 py-8" data-testid="menu-empty">
                <h2 className="text-base font-semibold text-ink">Your menu is empty</h2>
                <p className="max-w-prose text-sm text-ink-muted">
                  Add your first dish, or import your menu from photos or a CSV file. The assistant and your web menu sell what is listed here.
                </p>
                <div className="flex flex-wrap gap-2">
                  <Button onClick={handleNew}>
                    <Plus className="h-4 w-4" aria-hidden="true" />
                    Add item
                  </Button>
                  <Button variant="outline" onClick={() => setPhotoImportOpen(true)} data-testid="menu-empty-import-photos">
                    <ImagePlus className="h-4 w-4" aria-hidden="true" />
                    Import from photos
                    {!photoImportAvailable && <Lock className="h-3.5 w-3.5" aria-label="Not in your plan" />}
                  </Button>
                  <Button variant="outline" onClick={() => setCsvOpen(true)}>
                    Import from CSV
                  </Button>
                </div>
              </div>
            ) : pageItems.length === 0 ? (
              <div className="flex flex-col items-start gap-3 px-5 py-8" data-testid="menu-no-match">
                <p className="text-sm text-ink">{emptyText}</p>
                <div className="flex flex-wrap gap-2">
                  {searchQuery && (
                    <Button variant="outline" onClick={() => setSearchQuery('')}>
                      Clear search
                    </Button>
                  )}
                  {selectedCategory !== 'cat_all' && (
                    <Button variant="outline" onClick={() => setSelectedCategory('cat_all')}>
                      Show all dishes
                    </Button>
                  )}
                </div>
              </div>
            ) : (
              <ul className="divide-y divide-line">
                {pageItems.map((item) => {
                  const isSelected = selectedItemIds.includes(item.id);
                  const isDeletingThis = deletingItemId === item.id;
                  const meta = itemMetaLine(item, selectedCategory === 'cat_all');
                  const priceText = itemPriceText(item);
                  const switchId = `${ids}-avail-${item.id}`;
                  return (
                    <li
                      key={item.id}
                      data-testid="menu-row"
                      className={cn(
                        'grid grid-cols-[auto_minmax(0,1fr)_auto] items-start gap-x-2.5 gap-y-1 px-3 py-2.5 sm:grid-cols-[auto_minmax(0,1fr)_auto_auto] sm:items-center sm:gap-x-4 sm:px-4 sm:py-3',
                        isSelected && 'bg-accent-soft',
                        isDeletingThis && 'pointer-events-none opacity-40'
                      )}
                    >
                      <TouchCheckbox
                        className="-ml-2 -mt-2 sm:my-0"
                        checked={isSelected}
                        onChange={() => toggleSelectItem(item.id)}
                        disabled={isDeletingThis || isBulkDeleting}
                        aria-label={`Select ${item.name}`}
                      />

                      <div className="flex min-w-0 items-start gap-3">
                        {item.imageUrl && <MenuItemThumb src={item.imageUrl} />}
                        <div className="min-w-0">
                          <p className="text-base font-semibold text-ink sm:text-sm">{item.name}</p>
                          {meta && <p className="mt-0.5 text-sm text-ink-muted">{meta}</p>}
                        </div>
                      </div>

                      <p
                        className={cn(
                          'text-right text-base font-semibold tabular-nums sm:text-sm',
                          priceText === 'No price' ? 'text-warning' : 'text-ink'
                        )}
                      >
                        {priceText.startsWith('From ') ? (
                          <>
                            <span className="block text-xs font-normal text-ink-muted">From</span>
                            {priceText.slice(5)}
                          </>
                        ) : (
                          priceText
                        )}
                      </p>

                      <div className="col-span-2 col-start-2 flex items-center justify-between gap-2 sm:col-span-1 sm:col-start-auto sm:justify-end sm:gap-3">
                        <div className="flex min-h-11 items-center gap-2">
                          <Switch
                            id={switchId}
                            checked={item.isAvailable}
                            onCheckedChange={(checked) => toggleAvailability(item.id, checked)}
                            aria-label={`${item.name} available to order`}
                            className="isolate h-11 border-0 bg-transparent data-[state=checked]:bg-transparent data-[state=unchecked]:bg-transparent before:hidden after:absolute after:-z-10 after:-inset-x-0 after:top-1/2 after:h-6 after:-translate-y-1/2 after:rounded-full after:transition-colors data-[state=checked]:after:bg-accent data-[state=unchecked]:after:bg-line-strong focus-visible:ring-0 focus-visible:after:ring-2 focus-visible:after:ring-accent focus-visible:after:ring-offset-2 after:content-['']"
                          />
                          <label
                            htmlFor={switchId}
                            className={cn('flex min-h-11 w-16 cursor-pointer items-center text-sm', item.isAvailable ? 'text-ink-muted' : 'font-semibold text-warning')}
                          >
                            {item.isAvailable ? 'Available' : 'Sold out'}
                          </label>
                        </div>
                        <div className="flex items-center gap-1">
                          <Button size="sm" variant="outline" onClick={() => handleEdit(item)} disabled={isDeletingThis || isBulkDeleting} aria-label={`Edit ${item.name}`}>
                            <Pencil className="h-4 w-4" aria-hidden="true" />
                            Edit
                          </Button>
                          <Button size="icon" variant="ghost" onClick={() => handleDeleteSingle(item)} disabled={isDeletingThis || isBulkDeleting} aria-label={`Delete ${item.name}`}>
                            {isDeletingThis ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Trash2 className="h-4 w-4" aria-hidden="true" />}
                          </Button>
                        </div>
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </div>
          <ListPagination page={currentPage} pageSize={MENU_PAGE_SIZE} total={sortedItems.length} onPageChange={setPage} />
        </section>
      )}

      {/* Add / edit sheet: mounted only while it is open */}
      {formOpen && (
        <MenuItemForm
          initialItem={editingItem}
          isOpen={formOpen}
          onClose={() => {
            setFormOpen(false);
            setEditingItem(null);
          }}
        />
      )}

      {csvOpen && <CSVImportDialog isOpen={csvOpen} onClose={() => setCsvOpen(false)} />}
      {photoImportOpen && <MenuImageImportDialog isOpen={photoImportOpen} onClose={() => setPhotoImportOpen(false)} />}
      {categoryModalOpen && <CategoryFormModal isOpen={categoryModalOpen} onClose={() => setCategoryModalOpen(false)} />}
      {addOnsModalOpen && <AddOnsManagementModal isOpen={addOnsModalOpen} onClose={() => setAddOnsModalOpen(false)} />}
      <ConfirmModal
        isOpen={pendingDelete !== null}
        onClose={() => setPendingDelete(null)}
        onConfirm={confirmDelete}
        title={
          pendingDelete?.kind === 'one'
            ? `Delete "${pendingDelete.item.name}"?`
            : `Delete ${pendingDelete?.ids.length ?? 0} ${pendingDelete?.ids.length === 1 ? 'item' : 'items'}?`
        }
        description="This deletes permanently. It cannot be brought back; you would have to add it again. The assistant and the storefront stop offering it at once."
        confirmText="Delete permanently"
        loadingText="Deleting..."
        isLoading={deletingItemId !== null || isBulkDeleting}
      />

    </div>
  );
}
