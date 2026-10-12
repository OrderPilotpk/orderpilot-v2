import { useState } from 'react';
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
  Sparkles,
  Trash2,
  Search,
  Package,
  Utensils,
  Plus,
  Loader2,
  Check,
  X,
  Link as LinkIcon,
} from 'lucide-react';
import { formatPKR, cn } from '../../lib/utils';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';
import { MenuItem } from '../../types';

interface AddOnsManagementModalProps {
  isOpen: boolean;
  onClose: () => void;
}

interface DisplayAddOn {
  key: string;
  isRelational: boolean;
  addonItemId?: string;
  relationshipId?: string;
  parentItemId?: string;
  parentItemName?: string;
  name: string;
  price: number;
  attachedItemNames: string[];
}

export function AddOnsManagementModal({ isOpen, onClose }: AddOnsManagementModalProps) {
  const { items, categories } = useCatalog();
  const queryClient = useQueryClient();

  const [searchQuery, setSearchQuery] = useState('');
  const [hiddenAddOnKeys, setHiddenAddOnKeys] = useState<Set<string>>(new Set());

  // Creation Form State
  const [showCreateForm, setShowCreateForm] = useState(false);
  const [newAddonName, setNewAddonName] = useState('');
  const [newAddonPrice, setNewAddonPrice] = useState('');
  const [newAddonCategoryId, setNewAddonCategoryId] = useState('');
  const [newAddonAvailable, setNewAddonAvailable] = useState(true);
  const [createFormDishSearch, setCreateFormDishSearch] = useState('');
  const [selectedParentDishIds, setSelectedParentDishIds] = useState<string[]>([]);
  const [isCreating, setIsCreating] = useState(false);
  const [pendingCreatedItem, setPendingCreatedItem] = useState<{ id: string; name: string } | null>(null);

  // Attach Existing Catalog Item State
  const [attachingCatalogItem, setAttachingCatalogItem] = useState<MenuItem | null>(null);
  const [attachExistingDishSearch, setAttachExistingDishSearch] = useState('');
  const [targetDishIds, setTargetDishIds] = useState<string[]>([]);
  const [isAttaching, setIsAttaching] = useState(false);

  const availableCategories = categories.filter((c) => c.id !== 'cat_all');

  // Derive distinct active add-on relationships from live menu items
  const relationalMap = new Map<string, DisplayAddOn>();
  const legacyList: DisplayAddOn[] = [];

  items.forEach((item) => {
    const itemAddOns = item.aiDetails?.addOns || (item as any).addOns || (item as any).add_ons || [];
    itemAddOns.forEach((a: any, idx: number) => {
      const cleanName = (a.name || '').trim();
      if (!cleanName) return;

      const addonItemId = a.addon_item_id || a.addonItemId;
      if (addonItemId) {
        // Relational add-on referencing a real catalog item
        const key = `rel_${addonItemId.toLowerCase()}`;
        const existing = relationalMap.get(key);
        const catalogItem = items.find((it) => it.id === addonItemId);
        const resolvedPrice = catalogItem ? Number(catalogItem.price) : Number(a.price || 0);
        const resolvedName = catalogItem ? catalogItem.name : cleanName;

        if (existing) {
          if (!existing.attachedItemNames.includes(item.name)) {
            existing.attachedItemNames.push(item.name);
          }
        } else {
          relationalMap.set(key, {
            key,
            isRelational: true,
            addonItemId,
            name: resolvedName,
            price: resolvedPrice,
            attachedItemNames: [item.name],
          });
        }
      } else {
        // Legacy unlinked add-on row (scoped to this specific parent item)
        const relId = a.id || `leg_${item.id}_${cleanName}_${idx}`;
        legacyList.push({
          key: `leg_${relId}`,
          isRelational: false,
          relationshipId: a.id,
          parentItemId: item.id,
          parentItemName: item.name,
          name: cleanName,
          price: Number(a.price || 0),
          attachedItemNames: [item.name],
        });
      }
    });
  });

  const allActiveAddOns = [...Array.from(relationalMap.values()), ...legacyList];
  const filteredActiveAddOns = allActiveAddOns.filter(
    (a) =>
      !hiddenAddOnKeys.has(a.key) &&
      (a.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
        a.attachedItemNames.some((itemName) => itemName.toLowerCase().includes(searchQuery.toLowerCase())))
  );

  const handleDeleteAddOn = (addon: DisplayAddOn) => {
    const key = addon.key;

    // 1. Optimistic instant removal from UI
    setHiddenAddOnKeys((prev) => new Set(prev).add(key));

    // 2. Trigger toast with live 10-second countdown & Undo action
    showDeleteUndoToast({
      itemName: addon.isRelational
        ? `Add-on "${addon.name}"`
        : `Legacy Add-on "${addon.name}" (${addon.parentItemName})`,
      itemType: 'Add-on',
      durationSeconds: 10,
      onUndo: () => {
        setHiddenAddOnKeys((prev) => {
          const next = new Set(prev);
          next.delete(key);
          return next;
        });
      },
      onCommit: async () => {
        try {
          if (addon.isRelational && addon.addonItemId) {
            await catalogApi.detachAddOn(addon.addonItemId);
          } else if (addon.relationshipId) {
            await catalogApi.detachAddOn(addon.relationshipId, addon.parentItemId);
          }
          await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
        } catch (err: any) {
          console.error('Failed to detach add-on:', err);
          setHiddenAddOnKeys((prev) => {
            const next = new Set(prev);
            next.delete(key);
            return next;
          });
          toast.error(err?.response?.data?.message || err?.message || `Failed to detach "${addon.name}". Restored.`);
        }
      },
    });
  };

  const handleCreateAndAttach = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!newAddonName.trim()) {
      toast.error('Add-on name is required');
      return;
    }
    const numericPrice = Number(newAddonPrice);
    if (isNaN(numericPrice) || numericPrice < 0) {
      toast.error('Price must be a non-negative number');
      return;
    }
    const resolvedCatId = newAddonCategoryId || (availableCategories[0]?.id ?? '');
    if (!resolvedCatId) {
      toast.error('Please select a category');
      return;
    }

    setIsCreating(true);
    try {
      let targetItemId = pendingCreatedItem?.id;
      let targetItemName = pendingCreatedItem?.name || newAddonName.trim();

      // 1. If not already created in catalog, create the real catalog item
      if (!targetItemId) {
        const createdItem = await catalogApi.createMenuItem({
          name: newAddonName.trim(),
          price: numericPrice,
          categoryId: resolvedCatId,
          categoryName: categories.find((c) => c.id === resolvedCatId)?.name || '',
          description: '',
          isAvailable: newAddonAvailable,
        });
        targetItemId = createdItem.id;
        targetItemName = createdItem.name;
        setPendingCreatedItem({ id: targetItemId, name: targetItemName });
      }

      // 2. Attach to selected parent dishes if any
      if (selectedParentDishIds.length > 0) {
        try {
          await catalogApi.attachAddOn(targetItemId, selectedParentDishIds);
        } catch (attachErr: any) {
          await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
          toast.error(
            `Add-on "${targetItemName}" was created in catalog, but attaching to dishes failed: ` +
              (attachErr?.response?.data?.message || attachErr?.message || 'Error') +
              '. Click Retry to attach.'
          );
          setIsCreating(false);
          return;
        }
      }

      await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
      toast.success(`Add-on "${targetItemName}" created and saved!`);
      // Reset form and clear pending state
      setPendingCreatedItem(null);
      setNewAddonName('');
      setNewAddonPrice('');
      setSelectedParentDishIds([]);
      setShowCreateForm(false);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || err?.message || 'Failed to create add-on.');
    } finally {
      setIsCreating(false);
    }
  };

  const handleAttachExisting = async () => {
    if (!attachingCatalogItem || targetDishIds.length === 0) return;
    setIsAttaching(true);
    try {
      await catalogApi.attachAddOn(attachingCatalogItem.id, targetDishIds);
      await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
      toast.success(`Attached "${attachingCatalogItem.name}" to ${targetDishIds.length} dishes.`);
      setAttachingCatalogItem(null);
      setTargetDishIds([]);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || err?.message || 'Failed to attach add-on.');
    } finally {
      setIsAttaching(false);
    }
  };

  // Attachable catalog items (items that can serve as add-ons)
  const attachableCatalogItems = items.filter((item) =>
    item.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
    item.categoryName.toLowerCase().includes(searchQuery.toLowerCase())
  );

  // Dishes for Create Form (cannot be empty)
  const createFormFilteredDishes = items.filter((item) =>
    item.name.toLowerCase().includes(createFormDishSearch.toLowerCase())
  );

  // Dishes for Attach Existing (exclude the attaching item itself to prevent self-attachment)
  const attachExistingFilteredDishes = attachingCatalogItem
    ? items.filter(
        (item) =>
          item.id !== attachingCatalogItem.id &&
          item.name.toLowerCase().includes(attachExistingDishSearch.toLowerCase())
      )
    : [];

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <DialogContent
        className="max-w-4xl max-h-[90vh] overflow-y-auto p-6 sm:p-7 rounded-2xl"
        onPointerDownOutside={(e) => e.preventDefault()}
        onInteractOutside={(e) => e.preventDefault()}
      >
        <DialogHeader className="pb-3.5 border-b border-slate-100 flex flex-row items-center justify-between">
          <div>
            <DialogTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
              <Sparkles className="w-5 h-5 text-[#16A34A]" />
              Manage Add-on Item Relationships
            </DialogTitle>
            <p className="text-xs text-slate-500 mt-1">
              Centralized add-on management. Create add-ons and attach canonical catalog items across your dishes.
            </p>
          </div>
          <Button
            type="button"
            size="sm"
            onClick={() => {
              setShowCreateForm((prev) => !prev);
              setPendingCreatedItem(null);
            }}
            className="text-xs bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold gap-1.5 rounded-xl shrink-0"
          >
            {showCreateForm ? <X className="w-3.5 h-3.5" /> : <Plus className="w-3.5 h-3.5" />}
            <span>{showCreateForm ? 'Cancel' : 'New Add-on'}</span>
          </Button>
        </DialogHeader>

        {/* Compact Add-on Creation Form */}
        {showCreateForm && (
          <form
            onSubmit={handleCreateAndAttach}
            className="p-4 rounded-2xl bg-emerald-50/50 border border-emerald-200/80 space-y-3.5 animate-in fade-in slide-in-from-top-2"
          >
            {/* Partial Success / Pending Attachment Banner */}
            {pendingCreatedItem && (
              <div className="p-3 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-900 text-xs flex items-center justify-between">
                <div>
                  <span className="font-bold">Item Created in Catalog:</span> "{pendingCreatedItem.name}".
                  <p className="text-[11px] text-amber-800/80 mt-0.5">
                    Attachment to dishes is pending. Retrying will only attach to selected dishes without creating a duplicate catalog item.
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => setPendingCreatedItem(null)}
                  className="text-[11px] text-amber-800 hover:text-amber-950 underline font-semibold ml-2 shrink-0"
                >
                  Start New
                </button>
              </div>
            )}

            <div className="flex items-center justify-between">
              <span className="text-xs font-bold text-emerald-900 flex items-center gap-1.5">
                <Plus className="w-4 h-4 text-[#16A34A]" />
                {pendingCreatedItem ? 'Retry Attaching Add-on to Dishes' : 'Create New Catalog Add-on & Attach to Dishes'}
              </span>
              <button
                type="button"
                onClick={() => {
                  setShowCreateForm(false);
                  setPendingCreatedItem(null);
                }}
                className="text-slate-400 hover:text-slate-600 text-xs"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <div>
                <label className="block text-[11px] font-semibold text-slate-700 mb-1">
                  Add-on Name <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="text"
                  placeholder="e.g. Extra Cheese"
                  value={newAddonName}
                  onChange={(e) => setNewAddonName(e.target.value)}
                  className="text-xs h-9 bg-white rounded-xl border-slate-200"
                  required
                />
              </div>

              <div>
                <label className="block text-[11px] font-semibold text-slate-700 mb-1">
                  Price (PKR) <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="number"
                  min="0"
                  step="1"
                  placeholder="100"
                  value={newAddonPrice}
                  onChange={(e) => setNewAddonPrice(e.target.value)}
                  className="text-xs h-9 bg-white rounded-xl border-slate-200"
                  required
                />
              </div>

              <div>
                <label className="block text-[11px] font-semibold text-slate-700 mb-1">
                  Category <span className="text-rose-500">*</span>
                </label>
                <select
                  value={newAddonCategoryId || availableCategories[0]?.id || ''}
                  onChange={(e) => setNewAddonCategoryId(e.target.value)}
                  className="w-full text-xs h-9 rounded-xl border border-slate-200 bg-white px-3 focus:outline-none focus:ring-2 focus:ring-[#16A34A]/20"
                >
                  {availableCategories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </div>
            </div>

            <div className="flex items-center justify-between pt-1">
              <span className="text-xs font-medium text-slate-700">Available & In Stock</span>
              <Switch checked={newAddonAvailable} onCheckedChange={setNewAddonAvailable} />
            </div>

            {/* Parent Dishes Multi-Select */}
            <div className="space-y-1.5 pt-1">
              <div className="flex items-center justify-between">
                <label className="text-[11px] font-semibold text-slate-700">
                  Attach To Parent Dishes ({selectedParentDishIds.length} selected)
                </label>
                <div className="flex gap-2">
                  <button
                    type="button"
                    onClick={() => setSelectedParentDishIds(items.map((i) => i.id))}
                    className="text-[10px] text-[#16A34A] hover:underline font-semibold"
                  >
                    Select All
                  </button>
                  <button
                    type="button"
                    onClick={() => setSelectedParentDishIds([])}
                    className="text-[10px] text-slate-500 hover:underline"
                  >
                    Clear
                  </button>
                </div>
              </div>

              <Input
                type="text"
                placeholder="Filter dishes..."
                value={createFormDishSearch}
                onChange={(e) => setCreateFormDishSearch(e.target.value)}
                className="text-xs h-8 bg-white rounded-lg border-slate-200"
              />

              <div className="max-h-36 overflow-y-auto border border-slate-200 rounded-xl bg-white p-2 grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                {createFormFilteredDishes.map((dish) => {
                  const isChecked = selectedParentDishIds.includes(dish.id);
                  return (
                    <label
                      key={dish.id}
                      className={cn(
                        'flex items-center gap-2 p-1.5 rounded-lg border text-xs cursor-pointer transition-colors',
                        isChecked
                          ? 'bg-emerald-50 border-emerald-300 text-emerald-900 font-semibold'
                          : 'border-slate-100 hover:bg-slate-50 text-slate-700'
                      )}
                    >
                      <input
                        type="checkbox"
                        checked={isChecked}
                        onChange={(e) => {
                          if (e.target.checked) {
                            setSelectedParentDishIds([...selectedParentDishIds, dish.id]);
                          } else {
                            setSelectedParentDishIds(selectedParentDishIds.filter((id) => id !== dish.id));
                          }
                        }}
                        className="rounded border-slate-300 text-[#16A34A] focus:ring-[#16A34A]/20 cursor-pointer"
                      />
                      <span className="truncate">{dish.name}</span>
                    </label>
                  );
                })}
              </div>
            </div>

            <div className="flex justify-end gap-2 pt-2">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => {
                  setShowCreateForm(false);
                  setPendingCreatedItem(null);
                }}
                className="text-xs rounded-xl"
              >
                Cancel
              </Button>
              <Button
                type="submit"
                size="sm"
                disabled={isCreating}
                className="text-xs bg-[#16A34A] hover:bg-[#15803D] text-white font-bold rounded-xl gap-1.5"
              >
                {isCreating ? (
                  <>
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    <span>{pendingCreatedItem ? 'Attaching...' : 'Saving...'}</span>
                  </>
                ) : (
                  <>
                    <Check className="w-3.5 h-3.5" />
                    <span>{pendingCreatedItem ? 'Retry Attaching Add-on' : 'Create & Attach Add-on'}</span>
                  </>
                )}
              </Button>
            </div>
          </form>
        )}

        {/* Attach Existing Item Sub-Dialog / Section */}
        {attachingCatalogItem && (
          <div className="p-4 rounded-2xl bg-amber-50/60 border border-amber-200 space-y-3 animate-in fade-in slide-in-from-top-2">
            <div className="flex items-center justify-between">
              <div>
                <span className="text-xs font-bold text-amber-950 flex items-center gap-1.5">
                  <LinkIcon className="w-3.5 h-3.5 text-amber-600" />
                  Attach Existing Catalog Item: "{attachingCatalogItem.name}" ({formatPKR(attachingCatalogItem.price)})
                </span>
                <p className="text-[11px] text-amber-800/80 mt-0.5">
                  Select which dishes will have this item available as an add-on.
                </p>
              </div>
              <button
                type="button"
                onClick={() => {
                  setAttachingCatalogItem(null);
                  setTargetDishIds([]);
                }}
                className="text-slate-400 hover:text-slate-600 text-xs"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <Input
              type="text"
              placeholder="Filter dishes..."
              value={attachExistingDishSearch}
              onChange={(e) => setAttachExistingDishSearch(e.target.value)}
              className="text-xs h-8 bg-white rounded-lg border-amber-200"
            />

            <div className="max-h-36 overflow-y-auto border border-amber-200/80 rounded-xl bg-white p-2 grid grid-cols-1 sm:grid-cols-2 gap-1.5">
              {attachExistingFilteredDishes.map((dish) => {
                const isChecked = targetDishIds.includes(dish.id);
                return (
                  <label
                    key={dish.id}
                    className={cn(
                      'flex items-center gap-2 p-1.5 rounded-lg border text-xs cursor-pointer transition-colors',
                      isChecked
                        ? 'bg-amber-100/70 border-amber-300 text-amber-950 font-semibold'
                        : 'border-slate-100 hover:bg-slate-50 text-slate-700'
                    )}
                  >
                    <input
                      type="checkbox"
                      checked={isChecked}
                      onChange={(e) => {
                        if (e.target.checked) {
                          setTargetDishIds([...targetDishIds, dish.id]);
                        } else {
                          setTargetDishIds(targetDishIds.filter((id) => id !== dish.id));
                        }
                      }}
                      className="rounded border-slate-300 text-amber-600 focus:ring-amber-500/20 cursor-pointer"
                    />
                    <span className="truncate">{dish.name}</span>
                  </label>
                );
              })}
            </div>

            <div className="flex justify-end gap-2 pt-1">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => {
                  setAttachingCatalogItem(null);
                  setTargetDishIds([]);
                }}
                className="text-xs rounded-xl"
              >
                Cancel
              </Button>
              <Button
                type="button"
                size="sm"
                disabled={isAttaching || targetDishIds.length === 0}
                onClick={handleAttachExisting}
                className="text-xs bg-amber-600 hover:bg-amber-700 text-white font-bold rounded-xl gap-1.5"
              >
                {isAttaching ? (
                  <>
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    <span>Attaching...</span>
                  </>
                ) : (
                  <>
                    <Check className="w-3.5 h-3.5" />
                    <span>Attach to {targetDishIds.length} Selected Dishes</span>
                  </>
                )}
              </Button>
            </div>
          </div>
        )}

        {/* Search Bar */}
        <div className="relative pt-1">
          <Search className="w-4 h-4 text-slate-400 absolute left-3.5 top-4.5 pointer-events-none" />
          <Input
            type="text"
            placeholder="Search add-on names, attached dishes, or catalog items..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            className="pl-9 text-xs h-10 rounded-xl border-slate-200"
          />
        </div>

        <div className="grid grid-cols-1 md:grid-cols-12 gap-6 pt-1">
          {/* Left Panel: Active Add-on Relationships */}
          <div className="md:col-span-7 space-y-4 border-b md:border-b-0 md:border-r border-slate-100 pb-6 md:pb-0 md:pr-6">
            <div className="flex items-center justify-between">
              <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                <Sparkles className="w-3.5 h-3.5 text-[#16A34A]" />
                <span>Active Add-ons in Menu</span>
                <span className="text-slate-400 font-normal font-mono text-xs">
                  ({filteredActiveAddOns.length})
                </span>
              </h4>
            </div>

            <div className="max-h-96 overflow-y-auto space-y-2.5 pr-1">
              {filteredActiveAddOns.length === 0 ? (
                <div className="text-center py-10 border border-dashed border-slate-200 rounded-2xl">
                  <Sparkles className="w-8 h-8 text-slate-300 mx-auto mb-1.5" />
                  <p className="text-xs text-slate-500 font-semibold">No active add-on relationships found.</p>
                  <p className="text-[11px] text-slate-400 mt-0.5">
                    Create a new add-on or attach catalog items using the buttons above.
                  </p>
                </div>
              ) : (
                filteredActiveAddOns.map((addon) => (
                  <div
                    key={addon.key}
                    className="p-4 rounded-2xl border border-slate-200/80 bg-white hover:border-slate-300 transition-all shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-2"
                  >
                    <div className="flex items-center justify-between">
                      <div className="flex items-center gap-3 min-w-0 pr-2">
                        <div className="p-2 rounded-xl bg-emerald-50 text-[#16A34A] shrink-0 border border-emerald-100">
                          <Package className="w-4 h-4" />
                        </div>
                        <div className="min-w-0">
                          <div className="flex items-center gap-2">
                            <span className="text-xs font-bold text-slate-900 truncate">{addon.name}</span>
                            {!addon.isRelational && (
                              <span className="text-[9px] font-bold px-1.5 py-0.5 rounded bg-amber-100 text-amber-800">
                                Legacy
                              </span>
                            )}
                            <span className="text-xs font-bold text-[#16A34A] shrink-0 font-mono">
                              {formatPKR(addon.price)}
                            </span>
                          </div>
                          <p className="text-[11px] text-slate-400 truncate mt-0.5">
                            {addon.isRelational
                              ? `Attached to ${addon.attachedItemNames.length} menu ${addon.attachedItemNames.length === 1 ? 'item' : 'items'}`
                              : `Attached to: ${addon.parentItemName}`}
                          </p>
                        </div>
                      </div>

                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => handleDeleteAddOn(addon)}
                        className="h-8 w-8 p-0 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg shrink-0"
                        title={addon.isRelational ? 'Detach from all items' : `Detach from ${addon.parentItemName}`}
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </Button>
                    </div>

                    {/* Attached Dishes Tags */}
                    {addon.attachedItemNames.length > 0 && (
                      <div className="pt-2 border-t border-slate-100 flex flex-wrap gap-1">
                        <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider block mr-1 self-center">
                          Dishes:
                        </span>
                        {addon.attachedItemNames.map((itemName, idx) => (
                          <span
                            key={idx}
                            className="inline-flex items-center text-[10px] px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 font-medium"
                          >
                            {itemName}
                          </span>
                        ))}
                      </div>
                    )}
                  </div>
                ))
              )}
            </div>
          </div>

          {/* Right Panel: Available Attachable Menu Items */}
          <div className="md:col-span-5 space-y-4">
            <div className="flex items-center justify-between">
              <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                <Utensils className="w-3.5 h-3.5 text-[#16A34A]" />
                <span>Available Menu Items</span>
                <span className="text-slate-400 font-normal font-mono text-xs">
                  ({attachableCatalogItems.length})
                </span>
              </h4>
            </div>

            <p className="text-xs text-slate-400">
              Any item from your catalog can be attached as an add-on to other dishes.
            </p>

            <div className="max-h-96 overflow-y-auto space-y-2 pr-1">
              {attachableCatalogItems.length === 0 ? (
                <div className="text-center py-8 border border-dashed border-slate-200 rounded-2xl text-xs text-slate-400">
                  No catalog items found.
                </div>
              ) : (
                attachableCatalogItems.map((item) => (
                  <div
                    key={item.id}
                    className="flex items-center justify-between p-3 rounded-xl border border-slate-200/80 bg-slate-50/50 text-xs"
                  >
                    <div className="min-w-0 pr-2">
                      <p className="font-semibold text-slate-900 truncate">{item.name}</p>
                      <p className="text-[10px] text-slate-400 truncate">
                        {item.categoryName} • {item.isAvailable ? 'In Stock' : 'Sold Out'}
                      </p>
                    </div>
                    <div className="flex items-center gap-2 shrink-0">
                      <span className="font-bold text-[#16A34A] font-mono">
                        {formatPKR(item.price)}
                      </span>
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => {
                          setAttachingCatalogItem(item);
                          setTargetDishIds([]);
                        }}
                        className="h-7 px-2.5 text-[11px] font-semibold text-emerald-700 border-emerald-300 hover:bg-emerald-50 rounded-lg"
                      >
                        Attach
                      </Button>
                    </div>
                  </div>
                ))
              )}
            </div>
          </div>
        </div>

        <div className="pt-3 border-t border-slate-100 flex justify-end">
          <Button
            type="button"
            onClick={onClose}
            className="rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-semibold h-10 px-5 text-xs shadow-xs"
          >
            Close
          </Button>
        </div>
      </DialogContent>
    </Dialog>
  );
}
