import { useState, useMemo } from 'react';
import { MAX_PRICE_MESSAGE, MAX_PRICE_PKR } from '../../lib/limits';
import { useCatalog } from '../../hooks/useCatalog';
import { catalogApi } from '../../api/catalog.api';
import { useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Switch } from '../../components/ui/switch';
import {
  Trash2,
  Search,
  Plus,
  Loader2,
  Check,
  X,
  Pencil,
  AlertCircle,
  Utensils,
} from 'lucide-react';
import { formatPKR, cn } from '../../lib/utils';
import { ConfirmModal } from '../../components/ui/confirm-modal';
import { MenuItem } from '../../types';

interface AddOnsManagementModalProps {
  isOpen: boolean;
  onClose: () => void;
}

interface DisplayAddOn {
  key: string;
  id?: string;
  addonItemId?: string;
  name: string;
  price: number;
  categoryId?: string;
  isAvailable: boolean;
  isRelational: boolean;
  /** The add-on is its own add-on item (not a dish of the menu): deleting it deletes the item. */
  isAddonItem?: boolean;
  relationshipId?: string;
  parentItemId?: string;
  parentItemName?: string;
  attachedParentDishIds: string[];
  attachedItemNames: string[];
}

export function AddOnsManagementModal({ isOpen, onClose }: AddOnsManagementModalProps) {
  const { items, categories } = useCatalog();
  const queryClient = useQueryClient();

  // Search & Filtering
  const [searchQuery, setSearchQuery] = useState('');
  const [dishSearch, setDishSearch] = useState('');
  const [hiddenAddOnKeys, setHiddenAddOnKeys] = useState<Set<string>>(new Set());
  const [pendingDelete, setPendingDelete] = useState<DisplayAddOn | null>(null);
  const [isDeleting, setIsDeleting] = useState(false);

  // Form State (Shared between Create and Edit modes)
  const [editingAddon, setEditingAddon] = useState<DisplayAddOn | null>(null);
  const [addonName, setAddonName] = useState('');
  const [addonPrice, setAddonPrice] = useState<string | number>('');
  const [addonCategoryId, setAddonCategoryId] = useState('');
  const [addonAvailable, setAddonAvailable] = useState(true);
  const [selectedParentDishIds, setSelectedParentDishIds] = useState<string[]>([]);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [pendingCreatedItem, setPendingCreatedItem] = useState<{ id: string; name: string } | null>(null);

  const availableCategories = useMemo(
    () => categories.filter((c) => c.id !== 'cat_all'),
    [categories]
  );

  // Normal dishes eligible to attach add-ons to (excludes add-on-only items)
  const normalDishes = useMemo(() => {
    return items.filter((item) => !item.is_addon);
  }, [items]);

  const filteredDishes = useMemo(() => {
    if (!dishSearch.trim()) return normalDishes;
    const q = dishSearch.toLowerCase();
    return normalDishes.filter(
      (d) => d.name.toLowerCase().includes(q) || d.categoryName?.toLowerCase().includes(q)
    );
  }, [normalDishes, dishSearch]);

  // Derive distinct active add-on entities from live catalog
  const allActiveAddOns = useMemo(() => {
    const relationalMap = new Map<string, DisplayAddOn>();
    const legacyList: DisplayAddOn[] = [];

    // 1. Explicit catalog add-ons (is_addon: true)
    items.forEach((item) => {
      if (item.is_addon) {
        const key = `rel_${item.id.toLowerCase()}`;
        relationalMap.set(key, {
          key,
          id: item.id,
          addonItemId: item.id,
          name: item.name,
          price: Number(item.price),
          categoryId: item.categoryId,
          isAvailable: item.isAvailable,
          isRelational: true,
          isAddonItem: true,
          attachedParentDishIds: [],
          attachedItemNames: [],
        });
      }
    });

    // 2. Scan all dishes to discover attached add-ons
    items.forEach((dish) => {
      const dishAddOns = dish.addOns || dish.add_ons || dish.aiDetails?.addOns || [];
      dishAddOns.forEach((a: any, idx: number) => {
        const addonItemId = a.addon_item_id || a.addonItemId;
        const cleanName = (a.name || a.addon_item?.name || a.addonItem?.name || '').trim();

        if (addonItemId) {
          const key = `rel_${addonItemId.toLowerCase()}`;
          const existing = relationalMap.get(key);
          const catalogItem = items.find((it) => it.id === addonItemId);
          const resolvedPrice = catalogItem ? Number(catalogItem.price) : Number(a.addon_item?.price ?? a.price ?? 0);
          const resolvedName = catalogItem ? catalogItem.name : (cleanName || 'Unnamed Add-on');
          const resolvedAvail = catalogItem ? catalogItem.isAvailable : Boolean(a.is_available ?? true);
          const resolvedCatId = catalogItem ? catalogItem.categoryId : undefined;

          if (existing) {
            if (!existing.attachedParentDishIds.includes(dish.id)) {
              existing.attachedParentDishIds.push(dish.id);
              existing.attachedItemNames.push(dish.name);
            }
          } else {
            relationalMap.set(key, {
              key,
              id: addonItemId,
              addonItemId,
              name: resolvedName,
              price: resolvedPrice,
              categoryId: resolvedCatId,
              isAvailable: resolvedAvail,
              isRelational: true,
              isAddonItem: Boolean(catalogItem?.is_addon),
              attachedParentDishIds: [dish.id],
              attachedItemNames: [dish.name],
            });
          }
        } else if (cleanName) {
          // Legacy unlinked add-on row
          const relId = a.id || `leg_${dish.id}_${cleanName}_${idx}`;
          legacyList.push({
            key: `leg_${relId}`,
            id: a.id,
            relationshipId: a.id,
            parentItemId: dish.id,
            parentItemName: dish.name,
            name: cleanName,
            price: Number(a.price || 0),
            isAvailable: Boolean(a.is_available ?? true),
            isRelational: false,
            attachedParentDishIds: [dish.id],
            attachedItemNames: [dish.name],
          });
        }
      });
    });

    return [...Array.from(relationalMap.values()), ...legacyList];
  }, [items]);

  const filteredAddOns = useMemo(() => {
    return allActiveAddOns.filter(
      (a) =>
        !hiddenAddOnKeys.has(a.key) &&
        (a.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
          a.attachedItemNames.some((itemName) =>
            itemName.toLowerCase().includes(searchQuery.toLowerCase())
          ))
    );
  }, [allActiveAddOns, hiddenAddOnKeys, searchQuery]);

  const resetForm = () => {
    setEditingAddon(null);
    setAddonName('');
    setAddonPrice('');
    setAddonCategoryId(availableCategories[0]?.id || '');
    setAddonAvailable(true);
    setSelectedParentDishIds([]);
    setDishSearch('');
    setFormError(null);
    setPendingCreatedItem(null);
  };

  const handleEditClick = (addon: DisplayAddOn) => {
    setEditingAddon(addon);
    setAddonName(addon.name);
    setAddonPrice(addon.price);
    setAddonCategoryId(addon.categoryId || availableCategories[0]?.id || '');
    setAddonAvailable(addon.isAvailable);
    setSelectedParentDishIds([...addon.attachedParentDishIds]);
    setDishSearch('');
    setFormError(null);
    setPendingCreatedItem(null);
  };

  const handleToggleDishSelection = (dishId: string) => {
    setSelectedParentDishIds((prev) =>
      prev.includes(dishId) ? prev.filter((id) => id !== dishId) : [...prev, dishId]
    );
  };

  const handleSelectAllFilteredDishes = () => {
    const filteredIds = filteredDishes.map((d) => d.id);
    const allSelected = filteredIds.every((id) => selectedParentDishIds.includes(id));
    if (allSelected) {
      setSelectedParentDishIds((prev) => prev.filter((id) => !filteredIds.includes(id)));
    } else {
      setSelectedParentDishIds((prev) => Array.from(new Set([...prev, ...filteredIds])));
    }
  };

  // Asks first, then deletes at once. It used to wait ten seconds for an undo (a refresh in those seconds cancelled it), and it only
  // unlinked the add-on from dishes, so an add-on item stayed and came back on the next load.
  const handleDeleteAddOn = (addon: DisplayAddOn) => setPendingDelete(addon);

  const confirmDeleteAddOn = async () => {
    const addon = pendingDelete;
    if (!addon) return;
    setIsDeleting(true);
    try {
      if (addon.isAddonItem && addon.addonItemId) {
        // Deleting the add-on item also removes its links to dishes.
        await catalogApi.deleteMenuItem(addon.addonItemId);
      } else if (addon.isRelational && (addon.id || addon.addonItemId)) {
        // A dish of the menu used as an add-on: only the links go, the dish stays on the menu.
        await catalogApi.detachAddOn(addon.id || addon.addonItemId!);
      } else if (addon.relationshipId) {
        await catalogApi.detachAddOn(addon.relationshipId, addon.parentItemId);
      }
      setHiddenAddOnKeys((prev) => new Set(prev).add(addon.key));
      if (editingAddon?.key === addon.key) resetForm();
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['menu-items'] }),
        queryClient.invalidateQueries({ queryKey: ['menu-categories'] }),
      ]);
      toast.success(`Deleted add-on "${addon.name}".`);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || err?.message || `Failed to delete add-on "${addon.name}". Please try again.`);
    } finally {
      setIsDeleting(false);
      setPendingDelete(null);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const cleanName = addonName.trim();
    if (!cleanName) {
      setFormError('Add-on name is required.');
      return;
    }
    const numericPrice = Number(addonPrice);
    if (isNaN(numericPrice) || numericPrice < 0) {
      setFormError('Price must be a non-negative number.');
      return;
    }
    if (numericPrice > MAX_PRICE_PKR) {
      setFormError(MAX_PRICE_MESSAGE);
      return;
    }
    const resolvedCatId = addonCategoryId || (availableCategories[0]?.id ?? '');
    if (!resolvedCatId) {
      setFormError('Please select a category.');
      return;
    }

    setIsSubmitting(true);
    setFormError(null);

    // Resolve final target dish IDs:
    // If user explicitly selected dishes, use those.
    // Otherwise fall back to ALL normal dishes in the selected category.
    const resolvedParentIds =
      selectedParentDishIds.length > 0
        ? selectedParentDishIds
        : normalDishes.filter((d) => d.categoryId === resolvedCatId).map((d) => d.id);

    try {
      if (editingAddon) {
        // --- EDIT MODE ---
        if (editingAddon.id) {
          // 1. Update the canonical catalog item
          await catalogApi.updateMenuItem(editingAddon.id, {
            name: cleanName,
            price: numericPrice,
            categoryId: resolvedCatId,
            isAvailable: addonAvailable,
            is_addon: true,
          });

          // 2. Transactionally update dish attachments
          const currentAttachedIds = editingAddon.attachedParentDishIds || [];
          const toAttach = resolvedParentIds.filter((id) => !currentAttachedIds.includes(id));
          const toDetach = currentAttachedIds.filter((id) => !resolvedParentIds.includes(id));

          for (const dishId of toDetach) {
            await catalogApi.detachAddOn(editingAddon.id, dishId);
          }
          if (toAttach.length > 0) {
            await catalogApi.attachAddOn(editingAddon.id, toAttach);
          }
        }

        await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
        const categoryName = categories.find((c) => c.id === resolvedCatId)?.name;
        const successMsg =
          selectedParentDishIds.length === 0 && categoryName
            ? `Add-on "${cleanName}" updated and attached to all ${categoryName} dishes!`
            : `Add-on "${cleanName}" updated successfully!`;
        toast.success(successMsg);
        resetForm();
      } else {
        // --- CREATE MODE ---
        let targetItemId = pendingCreatedItem?.id;
        let targetItemName = pendingCreatedItem?.name || cleanName;

        // 1. If not already created in catalog, create the real catalog item
        if (!targetItemId) {
          const createdItem = await catalogApi.createMenuItem({
            name: cleanName,
            price: numericPrice,
            categoryId: resolvedCatId,
            categoryName: categories.find((c) => c.id === resolvedCatId)?.name || 'General',
            description: '',
            isAvailable: addonAvailable,
            is_addon: true,
          });
          targetItemId = createdItem.id;
          targetItemName = createdItem.name;
          setPendingCreatedItem({ id: targetItemId, name: targetItemName });
        }

        // 2. Attach to resolved dishes (explicit selection OR full category fallback)
        if (resolvedParentIds.length > 0) {
          try {
            await catalogApi.attachAddOn(targetItemId, resolvedParentIds);
          } catch (attachErr: any) {
            await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
            toast.error(
              `Add-on "${targetItemName}" was created in catalog, but attaching to dishes failed: ` +
                (attachErr?.response?.data?.message || attachErr?.message || 'Error') +
                '. Click Retry Attaching Add-on to complete.'
            );
            setIsSubmitting(false);
            return;
          }
        }

        await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
        const categoryName = categories.find((c) => c.id === resolvedCatId)?.name;
        const successMsg =
          selectedParentDishIds.length === 0 && categoryName
            ? `Add-on "${targetItemName}" created and attached to all ${categoryName} dishes!`
            : `Add-on "${targetItemName}" created and saved!`;
        toast.success(successMsg);
        resetForm();
      }
    } catch (err: any) {
      const errMsg = err?.response?.data?.message || err?.message || 'Failed to save add-on.';
      setFormError(errMsg);
      toast.error(errMsg);
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleClose = () => {
    resetForm();
    onClose();
  };

  return (
    <>
    <Dialog open={isOpen} onOpenChange={(open) => !open && handleClose()}>
      <DialogContent
        className="max-w-4xl p-0 overflow-hidden rounded-2xl border border-line shadow-raised"
        onPointerDownOutside={(e) => e.preventDefault()}
        onInteractOutside={(e) => e.preventDefault()}
      >
        {/* Header */}
        <div className="px-6 py-4 border-b border-line bg-counter flex items-center justify-between">
          <div className="flex items-center gap-3">
            <div>
              <DialogTitle className="text-lg font-bold text-ink">
                Manage Add-on Items
              </DialogTitle>
              <p className="text-xs text-ink-muted mt-0.5">
                Centralized add-on management. Create, edit pricing, and attach add-ons across dishes.
              </p>
            </div>
          </div>
        </div>

        {/* Partial Success / Pending Attachment Banner (Blocker 2 safe recovery) */}
        {pendingCreatedItem && (
          <div className="bg-accent/10 border-b border-accent/30 px-6 py-2.5 text-xs text-warning flex items-center justify-between">
            <div className="flex items-center gap-2">
              <AlertCircle className="w-4 h-4 text-warning shrink-0" />
              <span>
                <strong className="font-semibold">Item Created in Catalog:</strong> "{pendingCreatedItem.name}". Attachment to dishes is pending. Retrying will only attach without creating duplicates.
              </span>
            </div>
            <button
              type="button"
              onClick={() => setPendingCreatedItem(null)}
              className="text-xs text-warning hover:text-ink underline font-semibold ml-2 shrink-0"
            >
              Start New
            </button>
          </div>
        )}

        {/* 2-Column Management Grid */}
        <div className="grid grid-cols-1 md:grid-cols-12 divide-y md:divide-y-0 md:divide-x divide-line bg-paper min-h-[460px]">
          {/* Left Column: Create / Edit Form */}
          <div className="md:col-span-5 p-6 flex flex-col justify-between">
            <div>
              <div className="flex items-center justify-between mb-4">
                <span className="text-xs font-bold text-ink">
                  {editingAddon ? 'Edit Add-on' : 'Add New Add-on'}
                </span>
                {editingAddon && (
                  <button
                    type="button"
                    onClick={resetForm}
                    className="text-xs font-medium text-accent hover:underline flex items-center gap-1"
                  >
                    <X className="w-3.5 h-3.5" /> Cancel Edit
                  </button>
                )}
              </div>

              <form id="addon-form" onSubmit={handleSubmit} className="space-y-3.5">
                {/* Name */}
                <div className="space-y-1">
                  <label className="text-xs font-bold text-ink-muted block">
                    Add-on Name <span className="text-danger">*</span>
                  </label>
                  <Input
                    value={addonName}
                    onChange={(e) => {
                      setAddonName(e.target.value);
                      if (formError) setFormError(null);
                    }}
                    placeholder="e.g. Extra Cheese, Dip Sauce, Raita"
                    required
                    className="w-full text-xs h-10 px-3.5 rounded-xl border-line"
                  />
                </div>

                {/* Price & Category */}
                <div className="grid grid-cols-2 gap-2.5">
                  <div className="space-y-1">
                    <label className="text-xs font-bold text-ink-muted block">
                      Price (PKR) <span className="text-danger">*</span>
                    </label>
                    <Input
                      type="number"
                      min="0"
                      max={MAX_PRICE_PKR}
                      step="any"
                      value={addonPrice}
                      onChange={(e) => {
                        setAddonPrice(e.target.value);
                        if (formError) setFormError(null);
                      }}
                      placeholder="e.g. 100"
                      required
                      className="w-full text-xs h-10 px-3.5 rounded-xl border-line"
                    />
                  </div>

                  <div className="space-y-1">
                    <label className="text-xs font-bold text-ink-muted block">
                      Category <span className="text-danger">*</span>
                    </label>
                    <select
                      value={addonCategoryId || availableCategories[0]?.id || ''}
                      onChange={(e) => setAddonCategoryId(e.target.value)}
                      className="w-full text-xs h-10 px-2.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent"
                    >
                      {availableCategories.map((c) => (
                        <option key={c.id} value={c.id}>
                          {c.name}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>

                {/* Availability Switch */}
                <div className="flex items-center justify-between p-2.5 rounded-xl border border-line bg-counter">
                  <div>
                    <span className="text-xs font-semibold text-ink block">Availability</span>
                    <span className="text-xs text-ink-subtle">Available to customers</span>
                  </div>
                  <Switch
                    checked={addonAvailable}
                    onCheckedChange={setAddonAvailable}
                  />
                </div>

                {/* Attached Dishes Selector */}
                <div className="space-y-2 pt-1 border-t border-line">
                  <div className="flex items-center justify-between">
                    <div>
                      <label className="text-xs font-bold text-ink-muted block">
                        Attach to Dishes ({selectedParentDishIds.length})
                      </label>
                      <p className="text-xs text-ink-subtle">
                        {selectedParentDishIds.length === 0
                          ? 'No items selected — will attach to all dishes in the chosen category.'
                          : 'Only selected dishes will receive this add-on.'}
                      </p>
                    </div>
                    {filteredDishes.length > 0 && (
                      <button
                        type="button"
                        onClick={handleSelectAllFilteredDishes}
                        className="text-xs font-semibold text-accent hover:underline"
                      >
                        {filteredDishes.every((d) => selectedParentDishIds.includes(d.id))
                          ? 'Deselect All'
                          : 'Select All'}
                      </button>
                    )}
                  </div>

                  {/* Dish Search */}
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-ink-subtle absolute left-2.5 top-1/2 -translate-y-1/2" />
                    <Input
                      value={dishSearch}
                      onChange={(e) => setDishSearch(e.target.value)}
                      placeholder="Filter dishes..."
                      className="w-full text-xs h-8 pl-8 pr-2.5 rounded-lg border-line"
                    />
                  </div>

                  {/* Scrollable Dish List */}
                  <div className="max-h-36 overflow-y-auto space-y-1 p-1 rounded-xl border border-line bg-counter">
                    {filteredDishes.length === 0 ? (
                      <p className="text-xs text-ink-subtle italic p-2 text-center">
                        No matching dishes found.
                      </p>
                    ) : (
                      filteredDishes.map((dish) => {
                        const isSelected = selectedParentDishIds.includes(dish.id);
                        return (
                          <div
                            key={dish.id}
                            onClick={() => handleToggleDishSelection(dish.id)}
                            className={cn(
                              'flex items-center justify-between px-2.5 py-1.5 rounded-lg text-xs cursor-pointer transition-colors border',
                              isSelected
                                ? 'bg-accent-soft/80 border-accent/30 text-ink font-medium'
                                : 'bg-paper border-transparent text-ink hover:bg-counter'
                            )}
                          >
                            <div className="flex items-center gap-2 truncate pr-2">
                              <input
                                type="checkbox"
                                checked={isSelected}
                                onChange={() => {}} // handled by parent onClick
                                className="w-3.5 h-3.5 accent-accent rounded"
                              />
                              <span className="truncate">{dish.name}</span>
                            </div>
                            <span className="text-xs text-ink-subtle shrink-0 ">
                              PKR {dish.price}
                            </span>
                          </div>
                        );
                      })
                    )}
                  </div>
                </div>

                {formError && (
                  <p className="text-xs font-semibold text-danger flex items-center gap-1">
                    <AlertCircle className="w-3.5 h-3.5 shrink-0" />
                    <span>{formError}</span>
                  </p>
                )}
              </form>
            </div>

            {/* Bottom Actions */}
            <div className="pt-4 mt-4 border-t border-line flex items-center justify-end gap-2.5">
              <Button
                type="button"
                variant="outline"
                onClick={handleClose}
                disabled={isSubmitting}
                className="rounded-lg border-line text-ink hover:bg-counter font-semibold h-9 px-3.5 text-xs"
              >
                Cancel
              </Button>
              <Button
                type="submit"
                form="addon-form"
                disabled={isSubmitting || !addonName.trim()}
                className="font-semibold flex items-center gap-1.5 rounded-lg bg-accent hover:bg-accent-strong text-white h-9 px-4 text-xs shadow-subtle"
              >
                {isSubmitting ? (
                  <>
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    Saving...
                  </>
                ) : editingAddon ? (
                  <>
                    <Check className="w-3.5 h-3.5" /> Save Changes
                  </>
                ) : pendingCreatedItem ? (
                  <>
                    <Check className="w-3.5 h-3.5" /> Retry Attaching Add-on
                  </>
                ) : (
                  <>
                    <Plus className="w-3.5 h-3.5" /> Create Add-on
                  </>
                )}
              </Button>
            </div>
          </div>

          {/* Right Column: Existing Add-ons List */}
          <div className="md:col-span-7 p-6 flex flex-col justify-between">
            <div>
              {/* Header & Search */}
              <div className="flex items-center justify-between gap-3 mb-4">
                <div className="flex items-center gap-2">
                  <span className="text-xs font-bold text-ink">
                    Existing Add-ons
                  </span>
                  <span className="text-xs px-2 py-0.5 rounded-md bg-counter text-ink-muted font-semibold">
                    {filteredAddOns.length}
                  </span>
                </div>
                <div className="w-48">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-ink-subtle absolute left-2.5 top-1/2 -translate-y-1/2" />
                    <Input
                      value={searchQuery}
                      onChange={(e) => setSearchQuery(e.target.value)}
                      placeholder="Search add-ons..."
                      className="w-full text-xs h-8 pl-8 pr-2.5 rounded-lg border-line"
                    />
                  </div>
                </div>
              </div>

              {/* Add-ons List */}
              <div className="max-h-[380px] overflow-y-auto space-y-2.5 pr-1">
                {filteredAddOns.length === 0 ? (
                  <div className="p-8 text-center rounded-2xl border border-dashed border-line bg-counter">
                    <Utensils className="w-6 h-6 text-ink-subtle mx-auto mb-2" />
                    <p className="text-xs font-semibold text-ink-muted">No add-ons found</p>
                    <p className="text-xs text-ink-subtle mt-0.5">
                      {searchQuery
                        ? 'Try a different search query.'
                        : 'Use the form on the left to create and attach your first add-on.'}
                    </p>
                  </div>
                ) : (
                  filteredAddOns.map((addon) => {
                    const isCurrentlyEditing = editingAddon?.key === addon.key;
                    const attachedCount = addon.attachedItemNames.length;

                    return (
                      <div
                        key={addon.key}
                        className={cn(
                          'p-3.5 rounded-xl border transition-colors flex items-start justify-between gap-3',
                          isCurrentlyEditing
                            ? 'border-accent/30 bg-accent-soft/40 shadow-subtle'
                            : 'border-line bg-paper hover:border-line-strong hover:shadow-subtle'
                        )}
                      >
                        <div className="space-y-1 min-w-0">
                          <div className="flex items-center gap-2 flex-wrap">
                            <span className="text-xs font-bold text-ink truncate">
                              {addon.name}
                            </span>
                            <span className="text-xs font-bold text-accent-strong bg-accent-soft px-2 py-0.5 rounded-md border border-accent/30">
                              PKR {addon.price}
                            </span>
                            <span
                              className={cn(
                                'text-xs px-1.5 py-0.5 rounded font-medium',
                                addon.isAvailable
                                  ? 'bg-counter text-ink'
                                  : 'bg-danger-soft text-danger border border-danger/30'
                              )}
                            >
                              {addon.isAvailable ? 'Available' : 'Sold Out'}
                            </span>
                          </div>

                          <div className="text-xs text-ink-muted">
                            {attachedCount > 0 ? (
                              <span>
                                Attached to <strong className="text-ink">{attachedCount}</strong> {attachedCount === 1 ? 'dish' : 'dishes'}
                              </span>
                            ) : (
                              <span className="italic text-ink-subtle">
                                Not attached to any dishes yet
                              </span>
                            )}
                          </div>
                        </div>

                        {/* Row Actions */}
                        <div className="flex items-center gap-1 shrink-0 pt-0.5">
                          <button
                            type="button"
                            onClick={() => handleEditClick(addon)}
                            className={cn(
                              'p-1.5 rounded-lg transition-colors',
                              isCurrentlyEditing
                                ? 'bg-accent text-white'
                                : 'text-ink-subtle hover:text-ink hover:bg-counter'
                            )}
                            title="Edit Add-on"
                          >
                            <Pencil className="w-3.5 h-3.5" />
                          </button>
                          <button
                            type="button"
                            onClick={() => handleDeleteAddOn(addon)}
                            className="p-1.5 rounded-lg text-ink-subtle hover:text-danger hover:bg-danger-soft transition-colors"
                            title="Delete add-on"
                            aria-label={`Delete add-on ${addon.name}`}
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

            {/* Footer Summary */}
            <div className="pt-3 border-t border-line text-xs text-ink-subtle flex items-center justify-between">
              <span>Add-ons are canonical catalog-backed items</span>
              <span>{allActiveAddOns.length} total add-ons</span>
            </div>
          </div>
        </div>
      </DialogContent>
    </Dialog>
    <ConfirmModal
      isOpen={pendingDelete !== null}
      onClose={() => setPendingDelete(null)}
      onConfirm={confirmDeleteAddOn}
      title={`Delete add-on "${pendingDelete?.name ?? ''}"?`}
      description={
        pendingDelete?.isAddonItem
          ? 'This deletes the add-on permanently and removes it from every dish. It cannot be brought back; you would have to add it again.'
          : 'This removes the add-on from the dishes it is attached to. The dish itself stays on your menu.'
      }
      confirmText={pendingDelete?.isAddonItem ? 'Delete permanently' : 'Remove add-on'}
      loadingText="Deleting..."
      isLoading={isDeleting}
    />
    </>
  );
}
