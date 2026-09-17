import { useState } from 'react';
import { useCatalog } from '../../hooks/useCatalog';
import { AddOnVariation } from '../../types';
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
import { ConfirmModal } from '../../components/ui/confirm-modal';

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
  const { items, updateItem } = useCatalog();

  const [name, setName] = useState('');
  const [price, setPrice] = useState('');
  const [variations, setVariations] = useState<{ id: string; name: string; price: string }[]>([]);
  const [editingAddOn, setEditingAddOn] = useState<AddOnItem | null>(null);
  const [searchQuery, setSearchQuery] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [deletingId, setDeletingId] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [toast, setToast] = useState<string | null>(null);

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
  const filteredAddOns = allAddOns.filter((a) =>
    a.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
    (a.variations || []).some((v) => v.name.toLowerCase().includes(searchQuery.toLowerCase()))
  );

  // Confirm Modal State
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
    onConfirm: async () => {},
  });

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

  const handleDeleteClick = (addon: AddOnItem) => {
    setConfirmModal({
      isOpen: true,
      title: `Delete Add-on "${addon.name}"?`,
      description: addon.itemCount && addon.itemCount > 0
        ? `This add-on is attached to ${addon.itemCount} menu items. Deleting it will remove it from those menu items.`
        : `Are you sure you want to remove the add-on "${addon.name}"?`,
      confirmText: 'Delete Add-on',
      onConfirm: async () => {
        setDeletingId(addon.id);
        try {
          // Remove from custom local storage
          const updatedCustom = customAddOns.filter((a) => a.name.toLowerCase() !== addon.name.toLowerCase());
          saveCustomAddOns(updatedCustom);

          // Remove from attached catalog items
          const itemsWithThisAddon = items.filter((item) =>
            (item.aiDetails?.addOns || []).some((a) => a.name.toLowerCase() === addon.name.toLowerCase())
          );

          for (const item of itemsWithThisAddon) {
            const updatedAddons = (item.aiDetails?.addOns || []).filter(
              (a) => a.name.toLowerCase() !== addon.name.toLowerCase()
            );
            await updateItem({
              id: item.id,
              updates: {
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
              },
            });
          }

          showToast(`Add-on "${addon.name}" deleted.`);
          if (editingAddOn?.name.toLowerCase() === addon.name.toLowerCase()) {
            resetForm();
          }
        } catch {
          setError('Failed to delete add-on. Please try again.');
        } finally {
          setDeletingId(null);
          setConfirmModal((prev) => ({ ...prev, isOpen: false }));
        }
      },
    });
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
        // Update custom local storage
        const updatedCustom = customAddOns.map((a) =>
          a.name.toLowerCase() === editingAddOn.name.toLowerCase() ? newAddonObj : a
        );
        if (!updatedCustom.some((a) => a.name.toLowerCase() === trimmedName.toLowerCase())) {
          updatedCustom.push(newAddonObj);
        }
        saveCustomAddOns(updatedCustom);

        // Update items attached to old add-on name
        const itemsToUpdate = items.filter((item) =>
          (item.aiDetails?.addOns || []).some((a) => a.name.toLowerCase() === editingAddOn.name.toLowerCase())
        );

        for (const item of itemsToUpdate) {
          const updatedAddons = (item.aiDetails?.addOns || []).map((a) =>
            a.name.toLowerCase() === editingAddOn.name.toLowerCase()
              ? { ...a, name: trimmedName, price: parsedPrice, variations: parsedVariations.length > 0 ? parsedVariations : undefined }
              : a
          );
          await updateItem({
            id: item.id,
            updates: {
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
            },
          });
        }

        showToast(`Add-on updated to "${trimmedName}" (${formatPKR(parsedPrice)})`);
      } else {
        // Create new add-on
        const updatedCustom = [...customAddOns, newAddonObj];
        saveCustomAddOns(updatedCustom);
        showToast(`Added new add-on "${trimmedName}" (${formatPKR(parsedPrice)})`);
      }

      resetForm();
    } catch {
      setError('Failed to save add-on. Please try again.');
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-4xl max-h-[90vh] overflow-y-auto p-6 rounded-2xl">
        <DialogHeader className="pb-3.5 border-b border-slate-100">
          <DialogTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
            <Sparkles className="w-5 h-5 text-[#16A34A]" />
            Manage Add-ons & Extra Toppings
          </DialogTitle>
          <p className="text-xs text-slate-500 mt-1">
            Create, edit, or remove extra dips, cheese slices, and variation options available across your restaurant menu.
          </p>
        </DialogHeader>

        {/* Status Toast */}
        {toast && (
          <div className="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200/80 text-xs font-semibold text-[#16A34A] flex items-center justify-between animate-in fade-in">
            <span>{toast}</span>
            <X className="w-4 h-4 cursor-pointer" onClick={() => setToast(null)} />
          </div>
        )}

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
                  step="5"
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
                            step="5"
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
                            disabled={deletingId === addon.id}
                            className="h-8 w-8 p-0 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg"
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

        {/* Confirmation Modal */}
        <ConfirmModal
          isOpen={confirmModal.isOpen}
          title={confirmModal.title}
          description={confirmModal.description}
          confirmText={confirmModal.confirmText}
          onConfirm={confirmModal.onConfirm}
          onClose={() => setConfirmModal((prev) => ({ ...prev, isOpen: false }))}
        />
      </DialogContent>
    </Dialog>
  );
}
