import { useState } from 'react';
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
  CheckCircle2,
  X,
  Flame,
  ArrowLeft,
} from 'lucide-react';
import { MenuItem } from '../../types';
import { cn } from '../../lib/utils';

import { ConfirmModal } from '../../components/ui/confirm-modal';

export function MenuPage() {
  const {
    items,
    categories,
    isLoading,
    toggleAvailability,
    deleteItemAsync,
    bulkDeleteItems,
  } = useCatalog();

  const [activeView, setActiveView] = useState<'menu' | 'deals'>('menu');
  const [selectedCategory, setSelectedCategory] = useState<string>('cat_all');
  const [searchQuery, setSearchQuery] = useState('');
  const [showFlyerSection, setShowFlyerSection] = useState(false);

  const [formOpen, setFormOpen] = useState(false);
  const [editingItem, setEditingItem] = useState<MenuItem | null>(null);
  const [csvOpen, setCsvOpen] = useState(false);
  const [categoryModalOpen, setCategoryModalOpen] = useState(false);
  const [addOnsModalOpen, setAddOnsModalOpen] = useState(false);

  // Deletion & Selection States
  const [selectedItemIds, setSelectedItemIds] = useState<string[]>([]);
  const [deletingItemId, setDeletingItemId] = useState<string | null>(null);
  const [isBulkDeleting, setIsBulkDeleting] = useState(false);
  const [toast, setToast] = useState<{ message: string; type: 'success' | 'error' } | null>(null);

  // Custom Confirmation Dialog State
  const [confirmModal, setConfirmModal] = useState<{
    isOpen: boolean;
    title: string;
    description: string;
    confirmText?: string;
    onConfirm: () => Promise<void>;
  }>({
    isOpen: false,
    title: '',
    description: '',
    onConfirm: async () => { },
  });

  const showToast = (message: string, type: 'success' | 'error' = 'success') => {
    setToast({ message, type });
    setTimeout(() => setToast(null), 3500);
  };

  const filteredItems = items.filter((item) => {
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

  const handleEdit = (item: MenuItem) => {
    setEditingItem(item);
    setFormOpen(true);
  };

  const handleNew = () => {
    setEditingItem(null);
    setFormOpen(true);
  };

  // Single Item Delete with Custom Confirmation Dialog
  const handleDeleteSingle = (item: MenuItem) => {
    if (deletingItemId || isBulkDeleting) return;
    setConfirmModal({
      isOpen: true,
      title: 'Delete Menu Item',
      description: `Are you sure you want to delete "${item.name}"? This action will remove the item from your menu catalog and AI ordering.`,
      confirmText: 'Delete Item',
      onConfirm: async () => {
        setDeletingItemId(item.id);
        try {
          await deleteItemAsync(item.id);
          setSelectedItemIds((prev) => prev.filter((id) => id !== item.id));
          showToast(`Menu item "${item.name}" deleted successfully.`);
        } catch (err) {
          console.error('Failed to delete menu item:', err);
          showToast(`Failed to delete "${item.name}". Please try again.`, 'error');
        } finally {
          setDeletingItemId(null);
          setConfirmModal((prev) => ({ ...prev, isOpen: false }));
        }
      },
    });
  };

  // Bulk Item Delete with Custom Confirmation Dialog
  const handleBulkDelete = () => {
    if (selectedItemIds.length === 0 || isBulkDeleting) return;
    const count = selectedItemIds.length;
    setConfirmModal({
      isOpen: true,
      title: `Delete ${count} Menu Items`,
      description: `Are you sure you want to delete ${count} selected menu items from your catalog? This action cannot be undone.`,
      confirmText: `Delete ${count} Items`,
      onConfirm: async () => {
        setIsBulkDeleting(true);
        try {
          await bulkDeleteItems(selectedItemIds);
          setSelectedItemIds([]);
          showToast(`Successfully deleted ${count} menu items.`);
        } catch (err) {
          console.error('Failed bulk delete:', err);
          showToast('Failed to delete selected items.', 'error');
        } finally {
          setIsBulkDeleting(false);
          setConfirmModal((prev) => ({ ...prev, isOpen: false }));
        }
      },
    });
  };

  const toggleSelectItem = (id: string) => {
    setSelectedItemIds((prev) =>
      prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id]
    );
  };

  const toggleSelectAll = () => {
    if (selectedItemIds.length === filteredItems.length && filteredItems.length > 0) {
      setSelectedItemIds([]);
    } else {
      setSelectedItemIds(filteredItems.map((i) => i.id));
    }
  };

  const allFilteredSelected =
    filteredItems.length > 0 && selectedItemIds.length === filteredItems.length;

  return (
    <div className="space-y-6 relative">
      {/* Toast Notification Popup */}
      {toast && (
        <div
          className={cn(
            'fixed bottom-6 right-6 z-50 px-4 py-3 rounded-xl shadow-lg border text-xs font-semibold flex items-center gap-2.5 transition-all animate-in fade-in slide-in-from-bottom-5',
            toast.type === 'success'
              ? 'bg-slate-900 text-white border-slate-800'
              : 'bg-rose-600 text-white border-rose-700'
          )}
        >
          <CheckCircle2 className="w-4 h-4 text-emerald-400 shrink-0" />
          <span>{toast.message}</span>
          <button
            onClick={() => setToast(null)}
            className="ml-2 text-slate-400 hover:text-white"
          >
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {/* Floating Bulk Action Bar */}
      {selectedItemIds.length > 0 && (
        <div className="sticky top-4 z-30 p-3 px-5 rounded-2xl bg-brand-navy text-white shadow-xl flex items-center justify-between gap-4 border border-slate-700 animate-in fade-in slide-in-from-top-3">
          <div className="flex items-center gap-3">
            <span className="w-6 h-6 rounded-full bg-brand-primary/20 text-brand-primary flex items-center justify-center font-bold text-xs">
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
          <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
            Menu Catalog
          </h1>

        </div>

        <div className="flex items-center gap-2.5 shrink-0 flex-wrap">
          {activeView === 'menu' ? (
            <Button
              variant="outline"
              onClick={() => setActiveView('deals')}
              className="gap-2 border-amber-300 bg-amber-50/60 text-amber-900 hover:bg-amber-100 hover:border-amber-400 font-semibold transition-all shadow-sm"
            >
              <Flame className="w-4 h-4 text-amber-600 fill-amber-500 animate-pulse" />
              <span>Manage Deals</span>
            </Button>
          ) : (
            <Button
              variant="outline"
              onClick={() => setActiveView('menu')}
              className="gap-2 border-slate-300 text-brand-navy hover:bg-slate-100 font-semibold"
            >
              <ArrowLeft className="w-4 h-4" />
              <span>Back to Menu Catalog</span>
            </Button>
          )}

          <Button variant="outline" onClick={() => setCategoryModalOpen(true)} className="gap-2">
            <FolderPlus className="w-4 h-4 text-brand-primary" />
            <span>Manage Categories</span>
          </Button>

          <Button
            variant="outline"
            onClick={() => setAddOnsModalOpen(true)}
            className="gap-2 border-emerald-300 bg-emerald-50/60 text-emerald-900 hover:bg-emerald-100 hover:border-emerald-400 font-semibold transition-all shadow-sm"
          >
            <Sparkles className="w-4 h-4 text-emerald-600" />
            <span>Manage Add-ons</span>
          </Button>

          <Button variant="outline" onClick={() => setCsvOpen(true)} className="gap-2">
            <Upload className="w-4 h-4" />
            <span>Import CSV</span>
          </Button>

          <Button
            variant="outline"
            onClick={() => setShowFlyerSection(!showFlyerSection)}
            className={cn(
              'gap-2 transition-all',
              showFlyerSection
                ? 'bg-brand-navy text-white border-brand-navy hover:bg-brand-navy/90 hover:text-white'
                : 'border-brand-border text-brand-navy hover:bg-brand-bg'
            )}
          >
            <FileText className="w-4 h-4" />
            <span>Upload Flyer</span>
          </Button>

          <Button onClick={handleNew} className="gap-1.5 font-bold">
            <Plus className="w-4 h-4" />
            <span>Add Menu Item</span>
          </Button>
        </div>
      </div>

      {/* Menu Flyer Image & Document Uploader - Conditionally visible */}
      {showFlyerSection && (
        <MenuFlyerUploader onClose={() => setShowFlyerSection(false)} />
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
                        'px-3.5 py-1.5 rounded-xl text-xs font-semibold whitespace-nowrap transition-colors border',
                        selectedCategory === cat.id
                          ? 'bg-brand-navy text-white border-brand-navy shadow-sm'
                          : 'bg-white text-brand-muted border-brand-border hover:border-brand-border-dark hover:text-brand-slate'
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
            <div className="border border-brand-border rounded-xl bg-white shadow-subtle overflow-hidden">
              <Table>
                <TableHeader>
                  <TableRow className="bg-slate-50/50">
                    <TableHead className="w-[40px] pl-4">
                      <input
                        type="checkbox"
                        checked={allFilteredSelected}
                        onChange={toggleSelectAll}
                        className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20 cursor-pointer"
                        title="Select All Items"
                      />
                    </TableHead>
                    <TableHead className="w-[80px]">Item</TableHead>
                    <TableHead>Details & AI Aliases</TableHead>
                    <TableHead>Category</TableHead>
                    <TableHead>Price (PKR)</TableHead>
                    <TableHead>In Stock</TableHead>
                    <TableHead className="w-[100px] text-right">Actions</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {isLoading ? (
                    Array.from({ length: 5 }).map((_, idx) => (
                      <TableRow key={idx} className="animate-pulse border-b border-brand-border/40">
                        <TableCell className="pl-4">
                          <div className="w-4 h-4 rounded bg-slate-200" />
                        </TableCell>
                        <TableCell>
                          <div className="w-12 h-12 rounded-lg bg-slate-200" />
                        </TableCell>
                        <TableCell>
                          <div className="space-y-2">
                            <div className="h-4 w-36 bg-slate-200 rounded" />
                            <div className="h-3 w-48 bg-slate-150 bg-slate-200/50 rounded" />
                            <div className="flex items-center gap-1.5 mt-1">
                              <div className="h-3 w-10 bg-slate-200 rounded" />
                              <div className="h-4 w-14 bg-slate-200/60 rounded" />
                              <div className="h-4 w-14 bg-slate-200/60 rounded" />
                            </div>
                          </div>
                        </TableCell>
                        <TableCell>
                          <div className="h-4 w-20 bg-slate-200 rounded" />
                        </TableCell>
                        <TableCell>
                          <div className="h-4 w-16 bg-slate-200 rounded" />
                        </TableCell>
                        <TableCell>
                          <div className="flex items-center gap-2">
                            <div className="w-9 h-5 rounded-full bg-slate-200" />
                            <div className="h-3 w-14 bg-slate-200/60 rounded" />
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
                      <TableCell colSpan={7} className="h-32 text-center text-brand-muted text-sm">
                        No menu items found in this category.
                      </TableCell>
                    </TableRow>
                  ) : (
                    filteredItems.map((item) => {
                      const isSelected = selectedItemIds.includes(item.id);
                      const isDeletingThis = deletingItemId === item.id;

                      return (
                        <TableRow
                          key={item.id}
                          className={cn(
                            'transition-colors',
                            isSelected ? 'bg-brand-primary/5 hover:bg-brand-primary/10' : 'hover:bg-brand-bg/50',
                            isDeletingThis && 'opacity-40 pointer-events-none bg-rose-50/30'
                          )}
                        >
                          <TableCell className="pl-4">
                            <input
                              type="checkbox"
                              checked={isSelected}
                              onChange={() => toggleSelectItem(item.id)}
                              disabled={isDeletingThis || isBulkDeleting}
                              className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20 cursor-pointer"
                            />
                          </TableCell>

                          <TableCell>
                            {item.imageUrl ? (
                              <img
                                src={item.imageUrl}
                                alt={item.name}
                                className="w-12 h-12 rounded-lg object-cover border border-brand-border"
                              />
                            ) : (
                              <div className="w-12 h-12 rounded-lg bg-brand-bg border border-brand-border flex items-center justify-center text-brand-muted">
                                <ImageIcon className="w-5 h-5" />
                              </div>
                            )}
                          </TableCell>

                          <TableCell>
                            <div className="flex items-center gap-2">
                              <h4 className="font-semibold text-brand-navy text-sm">
                                {item.name}
                              </h4>
                              {item.aiDetails && (
                                <span
                                  className="inline-flex items-center p-0.5 text-brand-primary"
                                  title="AI Ground Truth Structured"
                                >
                                  <Sparkles className="w-3.5 h-3.5" />
                                </span>
                              )}
                            </div>
                            <p className="text-xs text-brand-muted line-clamp-1 mt-0.5">
                              {item.description}
                            </p>
                            {item.aiDetails?.aliases && item.aiDetails.aliases.length > 0 && (
                              <div className="flex items-center gap-1.5 mt-1.5 flex-wrap">
                                <span className="text-[10px] uppercase font-bold text-brand-muted">
                                  Aliases:
                                </span>
                                {item.aiDetails.aliases.slice(0, 3).map((al, idx) => (
                                  <span
                                    key={idx}
                                    className="px-1.5 py-0.2 rounded bg-brand-bg border border-brand-border text-[10px] text-brand-slate"
                                  >
                                    {al}
                                  </span>
                                ))}
                              </div>
                            )}
                          </TableCell>

                          <TableCell className="text-xs font-medium text-brand-slate">
                            {item.categoryName}
                          </TableCell>

                          <TableCell className="font-bold text-sm text-brand-navy">
                            {formatPKR(item.price)}
                          </TableCell>

                          <TableCell>
                            <div className="flex items-center gap-2">
                              <Switch
                                checked={item.isAvailable}
                                onChange={() => toggleAvailability(item.id)}
                              />
                              <span className="text-xs text-brand-muted font-medium">
                                {item.isAvailable ? 'Available' : 'Sold Out'}
                              </span>
                            </div>
                          </TableCell>

                          <TableCell className="text-right">
                            <div className="flex items-center justify-end gap-1">
                              <button
                                onClick={() => handleEdit(item)}
                                disabled={isDeletingThis || isBulkDeleting}
                                className="p-1.5 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg transition-colors disabled:opacity-40"
                                title="Edit Item"
                              >
                                <Edit className="w-4 h-4" />
                              </button>
                              <button
                                onClick={() => handleDeleteSingle(item)}
                                disabled={isDeletingThis || isBulkDeleting}
                                className="p-1.5 rounded-lg text-brand-muted hover:text-status-danger hover:bg-status-danger-bg transition-colors disabled:opacity-40"
                                title="Delete Item"
                              >
                                {isDeletingThis ? (
                                  <Loader2 className="w-4 h-4 animate-spin text-status-danger" />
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

      {/* Custom Confirmation Dialog */}
      <ConfirmModal
        isOpen={confirmModal.isOpen}
        onClose={() => setConfirmModal((prev) => ({ ...prev, isOpen: false }))}
        onConfirm={confirmModal.onConfirm}
        title={confirmModal.title}
        description={confirmModal.description}
        confirmText={confirmModal.confirmText}
        variant="danger"
        isLoading={deletingItemId !== null || isBulkDeleting}
      />
    </div>
  );
}
