import { useState, useEffect, useRef } from 'react';
import { toast } from 'sonner';
import { useQueryClient } from '@tanstack/react-query';
import { useCatalog } from '../../hooks/useCatalog';
import { catalogApi } from '../../api/catalog.api';
import { MENU_IMAGE_TYPES, prepareMenuImage } from '../../lib/menuImage';
import { CategoryFormModal } from './CategoryFormModal';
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
  Accordion,
  AccordionItem,
  AccordionTrigger,
  AccordionContent,
} from '../../components/ui/accordion';
import { MenuItem } from '../../types';
import { Sparkles, Plus, Trash2, Utensils, AlertCircle, ImagePlus } from 'lucide-react';

interface MenuItemFormProps {
  initialItem?: MenuItem | null;
  isOpen: boolean;
  onClose: () => void;
}

export function MenuItemForm({ initialItem, isOpen, onClose }: MenuItemFormProps) {
  const { categories, items: catalogItems, createItem, updateItem, isCreatingItem, isUpdatingItem } = useCatalog();
  const [categoryModalOpen, setCategoryModalOpen] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  // Primary form fields
  const [name, setName] = useState('');
  const [categoryId, setCategoryId] = useState('');
  const [price, setPrice] = useState<number | ''>('');
  const [description, setDescription] = useState('');
  // Dish picture: the one it has now, a new one chosen (already shrunk), or "remove it".
  const queryClient = useQueryClient();
  const fileInput = useRef<HTMLInputElement>(null);
  const [currentImageUrl, setCurrentImageUrl] = useState('');
  const [newImage, setNewImage] = useState<File | null>(null);
  const [newImagePreview, setNewImagePreview] = useState<string | null>(null);
  const [removeImage, setRemoveImage] = useState(false);
  const [imageError, setImageError] = useState<string | null>(null);
  const [isPreparingImage, setIsPreparingImage] = useState(false);
  const [isAvailable, setIsAvailable] = useState(true);

  // AI Details (Optional, collapsed by default, no fake defaults)
  const [aliases, setAliases] = useState('');
  const [ingredients, setIngredients] = useState('');
  const [spiceLevel, setSpiceLevel] = useState<string>('');
  const [dietaryType, setDietaryType] = useState<string>('');
  const [servingSize, setServingSize] = useState('');
  const [prepTimeMinutes, setPrepTimeMinutes] = useState<number | ''>('');
  const [variants, setVariants] = useState<{ id: string; name: string; price: number }[]>([]);
  const [addOns, setAddOns] = useState<{ id: string; addon_item_id?: string; name: string; price: number }[]>([]);
  const [legacyAddOns, setLegacyAddOns] = useState<{ id: string; name: string; price: number }[]>([]);
  const [selectedAttachItemId, setSelectedAttachItemId] = useState<string>('');

  useEffect(() => {
    const firstRealCategory = categories.find((c) => c.id !== 'cat_all')?.id || categories[0]?.id || '';
    setFormError(null);

    const currentItem = initialItem ? (catalogItems.find((ci) => ci.id === initialItem.id) || initialItem) : null;

    if (currentItem) {
      setName(currentItem.name);
      setCategoryId(currentItem.categoryId || firstRealCategory);
      setPrice(currentItem.price);
      setDescription(currentItem.description || '');
      setCurrentImageUrl(currentItem.imageUrl ? currentItem.imageUrl : '');
      setIsAvailable(currentItem.isAvailable);

      // Authoritative hydration of variants and add-ons from relational fields
      const rawVariants = currentItem.aiDetails?.variants || (currentItem as any).variants || [];
      const rawAddOns = currentItem.addOns || currentItem.add_ons || currentItem.aiDetails?.addOns || (currentItem as any).addOns || (currentItem as any).add_ons || [];

      setVariants(rawVariants.map((v: any) => ({
        id: String(v.id || `var_${Date.now()}_${Math.random()}`),
        name: v.name || '',
        price: Number(v.price_override ?? v.price ?? 0),
      })));

      const validList: { id: string; addon_item_id?: string; name: string; price: number }[] = [];
      const legacyList: { id: string; name: string; price: number }[] = [];

      rawAddOns.forEach((a: any) => {
        const addonItemId = a.addon_item_id || a.addonItemId;
        const refItem = addonItemId ? catalogItems.find((ci) => ci.id === addonItemId) : null;
        const resolvedName = (refItem?.name || a.name || a.addon_item?.name || a.addonItem?.name || '').trim();
        const resolvedPrice = Number(refItem?.price ?? a.addon_item?.price ?? a.addonItem?.price ?? a.price ?? 0);

        if (addonItemId) {
          validList.push({
            id: String(a.id || `add_${Date.now()}_${Math.random()}`),
            addon_item_id: addonItemId,
            name: resolvedName || 'Unnamed Add-on',
            price: resolvedPrice,
          });
        } else {
          legacyList.push({
            id: String(a.id),
            name: resolvedName || 'Unnamed Add-on',
            price: resolvedPrice,
          });
        }
      });

      setAddOns(validList);
      setLegacyAddOns(legacyList);

      const ai = currentItem.aiDetails || (currentItem as any);
      const rawAliases = ai?.aliases || (currentItem as any).aliases || [];
      const rawIngredients = ai?.ingredients || (currentItem as any).ingredients || [];
      setAliases(Array.isArray(rawAliases) ? rawAliases.join(', ') : (rawAliases || ''));
      setIngredients(Array.isArray(rawIngredients) ? rawIngredients.join(', ') : (rawIngredients || ''));
      setSpiceLevel(ai?.spiceLevel ?? (currentItem as any).spice_level ?? '');
      setDietaryType((ai?.dietaryType ?? (currentItem as any).dietary_type ?? '') as any);
      setServingSize(ai?.servingSize !== undefined && ai?.servingSize !== null ? ai.servingSize : ((currentItem as any).serving_size || ''));
      const rawPrep = ai?.prepTimeMinutes ?? (currentItem as any).prep_time_minutes;
      setPrepTimeMinutes(rawPrep !== undefined && rawPrep !== null && rawPrep !== '' ? Number(rawPrep) : '');
    } else {
      setName('');
      setCategoryId(firstRealCategory);
      setPrice('');
      setDescription('');
      setCurrentImageUrl('');
      setIsAvailable(true);
      setAliases('');
      setIngredients('');
      setSpiceLevel('');
      setDietaryType('');
      setServingSize('');
      setPrepTimeMinutes('');
      setVariants([]);
      setAddOns([]);
    }
  }, [initialItem?.id, isOpen, categories, catalogItems]);

  // A picture chosen in this form is dropped when the form is opened for another dish (not on every list refresh).
  useEffect(() => {
    setNewImage(null);
    setNewImagePreview((previous) => {
      if (previous) URL.revokeObjectURL(previous);
      return null;
    });
    setRemoveImage(false);
    setImageError(null);
  }, [initialItem?.id, isOpen]);

  const handleAddVariant = () => {
    setVariants([...variants, { id: `var_${Date.now()}`, name: '', price: 0 }]);
  };

  const handleRemoveVariant = (index: number) => {
    setVariants(variants.filter((_, i) => i !== index));
  };

  const handleAttachExistingItemAsAddOn = (menuItemId: string) => {
    if (!menuItemId) return;
    const itemToAttach = catalogItems.find((i) => i.id === menuItemId);
    if (!itemToAttach) return;

    if (!addOns.some((a) => a.addon_item_id === itemToAttach.id || a.name.toLowerCase() === itemToAttach.name.toLowerCase())) {
      setAddOns([
        ...addOns,
        {
          id: `add_${Date.now()}`,
          addon_item_id: itemToAttach.id,
          name: itemToAttach.name,
          price: Number(itemToAttach.price) || 0,
        },
      ]);
    }
    setSelectedAttachItemId('');
  };

  const handleRemoveAddOn = (index: number) => {
    setAddOns(addOns.filter((_, i) => i !== index));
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

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isSubmitting || isCreatingItem || isUpdatingItem) return;

    const trimmedName = name.trim();
    if (!initialItem) {
      const isDuplicate = catalogItems.some(
        (it) => it.name.trim().toLowerCase() === trimmedName.toLowerCase()
      );
      if (isDuplicate) {
        setFormError(`An item named "${trimmedName}" already exists in your menu. Duplicate items are not allowed.`);
        return;
      }
    }

    const selectedCategory = categories.find((c) => c.id === categoryId);
    const payload: any = {
      name: trimmedName,
      categoryId,
      categoryName: selectedCategory?.name || 'General',
      price: Number(price) || 0,
      description: description.trim(),
      isAvailable,
      updated_at: initialItem?.updated_at,
      aiDetails: {
        aliases: aliases ? aliases.split(',').map((s) => s.trim()).filter(Boolean) : [],
        ingredients: ingredients ? ingredients.split(',').map((s) => s.trim()).filter(Boolean) : [],
        spiceLevel: spiceLevel ? spiceLevel : undefined,
        dietaryType: dietaryType ? dietaryType : undefined,
        servingSize: servingSize.trim() ? servingSize.trim() : undefined,
        prepTimeMinutes: prepTimeMinutes !== '' && prepTimeMinutes !== null ? Number(prepTimeMinutes) : undefined,
        variants: variants.filter((v) => v.name.trim().length > 0),
        addOns: addOns.map((a) => ({
          id: a.id,
          addon_item_id: a.addon_item_id || (a.id && !String(a.id).startsWith('add_') ? a.id : undefined),
          name: a.name.trim(),
          price: Number(a.price) || 0,
          is_available: true,
        })).filter((a) => a.name.length > 0),
      },
    };

    setIsSubmitting(true);
    setFormError(null);

    try {
      let savedId = initialItem?.id;
      if (initialItem) {
        await updateItem({ id: initialItem.id, updates: payload });
      } else {
        const created = await createItem(payload);
        savedId = created?.id;
      }

      // The picture is sent after the dish is saved (a new dish has no id before that). A failed picture does not
      // undo the dish: say so, and the owner can edit the dish to try again.
      if (savedId && (newImage || removeImage)) {
        try {
          if (newImage) {
            await catalogApi.uploadMenuItemImage(savedId, newImage);
          } else {
            await catalogApi.deleteMenuItemImage(savedId);
          }
          await queryClient.invalidateQueries({ queryKey: ['menu-items'] });
        } catch (imageErr: any) {
          toast.error(`The item was saved, but its picture was not: ${imageErr?.message || 'upload failed'}. Edit the item to try again.`);
        }
      }
      onClose();
    } catch (err: any) {
      console.error('Failed to save menu item:', err);
      setFormError(err?.message || 'Failed to save menu item. Please verify all fields and try again.');
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-2xl max-h-[90vh] overflow-y-auto p-6 sm:p-7 rounded-2xl">
        <DialogHeader className="pb-3.5 border-b border-slate-100">
          <DialogTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
            <Utensils className="w-5 h-5 text-[#16A34A]" />
            {initialItem ? 'Edit Menu Item' : 'Add Menu Item'}
          </DialogTitle>
        </DialogHeader>

        <form onSubmit={handleSubmit} className="space-y-4 mt-3">
          {/* Primary Form Fields */}
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div className="space-y-1.5 sm:col-span-2">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                Name <span className="text-rose-500">*</span>
              </label>
              <Input
                value={name}
                onChange={(e) => setName(e.target.value)}
                placeholder="e.g. Chicken Biryani"
                className="w-full text-xs h-11 px-3.5 rounded-xl border-slate-200"
                required
              />
            </div>

            <div className="space-y-1.5">
              <div className="flex items-center justify-between mb-1">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                  Category <span className="text-rose-500">*</span>
                </label>
                <button
                  type="button"
                  onClick={() => setCategoryModalOpen(true)}
                  className="text-[11px] text-[#16A34A] hover:underline font-semibold flex items-center gap-1 cursor-pointer"
                >
                  + New Category
                </button>
              </div>
              <select
                value={categoryId}
                onChange={(e) => setCategoryId(e.target.value)}
                className="w-full text-xs h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
              >
                {categories.filter(c => c.id !== 'cat_all').map((cat) => (
                  <option key={cat.id} value={cat.id}>
                    {cat.name}
                  </option>
                ))}
              </select>
            </div>

            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                Price (PKR) <span className="text-rose-500">*</span>
              </label>
              <div className="relative flex items-center">
                <span className="absolute left-3.5 text-xs font-bold text-slate-400 pointer-events-none">
                  PKR
                </span>
                <Input
                  type="number"
                  value={price}
                  onChange={(e) => setPrice(e.target.value ? Number(e.target.value) : '')}
                  className="pl-12 font-semibold text-xs h-11 rounded-xl border-slate-200"
                  placeholder="850"
                  required
                />
              </div>
            </div>

            <div className="space-y-1.5 sm:col-span-2">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                Description
              </label>
              <textarea
                rows={2}
                value={description}
                onChange={(e) => setDescription(e.target.value)}
                placeholder="Item description..."
                className="w-full text-xs p-3.5 rounded-xl border border-slate-200 bg-white focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none resize-none"
              />
            </div>

            <div className="space-y-1.5 sm:col-span-2">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                Picture
              </label>
              <div className="flex items-center gap-3">
                {shownImage ? (
                  <img
                    src={shownImage}
                    alt="Dish picture"
                    className="w-20 h-20 rounded-xl object-cover border border-slate-200 shrink-0"
                  />
                ) : (
                  <div className="w-20 h-20 rounded-xl border border-dashed border-slate-300 bg-slate-50 flex items-center justify-center shrink-0 text-slate-400">
                    <ImagePlus className="w-6 h-6" />
                  </div>
                )}
                <div className="space-y-1.5">
                  <div className="flex items-center gap-2">
                    <input
                      ref={fileInput}
                      type="file"
                      accept={MENU_IMAGE_TYPES.join(',')}
                      onChange={chooseImage}
                      className="hidden"
                      data-testid="menu-image-input"
                    />
                    <Button
                      type="button"
                      variant="outline"
                      disabled={isPreparingImage}
                      onClick={() => fileInput.current?.click()}
                      className="h-9 px-3 text-xs rounded-xl font-semibold"
                    >
                      {isPreparingImage ? 'Preparing...' : shownImage ? 'Replace picture' : 'Upload picture'}
                    </Button>
                    {shownImage && (
                      <button
                        type="button"
                        onClick={clearImage}
                        className="text-xs text-rose-600 hover:underline font-semibold flex items-center gap-0.5 cursor-pointer"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                        Remove
                      </button>
                    )}
                  </div>
                  <p className="text-[11px] text-slate-500">JPG, PNG or WebP. It is resized automatically and shown in the menu and on your web menu.</p>
                  {imageError && <p className="text-[11px] text-rose-600" role="alert">{imageError}</p>}
                </div>
              </div>
            </div>

            <div className="flex items-center justify-between sm:col-span-2 p-4 rounded-2xl border border-slate-200/80 bg-slate-50/60">
              <div>
                <span className="font-bold text-xs text-slate-900 block">
                  Availability
                </span>
                <span className="text-xs text-slate-400">
                  Toggle on if item is active and available to order
                </span>
              </div>
              <Switch checked={isAvailable} onCheckedChange={setIsAvailable} />
            </div>
          </div>

          {/* AI Details (Optional) — Collapsed by default */}
          <div className="pt-2">
            <Accordion type="single" collapsible className="border border-slate-200/80 rounded-2xl px-4 bg-slate-50/40">
              <AccordionItem value="ai-details" className="border-0">
                <AccordionTrigger className="hover:no-underline py-3.5">
                  <div className="flex items-center gap-2.5 text-left">
                    <Sparkles className="w-4 h-4 text-[#16A34A] shrink-0" />
                    <div>
                      <span className="font-bold text-sm text-slate-900 block">
                        AI Details (Optional)
                      </span>
                      <span className="text-xs font-normal text-slate-400">
                        Structured menu knowledge used by WhatsApp AI for accurate customer replies.
                      </span>
                    </div>
                  </div>
                </AccordionTrigger>
                <AccordionContent className="pt-3 pb-4 space-y-4">
                  {/* Aliases */}
                  <div className="space-y-1.5">
                    <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                      Aliases (Comma separated)
                    </label>
                    <Input
                      value={aliases}
                      onChange={(e) => setAliases(e.target.value)}
                      placeholder="e.g. zinger, zinger burger, crispy burger"
                      className="w-full text-xs h-10 rounded-xl border-slate-200 bg-white"
                    />
                  </div>

                  {/* Ingredients */}
                  <div className="space-y-1.5">
                    <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                      Ingredients (Comma separated)
                    </label>
                    <Input
                      value={ingredients}
                      onChange={(e) => setIngredients(e.target.value)}
                      placeholder="e.g. Chicken, Bun, Mayo, Lettuce"
                      className="w-full text-xs h-10 rounded-xl border-slate-200 bg-white"
                    />
                  </div>

                  <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div className="space-y-1">
                      <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                        Spice Level
                      </label>
                      <select
                        value={spiceLevel}
                        onChange={(e) => setSpiceLevel(e.target.value)}
                        className="w-full text-xs h-10 rounded-xl border border-slate-200 bg-white px-3 outline-none"
                      >
                        <option value="">Not Specified</option>
                        <option value="none">None</option>
                        <option value="mild">Mild</option>
                        <option value="medium">Medium</option>
                        <option value="hot">Hot</option>
                      </select>
                    </div>

                    <div className="space-y-1">
                      <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                        Dietary Type
                      </label>
                      <select
                        value={dietaryType}
                        onChange={(e) => setDietaryType(e.target.value)}
                        className="w-full text-xs h-10 rounded-xl border border-slate-200 bg-white px-3 outline-none"
                      >
                        <option value="">Not Specified</option>
                        <option value="halal">Halal</option>
                        <option value="vegetarian">Vegetarian</option>
                        <option value="non_vegetarian">Non-Vegetarian</option>
                        <option value="vegan">Vegan</option>
                        <option value="other">Other</option>
                      </select>
                    </div>

                    <div className="space-y-1">
                      <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                        Serving Size
                      </label>
                      <Input
                        value={servingSize}
                        onChange={(e) => setServingSize(e.target.value)}
                        placeholder="e.g. 1 Person / 2 People"
                        className="h-10 text-xs rounded-xl border-slate-200 bg-white"
                      />
                    </div>

                    <div className="space-y-1">
                      <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                        Prep Time (Mins)
                      </label>
                      <Input
                        type="number"
                        min="0"
                        value={prepTimeMinutes}
                        onChange={(e) => setPrepTimeMinutes(e.target.value ? Number(e.target.value) : '')}
                        placeholder="e.g. 15"
                        className="h-10 text-xs rounded-xl border-slate-200 bg-white"
                      />
                    </div>
                  </div>

                  {/* Variants */}
                  <div className="space-y-2 pt-3 border-t border-slate-200/60">
                    <div className="flex items-center justify-between">
                      <label className="text-xs font-semibold text-slate-800 block">
                        Variants
                      </label>
                      <button
                        type="button"
                        onClick={handleAddVariant}
                        className="text-xs text-[#16A34A] hover:underline font-semibold flex items-center gap-1"
                      >
                        <Plus className="w-3.5 h-3.5" />
                        Add Variant
                      </button>
                    </div>
                    {variants.map((v, idx) => (
                      <div key={v.id} className="flex items-center gap-2">
                        <Input
                          placeholder="e.g. Regular"
                          value={v.name}
                          onChange={(e) => {
                            const copy = [...variants];
                            copy[idx].name = e.target.value;
                            setVariants(copy);
                          }}
                          className="text-xs h-9 rounded-xl border-slate-200 bg-white"
                        />
                        <div className="relative w-32 shrink-0 flex items-center">
                          <span className="absolute left-2.5 text-[11px] font-bold text-slate-400 pointer-events-none">
                            PKR
                          </span>
                          <Input
                            type="number"
                            placeholder="Price"
                            value={v.price || ''}
                            onChange={(e) => {
                              const copy = [...variants];
                              copy[idx].price = Number(e.target.value);
                              setVariants(copy);
                            }}
                            className="text-xs h-9 pl-11 rounded-xl border-slate-200 bg-white"
                          />
                        </div>
                        <button
                          type="button"
                          onClick={() => handleRemoveVariant(idx)}
                          className="p-1.5 text-rose-500 hover:bg-rose-50 rounded-lg"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                        </button>
                      </div>
                    ))}
                  </div>

                  {/* Add-ons (Real Menu Items Attachment Model) */}
                  <div className="space-y-2.5 pt-3 border-t border-slate-200/60">
                    <div>
                      <label className="text-xs font-semibold text-slate-800 block">
                        Allowed Add-on Items
                      </label>
                      <p className="text-[11px] text-slate-400">
                        Attach real menu items from your catalog (e.g. Raita, Dip Sauce, Fries). Pricing comes directly from the referenced item.
                      </p>
                    </div>

                    {/* Legacy unlinked add-ons warning banner */}
                    {legacyAddOns.length > 0 && (
                      <div className="p-3 bg-amber-50 border border-amber-200 rounded-xl space-y-1.5 text-xs text-amber-900">
                        <div className="flex items-center gap-1.5 font-medium text-amber-800">
                          <AlertCircle className="w-4 h-4 text-amber-600 shrink-0" />
                          <span>Some legacy add-ons need to be linked to real Menu Items:</span>
                        </div>
                        <div className="flex flex-wrap gap-1.5 pt-0.5">
                          {legacyAddOns.map((la) => (
                            <span
                              key={la.id}
                              className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-amber-100/80 border border-amber-300/60 text-amber-900 text-[11px]"
                            >
                              {la.name} (PKR {la.price})
                            </span>
                          ))}
                        </div>
                        <p className="text-[11px] text-amber-700/90 pt-0.5">
                          Please use the selector below to attach the corresponding menu items.
                        </p>
                      </div>
                    )}

                    {/* Quick Attach Dropdown for Real Menu Items */}
                    <div className="flex items-center gap-2 pt-1">
                      <select
                        value={selectedAttachItemId}
                        onChange={(e) => handleAttachExistingItemAsAddOn(e.target.value)}
                        className="w-full text-xs h-9 px-3 rounded-xl border border-slate-200 bg-white text-slate-700 outline-none focus:border-[#16A34A]"
                      >
                        <option value="">+ Attach Existing Menu Item as Add-on...</option>
                        {catalogItems
                          .filter((i) => i.id !== initialItem?.id && !addOns.some((a) => a.addon_item_id === i.id))
                          .map((item) => (
                            <option key={item.id} value={item.id}>
                              {item.name} — PKR {item.price} ({item.categoryName})
                            </option>
                          ))}
                      </select>
                    </div>

                    {addOns.length === 0 ? (
                      <p className="text-xs text-slate-400 italic py-1">No add-ons attached to this menu item.</p>
                    ) : (
                      <div className="space-y-1.5 pt-1">
                        {addOns.map((a, idx) => (
                          <div
                            key={a.id}
                            className="flex items-center justify-between p-2.5 rounded-xl border border-slate-200/80 bg-slate-50/80"
                          >
                            <div className="flex items-center gap-2">
                              <span className="text-xs font-bold text-slate-900">{a.name}</span>
                              <span className="text-[11px] text-emerald-700 font-mono font-semibold bg-emerald-50 px-2 py-0.5 rounded-md">
                                PKR {a.price}
                              </span>
                            </div>
                            <button
                              type="button"
                              onClick={() => handleRemoveAddOn(idx)}
                              className="p-1 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-colors"
                              title="Detach Add-on"
                            >
                              <Trash2 className="w-3.5 h-3.5" />
                            </button>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                </AccordionContent>
              </AccordionItem>
            </Accordion>
          </div>

          {formError && (
            <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-700">
              {formError}
            </div>
          )}

          <div className="pt-3 border-t border-slate-100 flex justify-end gap-2.5">
            <Button
              type="button"
              variant="outline"
              disabled={isSubmitting || isCreatingItem || isUpdatingItem}
              onClick={onClose}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
            >
              Cancel
            </Button>
            <Button
              type="submit"
              disabled={isSubmitting || isCreatingItem || isUpdatingItem}
              className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold h-10 px-4 text-xs shadow-xs"
            >
              {isSubmitting || isCreatingItem || isUpdatingItem ? 'Saving...' : 'Save Item'}
            </Button>
          </div>
        </form>
      </DialogContent>

      <CategoryFormModal
        isOpen={categoryModalOpen}
        onClose={() => setCategoryModalOpen(false)}
        onSuccess={(newCat) => setCategoryId(newCat.id)}
      />
    </Dialog>
  );
}
