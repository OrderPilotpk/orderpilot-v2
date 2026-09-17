import { useState, useRef } from 'react';
import { useCatalog } from '../../hooks/useCatalog';
import { AddOnVariation } from '../../types';
import { catalogApi } from '../../api/catalog.api';
import { useQueryClient } from '@tanstack/react-query';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Sparkles, Pencil, Trash2, Search, X, Check, Loader2, AlertCircle, Plus, Layers, Undo2 } from 'lucide-react';
import { formatPKR } from '../../lib/utils';

interface AddOnItem {
  id: string;
  name: string;
  price: number;
  variations?: AddOnVariation[];
  itemCount?: number;
}

interface AddOnsManagementModalProps {
  isOpen: boolean;
  onClose: () => void;
}

export function AddOnsManagementModal({ isOpen, onClose }: AddOnsManagementModalProps) {
  const { items } = useCatalog();
  const queryClient = useQueryClient();

  const [name, setName] = useState('');
  const [price, setPrice] = useState('');
  const [variations, setVariations] = useState<{ id: string; name: string; price: string }[]>([]);
  const [editingAddOn, setEditingAddOn] = useState<AddOnItem | null>(null);
  const [searchQuery, setSearchQuery] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [deletingId, setDeletingId] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [toast, setToast] = useState<string | null>(null);

  // Optimistic Instant Deletion & 10s Undo State
  const [hiddenAddOnNames, setHiddenAddOnNames] = useState<Set<string>>(new Set());
  const [undoNotice, setUndoNotice] = useState<{ addon: AddOnItem; secondsLeft: number } | null>(null);

  const pendingDeleteRef = useRef<{
    addon: AddOnItem;
    timeoutId: NodeJS.Timeout;
    intervalId: NodeJS.Timeout;
  } | null>(null);

  // Custom Local Storage Add-ons State
  const [customAddOns, setCustomAddOns] = useState<AddOnItem[]>(() => {
    try {
      const saved = localStorage.getItem('orderpilot_custom_addons');
      return saved ? JSON.parse(saved) : [];
    } catch {
      return [];
    }
  });

  const saveCustomAddOns = (list: AddOnItem[]) => {
    setCustomAddOns(list);
    try {
      localStorage.setItem('orderpilot_custom_addons', JSON.stringify(list));
    } catch (e) {
      console.error('Failed to save add-ons to localStorage', e);
    }
  };

  const showToast = (msg: string) => {
    setToast(msg);
    setTimeout(() => setToast(null), 3000);
  };

  // Derive aggregated Add-ons list from all menu items + custom add-ons
  const derivedAddOnsMap = new Map<string, AddOnItem>();

  // 1. Add custom stored add-ons
  customAddOns.forEach((a) => {
    const key = a.name.trim().toLowerCase();
    derivedAddOnsMap.set(key, { ...a, itemCount: 0 });
  });

  // 2. Aggregate add-ons attached to catalog items
  items.forEach((item) => {
    const itemAddOns = item.aiDetails?.addOns || [];
    itemAddOns.forEach((a) => {
      const key = a.name.trim().toLowerCase();
      const existing = derivedAddOnsMap.get(key);
      if (existing) {
        existing.itemCount = (existing.itemCount || 0) + 1;
        if (!existing.price && a.price) existing.price = a.price;
        if ((!existing.variations || existing.variations.length === 0) && a.variations && a.variations.length > 0) {
          existing.variations = a.variations;
        }
      } else {
        derivedAddOnsMap.set(key, {
          id: a.id || `add_${Date.now()}_${Math.random().toString(36).substr(2, 4)}`,
          name: a.name.trim(),
          price: a.price || 0,
          variations: a.variations || [],
          itemCount: 1,
        });
      }
    });
  });

  const allAddOns = Array.from(derivedAddOnsMap.values());
  const filteredAddOns = allAddOns.filter(
    (a) =>
      !hiddenAddOnNames.has(a.name.trim().toLowerCase()) &&
      (a.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
        (a.variations || []).some((v) => v.name.toLowerCase().includes(searchQuery.toLowerCase())))
  );

  const resetForm = () => {
    setName('');
    setPrice('');
    setVariations([]);
    setEditingAddOn(null);
    setError(null);
  };

  const handleEditClick = (addon: AddOnItem) => {
    setEditingAddOn(addon);
    setName(addon.name);
    setPrice(addon.price.toString());
    setVariations(
      (addon.variations || []).map((v) => ({
        id: v.id,
        name: v.name,
        price: v.price.toString(),
      }))
    );
    setError(null);
  };

  const handleAddVariation = () => {
    setVariations((prev) => [
      ...prev,
      { id: `var_${Date.now()}_${Math.random().toString(36).substr(2, 4)}`, name: '', price: '' },
    ]);
  };

  const handleRemoveVariation = (index: number) => {
    setVariations((prev) => prev.filter((_, i) => i !== index));
  };

  const handleVariationChange = (index: number, field: 'name' | 'price', value: string) => {
    setVariations((prev) => {
      const copy = [...prev];
      copy[index] = { ...copy[index], [field]: value };
      return copy;
    });
  };

  const commitPendingDelete = async (addonToCommit: AddOnItem) => {
    const targetName = addonToCommit.name.trim();

    // Remove from local custom store
    const updatedCustom = customAddOns.filter((a) => a.name.trim().toLowerCase() !== targetName.toLowerCase());
    saveCustomAddOns(updatedCustom);

    // Call fast 5ms backend SQL delete by name
    await catalogApi.deleteAddOnByName(targetName);
    await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
  };

  const handleDeleteClick = (addon: AddOnItem) => {
    const targetName = addon.name.trim();
    const key = targetName.toLowerCase();

    // If there is already a pending delete waiting, commit it immediately
    if (pendingDeleteRef.current) {
      clearTimeout(pendingDeleteRef.current.timeoutId);
      clearInterval(pendingDeleteRef.current.intervalId);
      commitPendingDelete(pendingDeleteRef.current.addon);
      pendingDeleteRef.current = null;
    }

    // 1. Optimistic instant removal from UI (0ms delay!)
    setHiddenAddOnNames((prev) => new Set(prev).add(key));

    if (editingAddOn?.name.trim().toLowerCase() === key) {
      resetForm();
    }

    // 2. Start 10-second undo countdown timer
    let secondsLeft = 10;
    setUndoNotice({ addon, secondsLeft });

    const intervalId = setInterval(() => {
      secondsLeft -= 1;
      if (secondsLeft > 0) {
        setUndoNotice({ addon, secondsLeft });
      } else {
        clearInterval(intervalId);
      }
    }, 1000);

    const timeoutId = setTimeout(async () => {
      clearInterval(intervalId);
      setUndoNotice(null);
      pendingDeleteRef.current = null;
      await commitPendingDelete(addon);
    }, 10000);

    pendingDeleteRef.current = { addon, timeoutId, intervalId };
  };

  const handleUndoDelete = () => {
    if (pendingDeleteRef.current) {
      clearTimeout(pendingDeleteRef.current.timeoutId);
      clearInterval(pendingDeleteRef.current.intervalId);

      const restoredKey = pendingDeleteRef.current.addon.name.trim().toLowerCase();
      setHiddenAddOnNames((prev) => {
        const next = new Set(prev);
        next.delete(restoredKey);
        return next;
      });

      showToast(`Restored add-on "${pendingDeleteRef.current.addon.name}".`);
      pendingDeleteRef.current = null;
      setUndoNotice(null);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const trimmedName = name.trim();
    const parsedPrice = parseFloat(price) || 0;

    if (!trimmedName) {
      setError('Please enter an add-on name.');
      return;
    }

    const isDuplicate = allAddOns.some(
      (a) => a.name.toLowerCase() === trimmedName.toLowerCase() && a.name.toLowerCase() !== editingAddOn?.name.toLowerCase()
    );

    if (isDuplicate) {
      setError('An add-on with this name already exists.');
      return;
    }

    setIsSubmitting(true);
    setError(null);

    const parsedVariations: AddOnVariation[] = variations
      .filter((v) => v.name.trim().length > 0)
      .map((v) => ({
        id: v.id || `var_${Date.now()}_${Math.random().toString(36).substr(2, 4)}`,
        name: v.name.trim(),
        price: parseFloat(v.price) || 0,
      }));

    try {
      const newAddonObj: AddOnItem = {
        id: editingAddOn?.id || `add_${Date.now()}`,
        name: trimmedName,
        price: parsedPrice,
        variations: parsedVariations.length > 0 ? parsedVariations : undefined,
      };

      if (editingAddOn) {
        const oldTargetName = editingAddOn.name.trim().toLowerCase();

        // Update custom local storage
        const updatedCustom = customAddOns.map((a) =>
          a.name.trim().toLowerCase() === oldTargetName ? newAddonObj : a
        );
        if (!updatedCustom.some((a) => a.name.trim().toLowerCase() === trimmedName.toLowerCase())) {
          updatedCustom.push(newAddonObj);
        }
        saveCustomAddOns(updatedCustom);

        // Update items attached to old add-on name concurrently
        const itemsToUpdate = items.filter((item) =>
          (item.aiDetails?.addOns || []).some((a) => a.name.trim().toLowerCase() === oldTargetName)
        );

        if (itemsToUpdate.length > 0) {
          await Promise.all(
            itemsToUpdate.map((item) => {
              const updatedAddons = (item.aiDetails?.addOns || []).map((a) =>
                a.name.trim().toLowerCase() === oldTargetName
                  ? { ...a, name: trimmedName, price: parsedPrice, variations: parsedVariations.length > 0 ? parsedVariations : undefined }
                  : a
              );
              return catalogApi.updateMenuItem(item.id, {
                ...item,
                aiDetails: {
                  aliases: item.aiDetails?.aliases || [item.name],
                  ingredients: item.aiDetails?.ingredients || [],
                  spiceLevel: item.aiDetails?.spiceLevel || 'mild',
                  dietaryType: item.aiDetails?.dietaryType || 'halal',
                  servingSize: item.aiDetails?.servingSize || '1 Person',
                  prepTimeMinutes: item.aiDetails?.prepTimeMinutes || 15,
                  variants: item.aiDetails?.variants || [],
                  addOns: updatedAddons,
                },
              });
            })
          );

          await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
        }

        showToast(`Add-on updated to "${trimmedName}" (${formatPKR(parsedPrice)})`);
      } else {
        // Create new add-on
        const updatedCustom = [...customAddOns, newAddonObj];
        saveCustomAddOns(updatedCustom);
        showToast(`Added new add-on "${trimmedName}" (${formatPKR(parsedPrice)})`);
      }

      resetForm();
    } catch (err: any) {
      console.error('Failed to save add-on:', err);
      setError(err?.message || 'Failed to save add-on. Please try again.');
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-4xl max-h-[90vh] overflow-y-auto">
        <DialogHeader className="pb-3 border-b border-brand-border">
          <DialogTitle className="text-lg font-bold text-brand-navy flex items-center gap-2">
            <Sparkles className="w-5 h-5 text-emerald-600" />
            Manage Add-ons & Extra Toppings
          </DialogTitle>
          <p className="text-xs text-brand-muted mt-0.5">
            Create, edit, or remove extra dips, cheese slices, and variation options available across your restaurant menu.
          </p>
        </DialogHeader>

        {/* 10-Second Undo Banner Toast */}
        {undoNotice && (
          <div className="p-3 rounded-xl bg-slate-900 text-white shadow-md border border-slate-800 text-xs font-semibold flex items-center justify-between animate-in fade-in slide-in-from-top-2">
            <div className="flex items-center gap-2">
              <span className="w-2 h-2 rounded-full bg-rose-500 animate-pulse" />
              <span>
                Add-on <strong className="text-white">"{undoNotice.addon.name}"</strong> deleted.
              </span>
            </div>
            <button
              type="button"
              onClick={handleUndoDelete}
              className="px-3 py-1 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-lg transition-colors flex items-center gap-1.5 shadow-sm"
            >
              <Undo2 className="w-3.5 h-3.5" />
              <span>Undo ({undoNotice.secondsLeft}s)</span>
            </button>
          </div>
        )}

        {/* Status Toast */}
        {toast && (
          <div className="p-3 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-xs font-semibold text-emerald-600 flex items-center justify-between animate-in fade-in">
            <span>{toast}</span>
            <X className="w-3.5 h-3.5 cursor-pointer" onClick={() => setToast(null)} />
          </div>
        )}

        {/* Error Notification */}
        {error && (
          <div className="p-3 rounded-xl bg-rose-500/10 border border-rose-500/20 text-xs font-semibold text-rose-600 flex items-center gap-2">
            <AlertCircle className="w-4 h-4 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        <div className="grid grid-cols-1 md:grid-cols-12 gap-6 pt-2">
          {/* Left Form: Add / Edit Add-on & Variations */}
          <div className="md:col-span-5 space-y-4 border-b md:border-b-0 md:border-r border-brand-border pb-6 md:pb-0 md:pr-6">
            <h4 className="text-xs font-bold uppercase tracking-wider text-brand-navy flex items-center justify-between">
              <span>{editingAddOn ? 'Edit Add-on' : 'Add New Add-on'}</span>
              {editingAddOn && (
                <button
                  type="button"
                  onClick={resetForm}
                  className="text-[11px] text-brand-muted hover:text-brand-navy underline lowercase font-normal"
                >
                  Cancel Edit
                </button>
              )}
            </h4>

            <form onSubmit={handleSubmit} className="space-y-4">
              <div>
                <label className="block text-xs font-medium text-brand-navy mb-1">
                  Add-on Name <span className="text-brand-rose-500">*</span>
                </label>
                <Input
                  type="text"
                  placeholder="e.g. Dip Sauce, Extra Cheese"
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  className="text-xs"
                  required
                />
              </div>

              <div>
                <label className="block text-xs font-medium text-brand-navy mb-1">
                  Base Price (PKR) <span className="text-brand-rose-500">*</span>
                </label>
                <Input
                  type="number"
                  min="0"
                  step="5"
                  placeholder="e.g. 50"
                  value={price}
                  onChange={(e) => setPrice(e.target.value)}
                  className="text-xs"
                  required
                />
              </div>

              {/* Add-on Variations / Options */}
              <div className="space-y-2 pt-2 border-t border-brand-border/60">
                <div className="flex items-center justify-between">
                  <label className="text-xs font-semibold text-brand-navy flex items-center gap-1">
                    <Layers className="w-3.5 h-3.5 text-emerald-600" />
                    <span>Add-on Variations / Options</span>
                  </label>
                  <button
                    type="button"
                    onClick={handleAddVariation}
                    className="text-xs text-emerald-600 hover:text-emerald-700 font-semibold flex items-center gap-1 bg-emerald-50 dark:bg-emerald-950 px-2 py-0.5 rounded border border-emerald-200"
                  >
                    <Plus className="w-3.5 h-3.5" /> Add Variation
                  </button>
                </div>
                <p className="text-[11px] text-brand-muted">
                  Add flavor options (e.g. Garlic Mayo, Chipotle, BBQ) with specific prices.
                </p>

                <div className="space-y-2 max-h-48 overflow-y-auto pr-1">
                  {variations.length === 0 ? (
                    <p className="text-[11px] text-slate-400 italic py-1">No variation options added yet.</p>
                  ) : (
                    variations.map((v, idx) => (
                      <div key={v.id || idx} className="flex items-center gap-2">
                        <Input
                          placeholder="e.g. Garlic Mayo"
                          value={v.name}
                          onChange={(e) => handleVariationChange(idx, 'name', e.target.value)}
                          className="text-xs h-8"
                        />
                        <div className="relative w-28 shrink-0 flex items-center">
                          <span className="absolute left-2 text-[10px] font-bold text-brand-muted pointer-events-none">
                            PKR
                          </span>
                          <Input
                            type="number"
                            min="0"
                            step="5"
                            placeholder="Price"
                            value={v.price}
                            onChange={(e) => handleVariationChange(idx, 'price', e.target.value)}
                            className="text-xs h-8 pl-9"
                          />
                        </div>
                        <button
                          type="button"
                          onClick={() => handleRemoveVariation(idx)}
                          className="p-1 text-rose-500 hover:bg-rose-50 rounded"
                          title="Remove Variation"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                        </button>
                      </div>
                    ))
                  )}
                </div>
              </div>

              <div className="pt-2">
                <Button
                  type="submit"
                  disabled={isSubmitting}
                  className="w-full text-xs font-bold gap-1.5 bg-emerald-600 hover:bg-emerald-700 text-white"
                >
                  {isSubmitting ? (
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                  ) : editingAddOn ? (
                    <Check className="w-3.5 h-3.5" />
                  ) : (
                    <Plus className="w-3.5 h-3.5" />
                  )}
                  <span>{editingAddOn ? 'Update Add-on' : 'Create Add-on'}</span>
                </Button>
              </div>
            </form>
          </div>

          {/* Right Panel: Searchable Add-ons List */}
          <div className="md:col-span-7 space-y-4">
            <div className="flex items-center justify-between">
              <h4 className="text-xs font-bold uppercase tracking-wider text-brand-navy flex items-center gap-1.5">
                <Sparkles className="w-3.5 h-3.5 text-emerald-600" />
                <span>Active Add-ons & Extra Toppings</span>
                <span className="text-brand-muted font-normal font-mono text-[11px]">({allAddOns.length})</span>
              </h4>
            </div>

            {/* Search Input */}
            <div className="relative">
              <Search className="w-3.5 h-3.5 text-brand-muted absolute left-3 top-3" />
              <Input
                type="text"
                placeholder="Search add-ons or variations..."
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                className="pl-8 text-xs"
              />
            </div>

            {/* Add-ons List Container */}
            <div className="max-h-80 overflow-y-auto space-y-2.5 pr-1">
              {filteredAddOns.length === 0 ? (
                <div className="text-center py-8 border border-dashed border-brand-border rounded-xl">
                  <Sparkles className="w-7 h-7 text-slate-300 mx-auto mb-1" />
                  <p className="text-xs text-brand-muted">No add-ons found.</p>
                </div>
              ) : (
                filteredAddOns.map((addon) => {
                  const isEditingThis = editingAddOn?.id === addon.id || editingAddOn?.name.toLowerCase() === addon.name.toLowerCase();
                  const hasVariations = addon.variations && addon.variations.length > 0;

                  return (
                    <div
                      key={addon.id}
                      className={`p-3 rounded-xl border transition-all space-y-2 ${
                        isEditingThis
                          ? 'border-emerald-500 bg-emerald-500/10'
                          : 'border-brand-border bg-brand-bg/40 hover:bg-brand-bg'
                      }`}
                    >
                      <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2.5 min-w-0 pr-2">
                          <div className="p-2 rounded-lg bg-emerald-500/15 text-emerald-600 shrink-0">
                            <Sparkles className="w-3.5 h-3.5" />
                          </div>
                          <div className="min-w-0">
                            <div className="flex items-center gap-2">
                              <span className="text-xs font-bold text-brand-navy truncate">{addon.name}</span>
                              <span className="text-xs font-extrabold text-emerald-600 shrink-0 font-mono">
                                {formatPKR(addon.price)}
                              </span>
                            </div>
                            {addon.itemCount !== undefined && addon.itemCount > 0 ? (
                              <p className="text-[11px] text-brand-muted truncate mt-0.5">
                                Attached to {addon.itemCount} menu {addon.itemCount === 1 ? 'item' : 'items'}
                              </p>
                            ) : (
                              <p className="text-[11px] text-slate-400 truncate mt-0.5">Preset store option</p>
                            )}
                          </div>
                        </div>

                        <div className="flex items-center gap-1 shrink-0">
                          <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => handleEditClick(addon)}
                            className="h-8 w-8 p-0 text-brand-muted hover:text-emerald-600 hover:bg-emerald-500/10"
                            title="Edit Add-on"
                          >
                            <Pencil className="w-3.5 h-3.5" />
                          </Button>
                          <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => handleDeleteClick(addon)}
                            disabled={deletingId === addon.id}
                            className="h-8 w-8 p-0 text-brand-muted hover:text-rose-600 hover:bg-rose-500/10"
                            title="Delete Add-on"
                          >
                            {deletingId === addon.id ? (
                              <Loader2 className="w-3.5 h-3.5 animate-spin text-rose-600" />
                            ) : (
                              <Trash2 className="w-3.5 h-3.5" />
                            )}
                          </Button>
                        </div>
                      </div>

                      {/* Render Variation Options Pills */}
                      {hasVariations && (
                        <div className="pt-1.5 border-t border-brand-border/40">
                          <span className="text-[10px] font-bold text-brand-muted uppercase tracking-wider block mb-1">
                            Variations ({addon.variations!.length})
                          </span>
                          <div className="flex flex-wrap gap-1.5">
                            {addon.variations!.map((v) => (
                              <span
                                key={v.id || v.name}
                                className="inline-flex items-center gap-1 text-[11px] px-2 py-0.5 rounded-lg bg-emerald-500/10 text-emerald-700 border border-emerald-500/20 font-medium"
                              >
                                <span>{v.name}</span>
                                <span className="font-bold font-mono">({formatPKR(v.price)})</span>
                              </span>
                            ))}
                          </div>
                        </div>
                      )}
                    </div>
                  );
                })
              )}
            </div>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}
