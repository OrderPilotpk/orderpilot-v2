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
import { Sparkles, Trash2, Search, X, Package, Utensils, Layers } from 'lucide-react';
import { formatPKR } from '../../lib/utils';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';

interface AddOnsManagementModalProps {
  isOpen: boolean;
  onClose: () => void;
}

interface AggregatedAddOn {
  id?: string;
  addonItemId?: string;
  name: string;
  price: number;
  attachedItemNames: string[];
  addonIds: string[];
}

export function AddOnsManagementModal({ isOpen, onClose }: AddOnsManagementModalProps) {
  const { items } = useCatalog();
  const queryClient = useQueryClient();

  const [searchQuery, setSearchQuery] = useState('');
  const [hiddenAddOnNames, setHiddenAddOnNames] = useState<Set<string>>(new Set());

  // Derive aggregated Add-ons list from all live menu items in the catalog (no fake localStorage!)
  const derivedAddOnsMap = new Map<string, AggregatedAddOn>();

  items.forEach((item) => {
    const itemAddOns = item.aiDetails?.addOns || (item as any).addOns || (item as any).add_ons || [];
    itemAddOns.forEach((a: any) => {
      const cleanName = (a.name || '').trim();
      if (!cleanName) return;

      const key = (a.addon_item_id || a.id || cleanName).toLowerCase();
      const existing = derivedAddOnsMap.get(key);

      if (existing) {
        if (!existing.attachedItemNames.includes(item.name)) {
          existing.attachedItemNames.push(item.name);
        }
        if (a.id && !existing.addonIds.includes(a.id)) {
          existing.addonIds.push(a.id);
        }
        if (!existing.price && a.price) {
          existing.price = Number(a.price);
        }
      } else {
        derivedAddOnsMap.set(key, {
          id: a.id,
          addonItemId: a.addon_item_id || a.id,
          name: cleanName,
          price: Number(a.price || 0),
          attachedItemNames: [item.name],
          addonIds: a.id ? [a.id] : [],
        });
      }
    });
  });

  const allActiveAddOns = Array.from(derivedAddOnsMap.values());
  const filteredActiveAddOns = allActiveAddOns.filter(
    (a) =>
      !hiddenAddOnNames.has(a.name.toLowerCase()) &&
      (a.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
        a.attachedItemNames.some((itemName) => itemName.toLowerCase().includes(searchQuery.toLowerCase())))
  );

  const handleDeleteAddOn = (addon: AggregatedAddOn) => {
    const targetName = addon.name.trim();
    const key = targetName.toLowerCase();

    // 1. Optimistic instant removal from UI (0ms delay)
    setHiddenAddOnNames((prev) => new Set(prev).add(key));

    // 2. Trigger toast with live 10-second countdown & Undo action
    showDeleteUndoToast({
      itemName: `Add-on "${addon.name}"`,
      itemType: 'Add-on',
      durationSeconds: 10,
      onUndo: () => {
        setHiddenAddOnNames((prev) => {
          const next = new Set(prev);
          next.delete(key);
          return next;
        });
      },
      onCommit: async () => {
        try {
          if (addon.addonItemId) {
            await catalogApi.detachAddOn(addon.addonItemId);
          } else {
            for (const aId of addon.addonIds) {
              await catalogApi.detachAddOn(aId);
            }
          }
          await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
        } catch (err) {
          console.error('Failed to remove add-on:', err);
          setHiddenAddOnNames((prev) => {
            const next = new Set(prev);
            next.delete(key);
            return next;
          });
          toast.error(`Failed to remove "${addon.name}". Restored.`);
        }
      },
    });
  };

  // Attachable catalog items (items that can serve as add-ons)
  const attachableCatalogItems = items.filter((item) =>
    item.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
    item.categoryName.toLowerCase().includes(searchQuery.toLowerCase())
  );

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <DialogContent
        className="max-w-4xl max-h-[90vh] overflow-y-auto p-6 sm:p-7 rounded-2xl"
        onPointerDownOutside={(e) => e.preventDefault()}
        onInteractOutside={(e) => e.preventDefault()}
      >
        <DialogHeader className="pb-3.5 border-b border-slate-100">
          <DialogTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
            <Sparkles className="w-5 h-5 text-[#16A34A]" />
            Manage Add-on Item Relationships
          </DialogTitle>
          <p className="text-xs text-slate-500 mt-1">
            View, search, and manage real menu items attached as add-ons across your dishes. Add-ons use real catalog item pricing.
          </p>
        </DialogHeader>

        {/* Search Bar */}
        <div className="relative pt-2">
          <Search className="w-4 h-4 text-slate-400 absolute left-3.5 top-5.5 pointer-events-none" />
          <Input
            type="text"
            placeholder="Search add-on names, attached dishes, or catalog items..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            className="pl-9 text-xs h-11 rounded-xl border-slate-200"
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
                    Open any menu item form to attach real menu items as add-ons.
                  </p>
                </div>
              ) : (
                filteredActiveAddOns.map((addon) => (
                  <div
                    key={addon.name}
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
                            <span className="text-xs font-bold text-[#16A34A] shrink-0">
                              {formatPKR(addon.price)}
                            </span>
                          </div>
                          <p className="text-[11px] text-slate-400 truncate mt-0.5">
                            Attached to {addon.attachedItemNames.length} menu {addon.attachedItemNames.length === 1 ? 'item' : 'items'}
                          </p>
                        </div>
                      </div>

                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => handleDeleteAddOn(addon)}
                        className="h-8 w-8 p-0 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg shrink-0"
                        title="Detach from all items"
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
              Any item from your catalog can be attached as an add-on when editing a dish.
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
                    <span className="font-bold text-[#16A34A] shrink-0 font-mono">
                      {formatPKR(item.price)}
                    </span>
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
