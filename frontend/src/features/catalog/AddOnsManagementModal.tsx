import { useState, useEffect } from 'react';
import { useCatalog } from '../../hooks/useCatalog';
import { AddOnVariation } from '../../types';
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
import { Sparkles, Pencil, Trash2, Search, X, Check, Loader2, AlertCircle, Plus, Layers } from 'lucide-react';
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

function DeleteToastCard({
  addonName,
  onUndo,
  onClose,
  durationSeconds = 10,
}: {
  addonName: string;
  onUndo: () => void;
  onClose: () => void;
  durationSeconds?: number;
}) {
  const [secondsLeft, setSecondsLeft] = useState(durationSeconds);

  useEffect(() => {
    const timer = setInterval(() => {
      setSecondsLeft((prev) => {
        if (prev <= 1) {
          clearInterval(timer);
          onClose();
          return 0;
        }
        return prev - 1;
      });
    }, 1000);
    return () => clearInterval(timer);
  }, [onClose]);

  return (
    <div
      style={{ pointerEvents: 'auto' }}
      onPointerDown={(e) => e.stopPropagation()}
      className="pointer-events-auto relative w-[370px] bg-white text-slate-900 border border-slate-200/90 shadow-xl rounded-2xl p-4 flex items-center justify-between gap-3 animate-in fade-in slide-in-from-bottom-4"
    >
      <button
        type="button"
        style={{ pointerEvents: 'auto' }}
        onPointerDown={(e) => e.stopPropagation()}
        onClick={(e) => {
          e.stopPropagation();
          onClose();
        }}
        className="pointer-events-auto absolute -top-2.5 -left-2.5 w-6 h-6 rounded-full bg-white border border-slate-200 shadow-sm flex items-center justify-center text-slate-500 hover:text-slate-800 hover:bg-slate-50 transition-colors cursor-pointer"
        title="Dismiss and confirm"
      >
        <X className="w-3.5 h-3.5" />
      </button>

      <div className="flex-1 min-w-0 pr-2">
        <p className="text-sm font-semibold text-slate-900 tracking-tight">
          Add-on &quot;{addonName}&quot; deleted
        </p>
        <p className="text-xs text-slate-500 mt-0.5">
          You can undo this deletion within {secondsLeft} seconds.
        </p>
      </div>

      <button
        type="button"
        style={{ pointerEvents: 'auto' }}
        onPointerDown={(e) => e.stopPropagation()}
        onClick={(e) => {
          e.stopPropagation();
          onUndo();
        }}
        className="pointer-events-auto px-3.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold rounded-lg transition-all shrink-0 cursor-pointer active:scale-95 shadow-sm"
      >
        Undo ({secondsLeft}s)
      </button>
    </div>
  );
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
  const [error, setError] = useState<string | null>(null);

  // Optimistic Instant Deletion State
  const [hiddenAddOnNames, setHiddenAddOnNames] = useState<Set<string>>(new Set());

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

  // Size suffix grouping regex
  const sizeSuffixRegex = /\s*[\(\[-–—:]?\s*(small|medium|large|jumbo|xl|xxl|half|full|regular|single|double|family|1\s*person|2\s*persons|\d+\s*pcs|\d+\s*inch)[\)\]]?\s*$/i;

  // Derive aggregated Add-ons list from all menu items + custom add-ons
  const derivedAddOnsMap = new Map<string, AddOnItem>();

  const processAddOnCandidate = (
    rawAddOn: { id?: string; name: string; price: number; variations?: AddOnVariation[] },
    isFromItem: boolean
  ) => {
    let cleanName = rawAddOn.name.trim();
    let variantName = '';

    const match = cleanName.match(sizeSuffixRegex);
    if (match) {
      const extractedSize = match[1].trim();
      cleanName = cleanName.replace(sizeSuffixRegex, '').trim();
      variantName = extractedSize.charAt(0).toUpperCase() + extractedSize.slice(1);
    }

    const key = cleanName.toLowerCase();
    const existing = derivedAddOnsMap.get(key);

    const incomingVariations: AddOnVariation[] = [];
    if (rawAddOn.variations && rawAddOn.variations.length > 0) {
      incomingVariations.push(...rawAddOn.variations);
    } else if (variantName) {
      incomingVariations.push({
        id: `var_${Date.now()}_${Math.random().toString(36).substr(2, 4)}`,
        name: variantName,
        price: rawAddOn.price || 0,
      });
    }

    if (existing) {
      if (isFromItem) {
        existing.itemCount = (existing.itemCount || 0) + 1;
      }
      if (!existing.price && rawAddOn.price) {
        existing.price = rawAddOn.price;
      }

      const currentVars = existing.variations || [];
      incomingVariations.forEach((iv) => {
        if (!currentVars.some((cv) => cv.name.toLowerCase() === iv.name.toLowerCase())) {
          currentVars.push(iv);
        }
      });
      existing.variations = currentVars;
    } else {
      derivedAddOnsMap.set(key, {
        id: rawAddOn.id || `add_${Date.now()}_${Math.random().toString(36).substr(2, 4)}`,
        name: cleanName,
        price: rawAddOn.price || 0,
        variations: incomingVariations,
        itemCount: isFromItem ? 1 : 0,
      });
    }
  };

  // 1. Add custom stored add-ons
  customAddOns.forEach((a) => processAddOnCandidate(a, false));

  // 2. Aggregate add-ons attached to catalog items
  items.forEach((item) => {
    const itemAddOns = item.aiDetails?.addOns || [];
    itemAddOns.forEach((a) => processAddOnCandidate(a, true));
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

    // 1. Optimistic instant removal from UI (0ms delay!)
    setHiddenAddOnNames((prev) => new Set(prev).add(key));

    if (editingAddOn?.name.trim().toLowerCase() === key) {
      resetForm();
    }

    let isUndone = false;
    let isCommitted = false;

    const executeCommit = () => {
      if (!isUndone && !isCommitted) {
        isCommitted = true;
        commitPendingDelete(addon);
      }
    };

    // 2. Trigger toast with live 10-second countdown & Undo action
    toast.custom(
      (t: string | number) => (
        <DeleteToastCard
          addonName={addon.name}
          durationSeconds={10}
          onUndo={() => {
            isUndone = true;
            setHiddenAddOnNames((prev) => {
              const next = new Set(prev);
              next.delete(key);
              return next;
            });
            toast.dismiss(t);
            toast.success(`Restored "${addon.name}"`, { duration: 2500 });
          }}
          onClose={() => {
            toast.dismiss(t);
            executeCommit();
          }}
        />
      ),
      {
        duration: 10000,
        onAutoClose: () => {
          executeCommit();
        },
        onDismiss: () => {
          executeCommit();
        },
      }
    );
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

        toast.success(`Add-on updated to "${trimmedName}" (${formatPKR(parsedPrice)})`);
      } else {
        // Create new add-on
        const updatedCustom = [...customAddOns, newAddonObj];
        saveCustomAddOns(updatedCustom);
        toast.success(`Added new add-on "${trimmedName}" (${formatPKR(parsedPrice)})`);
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
      <DialogContent
        className="max-w-4xl max-h-[90vh] overflow-y-auto p-6 rounded-2xl"
        onPointerDownOutside={(e) => {
          e.preventDefault();
        }}
        onInteractOutside={(e) => {
          e.preventDefault();
        }}
      >
        <DialogHeader className="pb-3.5 border-b border-slate-100">
          <DialogTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
            <Sparkles className="w-5 h-5 text-[#16A34A]" />
            Manage Add-ons & Extra Toppings
          </DialogTitle>
          <p className="text-xs text-slate-500 mt-1">
            Create, edit, or remove extra dips, cheese slices, and variation options available across your restaurant menu.
          </p>
        </DialogHeader>

        {/* Error Notification */}
        {error && (
          <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-700 flex items-center gap-2">
            <AlertCircle className="w-4 h-4 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        <div className="grid grid-cols-1 md:grid-cols-12 gap-6 pt-2">
          {/* Left Form: Add / Edit Add-on & Variations */}
          <div className="md:col-span-5 space-y-4 border-b md:border-b-0 md:border-r border-slate-100 pb-6 md:pb-0 md:pr-6">
            <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-700 flex items-center justify-between">
              <span>{editingAddOn ? 'Edit Add-on' : 'Add New Add-on'}</span>
              {editingAddOn && (
                <button
                  type="button"
                  onClick={resetForm}
                  className="text-xs text-slate-400 hover:text-slate-900 underline font-normal"
                >
                  Cancel Edit
                </button>
              )}
            </h4>

            <form onSubmit={handleSubmit} className="space-y-4">
              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  Add-on Name <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="text"
                  placeholder="e.g. Dip Sauce, Extra Cheese"
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  className="w-full text-xs h-11 px-3.5 rounded-xl border-slate-200"
                  required
                />
              </div>

              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  Base Price (PKR) <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="number"
                  min="0"
                  step="any"
                  placeholder="e.g. 50"
                  value={price}
                  onChange={(e) => setPrice(e.target.value)}
                  className="w-full text-xs h-11 px-3.5 rounded-xl border-slate-200"
                  required
                />
              </div>

              {/* Add-on Variations / Options */}
              <div className="space-y-2.5 pt-3 border-t border-slate-100">
                <div className="flex items-center justify-between">
                  <label className="text-xs font-semibold text-slate-800 flex items-center gap-1.5">
                    <Layers className="w-3.5 h-3.5 text-[#16A34A]" />
                    <span>Add-on Variations / Options</span>
                  </label>
                  <button
                    type="button"
                    onClick={handleAddVariation}
                    className="text-xs text-[#16A34A] hover:text-[#15803D] font-semibold flex items-center gap-1 bg-emerald-50 px-2.5 py-1 rounded-lg border border-emerald-200/60"
                  >
                    <Plus className="w-3.5 h-3.5" /> Add Variation
                  </button>
                </div>
                <p className="text-xs text-slate-400 leading-relaxed">
                  Add flavor options (e.g. Garlic Mayo, Chipotle, BBQ) with specific prices.
                </p>

                <div className="space-y-2 max-h-48 overflow-y-auto pr-1">
                  {variations.length === 0 ? (
                    <p className="text-xs text-slate-400 italic py-1">No variation options added yet.</p>
                  ) : (
                    variations.map((v, idx) => (
                      <div key={v.id || idx} className="flex items-center gap-2">
                        <Input
                          placeholder="e.g. Garlic Mayo"
                          value={v.name}
                          onChange={(e) => handleVariationChange(idx, 'name', e.target.value)}
                          className="text-xs h-9 rounded-xl border-slate-200"
                        />
                        <div className="relative w-28 shrink-0 flex items-center">
                          <span className="absolute left-2.5 text-[10px] font-bold text-slate-400 pointer-events-none">
                            PKR
                          </span>
                          <Input
                            type="number"
                            min="0"
                            step="any"
                            placeholder="Price"
                            value={v.price}
                            onChange={(e) => handleVariationChange(idx, 'price', e.target.value)}
                            className="text-xs h-9 pl-9 rounded-xl border-slate-200"
                          />
                        </div>
                        <button
                          type="button"
                          onClick={() => handleRemoveVariation(idx)}
                          className="p-1.5 text-rose-500 hover:bg-rose-50 rounded-lg"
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
                  className="w-full text-xs font-semibold gap-2 bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl h-11 shadow-xs"
                >
                  {isSubmitting ? (
                    <Loader2 className="w-4 h-4 animate-spin" />
                  ) : editingAddOn ? (
                    <Check className="w-4 h-4" />
                  ) : (
                    <Plus className="w-4 h-4" />
                  )}
                  <span>{editingAddOn ? 'Update Add-on' : 'Create Add-on'}</span>
                </Button>
              </div>
            </form>
          </div>

          {/* Right Panel: Searchable Add-ons List */}
          <div className="md:col-span-7 space-y-4">
            <div className="flex items-center justify-between">
              <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                <Sparkles className="w-3.5 h-3.5 text-[#16A34A]" />
                <span>Active Add-ons & Extra Toppings</span>
                <span className="text-slate-400 font-normal font-mono text-xs">({allAddOns.length})</span>
              </h4>
            </div>

            {/* Search Input */}
            <div className="relative">
              <Search className="w-4 h-4 text-slate-400 absolute left-3.5 top-3.5 pointer-events-none" />
              <Input
                type="text"
                placeholder="Search add-ons or variations..."
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                className="pl-9 text-xs h-10 rounded-xl border-slate-200"
              />
            </div>

            {/* Add-ons List Container */}
            <div className="max-h-80 overflow-y-auto space-y-2.5 pr-1">
              {filteredAddOns.length === 0 ? (
                <div className="text-center py-10 border border-dashed border-slate-200 rounded-2xl">
                  <Sparkles className="w-8 h-8 text-slate-300 mx-auto mb-1.5" />
                  <p className="text-xs text-slate-400">No add-ons found.</p>
                </div>
              ) : (
                filteredAddOns.map((addon) => {
                  const isEditingThis = editingAddOn?.id === addon.id || editingAddOn?.name.toLowerCase() === addon.name.toLowerCase();
                  const hasVariations = addon.variations && addon.variations.length > 0;

                  return (
                    <div
                      key={addon.id}
                      className={`p-4 rounded-2xl border transition-all space-y-2.5 ${
                        isEditingThis
                          ? 'border-[#16A34A] bg-emerald-50/50'
                          : 'border-slate-200/80 bg-white hover:border-slate-300 shadow-[0_1px_3px_rgba(0,0,0,0.02)]'
                      }`}
                    >
                      <div className="flex items-center justify-between">
                        <div className="flex items-center gap-3 min-w-0 pr-2">
                          <div className="p-2 rounded-xl bg-emerald-50 text-[#16A34A] shrink-0 border border-emerald-100">
                            <Sparkles className="w-4 h-4" />
                          </div>
                          <div className="min-w-0">
                            <div className="flex items-center gap-2">
                              <span className="text-xs font-bold text-slate-900 truncate">{addon.name}</span>
                              <span className="text-xs font-bold text-[#16A34A] shrink-0">
                                {formatPKR(addon.price)}
                              </span>
                            </div>
                            {addon.itemCount !== undefined && addon.itemCount > 0 ? (
                              <p className="text-[11px] text-slate-400 truncate mt-0.5">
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
                            className="h-8 w-8 p-0 text-slate-400 hover:text-slate-900 hover:bg-slate-100 rounded-lg"
                            title="Edit Add-on"
                          >
                            <Pencil className="w-3.5 h-3.5" />
                          </Button>
                          <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => handleDeleteClick(addon)}
                            className="h-8 w-8 p-0 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg"
                            title="Delete Add-on"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </Button>
                        </div>
                      </div>

                      {/* Render Variation Options Pills */}
                      {hasVariations && (
                        <div className="pt-2 border-t border-slate-100">
                          <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider block mb-1.5">
                            Variations ({addon.variations!.length})
                          </span>
                          <div className="flex flex-wrap gap-1.5">
                            {addon.variations!.map((v) => (
                              <span
                                key={v.id || v.name}
                                className="inline-flex items-center gap-1 text-[11px] px-2.5 py-0.5 rounded-lg bg-emerald-50 text-[#16A34A] border border-emerald-200/60 font-medium"
                              >
                                <span>{v.name}</span>
                                <span className="font-bold">({formatPKR(v.price)})</span>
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
