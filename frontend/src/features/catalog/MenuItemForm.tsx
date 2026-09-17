import { useState, useEffect } from 'react';
import { useCatalog } from '../../hooks/useCatalog';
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
import { Sparkles, Plus, Trash2, Utensils } from 'lucide-react';

interface MenuItemFormProps {
  initialItem?: MenuItem | null;
  isOpen: boolean;
  onClose: () => void;
}

export function MenuItemForm({ initialItem, isOpen, onClose }: MenuItemFormProps) {
  const { categories, createItem, updateItem } = useCatalog();
  const [categoryModalOpen, setCategoryModalOpen] = useState(false);

  // Primary form fields
  const [name, setName] = useState('');
  const [categoryId, setCategoryId] = useState('');
  const [price, setPrice] = useState<number | ''>('');
  const [description, setDescription] = useState('');
  const [imageUrl, setImageUrl] = useState('');
  const [isAvailable, setIsAvailable] = useState(true);

  // AI Details (Optional, collapsed by default)
  const [aliases, setAliases] = useState('');
  const [ingredients, setIngredients] = useState('');
  const [spiceLevel, setSpiceLevel] = useState<'none' | 'mild' | 'medium' | 'hot'>('mild');
  const [dietaryType, setDietaryType] = useState<'halal' | 'vegetarian' | 'non_vegetarian' | 'vegan' | 'other'>('halal');
  const [servingSize, setServingSize] = useState('');
  const [prepTimeMinutes, setPrepTimeMinutes] = useState<number | ''>(15);
  const [variants, setVariants] = useState<{ id: string; name: string; price: number }[]>([]);
  const [addOns, setAddOns] = useState<{ id: string; name: string; price: number }[]>([]);

  useEffect(() => {
    const firstRealCategory = categories.find((c) => c.id !== 'cat_all')?.id || categories[0]?.id || '';

    if (initialItem) {
      setName(initialItem.name);
      setCategoryId(initialItem.categoryId || firstRealCategory);
      setPrice(initialItem.price);
      setDescription(initialItem.description || '');
      setImageUrl(initialItem.imageUrl ? initialItem.imageUrl : '');
      setIsAvailable(initialItem.isAvailable);

      // Authoritative hydration of variants and add-ons from aiDetails or direct relational fields
      const rawVariants = initialItem.aiDetails?.variants || (initialItem as any).variants || [];
      const rawAddOns = initialItem.aiDetails?.addOns || (initialItem as any).addOns || (initialItem as any).add_ons || [];

      setVariants(rawVariants.map((v: any) => ({
        id: String(v.id || `var_${Date.now()}_${Math.random()}`),
        name: v.name || '',
        price: Number(v.price_override ?? v.price ?? 0),
      })));

      setAddOns(rawAddOns.map((a: any) => ({
        id: String(a.id || `add_${Date.now()}_${Math.random()}`),
        name: a.name || '',
        price: Number(a.price ?? 0),
      })));

      const ai = initialItem.aiDetails || (initialItem as any);
      const rawAliases = ai?.aliases || (initialItem as any).aliases || [];
      const rawIngredients = ai?.ingredients || (initialItem as any).ingredients || [];
      setAliases(Array.isArray(rawAliases) ? rawAliases.join(', ') : (rawAliases || ''));
      setIngredients(Array.isArray(rawIngredients) ? rawIngredients.join(', ') : (rawIngredients || ''));
      setSpiceLevel(ai?.spiceLevel || (initialItem as any).spice_level || 'mild');
      setDietaryType((ai?.dietaryType || (initialItem as any).dietary_type || 'halal') as any);
      setServingSize(ai?.servingSize !== undefined && ai?.servingSize !== null ? ai.servingSize : ((initialItem as any).serving_size || ''));
      const rawPrep = ai?.prepTimeMinutes ?? (initialItem as any).prep_time_minutes;
      setPrepTimeMinutes(rawPrep !== undefined && rawPrep !== null && rawPrep !== '' ? Number(rawPrep) : 15);
    } else {
      setName('');
      setCategoryId(firstRealCategory);
      setPrice('');
      setDescription('');
      setImageUrl('');
      setIsAvailable(true);
      setAliases('');
      setIngredients('');
      setSpiceLevel('mild');
      setDietaryType('halal');
      setServingSize('');
      setPrepTimeMinutes(15);
      setVariants([]);
      setAddOns([]);
    }
  }, [initialItem, isOpen, categories]);

  const handleAddVariant = () => {
    setVariants([...variants, { id: `var_${Date.now()}`, name: '', price: 0 }]);
  };

  const handleRemoveVariant = (index: number) => {
    setVariants(variants.filter((_, i) => i !== index));
  };

  const handleAddAddOn = () => {
    setAddOns([...addOns, { id: `add_${Date.now()}`, name: '', price: 0 }]);
  };

  const handleRemoveAddOn = (index: number) => {
    setAddOns(addOns.filter((_, i) => i !== index));
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const selectedCategory = categories.find((c) => c.id === categoryId);
    const cleanImageUrl = imageUrl && imageUrl.trim() ? imageUrl.trim() : null;

    const payload = {
      name: name.trim(),
      categoryId,
      categoryName: selectedCategory?.name || 'Burgers',
      price: Number(price) || 0,
      description: description.trim(),
      imageUrl: cleanImageUrl,
      isAvailable,
      aiDetails: {
        aliases: aliases ? aliases.split(',').map((s) => s.trim()).filter(Boolean) : [],
        ingredients: ingredients ? ingredients.split(',').map((s) => s.trim()).filter(Boolean) : [],
        spiceLevel,
        dietaryType,
        servingSize,
        prepTimeMinutes: Number(prepTimeMinutes) || 15,
        variants: variants.filter((v) => v.name.trim().length > 0),
        addOns: addOns.filter((a) => a.name.trim().length > 0),
      },
    };

    if (initialItem) {
      await updateItem({ id: initialItem.id, updates: payload });
    } else {
      await createItem(payload);
    }

    onClose();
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
                Image URL
              </label>
              <div className="flex items-center gap-2">
                <Input
                  type="url"
                  value={imageUrl}
                  onChange={(e) => setImageUrl(e.target.value)}
                  placeholder="https://images.unsplash.com/..."
                  className="w-full text-xs h-11 px-3.5 rounded-xl border-slate-200"
                />
                {imageUrl && (
                  <div className="relative shrink-0 flex items-center gap-1.5">
                    <img
                      src={imageUrl}
                      alt="Preview"
                      className="w-11 h-11 rounded-xl object-cover border border-slate-200 shrink-0"
                    />
                    <button
                      type="button"
                      onClick={() => setImageUrl('')}
                      className="text-xs text-rose-600 hover:underline font-semibold flex items-center gap-0.5 cursor-pointer"
                      title="Clear image"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                      Clear
                    </button>
                  </div>
                )}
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
                        onChange={(e) => setSpiceLevel(e.target.value as any)}
                        className="w-full text-xs h-10 rounded-xl border border-slate-200 bg-white px-3 outline-none"
                      >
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
                        onChange={(e) => setDietaryType(e.target.value as any)}
                        className="w-full text-xs h-10 rounded-xl border border-slate-200 bg-white px-3 outline-none"
                      >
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
                        value={prepTimeMinutes}
                        onChange={(e) => setPrepTimeMinutes(Number(e.target.value))}
                        placeholder="15"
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

                  {/* Add-ons */}
                  <div className="space-y-2 pt-3 border-t border-slate-200/60">
                    <div className="flex items-center justify-between">
                      <label className="text-xs font-semibold text-slate-800 block">
                        Add-ons
                      </label>
                      <button
                        type="button"
                        onClick={handleAddAddOn}
                        className="text-xs text-[#16A34A] hover:underline font-semibold flex items-center gap-1"
                      >
                        <Plus className="w-3.5 h-3.5" />
                        Add Add-on
                      </button>
                    </div>
                    {addOns.map((a, idx) => (
                      <div key={a.id} className="flex items-center gap-2">
                        <Input
                          placeholder="e.g. Extra Cheese"
                          value={a.name}
                          onChange={(e) => {
                            const copy = [...addOns];
                            copy[idx].name = e.target.value;
                            setAddOns(copy);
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
                            value={a.price || ''}
                            onChange={(e) => {
                              const copy = [...addOns];
                              copy[idx].price = Number(e.target.value);
                              setAddOns(copy);
                            }}
                            className="text-xs h-9 pl-11 rounded-xl border-slate-200 bg-white"
                          />
                        </div>
                        <button
                          type="button"
                          onClick={() => handleRemoveAddOn(idx)}
                          className="p-1.5 text-rose-500 hover:bg-rose-50 rounded-lg"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                        </button>
                      </div>
                    ))}
                  </div>
                </AccordionContent>
              </AccordionItem>
            </Accordion>
          </div>

          <div className="pt-3 border-t border-slate-100 flex justify-end gap-2.5">
            <Button
              type="button"
              variant="outline"
              onClick={onClose}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
            >
              Cancel
            </Button>
            <Button
              type="submit"
              className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold h-10 px-4 text-xs shadow-xs"
            >
              Save Item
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
