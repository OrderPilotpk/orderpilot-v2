import { useState, useRef, useEffect } from 'react';
import { MAX_PRICE_MESSAGE, MAX_PRICE_PKR } from '../../lib/limits';
import { useQueryClient } from '@tanstack/react-query';
import { dealsApi } from '../../api/deals.api';
import { MENU_IMAGE_TYPES, prepareMenuImage } from '../../lib/menuImage';
import { useDeals } from '../../hooks/useDeals';
import { useCatalog } from '../../hooks/useCatalog';
import { MenuDeal, MenuDealItem } from '../../types';
import { Button } from '../../components/ui/button';
import { Switch } from '../../components/ui/switch';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '../../components/ui/sheet';
import { SearchInput } from '../../components/shared/SearchInput';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';
import { useInAppShell } from '../../components/layout/appShellContext';
import { toast as sonnerToast } from 'sonner';
import { ManageDealGroupsModal } from './ManageDealGroupsModal';
import { formatPKR, cn } from '../../lib/utils';
import {
  Plus,
  Edit,
  Trash2,
  Loader2,
  CheckCircle2,
  X,
  Check,
  FolderEdit,
  ImagePlus,
} from 'lucide-react';

interface DealsManagementSectionProps {
  onBackToMenu: () => void;
  openNewSignal?: number;
}

// onBackToMenu is kept for callers; the Menu page's Dishes / Deals switch now does the job.
export function DealsManagementSection({ openNewSignal }: DealsManagementSectionProps) {
  const inAppShell = useInAppShell();
  const hasTopbarNewButton = inAppShell && openNewSignal !== undefined;
  const lastCreateSignalRef = useRef(openNewSignal ?? 0);
  const {
    deals,
    groups,
    isLoading,
    isError,
    error,
    refetch,
    createDealAsync,
    isCreating,
    updateDealAsync,
    isUpdating,
    deleteDealAsync,
    bulkDeleteDeals,
    toggleAvailability,
    createGroupAsync,
    renameGroupAsync,
    deleteGroupAsync,
  } = useDeals();

  const { items: catalogItems } = useCatalog();

  // Form State
  const [editingDeal, setEditingDeal] = useState<MenuDeal | null>(null);
  const [groupName, setGroupName] = useState('Special Deals');
  const [customGroups, setCustomGroups] = useState<string[]>([]);

  const saveCustomGroups = (groupsList: string[]) => {
    setCustomGroups(groupsList);
  };
  const [dealName, setDealName] = useState('');
  const [description, setDescription] = useState('');
  const [price, setPrice] = useState('');
  const [originalPrice, setOriginalPrice] = useState('');
  const [isAvailable, setIsAvailable] = useState(true);
  const [aiAliases, setAiAliases] = useState('');
  const queryClient = useQueryClient();
  const imageInput = useRef<HTMLInputElement>(null);
  const [currentImageUrl, setCurrentImageUrl] = useState('');
  const [newImage, setNewImage] = useState<File | null>(null);
  const [newImagePreview, setNewImagePreview] = useState<string | null>(null);
  const [removeImage, setRemoveImage] = useState(false);
  const [imageError, setImageError] = useState<string | null>(null);
  const [isPreparingImage, setIsPreparingImage] = useState(false);
  const [selectedItems, setSelectedItems] = useState<MenuDealItem[]>([]);

  // Item Picker Dropdown State & Ref
  const [itemPickerQuery, setItemPickerQuery] = useState('');
  const [showItemPicker, setShowItemPicker] = useState(false);
  const itemPickerRef = useRef<HTMLDivElement>(null);

  // Manage groups Modal State
  const [manageGroupsModalOpen, setManageGroupsModalOpen] = useState(false);

  // The editor is a sheet over the list: the list is the page, the form opens only when the owner adds or edits a deal.
  const [editorOpen, setEditorOpen] = useState(false);
  const [fieldErrors, setFieldErrors] = useState<{ name?: string; price?: string; items?: string }>({});

  // Close Item Picker when clicking outside
  useEffect(() => {
    function handleClickOutside(event: MouseEvent) {
      if (itemPickerRef.current && !itemPickerRef.current.contains(event.target as Node)) {
        setShowItemPicker(false);
      }
    }
    if (showItemPicker) {
      document.addEventListener('mousedown', handleClickOutside);
    }
    return () => {
      document.removeEventListener('mousedown', handleClickOutside);
    };
  }, [showItemPicker]);

  // Listing & Filter States
  const [selectedGroupFilter, setSelectedGroupFilter] = useState('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedDealIds, setSelectedDealIds] = useState<string[]>([]);
  const [hiddenDealIds, setHiddenDealIds] = useState<string[]>([]);
  const [deletingDealId, setDeletingDealId] = useState<string | null>(null);
  const [isBulkDeleting, setIsBulkDeleting] = useState(false);
  const [toast, setToast] = useState<{ message: string; type: 'success' | 'error' } | null>(null);

  const showToast = (message: string, type: 'success' | 'error' = 'success') => {
    setToast({ message, type });
    setTimeout(() => setToast(null), 3500);
  };

  // Derive existing Deal Groups (deduplicated & trimmed)
  const existingGroupsFromDeals = Array.from(
    new Set(
      deals
        .map((d) => d.group_name?.trim())
        .filter((g): g is string => Boolean(g))
    )
  );
  const defaultGroupOptions = ['Special Deals', 'Dream Deals'];
  const existingGroups = Array.from(
    new Set([...defaultGroupOptions, ...(groups || []), ...existingGroupsFromDeals, ...customGroups])
  );

  const resetImage = (existingUrl = '') => {
    setNewImagePreview((previous) => {
      if (previous) URL.revokeObjectURL(previous);
      return null;
    });
    setNewImage(null);
    setRemoveImage(false);
    setImageError(null);
    setCurrentImageUrl(existingUrl);
  };

  const chooseImage = async (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    setImageError(null);
    setIsPreparingImage(true);
    try {
      const prepared = await prepareMenuImage(file);
      if (newImagePreview) URL.revokeObjectURL(newImagePreview);
      setNewImage(prepared);
      setNewImagePreview(URL.createObjectURL(prepared));
      setRemoveImage(false);
    } catch (err: any) {
      setImageError(err?.message || 'This picture could not be used.');
    } finally {
      setIsPreparingImage(false);
    }
  };

  const clearImage = () => {
    if (newImagePreview) URL.revokeObjectURL(newImagePreview);
    setNewImage(null);
    setNewImagePreview(null);
    // Only an existing picture needs removing on the server; a picture just chosen is simply dropped.
    setRemoveImage(!newImage && Boolean(currentImageUrl));
    setImageError(null);
  };

  const shownImage = newImagePreview ?? (removeImage ? '' : currentImageUrl);

  const resetForm = () => {
    resetImage();
    setEditingDeal(null);
    setDealName('');
    setDescription('');
    setPrice('');
    setOriginalPrice('');
    setIsAvailable(true);
    setAiAliases('');
    setSelectedItems([]);
    setGroupName('Special Deals');
    setFieldErrors({});
    setShowItemPicker(false);
    setItemPickerQuery('');
    setEditorOpen(false);
  };

  const openNewDeal = () => {
    resetForm();
    setEditorOpen(true);
  };

  useEffect(() => {
    if (openNewSignal && openNewSignal > lastCreateSignalRef.current) {
      lastCreateSignalRef.current = openNewSignal;
      openNewDeal();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [openNewSignal]);

  const handleEdit = (deal: MenuDeal) => {
    setFieldErrors({});
    setEditorOpen(true);
    setEditingDeal(deal);
    setDealName(deal.name);
    setDescription(deal.description || '');
    setPrice(deal.price.toString());
    setOriginalPrice(deal.original_price ? deal.original_price.toString() : '');
    setIsAvailable(deal.is_available);
    setAiAliases(deal.ai_aliases ? deal.ai_aliases.join(', ') : '');
    setGroupName(deal.group_name || 'Special Deals');
    setSelectedItems(deal.items || []);
    resetImage(deal.image_url || '');
  };

  const handleAddItemToDeal = (menuItemId: string, variantName?: string, variantPrice?: number) => {
    const catalogItem = catalogItems.find((i) => i.id === menuItemId);
    if (!catalogItem) return;

    const trimmedVariant = variantName ? variantName.trim() : undefined;
    const finalPrice = variantPrice !== undefined ? variantPrice : catalogItem.price;

    const existingIndex = selectedItems.findIndex(
      (i) => i.menu_item_id === menuItemId && (i.special_instructions || '') === (trimmedVariant || '')
    );

    if (existingIndex >= 0) {
      const updated = [...selectedItems];
      updated[existingIndex].quantity += 1;
      setSelectedItems(updated);
    } else {
      setSelectedItems([
        ...selectedItems,
        {
          menu_item_id: catalogItem.id,
          name: trimmedVariant ? `${catalogItem.name} (${trimmedVariant})` : catalogItem.name,
          quantity: 1,
          price: finalPrice,
          special_instructions: trimmedVariant,
        },
      ]);
    }
  };

  const handleQuantityChange = (index: number, delta: number) => {
    const updated = selectedItems
      .map((item, idx) => {
        if (idx === index) {
          const newQty = item.quantity + delta;
          return newQty > 0 ? { ...item, quantity: newQty } : null;
        }
        return item;
      })
      .filter(Boolean) as MenuDealItem[];

    setSelectedItems(updated);
  };

  const handleRemoveItem = (index: number) => {
    setSelectedItems(selectedItems.filter((_, idx) => idx !== index));
  };

  const handleVariantChange = (index: number, newVariantName: string) => {
    const item = selectedItems[index];
    if (!item) return;

    const catalogItem = catalogItems.find((c) => c.id === item.menu_item_id);
    const variants = catalogItem?.aiDetails?.variants || (catalogItem as any)?.variants || [];
    const matched = variants.find((v: any) => v.name === newVariantName);

    const updated = [...selectedItems];
    const trimmed = newVariantName ? newVariantName.trim() : undefined;
    const baseName = catalogItem?.name || item.name?.replace(/\s*\([^)]+\)$/, '') || 'Item';

    updated[index] = {
      ...item,
      special_instructions: trimmed,
      name: trimmed ? `${baseName} (${trimmed})` : baseName,
      price: matched
        ? (matched.price_override ?? matched.price ?? catalogItem?.price ?? item.price)
        : (catalogItem?.price ?? item.price),
    };
    setSelectedItems(updated);
  };

  // Calculate auto-suggested original value from selected items
  const calcOriginalPrice = selectedItems.reduce((sum, item) => {
    const itemPrice = item.price ?? 0;
    return sum + itemPrice * item.quantity;
  }, 0);

  const numPrice = parseFloat(price) || 0;
  const numOrigPrice = parseFloat(originalPrice) || calcOriginalPrice;
  const savings = numOrigPrice > numPrice ? numOrigPrice - numPrice : 0;

  const handleSubmitForm = async (e: React.FormEvent) => {
    e.preventDefault();

    // Every missing field is named next to the field and again at Save; nothing is silently refused.
    const problems: { name?: string; price?: string; items?: string } = {};
    if (!dealName.trim()) problems.name = 'Add a name for the deal.';
    if (numPrice <= 0) problems.price = 'Add a deal price above zero.';
    else if (numPrice > MAX_PRICE_PKR) problems.price = MAX_PRICE_MESSAGE;
    if (selectedItems.length === 0) problems.items = 'Add at least one dish to the deal.';
    if (problems.name || problems.price || problems.items) {
      setFieldErrors(problems);
      const firstId = problems.name ? 'deal-name' : problems.items ? 'deal-add-dish' : 'deal-price';
      requestAnimationFrame(() => document.getElementById(firstId)?.focus());
      return;
    }
    setFieldErrors({});

    const payload = {
      name: dealName.trim(),
      description: description.trim() || undefined,
      price: numPrice,
      original_price: numOrigPrice > numPrice ? numOrigPrice : undefined,
      is_available: isAvailable,
      group_name: groupName.trim() || 'Special Deals',
      ai_aliases: aiAliases
        ? aiAliases
            .split(',')
            .map((s) => s.trim())
            .filter(Boolean)
        : undefined,
      items: selectedItems,
    };

    try {
      let savedId = editingDeal?.id;
      if (editingDeal) {
        await updateDealAsync({ id: editingDeal.id, data: payload });
        showToast(`Deal "${dealName}" updated successfully!`);
      } else {
        const created = await createDealAsync(payload);
        savedId = created?.id;
        showToast(`New Deal "${dealName}" created successfully!`);
      }

      // The picture is sent after the deal is saved (a new deal has no id before that). A failed picture does not
      // undo the deal: say so, and the owner can edit the deal to try again.
      if (savedId && (newImage || removeImage)) {
        try {
          if (newImage) {
            await dealsApi.uploadDealImage(savedId, newImage);
          } else {
            await dealsApi.deleteDealImage(savedId);
          }
          await queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
        } catch (imageErr: any) {
          showToast(`The deal was saved, but its picture was not: ${imageErr?.message || 'upload failed'}. Edit the deal to try again.`, 'error');
        }
      }
      resetForm();
      setSelectedGroupFilter('all');
      setSearchQuery('');
    } catch {
      showToast('Failed to save deal. Please try again.', 'error');
    }
  };

  const handleDeleteSingle = (deal: MenuDeal) => {
    // 1. Optimistic instant removal from UI (0ms delay!)
    setHiddenDealIds((prev) => [...prev, deal.id]);
    setSelectedDealIds((prev) => prev.filter((id) => id !== deal.id));
    if (editingDeal?.id === deal.id) resetForm();

    // 2. Trigger 10-second countdown undo toaster
    showDeleteUndoToast({
      itemName: deal.name,
      itemType: 'Deal',
      onUndo: () => {
        setHiddenDealIds((prev) => prev.filter((id) => id !== deal.id));
      },
      onCommit: async () => {
        try {
          await deleteDealAsync(deal.id);
        } catch (err) {
          console.error('Failed to delete deal:', err);
          setHiddenDealIds((prev) => prev.filter((id) => id !== deal.id));
          sonnerToast.error(`Failed to delete deal "${deal.name}". Restored.`);
        }
      },
    });
  };

  const handleBulkDelete = () => {
    if (selectedDealIds.length === 0) return;
    const targetIds = [...selectedDealIds];
    const count = targetIds.length;

    // 1. Optimistic instant removal from UI (0ms delay!)
    setHiddenDealIds((prev) => [...prev, ...targetIds]);
    setSelectedDealIds([]);
    if (editingDeal && targetIds.includes(editingDeal.id)) resetForm();

    // 2. Trigger 10-second countdown undo toaster
    showDeleteUndoToast({
      itemName: `${count} deals`,
      itemType: 'Bulk',
      onUndo: () => {
        setHiddenDealIds((prev) => prev.filter((id) => !targetIds.includes(id)));
      },
      onCommit: async () => {
        try {
          await bulkDeleteDeals(targetIds);
        } catch (err) {
          console.error('Failed bulk delete deals:', err);
          setHiddenDealIds((prev) => prev.filter((id) => !targetIds.includes(id)));
          sonnerToast.error('Failed to delete selected deals. Restored.');
        }
      },
    });
  };

  const filteredDeals = deals.filter((d) => {
    if (hiddenDealIds.includes(d.id)) return false;
    if (selectedGroupFilter !== 'all' && (d.group_name || 'Special Deals') !== selectedGroupFilter) {
      return false;
    }
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      d.name.toLowerCase().includes(q) ||
      d.group_name?.toLowerCase().includes(q) ||
      d.items.some((i) => i.name?.toLowerCase().includes(q))
    );
  });

  const allFilteredIds = filteredDeals.map((d) => d.id);
  const isAllSelected =
    allFilteredIds.length > 0 && allFilteredIds.every((id) => selectedDealIds.includes(id));

  const handleToggleSelectAll = () => {
    if (isAllSelected) {
      setSelectedDealIds(selectedDealIds.filter((id) => !allFilteredIds.includes(id)));
    } else {
      setSelectedDealIds(Array.from(new Set([...selectedDealIds, ...allFilteredIds])));
    }
  };

  const availableCatalogItemsForPicker = catalogItems.filter((item) => {
    if (!item.isAvailable) return false;
    if (!itemPickerQuery) return true;
    const q = itemPickerQuery.toLowerCase();
    return item.name.toLowerCase().includes(q) || item.categoryName?.toLowerCase().includes(q);
  });

  const isSavingDeal = isCreating || isUpdating;
  const dealProblems = [fieldErrors.name, fieldErrors.items, fieldErrors.price].filter(Boolean) as string[];
  const label = 'mb-1.5 block text-sm font-medium text-ink';
  const help = 'mt-1.5 text-sm text-ink-muted';
  const errorText = 'mt-1.5 text-sm text-danger';
  const chip = (active: boolean) =>
    cn(
      'inline-flex min-h-11 shrink-0 items-center whitespace-nowrap rounded-lg border px-3 text-sm font-medium transition-colors sm:min-h-9',
      active ? 'border-ink bg-ink text-paper' : 'border-line bg-paper text-ink hover:bg-counter'
    );

  return (
    <div className="space-y-5" data-testid="deals-page">
      {/* Short-lived confirmation of a server result (field problems are shown next to the fields instead) */}
      {toast && (
        <div
          role={toast.type === 'error' ? 'alert' : 'status'}
          className={cn(
            'fixed bottom-6 right-6 z-[60] flex max-w-sm items-center gap-2 rounded-lg px-4 py-3 text-sm font-medium text-paper shadow-raised',
            toast.type === 'success' ? 'bg-success' : 'bg-danger'
          )}
        >
          {toast.type === 'success' ? <CheckCircle2 className="h-5 w-5 shrink-0" aria-hidden="true" /> : <X className="h-5 w-5 shrink-0" aria-hidden="true" />}
          <span>{toast.message}</span>
        </div>
      )}

      {/* Header: standalone mode keeps heading + description */}
      {!inAppShell && (
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0 space-y-1">
            <h2 className="text-lg font-semibold text-ink">Deals</h2>
            <p className="text-sm text-ink-muted">
              Bundles of dishes sold at one price. They appear on your web menu, and the assistant offers them on WhatsApp.
            </p>
          </div>
          <Button type="button" onClick={openNewDeal} data-testid="deal-new">
            <Plus className="h-4 w-4" aria-hidden="true" />
            New deal
          </Button>
        </div>
      )}

      {/* The list is the page */}
      <section aria-label="Your deals" className="space-y-3 rounded-xl border border-line bg-paper p-4" data-testid="deals-list">
        <div className="flex flex-col gap-2.5 lg:flex-row lg:items-center lg:justify-between">
          <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Filter by group">
            <button type="button" onClick={() => setSelectedGroupFilter('all')} aria-pressed={selectedGroupFilter === 'all'} className={chip(selectedGroupFilter === 'all')}>
              All ({deals.length})
            </button>
            {existingGroups.map((group) => {
              const count = deals.filter((d) => (d.group_name || 'Special Deals') === group).length;
              return (
                <button type="button" key={group} onClick={() => setSelectedGroupFilter(group)} aria-pressed={selectedGroupFilter === group} className={chip(selectedGroupFilter === group)}>
                  {group} ({count})
                </button>
              );
            })}
            <button
              type="button"
              onClick={() => setManageGroupsModalOpen(true)}
              className="inline-flex min-h-11 items-center gap-1.5 rounded-lg px-2 text-sm font-semibold text-accent hover:bg-accent-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9"
            >
              <FolderEdit className="h-4 w-4" aria-hidden="true" /> Manage groups
            </button>
          </div>

          <div className="flex flex-wrap items-center gap-2 lg:shrink-0">
            <SearchInput value={searchQuery} onChange={(e) => setSearchQuery(e.target.value)} placeholder="Search deals" className="w-full sm:w-56" />
            {inAppShell && !hasTopbarNewButton && (
              <Button type="button" onClick={openNewDeal} data-testid="deal-new">
                <Plus className="h-4 w-4" aria-hidden="true" />
                New deal
              </Button>
            )}
          </div>
        </div>

        {filteredDeals.length > 0 && (
          <div className="flex min-h-11 items-center justify-between gap-2 border-y border-line text-sm text-ink-muted">
            <label className="flex min-h-11 cursor-pointer select-none items-center gap-3">
              <input
                type="checkbox"
                checked={isAllSelected}
                onChange={handleToggleSelectAll}
                className="h-5 w-5 cursor-pointer rounded border-line-strong text-accent focus:ring-accent"
              />
              <span>
                {selectedDealIds.length > 0
                  ? `Selected ${selectedDealIds.length} of ${filteredDeals.length} deals`
                  : `Select all deals (${filteredDeals.length})`}
              </span>
            </label>

            {selectedDealIds.length > 0 && (
              <Button type="button" variant="destructive" onClick={handleBulkDelete} disabled={isBulkDeleting}>
                {isBulkDeleting ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Trash2 className="h-4 w-4" aria-hidden="true" />}
                Delete selected ({selectedDealIds.length})
              </Button>
            )}
          </div>
        )}

        {isLoading ? (
          <div className="flex items-center justify-center gap-2 py-12 text-sm text-ink-muted" role="status">
            <Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />
            Loading deals
          </div>
        ) : isError ? (
          <div className="space-y-3 rounded-lg border border-danger/30 bg-danger-soft p-6 text-center" role="alert">
            <h3 className="text-base font-semibold text-danger">
              {(error as any)?.status === 403 ? 'You do not have permission to view deals.' : 'Deals could not be loaded.'}
            </h3>
            <p className="text-sm text-ink-muted">
              {(error as any)?.status === 403 ? 'Ask the restaurant owner for access.' : 'Check your connection, then try again.'}
            </p>
            <Button type="button" variant="outline" onClick={() => refetch()}>
              Try again
            </Button>
          </div>
        ) : filteredDeals.length === 0 ? (
          <div className="space-y-3 rounded-lg border border-dashed border-line-strong p-8 text-center" data-testid="deals-empty">
            {deals.length === 0 ? (
              <>
                <h3 className="text-base font-semibold text-ink">No deals yet</h3>
                <p className="text-sm text-ink-muted">A deal is several dishes sold together at one price.</p>
                {!hasTopbarNewButton && (
                  <Button type="button" onClick={openNewDeal}>
                    <Plus className="h-4 w-4" aria-hidden="true" />
                    Create your first deal
                  </Button>
                )}
              </>
            ) : (
              <>
                <h3 className="text-base font-semibold text-ink">No deal matches</h3>
                <p className="text-sm text-ink-muted">Try another search or group.</p>
                <Button type="button" variant="outline" onClick={() => { setSearchQuery(''); setSelectedGroupFilter('all'); }}>
                  Show all deals
                </Button>
              </>
            )}
          </div>
        ) : (
          <ul className="divide-y divide-line" data-testid="deal-rows">
            {filteredDeals.map((deal) => {
              const isSelected = selectedDealIds.includes(deal.id);
              const dishes = deal.items
                .map((i) => `${i.quantity}× ${i.name || 'Item'}${i.special_instructions && !i.name?.includes(`(${i.special_instructions})`) ? ` (${i.special_instructions})` : ''}`)
                .join(', ');
              return (
                <li key={deal.id} className="flex items-start gap-3 py-3" data-testid="deal-row">
                  <label className="-m-1 flex h-11 w-11 shrink-0 cursor-pointer items-center justify-center">
                    <input
                      type="checkbox"
                      checked={isSelected}
                      aria-label={`Select ${deal.name}`}
                      onChange={(e) => {
                        if (e.target.checked) setSelectedDealIds([...selectedDealIds, deal.id]);
                        else setSelectedDealIds(selectedDealIds.filter((id) => id !== deal.id));
                      }}
                      className="h-5 w-5 cursor-pointer rounded border-line-strong text-accent focus:ring-accent"
                    />
                  </label>

                  <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                      <h3 className={cn('text-base font-semibold', deal.is_available ? 'text-ink' : 'text-ink-muted')}>{deal.name}</h3>
                      <p className="whitespace-nowrap text-base font-bold tabular-nums text-ink">
                        {formatPKR(deal.price)}
                        {deal.original_price && deal.original_price > deal.price && (
                          <span className="ml-2 text-sm font-normal text-ink-muted line-through">{formatPKR(deal.original_price)}</span>
                        )}
                      </p>
                    </div>
                    <p className="text-sm text-ink-muted">
                      {deal.group_name || 'Special Deals'} · {deal.items.length} {deal.items.length === 1 ? 'dish' : 'dishes'}
                      {deal.savings && deal.savings > 0 ? <span className="text-success"> · Saves {formatPKR(deal.savings)}</span> : null}
                    </p>
                    {dishes && <p className="mt-0.5 text-sm text-ink">{dishes}</p>}
                    {deal.description && <p className="mt-0.5 text-sm text-ink-muted">{deal.description}</p>}

                    <div className="mt-2 flex items-center justify-between gap-2">
                      <label className="inline-flex min-h-11 items-center gap-2 text-sm text-ink sm:min-h-9">
                        <Switch
                          checked={deal.is_available}
                          onCheckedChange={() => toggleAvailability(deal.id)}
                          aria-label={`${deal.name} available to order`}
                          className="relative before:absolute before:-inset-y-3 before:inset-x-0 before:content-['']"
                        />
                        <span className={deal.is_available ? 'text-ink' : 'text-warning'}>{deal.is_available ? 'Available' : 'Not available'}</span>
                      </label>
                      <div className="flex shrink-0 items-center gap-1">
                      <Button type="button" variant="outline" aria-label={`Edit ${deal.name}`} onClick={() => handleEdit(deal)}>
                        <Edit className="h-4 w-4" aria-hidden="true" />
                        Edit
                      </Button>
                      <Button
                        type="button"
                        variant="ghost"
                        onClick={() => handleDeleteSingle(deal)}
                        disabled={deletingDealId === deal.id}
                        aria-label={`Delete ${deal.name}`}
                        className="w-11 px-0 text-ink-muted hover:bg-danger-soft hover:text-danger sm:w-9"
                      >
                        {deletingDealId === deal.id ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Trash2 className="h-4 w-4" aria-hidden="true" />}
                      </Button>
                      </div>
                    </div>
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </section>

      {/* The editor: a full-height sheet on phones, a side panel on desktop, Save always visible */}
      <Sheet open={editorOpen} onOpenChange={(open) => { if (!open) resetForm(); }}>
        <SheetContent side="right" className="flex w-full flex-col gap-0 overflow-hidden p-0 sm:max-w-xl" data-testid="deal-editor-sheet">
          <div className="shrink-0 border-b border-line bg-paper px-4 pb-4 pt-4 pr-16 sm:px-6">
            <SheetTitle className="text-xl font-bold text-ink">{editingDeal ? 'Edit deal' : 'New deal'}</SheetTitle>
            <SheetDescription className="mt-1 text-sm text-ink-muted">
              {editingDeal ? editingDeal.name : 'Choose the dishes and one price for them together.'}
            </SheetDescription>
          </div>

          <form id="deal-form" onSubmit={handleSubmitForm} noValidate className="min-h-0 flex-1 space-y-6 overflow-y-auto overscroll-contain px-4 py-5 sm:px-6">
            <section aria-labelledby="deal-basics" className="space-y-4">
              <h3 id="deal-basics" className="text-base font-semibold text-ink">Basics</h3>

              <div>
                <label htmlFor="deal-name" className={label}>Name</label>
                <input
                  id="deal-name"
                  type="text"
                  placeholder="e.g. Midnight Deal 1, Family Feast Combo"
                  value={dealName}
                  onChange={(e) => { setDealName(e.target.value); if (fieldErrors.name) setFieldErrors((p) => ({ ...p, name: undefined })); }}
                  aria-invalid={Boolean(fieldErrors.name)}
                  aria-describedby={fieldErrors.name ? 'deal-name-error' : undefined}
                  className={cn('control mt-0', fieldErrors.name && 'border-danger')}
                />
                {fieldErrors.name && <p id="deal-name-error" className={errorText}>{fieldErrors.name}</p>}
              </div>

              <div>
                <div className="mb-1.5 flex items-center justify-between gap-2">
                  <label htmlFor="deal-group" className="block text-sm font-medium text-ink">Group</label>
                  <button
                    type="button"
                    onClick={() => setManageGroupsModalOpen(true)}
                    className="inline-flex min-h-11 items-center gap-1.5 rounded-lg px-2 text-sm font-semibold text-accent hover:bg-accent-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9"
                  >
                    <FolderEdit className="h-4 w-4" aria-hidden="true" /> Manage groups
                  </button>
                </div>
                <select id="deal-group" value={groupName} onChange={(e) => setGroupName(e.target.value)} className="control mt-0">
                  {existingGroups.map((g) => (
                    <option key={g} value={g}>{g}</option>
                  ))}
                </select>
                <p className={help}>Groups organise deals on your web menu.</p>
              </div>

              <div>
                <span className={label}>Picture</span>
                <div className="flex items-center gap-3">
                  {shownImage ? (
                    <img src={shownImage} alt="Deal picture" className="h-20 w-20 shrink-0 rounded-lg border border-line object-cover" />
                  ) : (
                    <div className="flex h-20 w-20 shrink-0 items-center justify-center rounded-lg border border-dashed border-line-strong text-ink-subtle">
                      <ImagePlus className="h-6 w-6" aria-hidden="true" />
                    </div>
                  )}
                  <div className="space-y-1.5">
                    <div className="flex flex-wrap items-center gap-2">
                      <input
                        ref={imageInput}
                        type="file"
                        accept={MENU_IMAGE_TYPES.join(',')}
                        onChange={chooseImage}
                        className="hidden"
                        data-testid="deal-image-input"
                      />
                      <Button type="button" variant="outline" disabled={isPreparingImage} onClick={() => imageInput.current?.click()}>
                        {isPreparingImage ? 'Preparing...' : shownImage ? 'Replace picture' : 'Upload picture'}
                      </Button>
                      {shownImage && (
                        <Button type="button" variant="ghost" onClick={clearImage} className="text-danger hover:bg-danger-soft hover:text-danger">
                          <Trash2 className="h-4 w-4" aria-hidden="true" />
                          Remove
                        </Button>
                      )}
                    </div>
                    <p className="text-sm text-ink-muted">JPG, PNG or WebP. It is resized automatically and shown on your web menu.</p>
                    {imageError && <p className="text-sm text-danger" role="alert">{imageError}</p>}
                  </div>
                </div>
              </div>
            </section>

            <section aria-labelledby="deal-dishes" className="space-y-3 border-t border-line pt-5">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 id="deal-dishes" className="text-base font-semibold text-ink">Dishes in this deal</h3>
                <Button
                  id="deal-add-dish"
                  type="button"
                  variant="outline"
                  onClick={() => setShowItemPicker(!showItemPicker)}
                  aria-expanded={showItemPicker}
                  aria-describedby={fieldErrors.items ? 'deal-items-error' : undefined}
                >
                  <Plus className="h-4 w-4" aria-hidden="true" /> Add item to deal
                </Button>
              </div>

              {showItemPicker && (
                <div ref={itemPickerRef} className="space-y-2 rounded-lg border border-line bg-counter p-3" data-testid="deal-item-picker">
                  <div className="flex items-center justify-between">
                    <span className="text-sm font-semibold text-ink">Choose dishes (tap as many as you need)</span>
                    <Button type="button" variant="ghost" onClick={() => setShowItemPicker(false)} aria-label="Close dish picker" className="w-11 px-0 sm:w-9">
                      <X className="h-4 w-4" aria-hidden="true" />
                    </Button>
                  </div>
                  <input
                    type="text"
                    placeholder="Search dishes"
                    aria-label="Search dishes"
                    value={itemPickerQuery}
                    onChange={(e) => setItemPickerQuery(e.target.value)}
                    className="control mt-0"
                  />
                  <ul className="max-h-72 space-y-2 overflow-y-auto">
                    {availableCatalogItemsForPicker.length === 0 ? (
                      <li className="p-3 text-center text-sm text-ink-muted">No dishes found.</li>
                    ) : (
                      availableCatalogItemsForPicker.map((item) => {
                        const variants = item.aiDetails?.variants || (item as any).variants || [];
                        const hasVariants = variants.length > 0;
                        const existingBase = selectedItems.find((i) => i.menu_item_id === item.id && !i.special_instructions);

                        return (
                          <li key={item.id} className="space-y-2 rounded-lg border border-line bg-paper p-3">
                            <div className="flex items-center justify-between gap-2">
                              <div className="min-w-0">
                                <p className="truncate text-sm font-semibold text-ink">{item.name}</p>
                                <p className="text-sm tabular-nums text-ink-muted">{formatPKR(item.price)}</p>
                              </div>
                              {!hasVariants && (
                                <Button
                                  type="button"
                                  variant={existingBase ? 'default' : 'outline'}
                                  onClick={() => handleAddItemToDeal(item.id)}
                                  aria-label={existingBase ? `Add another ${item.name} (${existingBase.quantity} in deal)` : undefined}
                                >
                                  {existingBase ? (
                                    <>
                                      <Check className="h-4 w-4" aria-hidden="true" /> {existingBase.quantity}×
                                    </>
                                  ) : (
                                    <>
                                      <Plus className="h-4 w-4" aria-hidden="true" /> Add
                                    </>
                                  )}
                                </Button>
                              )}
                            </div>

                            {hasVariants && (
                              <div className="border-t border-line pt-2">
                                <p className="mb-1.5 text-sm text-ink-muted">Choose a size</p>
                                <div className="flex flex-wrap gap-2">
                                  {variants.map((v: any) => {
                                    const existingVar = selectedItems.find((i) => i.menu_item_id === item.id && i.special_instructions === v.name);
                                    const vPrice = v.price_override ?? v.price ?? item.price;
                                    return (
                                      <Button
                                        key={v.id || v.name}
                                        type="button"
                                        variant={existingVar ? 'default' : 'outline'}
                                        onClick={() => handleAddItemToDeal(item.id, v.name, vPrice)}
                                      >
                                        <span>{v.name}</span>
                                        <span className="tabular-nums opacity-80">{formatPKR(vPrice)}</span>
                                        {existingVar ? <span className="tabular-nums">· {existingVar.quantity}×</span> : <Plus className="h-4 w-4" aria-hidden="true" />}
                                      </Button>
                                    );
                                  })}
                                </div>
                              </div>
                            )}
                          </li>
                        );
                      })
                    )}
                  </ul>
                </div>
              )}

              {selectedItems.length === 0 ? (
                <p className={cn('rounded-lg border border-dashed p-4 text-center text-sm', fieldErrors.items ? 'border-danger text-danger' : 'border-line-strong text-ink-muted')}>
                  No dishes yet. Use Add item to deal to choose them.
                </p>
              ) : (
                <ul className="divide-y divide-line rounded-lg border border-line" data-testid="deal-selected-items">
                  {selectedItems.map((item, index) => {
                    const catalogItem = catalogItems.find((c) => c.id === item.menu_item_id);
                    const variants = catalogItem?.aiDetails?.variants || (catalogItem as any)?.variants || [];
                    const hasVariants = variants.length > 0;
                    const baseName = catalogItem?.name || item.name?.replace(/\s*\([^)]+\)$/, '') || item.name;

                    return (
                      <li key={`${item.menu_item_id}_${item.special_instructions || ''}_${index}`} className="space-y-2 p-3">
                        <div className="flex items-baseline justify-between gap-2">
                          <span className="min-w-0 truncate text-sm font-semibold text-ink">{baseName}</span>
                          <span className="whitespace-nowrap text-sm tabular-nums text-ink-muted">{formatPKR(item.price || catalogItem?.price || 0)}</span>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                          {hasVariants ? (
                            <select
                              value={item.special_instructions || ''}
                              onChange={(e) => handleVariantChange(index, e.target.value)}
                              aria-label={`Size of ${baseName}`}
                              className="control mt-0 w-auto min-w-40 flex-1"
                            >
                              <option value="">Choose a size</option>
                              {variants.map((v: any) => (
                                <option key={v.id || v.name} value={v.name}>
                                  {v.name} ({formatPKR(v.price_override ?? v.price ?? catalogItem?.price ?? 0)})
                                </option>
                              ))}
                            </select>
                          ) : item.special_instructions ? (
                            <span className="text-sm text-ink-muted">{item.special_instructions}</span>
                          ) : null}

                          <div className="ml-auto flex items-center rounded-lg border border-line" role="group" aria-label={`Quantity of ${baseName}`}>
                            <button
                              type="button"
                              onClick={() => handleQuantityChange(index, -1)}
                              aria-label={`One fewer ${baseName}`}
                              className="flex h-11 w-11 items-center justify-center text-base font-semibold text-ink hover:bg-counter sm:h-9 sm:w-9"
                            >
                              −
                            </button>
                            <span className="min-w-8 text-center text-sm font-semibold tabular-nums text-ink" aria-live="polite">{item.quantity}</span>
                            <button
                              type="button"
                              onClick={() => handleQuantityChange(index, 1)}
                              aria-label={`One more ${baseName}`}
                              className="flex h-11 w-11 items-center justify-center text-base font-semibold text-ink hover:bg-counter sm:h-9 sm:w-9"
                            >
                              +
                            </button>
                          </div>
                          <Button
                            type="button"
                            variant="ghost"
                            onClick={() => handleRemoveItem(index)}
                            aria-label={`Remove ${baseName} from the deal`}
                            title="Remove item"
                            className="w-11 px-0 text-ink-muted hover:bg-danger-soft hover:text-danger sm:w-9"
                          >
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                          </Button>
                        </div>
                      </li>
                    );
                  })}
                </ul>
              )}
              {fieldErrors.items && <p id="deal-items-error" className={errorText}>{fieldErrors.items}</p>}
            </section>

            <section aria-labelledby="deal-price-title" className="space-y-4 border-t border-line pt-5">
              <h3 id="deal-price-title" className="text-base font-semibold text-ink">Price</h3>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                  <label htmlFor="deal-price" className={label}>Deal price (PKR)</label>
                  <input
                    id="deal-price"
                    type="number"
                    inputMode="numeric"
                    min="0"
                    max={MAX_PRICE_PKR}
                    step="1"
                    placeholder="699"
                    value={price}
                    onChange={(e) => { setPrice(e.target.value); if (fieldErrors.price) setFieldErrors((p) => ({ ...p, price: undefined })); }}
                    aria-invalid={Boolean(fieldErrors.price)}
                    aria-describedby={fieldErrors.price ? 'deal-price-error' : undefined}
                    className={cn('control mt-0 tabular-nums', fieldErrors.price && 'border-danger')}
                  />
                  {fieldErrors.price && <p id="deal-price-error" className={errorText}>{fieldErrors.price}</p>}
                </div>
                <div>
                  <label htmlFor="deal-original-price" className={label}>Price without the deal (optional)</label>
                  <input
                    id="deal-original-price"
                    type="number"
                    inputMode="numeric"
                    min="0"
                    max={MAX_PRICE_PKR}
                    step="1"
                    placeholder={calcOriginalPrice ? calcOriginalPrice.toString() : '950'}
                    value={originalPrice}
                    onChange={(e) => setOriginalPrice(e.target.value)}
                    aria-describedby="deal-original-help"
                    className="control mt-0 tabular-nums"
                  />
                  <p id="deal-original-help" className={help}>Leave empty to use the dishes&apos; own prices added up.</p>
                </div>
              </div>

              {numPrice > 0 && (
                <p className="flex flex-wrap items-baseline justify-between gap-2 rounded-lg border border-line bg-counter px-3 py-2 text-sm" data-testid="deal-price-preview">
                  <span className="text-ink-muted">Customers see</span>
                  <span className="tabular-nums text-ink">
                    {numOrigPrice > numPrice && <span className="mr-2 text-ink-muted line-through">{formatPKR(numOrigPrice)}</span>}
                    <span className="font-semibold">{formatPKR(numPrice)}</span>
                    {savings > 0 && <span className="ml-2 font-semibold text-success">Saves {formatPKR(savings)}</span>}
                  </span>
                </p>
              )}
            </section>

            <section aria-labelledby="deal-more" className="space-y-4 border-t border-line pt-5">
              <h3 id="deal-more" className="text-base font-semibold text-ink">On WhatsApp</h3>
              <div>
                <label htmlFor="deal-aliases" className={label}>Words customers use for it</label>
                <input
                  id="deal-aliases"
                  type="text"
                  placeholder="e.g. deal 1, midnight deal, zinger combo"
                  value={aiAliases}
                  onChange={(e) => setAiAliases(e.target.value)}
                  aria-describedby="deal-aliases-help"
                  className="control mt-0"
                />
                <p id="deal-aliases-help" className={help}>Separate them with commas. The WhatsApp assistant uses them to recognise this deal.</p>
              </div>
              <label className="flex min-h-11 items-center justify-between gap-3">
                <span className="text-sm font-medium text-ink">Available to order</span>
                <Switch
                  checked={isAvailable}
                  onCheckedChange={setIsAvailable}
                  aria-label="Deal available to order"
                  className="relative before:absolute before:-inset-y-3 before:inset-x-0 before:content-['']"
                />
              </label>
            </section>
          </form>

          {/* Pinned at the bottom: what is missing, and the one action */}
          <div className="shrink-0 space-y-3 border-t border-line bg-paper px-4 py-3 sm:px-6" data-testid="deal-editor-actions">
            {dealProblems.length > 0 && (
              <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft px-3 py-2 text-sm text-danger" data-testid="deal-problems">
                <ul className="space-y-0.5">{dealProblems.map((msg) => <li key={msg}>{msg}</li>)}</ul>
              </div>
            )}
            <div className="flex gap-2">
              <Button type="button" variant="outline" disabled={isSavingDeal} onClick={resetForm}>
                Cancel
              </Button>
              <Button type="submit" form="deal-form" disabled={isSavingDeal} className="flex-1" data-testid="deal-save">
                {isSavingDeal ? (
                  <>
                    <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                    Saving
                  </>
                ) : editingDeal ? (
                  'Update deal offer'
                ) : (
                  'Save & publish deal'
                )}
              </Button>
            </div>
          </div>
        </SheetContent>
      </Sheet>

      {/* Manage Deal Groups Modal */}
      <ManageDealGroupsModal
        isOpen={manageGroupsModalOpen}
        onClose={() => setManageGroupsModalOpen(false)}
        groups={existingGroups}
        deals={deals}
        onRenameGroup={async (oldGroup, newGroup) => {
          await renameGroupAsync({ oldGroup, newGroup });
          saveCustomGroups(
            customGroups.map((g) => (g === oldGroup ? newGroup : g))
          );
          if (groupName === oldGroup) setGroupName(newGroup);
          if (selectedGroupFilter === oldGroup) setSelectedGroupFilter(newGroup);
          showToast(`Group "${oldGroup}" renamed to "${newGroup}"`);
        }}
        onDeleteGroup={async (groupNameToDelete, deleteDeals) => {
          await deleteGroupAsync({ groupName: groupNameToDelete, deleteDeals });
          saveCustomGroups(
            customGroups.filter((g) => g !== groupNameToDelete)
          );
          if (groupName === groupNameToDelete) setGroupName('Special Deals');
          if (selectedGroupFilter === groupNameToDelete) setSelectedGroupFilter('all');
          showToast(`Group "${groupNameToDelete}" deleted`);
        }}
        onGroupAdded={async (newGroup) => {
          await createGroupAsync(newGroup);
          const updated = Array.from(new Set([...customGroups, newGroup]));
          saveCustomGroups(updated);
          setGroupName(newGroup);
          showToast(`Created new group "${newGroup}" and selected it for your deal.`);
        }}
      />
    </div>
  );
}
