import { useState, useRef, useEffect } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { dealsApi } from '../../api/deals.api';
import { MENU_IMAGE_TYPES, prepareMenuImage } from '../../lib/menuImage';
import { useDeals } from '../../hooks/useDeals';
import { useCatalog } from '../../hooks/useCatalog';
import { MenuDeal, MenuDealItem } from '../../types';
import { Button } from '../../components/ui/button';
import { Switch } from '../../components/ui/switch';
import { SearchInput } from '../../components/shared/SearchInput';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';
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
  Package,
  Check,
  ChevronRight,
  Tag,
  FolderEdit,
  Layers,
  AlertCircle,
  ImagePlus,
} from 'lucide-react';

interface DealsManagementSectionProps {
  onBackToMenu: () => void;
}

// onBackToMenu is kept for callers; the Menu page's Dishes / Deals switch now does the job.
export function DealsManagementSection(_props: DealsManagementSectionProps) {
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
  };

  const handleEdit = (deal: MenuDeal) => {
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

    if (!dealName.trim()) {
      showToast('Please enter a Deal Name.', 'error');
      return;
    }

    if (numPrice <= 0) {
      showToast('Deal price must be greater than zero.', 'error');
      return;
    }

    if (selectedItems.length === 0) {
      showToast('Please add at least one item to this deal.', 'error');
      return;
    }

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

  return (
    <div className="space-y-6">
      {/* Toast Notification */}
      {toast && (
        <div
          className={cn(
            'fixed bottom-6 right-6 z-50 flex items-center gap-2 px-4 py-3 rounded-xl text-white text-sm font-medium shadow-raised transition-colors duration-300 animate-in fade-in slide-in-from-bottom-5',
            toast.type === 'success' ? 'bg-success' : 'bg-danger'
          )}
        >
          {toast.type === 'success' ? <CheckCircle2 className="w-5 h-5" /> : <X className="w-5 h-5" />}
          <span>{toast.message}</span>
        </div>
      )}

      {/* Header */}
      <div className="space-y-1">
        <h2 className="text-lg font-semibold text-ink">Deals</h2>
        <p className="text-sm text-ink-muted">
          Bundles of dishes sold at one price. They appear on your web menu, and the assistant offers them on WhatsApp.
        </p>
      </div>

      {/* 2-COLUMN MAIN CONTENT (Option B Layout) */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {/* LEFT COLUMN: Add / Edit Deal Form (5 Cols) */}
        <div className="lg:col-span-5 bg-paper rounded-2xl border border-line p-6 shadow-sm flex flex-col justify-between">
          <form onSubmit={handleSubmitForm} className="space-y-5">
            <div className="flex items-center justify-between border-b border-line/40 pb-3">
              <h2 className="text-sm font-semibold text-ink flex items-center gap-2">
                {editingDeal ? `Edit ${editingDeal.name}` : 'New deal'}
              </h2>
              {editingDeal && (
                <Button
                  type="button"
                  variant="ghost"
                  size="sm"
                  onClick={resetForm}
                  className="text-xs text-ink-muted hover:text-ink"
                >
                  <X className="w-3.5 h-3.5 mr-1" /> Start over
                </Button>
              )}
            </div>

            {/* Group Selection */}
            <div>
              <div className="flex items-center justify-between mb-1.5">
                <label className="text-xs font-medium text-ink flex items-center gap-1">
                  <Tag className="w-3.5 h-3.5 text-warning" /> Group
                </label>
                <button
                  type="button"
                  onClick={() => setManageGroupsModalOpen(true)}
                  className="inline-flex min-h-11 items-center gap-1 rounded-lg px-2 text-sm font-semibold text-accent hover:bg-accent-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9"
                >
                  <FolderEdit className="w-3.5 h-3.5" /> Manage groups
                </button>
              </div>

              <select
                value={groupName}
                onChange={(e) => setGroupName(e.target.value)}
                className="w-full px-3 py-2.5 rounded-xl bg-paper border border-line text-ink text-sm font-medium focus:outline-none focus:ring-2 focus:ring-accent/30 focus:border-accent"
              >
                {existingGroups.map((g) => (
                  <option key={g} value={g}>
                    {g}
                  </option>
                ))}
              </select>
            </div>

            {/* Name */}
            <div>
              <label className="block text-xs font-medium text-ink mb-1">
                Name <span className="text-danger">*</span>
              </label>
              <input
                type="text"
                placeholder="e.g. Midnight Deal 1, Family Feast Combo"
                value={dealName}
                onChange={(e) => setDealName(e.target.value)}
                className="w-full px-3.5 py-2.5 rounded-xl bg-paper border border-line text-ink text-sm focus:outline-none focus:ring-2 focus:ring-accent/30 focus:border-accent"
                required
              />
            </div>

            {/* Deal Picture */}
            <div>
              <label className="block text-xs font-medium text-ink mb-1">Picture</label>
              <div className="flex items-center gap-3">
                {shownImage ? (
                  <img
                    src={shownImage}
                    alt="Deal picture"
                    className="w-20 h-20 rounded-xl object-cover border border-line shrink-0"
                  />
                ) : (
                  <div className="w-20 h-20 rounded-xl border border-dashed border-line bg-paper flex items-center justify-center shrink-0 text-ink-muted">
                    <ImagePlus className="w-6 h-6" />
                  </div>
                )}
                <div className="space-y-1.5">
                  <div className="flex items-center gap-2">
                    <input
                      ref={imageInput}
                      type="file"
                      accept={MENU_IMAGE_TYPES.join(',')}
                      onChange={chooseImage}
                      className="hidden"
                      data-testid="deal-image-input"
                    />
                    <Button
                      type="button"
                      variant="outline"
                      disabled={isPreparingImage}
                      onClick={() => imageInput.current?.click()}
                      className="h-9 px-3 text-xs rounded-xl font-semibold"
                    >
                      {isPreparingImage ? 'Preparing...' : shownImage ? 'Replace picture' : 'Upload picture'}
                    </Button>
                    {shownImage && (
                      <button
                        type="button"
                        onClick={clearImage}
                        className="text-xs text-danger hover:underline font-semibold flex items-center gap-0.5 cursor-pointer"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                        Remove
                      </button>
                    )}
                  </div>
                  <p className="text-xs text-ink-muted">JPG, PNG or WebP. It is resized automatically and shown on your web menu.</p>
                  {imageError && <p className="text-xs text-danger" role="alert">{imageError}</p>}
                </div>
              </div>
            </div>

            {/* Included Items Picker */}
            <div>
              <div className="flex items-center justify-between mb-1.5">
                <label className="text-xs font-medium text-ink flex items-center gap-1">
                  <Package className="w-3.5 h-3.5 text-warning" /> Dishes in this deal <span className="text-danger">*</span>
                </label>
                <div className="relative">
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => setShowItemPicker(!showItemPicker)}
                    className="h-7 text-xs border-accent/30 text-warning hover:bg-accent-strong/10 font-semibold"
                  >
                    <Plus className="w-3.5 h-3.5 mr-1" /> Add item to deal
                  </Button>

                  {/* Dropdown Item Selector */}
                  {showItemPicker && (
                    <div
                      ref={itemPickerRef}
                      className="absolute right-0 top-full mt-1.5 z-50 w-80 bg-paper border border-line rounded-2xl shadow-raised p-3 space-y-2 animate-in fade-in zoom-in-95"
                    >
                      <div className="flex items-center justify-between pb-2 border-b border-line">
                        <span className="text-xs font-bold text-ink">Select Menu Items (Click multiple)</span>
                        <button type="button" onClick={() => setShowItemPicker(false)} className="p-1 hover:bg-counter rounded-lg">
                          <X className="w-4 h-4 text-ink-subtle hover:text-ink" />
                        </button>
                      </div>
                      <input
                        type="text"
                        placeholder="Search item..."
                        value={itemPickerQuery}
                        onChange={(e) => setItemPickerQuery(e.target.value)}
                        className="w-full px-3 py-1.5 text-xs rounded-xl bg-counter border border-line text-ink focus:outline-none"
                      />
                      <div className="max-h-60 overflow-y-auto space-y-1.5 pr-0.5">
                        {availableCatalogItemsForPicker.length === 0 ? (
                          <p className="text-xs text-ink-subtle p-3 text-center">No menu items found.</p>
                        ) : (
                          availableCatalogItemsForPicker.map((item) => {
                            const variants = item.aiDetails?.variants || (item as any).variants || [];
                            const hasVariants = variants.length > 0;
                            const existingBase = selectedItems.find(
                              (i) => i.menu_item_id === item.id && !i.special_instructions
                            );

                            return (
                              <div
                                key={item.id}
                                className="w-full p-2.5 rounded-xl text-xs border border-line bg-counter space-y-2"
                              >
                                <div className="flex items-center justify-between gap-2">
                                  <div className="truncate pr-1">
                                    <p className="font-semibold text-ink truncate">{item.name}</p>
                                    <p className="text-xs text-ink-subtle ">Base: {formatPKR(item.price)}</p>
                                  </div>

                                  {!hasVariants && (
                                    <button
                                      type="button"
                                      onClick={() => handleAddItemToDeal(item.id)}
                                      className={cn(
                                        "px-2.5 py-1 rounded-lg font-medium text-xs flex items-center gap-1 transition-colors cursor-pointer",
                                        existingBase
                                          ? "bg-accent text-white font-bold shadow-sm"
                                          : "bg-counter text-ink hover:bg-accent-strong hover:text-white"
                                      )}
                                    >
                                      {existingBase ? (
                                        <>
                                          <Check className="w-3 h-3" /> {existingBase.quantity}x
                                        </>
                                      ) : (
                                        <>
                                          <Plus className="w-3 h-3" /> Add
                                        </>
                                      )}
                                    </button>
                                  )}
                                </div>

                                {/* Variation / Size Option Chips */}
                                {hasVariants && (
                                  <div className="pt-1.5 border-t border-line">
                                    <div className="text-xs font-semibold text-warning mb-1 flex items-center gap-1">
                                      <Layers className="w-3 h-3" />
                                      <span>Choose Size / Variation:</span>
                                    </div>
                                    <div className="flex flex-wrap gap-1.5">
                                      {variants.map((v: any) => {
                                        const existingVar = selectedItems.find(
                                          (i) => i.menu_item_id === item.id && i.special_instructions === v.name
                                        );
                                        const vPrice = v.price_override ?? v.price ?? item.price;
                                        return (
                                          <button
                                            key={v.id || v.name}
                                            type="button"
                                            onClick={() => handleAddItemToDeal(item.id, v.name, vPrice)}
                                            className={cn(
                                              "px-2 py-1 rounded-lg text-xs font-medium border flex items-center gap-1 transition-colors cursor-pointer",
                                              existingVar
                                                ? "bg-accent text-white border-accent font-bold shadow-sm"
                                                : "bg-paper text-ink border-line hover:border-line-strong hover:bg-warning-soft"
                                            )}
                                          >
                                            <span>{v.name}</span>
                                            <span className="text-xs opacity-80">
                                              ({formatPKR(vPrice)})
                                            </span>
                                            {existingVar ? (
                                              <span className="ml-0.5 bg-black/25 rounded px-1 text-xs font-bold">
                                                {existingVar.quantity}x
                                              </span>
                                            ) : (
                                              <Plus className="w-2.5 h-2.5 ml-0.5 opacity-70" />
                                            )}
                                          </button>
                                        );
                                      })}
                                    </div>
                                  </div>
                                )}
                              </div>
                            );
                          })
                        )}
                      </div>
                    </div>
                  )}
                </div>
              </div>

              {/* Selected Items List */}
              <div className="space-y-2 min-h-[90px] p-3 rounded-xl bg-paper border border-line/60">
                {selectedItems.length === 0 ? (
                  <div className="text-center py-4">
                    <p className="text-xs text-ink-muted">No items attached yet.</p>
                    <p className="text-xs text-ink-muted/70 mt-0.5">Use "Add item to deal" to choose the dishes in this deal.</p>
                  </div>
                ) : (
                  selectedItems.map((item, index) => {
                    const catalogItem = catalogItems.find((c) => c.id === item.menu_item_id);
                    const variants = catalogItem?.aiDetails?.variants || (catalogItem as any)?.variants || [];
                    const hasVariants = variants.length > 0;

                    return (
                      <div
                        key={`${item.menu_item_id}_${item.special_instructions || ''}_${index}`}
                        className="flex flex-col sm:flex-row sm:items-center justify-between p-2.5 rounded-xl bg-paper border border-line/40 text-xs gap-2"
                      >
                        <div className="flex items-center gap-2 min-w-0 flex-wrap">
                          <Package className="w-3.5 h-3.5 text-warning shrink-0" />
                          <span className="font-semibold text-ink truncate">
                            {catalogItem?.name || item.name?.replace(/\s*\([^)]+\)$/, '') || item.name}
                          </span>

                          {/* Variation / Size Dropdown or Badge */}
                          {hasVariants ? (
                            <select
                              value={item.special_instructions || ''}
                              onChange={(e) => handleVariantChange(index, e.target.value)}
                              className="text-xs py-0.5 px-2 rounded-lg bg-accent/10 text-warning border border-accent/30 font-bold cursor-pointer focus:outline-none"
                            >
                              <option value="">Choose Size / Variant</option>
                              {variants.map((v: any) => (
                                <option key={v.id || v.name} value={v.name}>
                                  {v.name} ({formatPKR(v.price_override ?? v.price ?? catalogItem?.price ?? 0)})
                                </option>
                              ))}
                            </select>
                          ) : item.special_instructions ? (
                            <span className="px-1.5 py-0.5 rounded-md bg-accent/10 text-warning border border-accent/30 text-xs font-bold">
                              {item.special_instructions}
                            </span>
                          ) : null}

                          <span className="text-xs text-ink-muted shrink-0">
                            {formatPKR(item.price || catalogItem?.price || 0)}
                          </span>
                        </div>

                        <div className="flex items-center gap-3 shrink-0 self-end sm:self-auto">
                          {/* Quantity Counter */}
                          <div className="flex items-center border border-line rounded-md bg-paper">
                            <button
                              type="button"
                              onClick={() => handleQuantityChange(index, -1)}
                              className="px-2 py-0.5 text-ink hover:bg-line/40 rounded-l text-xs font-bold"
                            >
                              -
                            </button>
                            <span className="px-2.5 py-0.5 text-xs font-bold text-ink min-w-[24px] text-center">
                              {item.quantity}
                            </span>
                            <button
                              type="button"
                              onClick={() => handleQuantityChange(index, 1)}
                              className="px-2 py-0.5 text-ink hover:bg-line/40 rounded-r text-xs font-bold"
                            >
                              +
                            </button>
                          </div>

                          <button
                            type="button"
                            onClick={() => handleRemoveItem(index)}
                            className="p-1 text-ink-muted hover:text-danger hover:bg-danger/10 rounded transition-colors"
                            title="Remove item"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        </div>
                      </div>
                    );
                  })
                )}
              </div>
            </div>

            {/* Pricing Section (Selling Price vs Struck-through Price) */}
            <div className="grid grid-cols-2 gap-4">
              <div>
                <label className="block text-xs font-medium text-ink mb-1">
                  Deal price (PKR) <span className="text-danger">*</span>
                </label>
                <input
                  type="number"
                  step="1"
                  placeholder="699"
                  value={price}
                  onChange={(e) => setPrice(e.target.value)}
                  className="w-full px-3.5 py-2.5 rounded-xl bg-paper border border-line text-ink text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-accent/30 focus:border-accent"
                  required
                />
              </div>

              <div>
                <label className="block text-xs font-medium text-ink mb-1">
                  Price without the deal (optional)
                </label>
                <input
                  type="number"
                  step="1"
                  placeholder={calcOriginalPrice ? calcOriginalPrice.toString() : '950'}
                  value={originalPrice}
                  onChange={(e) => setOriginalPrice(e.target.value)}
                  className="w-full px-3.5 py-2.5 rounded-xl bg-paper border border-line text-ink text-sm focus:outline-none focus:ring-2 focus:ring-accent/30 focus:border-accent"
                />
              </div>
            </div>

            {/* Savings Badge Auto-Preview */}
            {numPrice > 0 && (
              <div className="p-3 rounded-xl bg-accent/10 border border-accent/30 flex items-center justify-between text-xs">
                <span className="text-ink">Customer Pricing Summary:</span>
                <span className="font-semibold text-accent-strong flex items-center gap-1">
                  {numOrigPrice > numPrice ? (
                    <>
                      <span className="line-through text-ink-muted">{formatPKR(numOrigPrice)}</span>
                      <span>{formatPKR(numPrice)}</span>
                      {savings > 0 && <span className="ml-1 bg-accent text-white text-xs px-1.5 py-0.5 rounded font-bold">Save {formatPKR(savings)}</span>}
                    </>
                  ) : (
                    <span>{formatPKR(numPrice)}</span>
                  )}
                </span>
              </div>
            )}

            {/* AI Aliases / Keywords */}
            <div>
              <label className="block text-xs font-medium text-ink mb-1">
                Words customers use for it
              </label>
              <input
                type="text"
                placeholder="e.g. deal 1, midnight deal, zinger combo"
                value={aiAliases}
                onChange={(e) => setAiAliases(e.target.value)}
                className="w-full px-3.5 py-2 rounded-xl bg-paper border border-line text-ink text-xs focus:outline-none focus:ring-2 focus:ring-accent/30 focus:border-accent"
              />
              <p className="text-xs text-ink-muted mt-1">Separate them with commas. The WhatsApp assistant uses them to recognise this deal.</p>
            </div>

            {/* Availability Switch */}
            <div className="flex items-center justify-between pt-2">
              <span className="text-xs font-medium text-ink">Available to order</span>
              <Switch checked={isAvailable} onCheckedChange={setIsAvailable} aria-label="Deal available to order" className="relative before:absolute before:-inset-y-2.5 before:inset-x-0 before:content-['']" />
            </div>

            {/* Submit Button */}
            <Button
              type="submit"
              disabled={isCreating || isUpdating}
              className="w-full py-2.5 rounded-xl bg-accent hover:bg-accent-strong text-white font-medium text-sm shadow-md flex items-center justify-center gap-2"
            >
              {isCreating || isUpdating ? (
                <Loader2 className="w-4 h-4 animate-spin" />
              ) : (
                <>
                  <Check className="w-4 h-4" />
                  {editingDeal ? 'Update deal offer' : 'Save & publish deal'}
                </>
              )}
            </Button>
          </form>
        </div>

        {/* RIGHT COLUMN: Created Deals & Groups Panel (7 Cols) */}
        <div className="lg:col-span-7 bg-paper rounded-2xl border border-line p-6 shadow-sm space-y-5">
          {/* Top Bar Filter & Search */}
          <div className="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3 pb-3 border-b border-line/40">
            <div className="flex flex-wrap items-center gap-2">
              <button
                type="button"
                onClick={() => setSelectedGroupFilter('all')}
                aria-pressed={selectedGroupFilter === 'all'}
                className={cn(
                  'inline-flex min-h-11 shrink-0 items-center whitespace-nowrap rounded-lg border px-3 text-sm font-medium transition-colors sm:min-h-9',
                  selectedGroupFilter === 'all' ? 'border-ink bg-ink text-paper' : 'border-line bg-paper text-ink hover:bg-counter'
                )}
              >
                All ({deals.length})
              </button>
              {existingGroups.map((group) => {
                const count = deals.filter((d) => (d.group_name || 'Special Deals') === group).length;
                return (
                  <button
                    type="button"
                    key={group}
                    onClick={() => setSelectedGroupFilter(group)}
                    aria-pressed={selectedGroupFilter === group}
                    className={cn(
                      'inline-flex min-h-11 shrink-0 items-center whitespace-nowrap rounded-lg border px-3 text-sm font-medium transition-colors sm:min-h-9',
                      selectedGroupFilter === group ? 'border-ink bg-ink text-paper' : 'border-line bg-paper text-ink hover:bg-counter'
                    )}
                  >
                    {group} ({count})
                  </button>
                );
              })}
            </div>

            <SearchInput
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Search deals"
              className="w-full sm:w-48 text-xs"
            />
          </div>

          {/* Select All & Bulk Action Bar */}
          {filteredDeals.length > 0 && (
            <div className="flex min-h-11 items-center justify-between gap-2 border-b border-line text-sm text-ink-muted">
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
                <button
                  type="button"
                  onClick={handleBulkDelete}
                  disabled={isBulkDeleting}
                  className="px-3.5 py-1.5 rounded-lg bg-danger hover:bg-danger text-white font-semibold text-xs shadow-md flex items-center gap-1.5 transition-colors cursor-pointer disabled:opacity-50"
                >
                  {isBulkDeleting ? (
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                  ) : (
                    <Trash2 className="w-3.5 h-3.5" />
                  )}
                  <span>Delete Selected ({selectedDealIds.length})</span>
                </button>
              )}
            </div>
          )}

          {/* Deals Cards Grid */}
          <div className="space-y-4 max-h-[600px] overflow-y-auto pr-1">
            {isLoading ? (
              <div className="flex items-center justify-center py-12 text-ink-muted">
                <Loader2 className="w-6 h-6 animate-spin mr-2 text-warning" />
                <span>Loading active deals...</span>
              </div>
            ) : isError ? (
              <div className="text-center py-12 border border-danger/30 bg-danger-soft/50 rounded-2xl p-8 space-y-3">
                <AlertCircle className="w-10 h-10 text-danger mx-auto" />
                <h3 className="text-sm font-semibold text-danger">
                  {(error as any)?.status === 403
                    ? 'Unauthorized: You do not have permission to view deals.'
                    : (error as any)?.message || 'Failed to load deals.'}
                </h3>
                <p className="text-xs text-ink-muted">
                  {(error as any)?.status === 403
                    ? 'Please contact your administrator for access.'
                    : 'There was an error communicating with the server.'}
                </p>
                <Button
                  type="button"
                  size="sm"
                  variant="outline"
                  onClick={() => refetch()}
                  className="text-xs border-danger/30 text-danger hover:bg-danger-soft"
                >
                  Retry
                </Button>
              </div>
            ) : filteredDeals.length === 0 ? (
              <div className="text-center py-12 border-2 border-dashed border-line/60 rounded-2xl p-8">
                <Package className="w-8 h-8 text-ink-subtle mx-auto mb-2" aria-hidden="true" />
                <h3 className="text-sm font-semibold text-ink">No deals yet</h3>
                <p className="text-xs text-ink-muted mt-1">
                  Create your first deal with the form. A deal is several dishes sold together at one price.
                </p>
              </div>
            ) : (
              filteredDeals.map((deal) => {
                const isSelected = selectedDealIds.includes(deal.id);
                return (
                  <div
                    key={deal.id}
                    className={cn(
                      'p-4 rounded-2xl border transition-colors duration-200 space-y-3 relative group',
                      deal.is_available
                        ? 'bg-paper border-line hover:border-line-strong shadow-sm'
                        : 'bg-paper/50 border-line/40 opacity-60'
                    )}
                  >
                    {/* Header Row */}
                    <div className="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
                      <div className="flex min-w-[12rem] flex-1 items-start gap-3">
                        <label className="-m-3 flex h-11 w-11 shrink-0 cursor-pointer items-center justify-center">
                        <input
                          type="checkbox"
                          checked={isSelected}
                          aria-label={`Select ${deal.name}`}
                          onChange={(e) => {
                            if (e.target.checked) {
                              setSelectedDealIds([...selectedDealIds, deal.id]);
                            } else {
                              setSelectedDealIds(selectedDealIds.filter((id) => id !== deal.id));
                            }
                          }}
                          className="h-5 w-5 shrink-0 cursor-pointer rounded border-line-strong text-accent focus:ring-accent"
                        />
                        </label>
                        <div className="min-w-0">
                          <div className="flex flex-col-reverse items-start">
                            <span className="text-sm text-ink-muted">
                              {deal.group_name || 'Special Deals'}
                            </span>
                            <h3 className="text-sm font-bold text-ink">{deal.name}</h3>
                          </div>
                          {deal.description && (
                            <p className="text-xs text-ink-muted mt-0.5">{deal.description}</p>
                          )}
                        </div>
                      </div>

                      {/* Status Toggle & Actions */}
                      <div className="ml-auto flex shrink-0 items-center gap-1">
                        <Switch
                          checked={deal.is_available}
                          onCheckedChange={() => toggleAvailability(deal.id)}
                          aria-label={`${deal.name} available to order`}
                          className="relative before:absolute before:-inset-y-2.5 before:inset-x-0 before:content-['']"
                        />
                        <Button
                          variant="ghost"
                          size="sm"
                          aria-label={`Edit ${deal.name}`}
                          onClick={() => handleEdit(deal)}
                          className="h-11 w-11 p-0 text-ink-muted hover:bg-counter hover:text-ink sm:h-9 sm:w-9"
                        >
                          <Edit className="w-4 h-4" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={() => handleDeleteSingle(deal)}
                          disabled={deletingDealId === deal.id}
                          aria-label={`Delete ${deal.name}`}
                          className="h-11 w-11 p-0 text-ink-muted hover:bg-danger-soft hover:text-danger sm:h-9 sm:w-9"
                        >
                          {deletingDealId === deal.id ? <Loader2 className="w-4 h-4 animate-spin" /> : <Trash2 className="w-4 h-4" />}
                        </Button>
                      </div>
                    </div>

                    {/* Pricing & Savings Row */}
                    <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-t border-line pt-2 text-sm">
                      <div className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                        <span className="whitespace-nowrap text-base font-bold tabular-nums text-ink">{formatPKR(deal.price)}</span>
                        {deal.original_price && deal.original_price > deal.price && (
                          <span className="whitespace-nowrap tabular-nums text-ink-muted line-through">
                            {formatPKR(deal.original_price)}
                          </span>
                        )}
                        {deal.savings && deal.savings > 0 ? (
                          <span className="whitespace-nowrap text-sm font-semibold text-success">
                            Save {formatPKR(deal.savings)}
                          </span>
                        ) : null}
                      </div>

                      <div className="text-sm text-ink-muted">
                        {deal.items.length} {deal.items.length === 1 ? 'dish' : 'dishes'}
                      </div>
                    </div>

                    {/* Bundled Items Tags */}
                    <div className="flex flex-wrap gap-1.5 pt-1">
                      {deal.items.map((i) => (
                        <span
                          key={i.id || i.menu_item_id}
                          className="text-xs px-2 py-1 rounded-lg bg-paper text-ink border border-line/60 font-medium"
                        >
                          {i.quantity}x {i.name || 'Item'}
                          {i.special_instructions && !i.name?.includes(`(${i.special_instructions})`)
                            ? ` (${i.special_instructions})`
                            : ''}
                        </span>
                      ))}
                    </div>
                  </div>
                );
              })
            )}
          </div>
        </div>
      </div>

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
