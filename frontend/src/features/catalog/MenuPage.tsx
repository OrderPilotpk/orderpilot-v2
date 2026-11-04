import { useState, useEffect } from 'react';
import { toast } from 'sonner';
import { useCatalog } from '../../hooks/useCatalog';
import { MenuItemForm } from './MenuItemForm';
import { CSVImportDialog } from './CSVImportDialog';
import { MenuFlyerUploader } from './MenuFlyerUploader';
import { CategoryFormModal } from './CategoryFormModal';
import { AddOnsManagementModal } from './AddOnsManagementModal';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import { Switch } from '../../components/ui/switch';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';
import { formatPKR } from '../../lib/utils';
import { DealsManagementSection } from './DealsManagementSection';
import {
  Plus,
  Upload,
  Edit,
  Trash2,
  Sparkles,
  Image as ImageIcon,
  FileText,
  FolderPlus,
  Loader2,
  Flame,
  ArrowLeft,
  ChevronUp,
  ChevronDown,
  ChevronsUpDown,
  AlertTriangle,
} from 'lucide-react';
import { MenuItem } from '../../types';
import { cn } from '../../lib/utils';
import { ListPagination } from '../../components/shared/ListPagination';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';

type SortKey = 'name' | 'category' | 'price' | 'stock';
type SortDir = 'asc' | 'desc';

/** Dishes shown per page: a long menu is shown ten at a time so the page stays quick. */
export const MENU_PAGE_SIZE = 10;

export function MenuPage() {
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
  } = useCatalog();

  // A dish with no price (and no priced option) cannot be sold: the order would be free.
  const unpricedItems = items.filter(
    (i) => !i.is_addon && Number(i.price) <= 0 && !(i.aiDetails?.variants ?? []).some((v) => Number(v.price_override ?? v.price) > 0)
  );
  const [activeView, setActiveView] = useState<'menu' | 'deals'>('menu');
  const [selectedCategory, setSelectedCategory] = useState<string>('cat_all');
  const [searchQuery, setSearchQuery] = useState('');
  const [showFlyerSection, setShowFlyerSection] = useState(false);

  const [formOpen, setFormOpen] = useState(false);
  const [editingItem, setEditingItem] = useState<MenuItem | null>(null);
  const [csvOpen, setCsvOpen] = useState(false);
  const [categoryModalOpen, setCategoryModalOpen] = useState(false);
  const [addOnsModalOpen, setAddOnsModalOpen] = useState(false);

  // Sort State — default: newest first (null = API order, which is created_at desc)
  const [sortKey, setSortKey] = useState<SortKey | null>(null);
  const [sortDir, setSortDir] = useState<SortDir>('desc');

  const handleSort = (key: SortKey) => {
    if (sortKey === key) {
      setSortDir((d) => (d === 'asc' ? 'desc' : 'asc'));
    } else {
      setSortKey(key);
      setSortDir('asc');
    }
  };

  const SortIcon = ({ col }: { col: SortKey }) => {
    if (sortKey !== col) return <ChevronsUpDown className="w-3 h-3 opacity-40" />;
    return sortDir === 'asc'
      ? <ChevronUp className="w-3 h-3 text-[#16A34A]" />
      : <ChevronDown className="w-3 h-3 text-[#16A34A]" />;
  };

  // Deletion & Selection States
  const [selectedItemIds, setSelectedItemIds] = useState<string[]>([]);
  const [hiddenItemIds, setHiddenItemIds] = useState<Set<string>>(new Set());
  const [deletingItemId, setDeletingItemId] = useState<string | null>(null);
  const [isBulkDeleting, setIsBulkDeleting] = useState(false);

  const showToast = (message: string, type: 'success' | 'error' = 'success') => {
    if (type === 'success') {
      toast.success(message);
    } else {
      toast.error(message);
    }
  };

  const filteredItems = items.filter((item) => {
    if (item.is_addon) return false;
    if (hiddenItemIds.has(item.id)) return false;
    if (
      selectedCategory !== 'cat_all' &&
      item.categoryId !== selectedCategory &&
      item.categoryName?.toLowerCase() !== categories.find((c) => c.id === selectedCategory)?.name?.toLowerCase()
    ) {
      return false;
    }
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      item.name.toLowerCase().includes(q) ||
      item.description.toLowerCase().includes(q) ||
      item.aiDetails?.aliases.some((a) => a.toLowerCase().includes(q))
    );
  });

  // Sort: if no sortKey, keep API order (newest first)
  const sortedItems = sortKey
    ? [...filteredItems].sort((a, b) => {
        let aVal: string | number = '';
        let bVal: string | number = '';
        if (sortKey === 'name') { aVal = a.name.toLowerCase(); bVal = b.name.toLowerCase(); }
        else if (sortKey === 'category') { aVal = (a.categoryName || '').toLowerCase(); bVal = (b.categoryName || '').toLowerCase(); }
        else if (sortKey === 'price') { aVal = Number(a.price); bVal = Number(b.price); }
        else if (sortKey === 'stock') { aVal = a.isAvailable ? 1 : 0; bVal = b.isAvailable ? 1 : 0; }
        if (aVal < bVal) return sortDir === 'asc' ? -1 : 1;
        if (aVal > bVal) return sortDir === 'asc' ? 1 : -1;
        return 0;
      })
    : filteredItems;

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

  // Single Item Delete with instant optimistic UI + 10s Undo Toast
  const handleDeleteSingle = (item: MenuItem) => {
    // 1. Optimistically hide item immediately
    setHiddenItemIds((prev) => new Set(prev).add(item.id));
    setSelectedItemIds((prev) => prev.filter((id) => id !== item.id));

    // 2. Trigger 10-second countdown undo toaster
    showDeleteUndoToast({
      itemName: item.name,
      itemType: 'Menu item',
      durationSeconds: 10,
      onUndo: () => {
        setHiddenItemIds((prev) => {
          const next = new Set(prev);
          next.delete(item.id);
          return next;
        });
      },
      onCommit: async () => {
        try {
          await deleteItemAsync(item.id);
        } catch (err: any) {
          console.error('Failed to delete menu item:', err);
          showToast(err?.response?.data?.message || err?.message || `Failed to delete "${item.name}". Please try again.`, 'error');
          setHiddenItemIds((prev) => {
            const next = new Set(prev);
            next.delete(item.id);
            return next;
          });
        }
      },
    });
  };

  // Visible item IDs based on active filter
  const visibleItemIds = sortedItems.map((item) => item.id);
  const pageItemIds = pageItems.map((item) => item.id);

  // Clear selection whenever category or search filter changes
  useEffect(() => {
    setSelectedItemIds([]);
  }, [selectedCategory, searchQuery]);

  // Bulk Item Delete with instant optimistic UI + 10s Undo Toast
  const handleBulkDelete = () => {
    const idsToDelete = selectedItemIds.filter((id) => visibleItemIds.includes(id));
    if (idsToDelete.length === 0) return;
    const count = idsToDelete.length;

    // 1. Optimistically hide all selected items immediately
    setHiddenItemIds((prev) => {
      const next = new Set(prev);
      idsToDelete.forEach((id) => next.add(id));
      return next;
    });
    setSelectedItemIds([]);

    // 2. Trigger 10-second countdown undo toaster
    showDeleteUndoToast({
      itemName: `${count} menu items`,
      itemType: 'Selected',
      durationSeconds: 10,
      onUndo: () => {
        setHiddenItemIds((prev) => {
          const next = new Set(prev);
          idsToDelete.forEach((id) => next.delete(id));
          return next;
        });
        setSelectedItemIds(idsToDelete);
      },
      onCommit: async () => {
        try {
          await bulkDeleteItems(idsToDelete);
        } catch (err: any) {
          console.error('Failed bulk delete:', err);
          showToast(err?.response?.data?.message || err?.message || 'Failed to delete selected items.', 'error');
          setHiddenItemIds((prev) => {
            const next = new Set(prev);
            idsToDelete.forEach((id) => next.delete(id));
            return next;
          });
          setSelectedItemIds(idsToDelete);
        }
      },
    });
  };

  const toggleSelectItem = (id: string) => {
    setSelectedItemIds((prev) =>
      prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id]
    );
  };

  // "Select all" means the dishes on this page, so what is deleted is what the owner can see.
  const allFilteredSelected =
    pageItemIds.length > 0 && pageItemIds.every((id) => selectedItemIds.includes(id));

  const toggleSelectAll = () => {
    if (allFilteredSelected) {
      setSelectedItemIds((prev) => prev.filter((id) => !pageItemIds.includes(id)));
    } else {
      setSelectedItemIds((prev) => Array.from(new Set([...prev, ...pageItemIds])));
    }
  };

  return (
    <div className="space-y-6 relative">

      {/* Floating Bulk Action Bar */}
      {selectedItemIds.length > 0 && (
        <div className="sticky top-4 z-30 p-3 px-5 rounded-2xl bg-slate-900 text-white shadow-xl flex items-center justify-between gap-4 border border-slate-700 animate-in fade-in slide-in-from-top-3">
          <div className="flex items-center gap-3">
            <span className="w-6 h-6 rounded-full bg-[#16A34A]/20 text-[#16A34A] flex items-center justify-center font-bold text-xs">
              {selectedItemIds.length}
            </span>
            <span className="text-xs font-semibold">
              {selectedItemIds.length} {selectedItemIds.length === 1 ? 'item' : 'items'} selected
            </span>
          </div>

          <div className="flex items-center gap-2">
            <Button
              size="sm"
              variant="outline"
              onClick={() => setSelectedItemIds([])}
              disabled={isBulkDeleting}
              className="text-xs bg-slate-800 text-slate-200 border-slate-700 hover:bg-slate-700"
            >
              Deselect All
            </Button>
            <Button
              size="sm"
              onClick={handleBulkDelete}
              disabled={isBulkDeleting}
              className="text-xs bg-rose-600 hover:bg-rose-700 text-white font-bold gap-1.5"
            >
              {isBulkDeleting ? (
                <>
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                  <span>Deleting...</span>
                </>
              ) : (
                <>
                  <Trash2 className="w-3.5 h-3.5" />
                  <span>Delete Selected ({selectedItemIds.length})</span>
                </>
              )}
            </Button>
          </div>
        </div>
      )}

      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
            Menu Catalog
          </h1>

        </div>

        <div className="grid grid-cols-2 sm:flex sm:flex-wrap sm:items-center gap-2 sm:gap-2.5 shrink-0 w-full sm:w-auto mt-2 sm:mt-0">
          {activeView === 'menu' ? (
            <Button
              variant="outline"
              onClick={() => setActiveView('deals')}
              className="gap-2 border-amber-300/80 bg-amber-50/70 text-amber-900 hover:bg-amber-100 hover:border-amber-400 font-semibold transition-all shadow-xs rounded-xl text-xs sm:text-sm py-2 sm:py-2.5 justify-center sm:justify-start"
            >
              <Flame className="w-4 h-4 text-amber-600 fill-amber-500 animate-pulse shrink-0" />
              <span>Manage Deals</span>
            </Button>
          ) : (
            <Button
              variant="outline"
              onClick={() => setActiveView('menu')}
              className="gap-2 border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold rounded-xl text-xs sm:text-sm py-2 sm:py-2.5 justify-center sm:justify-start"
            >
              <ArrowLeft className="w-4 h-4 shrink-0" />
              <span>Back to Menu Catalog</span>
            </Button>
          )}

          <Button
            variant="outline"
            onClick={() => setCategoryModalOpen(true)}
            className="gap-2 border-slate-200 text-slate-700 hover:bg-slate-50 rounded-xl font-semibold text-xs sm:text-sm py-2 sm:py-2.5 justify-center sm:justify-start"
          >
            <FolderPlus className="w-4 h-4 text-[#16A34A] shrink-0" />
            <span>Manage Categories</span>
          </Button>

          <Button
            variant="outline"
            onClick={() => setAddOnsModalOpen(true)}
            className="gap-2 border-emerald-300/80 bg-emerald-50/70 text-emerald-900 hover:bg-emerald-100 hover:border-emerald-400 font-semibold transition-all shadow-xs rounded-xl text-xs sm:text-sm py-2 sm:py-2.5 justify-center sm:justify-start"
          >
            <Sparkles className="w-4 h-4 text-[#16A34A] shrink-0" />
            <span>Manage Add-ons</span>
          </Button>

          <Button
            variant="outline"
            onClick={() => setCsvOpen(true)}
            className="gap-2 border-slate-200 text-slate-700 hover:bg-slate-50 rounded-xl font-semibold text-xs sm:text-sm py-2 sm:py-2.5 justify-center sm:justify-start"
          >
            <Upload className="w-4 h-4 shrink-0" />
            <span>Import CSV</span>
          </Button>

          <Button
            variant="outline"
            onClick={() => setShowFlyerSection(!showFlyerSection)}
            className={cn(
              'gap-2 transition-all rounded-xl font-semibold text-xs sm:text-sm py-2 sm:py-2.5 justify-center sm:justify-start col-span-2 sm:col-span-1',
              showFlyerSection
                ? 'bg-slate-900 text-white border-slate-900 hover:bg-slate-800'
                : 'border-slate-200 text-slate-700 hover:bg-slate-50'
            )}
          >
            <FileText className="w-4 h-4 shrink-0" />
            <span>Upload Flyer</span>
          </Button>

          <Button
            onClick={handleNew}
            className="col-span-2 sm:col-span-1 gap-1.5 font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-xs text-xs sm:text-sm py-2.5 justify-center sm:justify-start"
          >
            <Plus className="w-4 h-4 shrink-0" />
            <span>Add Menu Item</span>
          </Button>
        </div>
      </div>

      {unpricedItems.length > 0 && (
        <div role="alert" className="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
          <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
          <div>
            <p className="font-semibold">
              {unpricedItems.length} {unpricedItems.length === 1 ? 'item has' : 'items have'} no price
            </p>
            <p className="text-amber-800">
              The assistant and the storefront will not sell {unpricedItems.length === 1 ? 'it' : 'them'} until a price is set: {unpricedItems.slice(0, 5).map((i) => i.name).join(', ')}
              {unpricedItems.length > 5 ? ` and ${unpricedItems.length - 5} more` : ''}.
            </p>
          </div>
        </div>
      )}

      {/* Menu Flyer Image & Document Uploader - Conditionally visible */}
      {showFlyerSection && (
        <MenuFlyerUploader onClose={() => setShowFlyerSection(false)} />
      )}

      {/* Error State Banner if API fails */}
      {isError && (
        <div className="p-4 rounded-2xl bg-rose-50 border border-rose-200 flex items-center justify-between gap-4 text-rose-800">
          <div className="text-xs font-semibold">
            Failed to load menu catalog data. {error instanceof Error ? error.message : 'Please check your connection.'}
          </div>
          <Button
            size="sm"
            variant="outline"
            onClick={() => refetch()}
            className="bg-white border-rose-200 text-rose-700 hover:bg-rose-100 text-xs font-bold"
          >
            Retry
          </Button>
        </div>
      )}

      {/* Pure CSS Slider Container for Menu & Deals Views */}
      <div className="overflow-hidden w-full relative">
        <div
          className={cn(
            'w-[200%] flex transition-transform duration-300 ease-in-out items-start',
            activeView === 'deals' ? '-translate-x-1/2' : 'translate-x-0'
          )}
        >
          {/* Menu Catalog View (Left) */}
          <div className="w-1/2 pr-1 space-y-6">
            {/* Category Pills & Search */}
            <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
              {/* Category Pills */}
              <div className="flex items-center gap-2 overflow-x-auto pb-1 max-w-2xl">
                {isLoading && categories.length === 0 ? (
                  Array.from({ length: 5 }).map((_, idx) => (
                    <div
                      key={idx}
                      className="h-8 w-20 rounded-xl bg-slate-200/70 animate-pulse shrink-0"
                    />
                  ))
                ) : (
                  categories.map((cat) => (
                    <button
                      key={cat.id}
                      onClick={() => setSelectedCategory(cat.id)}
                      className={cn(
                        'px-3.5 py-1.5 rounded-xl text-xs font-semibold whitespace-nowrap transition-all border',
                        selectedCategory === cat.id
                          ? 'bg-slate-900 text-white border-slate-900 shadow-xs'
                          : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300 hover:text-slate-900'
                      )}
                    >
                      {cat.name}
                    </button>
                  ))
                )}
              </div>

              {/* Search */}
              <div className="w-full md:w-72 shrink-0">
                <SearchInput
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  placeholder="Search items or aliases..."
                />
              </div>
            </div>

            {/* Menu Items Table */}
            <div className="border border-slate-200/80 rounded-2xl bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
              <Table>
                <TableHeader>
                  <TableRow className="bg-slate-50/50">
                    <TableHead className="w-[40px] pl-4">
                      <input
                        type="checkbox"
                        checked={allFilteredSelected}
                        onChange={toggleSelectAll}
                        className="rounded border-slate-300 text-[#16A34A] focus:ring-[#16A34A]/20 cursor-pointer"
                        title="Select All Items"
                      />
                    </TableHead>
                    <TableHead className="w-[80px]">Item</TableHead>
                    <TableHead
                      className="cursor-pointer select-none hover:text-slate-900"
                      onClick={() => handleSort('name')}
                    >
                      <span className="inline-flex items-center gap-1">Details & AI Aliases <SortIcon col="name" /></span>
                    </TableHead>
                    <TableHead
                      className="cursor-pointer select-none hover:text-slate-900"
                      onClick={() => handleSort('category')}
                    >
                      <span className="inline-flex items-center gap-1">Category <SortIcon col="category" /></span>
                    </TableHead>
                    <TableHead
                      className="cursor-pointer select-none hover:text-slate-900"
                      onClick={() => handleSort('price')}
                    >
                      <span className="inline-flex items-center gap-1">Price (PKR) <SortIcon col="price" /></span>
                    </TableHead>
                    <TableHead
                      className="cursor-pointer select-none hover:text-slate-900"
                      onClick={() => handleSort('stock')}
                    >
                      <span className="inline-flex items-center gap-1">In Stock <SortIcon col="stock" /></span>
                    </TableHead>
                    <TableHead className="w-[100px] text-right">Actions</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {isLoading ? (
                    Array.from({ length: 5 }).map((_, idx) => (
                      <TableRow key={idx} className="animate-pulse border-b border-slate-100">
                        <TableCell className="pl-4">
                          <div className="w-4 h-4 rounded bg-slate-200" />
                        </TableCell>
                        <TableCell>
                          <div className="w-12 h-12 rounded-xl bg-slate-200" />
                        </TableCell>
                        <TableCell>
                          <div className="space-y-2">
                            <div className="h-4 w-36 bg-slate-200 rounded-lg" />
                            <div className="h-3 w-48 bg-slate-200/60 rounded-lg" />
                            <div className="flex items-center gap-1.5 mt-1">
                              <div className="h-3 w-10 bg-slate-200 rounded-lg" />
                              <div className="h-4 w-14 bg-slate-200/60 rounded-lg" />
                              <div className="h-4 w-14 bg-slate-200/60 rounded-lg" />
                            </div>
                          </div>
                        </TableCell>
                        <TableCell>
                          <div className="h-4 w-20 bg-slate-200 rounded-lg" />
                        </TableCell>
                        <TableCell>
                          <div className="h-4 w-16 bg-slate-200 rounded-lg" />
                        </TableCell>
                        <TableCell>
                          <div className="flex items-center gap-2">
                            <div className="w-9 h-5 rounded-full bg-slate-200" />
                            <div className="h-3 w-14 bg-slate-200/60 rounded-lg" />
                          </div>
                        </TableCell>
                        <TableCell className="text-right">
                          <div className="flex items-center justify-end gap-2">
                            <div className="w-7 h-7 rounded-lg bg-slate-200" />
                            <div className="w-7 h-7 rounded-lg bg-slate-200" />
                          </div>
                        </TableCell>
                      </TableRow>
                    ))
                  ) : filteredItems.length === 0 ? (
                    <TableRow>
                      <TableCell colSpan={7} className="h-32 text-center text-slate-400 text-sm">
                        No menu items found in this category.
                      </TableCell>
                    </TableRow>
                  ) : (
                    pageItems.map((item) => {
                      const isSelected = selectedItemIds.includes(item.id);
                      const isDeletingThis = deletingItemId === item.id;
                      const hasAiStructuredData = Boolean(
                        item.aiDetails &&
                          (item.aiDetails.dietaryType ||
                            item.aiDetails.spiceLevel ||
                            item.aiDetails.prepTimeMinutes ||
                            item.aiDetails.servingSize ||
                            (item.aiDetails.ingredients && item.aiDetails.ingredients.length > 0))
                      );

                      return (
                        <TableRow
                          key={item.id}
                          className={cn(
                            'transition-colors',
                            isSelected ? 'bg-emerald-50/50 hover:bg-emerald-50' : 'hover:bg-slate-50/50',
                            isDeletingThis && 'opacity-40 pointer-events-none bg-rose-50/30'
                          )}
                        >
                          <TableCell className="pl-4">
                            <input
                              type="checkbox"
                              checked={isSelected}
                              onChange={() => toggleSelectItem(item.id)}
                              disabled={isDeletingThis || isBulkDeleting}
                              className="rounded border-slate-300 text-[#16A34A] focus:ring-[#16A34A]/20 cursor-pointer"
                            />
                          </TableCell>

                          <TableCell>
                            {item.imageUrl ? (
                              <img
                                src={item.imageUrl}
                                alt={item.name}
                                className="w-12 h-12 rounded-xl object-cover border border-slate-200"
                              />
                            ) : (
                              <div className="w-12 h-12 rounded-xl bg-slate-100 border border-slate-200 flex items-center justify-center text-slate-400">
                                <ImageIcon className="w-5 h-5" />
                              </div>
                            )}
                          </TableCell>

                          <TableCell>
                            <div className="flex items-center gap-2">
                              <h4 className="font-semibold text-slate-900 text-sm">
                                {item.name}
                              </h4>
                              {hasAiStructuredData && (
                                <span
                                  className="inline-flex items-center p-0.5 text-[#16A34A]"
                                  title="AI Ground Truth Structured"
                                >
                                  <Sparkles className="w-3.5 h-3.5" />
                                </span>
                              )}
                            </div>
                            
                            {item.aiDetails && (item.aiDetails.dietaryType || item.aiDetails.spiceLevel || item.aiDetails.prepTimeMinutes || item.aiDetails.servingSize) && (
                              <div className="flex items-center gap-1.5 mt-1 flex-wrap text-[10px]">
                                {item.aiDetails.dietaryType && (
                                  <span className="px-1.5 py-0.5 rounded bg-emerald-50 border border-emerald-200/60 font-medium text-emerald-700 capitalize">
                                    {item.aiDetails.dietaryType}
                                  </span>
                                )}
                                {item.aiDetails.spiceLevel && (
                                  <span className="px-1.5 py-0.5 rounded bg-amber-50 border border-amber-200/60 font-medium text-amber-700 capitalize">
                                    {item.aiDetails.spiceLevel}
                                  </span>
                                )}
                                {item.aiDetails.servingSize && (
                                  <span className="px-1.5 py-0.5 rounded bg-slate-100 border border-slate-200/60 font-medium text-slate-600">
                                    {item.aiDetails.servingSize}
                                  </span>
                                )}
                                {item.aiDetails.prepTimeMinutes ? (
                                  <span className="text-slate-400">
                                    ⏱ {item.aiDetails.prepTimeMinutes}m
                                  </span>
                                ) : null}
                              </div>
                            )}
                          </TableCell>

                          <TableCell className="text-xs font-medium text-slate-600">
                            {item.categoryName}
                          </TableCell>

                          <TableCell className="font-bold text-sm text-slate-900">
                            {formatPKR(item.price)}
                          </TableCell>

                          <TableCell>
                            <div className="flex items-center gap-2">
                              <Switch
                                checked={item.isAvailable}
                                onCheckedChange={(checked) => toggleAvailability(item.id, checked)}
                              />
                              <span className="text-xs text-slate-500 font-medium">
                                {item.isAvailable ? 'Available' : 'Sold Out'}
                              </span>
                            </div>
                          </TableCell>

                          <TableCell className="text-right">
                            <div className="flex items-center justify-end gap-1">
                              <button
                                onClick={() => handleEdit(item)}
                                disabled={isDeletingThis || isBulkDeleting}
                                className="p-1.5 rounded-lg text-slate-400 hover:text-slate-900 hover:bg-slate-100 transition-colors disabled:opacity-40"
                                title="Edit Item"
                              >
                                <Edit className="w-4 h-4" />
                              </button>
                              <button
                                onClick={() => handleDeleteSingle(item)}
                                disabled={isDeletingThis || isBulkDeleting}
                                className="p-1.5 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition-colors disabled:opacity-40"
                                title="Delete Item"
                              >
                                {isDeletingThis ? (
                                  <Loader2 className="w-4 h-4 animate-spin text-rose-600" />
                                ) : (
                                  <Trash2 className="w-4 h-4" />
                                )}
                              </button>
                            </div>
                          </TableCell>
                        </TableRow>
                      );
                    })
                  )}
                </TableBody>
              </Table>
            </div>
            <ListPagination page={currentPage} pageSize={MENU_PAGE_SIZE} total={sortedItems.length} onPageChange={setPage} />
          </div>

          {/* Deals Management View (Right) */}
          <div className="w-1/2 pl-1">
            <DealsManagementSection onBackToMenu={() => setActiveView('menu')} />
          </div>
        </div>
      </div>

      {/* Add / Edit Dialog */}
      <MenuItemForm
        initialItem={editingItem}
        isOpen={formOpen}
        onClose={() => {
          setFormOpen(false);
          setEditingItem(null);
        }}
      />

      {/* CSV Import Wizard */}
      <CSVImportDialog isOpen={csvOpen} onClose={() => setCsvOpen(false)} />

      {/* Category Creation Modal */}
      <CategoryFormModal isOpen={categoryModalOpen} onClose={() => setCategoryModalOpen(false)} />

      {/* Add-ons Management Modal */}
      <AddOnsManagementModal isOpen={addOnsModalOpen} onClose={() => setAddOnsModalOpen(false)} />
    </div>
  );
}
