import { useState, useEffect, useRef, useId } from 'react';
import { MAX_PRICE_MESSAGE, MAX_PRICE_PKR } from '../../lib/limits';
import { toast } from 'sonner';
import { useQueryClient } from '@tanstack/react-query';
import { useCatalog } from '../../hooks/useCatalog';
import { catalogApi } from '../../api/catalog.api';
import { MENU_IMAGE_TYPES, prepareMenuImage } from '../../lib/menuImage';
import { CategoryFormModal } from './CategoryFormModal';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '../../components/ui/sheet';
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
import { Plus, Trash2, AlertCircle, ImagePlus, Loader2 } from 'lucide-react';
import { cn } from '../../lib/utils';

interface MenuItemFormProps {
  initialItem?: MenuItem | null;
  isOpen: boolean;
  onClose: () => void;
}

type FieldErrors = { name?: string; category?: string; price?: string };

const fieldLabel = 'mb-1.5 block text-sm font-medium text-ink';
const fieldHint = 'mt-1.5 text-sm text-ink-muted';
const fieldError = 'mt-1.5 text-sm text-danger';
const sectionTitle = 'text-base font-semibold text-ink';
const selectClass = 'control mt-0';

export function MenuItemForm({ initialItem, isOpen, onClose }: MenuItemFormProps) {
  const { categories, items: catalogItems, createItem, updateItem, isCreatingItem, isUpdatingItem } = useCatalog();
  const [categoryModalOpen, setCategoryModalOpen] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});
  const ids = useId();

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

  // Details for the assistant (optional, collapsed by default, no fake defaults)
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
    setFieldErrors({});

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
    // Say exactly what is missing, next to the field and at Save, instead of a silently disabled button.
    const nextErrors: FieldErrors = {};
    if (!trimmedName) nextErrors.name = 'Add the dish name.';
    if (!categoryId) nextErrors.category = 'Choose a category, or add one first.';
    if (price === '' || Number.isNaN(Number(price))) nextErrors.price = 'Add the price in PKR.';
    else if (Number(price) < 0) nextErrors.price = 'The price cannot be negative.';
    else if (Number(price) > MAX_PRICE_PKR) nextErrors.price = MAX_PRICE_MESSAGE;
    setFieldErrors(nextErrors);
    if (Object.keys(nextErrors).length > 0) {
      const first = nextErrors.name ? 'name' : nextErrors.category ? 'category' : 'price';
      document.getElementById(`${ids}-${first}`)?.focus();
      return;
    }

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

  const isSaving = isSubmitting || isCreatingItem || isUpdatingItem;
  const problems = [fieldErrors.name, fieldErrors.category, fieldErrors.price, formError].filter(Boolean) as string[];
  const clearError = (key: keyof FieldErrors) => {
    if (fieldErrors[key]) setFieldErrors((prev) => ({ ...prev, [key]: undefined }));
  };

  return (
    <Sheet open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <SheetContent side="right" className="flex w-full flex-col gap-0 overflow-hidden p-0 sm:max-w-xl" data-testid="menu-item-sheet">
        <div className="shrink-0 border-b border-line bg-paper px-4 pb-4 pt-4 pr-16 sm:px-6">
          <SheetTitle className="text-xl font-bold text-ink">{initialItem ? 'Edit dish' : 'New dish'}</SheetTitle>
          <SheetDescription className="mt-1 text-sm text-ink-muted">
            {initialItem ? initialItem.name : 'It appears on your web menu, and the assistant can sell it.'}
          </SheetDescription>
        </div>

        <form
          id={`${ids}-form`}
          onSubmit={handleSubmit}
          noValidate
          className="min-h-0 flex-1 space-y-7 overflow-y-auto overscroll-contain px-4 py-5 sm:px-6"
        >
          {/* Basics */}
          <section aria-labelledby={`${ids}-basics`} className="space-y-4">
            <h3 id={`${ids}-basics`} className={sectionTitle}>Basics</h3>
            <div>
              <label htmlFor={`${ids}-name`} className={fieldLabel}>Name</label>
              <Input
                id={`${ids}-name`}
                value={name}
                onChange={(e) => { setName(e.target.value); clearError('name'); }}
                placeholder="e.g. Chicken Biryani"
                autoComplete="off"
                aria-invalid={Boolean(fieldErrors.name)}
                aria-describedby={fieldErrors.name ? `${ids}-name-error` : undefined}
                className={cn(fieldErrors.name && 'border-danger')}
              />
              {fieldErrors.name && <p id={`${ids}-name-error`} className={fieldError}>{fieldErrors.name}</p>}
            </div>

            <div>
              <div className="mb-1.5 flex items-center justify-between gap-2">
                <label htmlFor={`${ids}-category`} className="text-sm font-medium text-ink">Category</label>
                <button
                  type="button"
                  onClick={() => setCategoryModalOpen(true)}
                  className="inline-flex min-h-11 items-center gap-1 rounded-lg px-2 text-sm font-semibold text-accent hover:bg-accent-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9"
                >
                  <Plus className="h-4 w-4" aria-hidden="true" />
                  New category
                </button>
              </div>
              <select
                id={`${ids}-category`}
                value={categoryId}
                onChange={(e) => { setCategoryId(e.target.value); clearError('category'); }}
                aria-invalid={Boolean(fieldErrors.category)}
                aria-describedby={fieldErrors.category ? `${ids}-category-error` : undefined}
                className={cn(selectClass, fieldErrors.category && 'border-danger')}
              >
                {categories.filter((c) => c.id !== 'cat_all').map((cat) => (
                  <option key={cat.id} value={cat.id}>
                    {cat.name}
                  </option>
                ))}
              </select>
              {fieldErrors.category && <p id={`${ids}-category-error`} className={fieldError}>{fieldErrors.category}</p>}
            </div>

            <div>
              <label htmlFor={`${ids}-description`} className={fieldLabel}>Description</label>
              <textarea
                id={`${ids}-description`}
                rows={3}
                value={description}
                onChange={(e) => setDescription(e.target.value)}
                placeholder="What is in it, and how much it serves"
                className="control mt-0 h-auto resize-none py-2.5"
              />
            </div>
          </section>

          {/* Price and sizes */}
          <section aria-labelledby={`${ids}-price-title`} className="space-y-4 border-t border-line pt-6">
            <h3 id={`${ids}-price-title`} className={sectionTitle}>Price and sizes</h3>
            <div>
              <label htmlFor={`${ids}-price`} className={fieldLabel}>Price</label>
              <div className="relative flex items-center">
                <span className="pointer-events-none absolute left-3.5 text-sm font-semibold text-ink-muted">PKR</span>
                <Input
                  id={`${ids}-price`}
                  type="number"
                  inputMode="numeric"
                  min="0"
                  max={MAX_PRICE_PKR}
                  value={price}
                  onChange={(e) => { setPrice(e.target.value ? Number(e.target.value) : ''); clearError('price'); }}
                  placeholder="850"
                  aria-invalid={Boolean(fieldErrors.price)}
                  aria-describedby={fieldErrors.price ? `${ids}-price-error` : `${ids}-price-hint`}
                  className={cn('pl-14 tabular-nums', fieldErrors.price && 'border-danger')}
                />
              </div>
              {fieldErrors.price ? (
                <p id={`${ids}-price-error`} className={fieldError}>{fieldErrors.price}</p>
              ) : (
                <p id={`${ids}-price-hint`} className={fieldHint}>If the dish is only sold by size, enter 0 and price each size below.</p>
              )}
            </div>

            <div className="space-y-2">
              <div className="flex items-center justify-between gap-2">
                <p className="text-sm font-medium text-ink">Sizes</p>
                <Button type="button" size="sm" variant="ghost" onClick={handleAddVariant}>
                  <Plus className="h-4 w-4" aria-hidden="true" />
                  Add size
                </Button>
              </div>
              {variants.length === 0 ? (
                <p className="text-sm text-ink-muted">No sizes. Add one for options such as Half and Full.</p>
              ) : (
                <ul className="space-y-2">
                  {variants.map((v, idx) => (
                    <li key={v.id} className="flex items-center gap-2">
                      <Input
                        placeholder="e.g. Regular"
                        value={v.name}
                        aria-label={`Size ${idx + 1} name`}
                        onChange={(e) => {
                          const copy = [...variants];
                          copy[idx].name = e.target.value;
                          setVariants(copy);
                        }}
                        className="min-w-0 flex-1"
                      />
                      <div className="relative flex w-32 shrink-0 items-center">
                        <span className="pointer-events-none absolute left-3 text-sm font-semibold text-ink-muted">PKR</span>
                        <Input
                          type="number"
                          inputMode="numeric"
                          placeholder="Price"
                          min="0"
                          max={MAX_PRICE_PKR}
                          aria-label={`Size ${idx + 1} price`}
                          value={v.price || ''}
                          onChange={(e) => {
                            const copy = [...variants];
                            copy[idx].price = Number(e.target.value);
                            setVariants(copy);
                          }}
                          className="pl-12 tabular-nums"
                        />
                      </div>
                      <Button type="button" size="icon" variant="ghost" onClick={() => handleRemoveVariant(idx)} aria-label={`Remove size ${v.name || idx + 1}`}>
                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                      </Button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </section>

          {/* Add-ons */}
          <section aria-labelledby={`${ids}-addons`} className="space-y-3 border-t border-line pt-6">
            <div>
              <h3 id={`${ids}-addons`} className={sectionTitle}>Add-ons</h3>
              <p className={fieldHint}>Extras the customer can add, such as raita or fries. Each one is a dish on your menu and keeps its own price.</p>
            </div>

            {legacyAddOns.length > 0 && (
              <div className="space-y-1.5 rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-ink">
                <p className="flex items-center gap-1.5 font-semibold">
                  <AlertCircle className="h-4 w-4 shrink-0 text-warning" aria-hidden="true" />
                  Some older add-ons are not linked to a dish yet
                </p>
                <p className="text-ink-muted">{legacyAddOns.map((la) => `${la.name} (PKR ${la.price})`).join(', ')}</p>
                <p className="text-ink-muted">Pick the matching dishes below to link them.</p>
              </div>
            )}

            <div>
              <label htmlFor={`${ids}-attach`} className="sr-only">Add an add-on</label>
              <select
                id={`${ids}-attach`}
                value={selectedAttachItemId}
                onChange={(e) => handleAttachExistingItemAsAddOn(e.target.value)}
                className={selectClass}
              >
                <option value="">Add an add-on from your menu</option>
                {catalogItems
                  .filter((i) => i.id !== initialItem?.id && !addOns.some((a) => a.addon_item_id === i.id))
                  .map((item) => (
                    <option key={item.id} value={item.id}>
                      {item.name}, PKR {item.price} ({item.categoryName})
                    </option>
                  ))}
              </select>
            </div>

            {addOns.length === 0 ? (
              <p className="text-sm text-ink-muted">No add-ons for this dish.</p>
            ) : (
              <ul className="divide-y divide-line rounded-lg border border-line" data-testid="menu-item-addons">
                {addOns.map((a, idx) => (
                  <li key={a.id} className="flex items-center gap-3 px-3 py-0.5">
                    <span className="min-w-0 text-sm text-ink">{a.name}</span>
                    <span className="ml-auto text-sm tabular-nums text-ink-muted">PKR {a.price}</span>
                    <Button type="button" size="icon" variant="ghost" onClick={() => handleRemoveAddOn(idx)} aria-label={`Remove ${a.name}`}>
                      <Trash2 className="h-4 w-4" aria-hidden="true" />
                    </Button>
                  </li>
                ))}
              </ul>
            )}
          </section>

          {/* Picture */}
          <section aria-labelledby={`${ids}-picture`} className="space-y-3 border-t border-line pt-6">
            <h3 id={`${ids}-picture`} className={sectionTitle}>Picture</h3>
            <div className="flex items-center gap-4">
              {shownImage ? (
                <img src={shownImage} alt="Dish picture" className="h-20 w-20 shrink-0 rounded-lg border border-line object-cover" />
              ) : (
                <div className="flex h-20 w-20 shrink-0 items-center justify-center rounded-lg border border-dashed border-line-strong bg-counter text-ink-subtle">
                  <ImagePlus className="h-6 w-6" aria-hidden="true" />
                </div>
              )}
              <div className="min-w-0 space-y-1.5">
                <div className="flex flex-wrap items-center gap-2">
                  <input
                    ref={fileInput}
                    type="file"
                    accept={MENU_IMAGE_TYPES.join(',')}
                    onChange={chooseImage}
                    className="hidden"
                    data-testid="menu-image-input"
                  />
                  <Button type="button" variant="outline" size="sm" disabled={isPreparingImage} onClick={() => fileInput.current?.click()}>
                    {isPreparingImage ? 'Preparing...' : shownImage ? 'Replace picture' : 'Upload picture'}
                  </Button>
                  {shownImage && (
                    <Button type="button" variant="ghost" size="sm" onClick={clearImage} className="text-danger hover:text-danger">
                      <Trash2 className="h-4 w-4" aria-hidden="true" />
                      Remove
                    </Button>
                  )}
                </div>
                <p className="text-sm text-ink-muted">JPG, PNG or WebP. It is resized automatically and shown in the menu and on your web menu.</p>
                {imageError && <p className="text-sm text-danger" role="alert">{imageError}</p>}
              </div>
            </div>
          </section>

          {/* Availability */}
          <section className="flex items-center justify-between gap-4 border-t border-line pt-6">
            <div>
              <label htmlFor={`${ids}-available`} className={sectionTitle}>Available to order</label>
              <p className={fieldHint}>Turn off when the dish is sold out. It stays on your menu.</p>
            </div>
            <Switch id={`${ids}-available`} checked={isAvailable} onCheckedChange={setIsAvailable} className="relative before:absolute before:-inset-x-0 before:-inset-y-2.5 before:content-['']" />
          </section>

          {/* Details the assistant uses */}
          <section className="border-t border-line pt-6">
            <Accordion type="single" collapsible>
              <AccordionItem value="ai-details" className="border-0">
                <AccordionTrigger className="py-0 text-left hover:no-underline">
                  <span>
                    <span className={cn(sectionTitle, 'block')}>Details for the assistant</span>
                    <span className="mt-0.5 block text-sm font-normal text-ink-muted">
                      Other names, ingredients, spice and prep time. The WhatsApp assistant uses them to answer questions about this dish.
                    </span>
                  </span>
                </AccordionTrigger>
                <AccordionContent className="space-y-4 pb-1 pt-4">
                  <div>
                    <label htmlFor={`${ids}-aliases`} className={fieldLabel}>Other names customers use</label>
                    <Input
                      id={`${ids}-aliases`}
                      value={aliases}
                      onChange={(e) => setAliases(e.target.value)}
                      placeholder="e.g. zinger, zinger burger, crispy burger"
                      aria-describedby={`${ids}-aliases-hint`}
                    />
                    <p id={`${ids}-aliases-hint`} className={fieldHint}>Separate them with commas.</p>
                  </div>

                  <div>
                    <label htmlFor={`${ids}-ingredients`} className={fieldLabel}>Ingredients</label>
                    <Input
                      id={`${ids}-ingredients`}
                      value={ingredients}
                      onChange={(e) => setIngredients(e.target.value)}
                      placeholder="e.g. Chicken, Bun, Mayo, Lettuce"
                    />
                  </div>

                  <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                      <label htmlFor={`${ids}-spice`} className={fieldLabel}>Spice</label>
                      <select id={`${ids}-spice`} value={spiceLevel} onChange={(e) => setSpiceLevel(e.target.value)} className={selectClass}>
                        <option value="">Not set</option>
                        <option value="none">None</option>
                        <option value="mild">Mild</option>
                        <option value="medium">Medium</option>
                        <option value="hot">Hot</option>
                      </select>
                    </div>

                    <div>
                      <label htmlFor={`${ids}-diet`} className={fieldLabel}>Dietary type</label>
                      <select id={`${ids}-diet`} value={dietaryType} onChange={(e) => setDietaryType(e.target.value)} className={selectClass}>
                        <option value="">Not set</option>
                        <option value="halal">Halal</option>
                        <option value="vegetarian">Vegetarian</option>
                        <option value="non_vegetarian">Non-vegetarian</option>
                        <option value="vegan">Vegan</option>
                        <option value="other">Other</option>
                      </select>
                    </div>

                    <div>
                      <label htmlFor={`${ids}-serving`} className={fieldLabel}>Serves</label>
                      <Input
                        id={`${ids}-serving`}
                        value={servingSize}
                        onChange={(e) => setServingSize(e.target.value)}
                        placeholder="e.g. 1 person"
                      />
                    </div>

                    <div>
                      <label htmlFor={`${ids}-prep`} className={fieldLabel}>Prep time (minutes)</label>
                      <Input
                        id={`${ids}-prep`}
                        type="number"
                        inputMode="numeric"
                        min="0"
                        value={prepTimeMinutes}
                        onChange={(e) => setPrepTimeMinutes(e.target.value ? Number(e.target.value) : '')}
                        placeholder="e.g. 15"
                        className="tabular-nums"
                      />
                    </div>
                  </div>
                </AccordionContent>
              </AccordionItem>
            </Accordion>
          </section>
        </form>

        {/* Pinned at the bottom: what is wrong, and the one action */}
        <div className="shrink-0 space-y-3 border-t border-line bg-paper px-4 py-3 sm:px-6" data-testid="menu-item-actions">
          {problems.length > 0 && (
            <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft px-3 py-2 text-sm text-danger" data-testid="menu-item-problems">
              <ul className="space-y-0.5">{problems.map((msg) => <li key={msg}>{msg}</li>)}</ul>
            </div>
          )}
          <div className="flex gap-2">
            <Button type="button" variant="outline" disabled={isSaving} onClick={onClose}>
              Cancel
            </Button>
            <Button type="submit" form={`${ids}-form`} disabled={isSaving} className="flex-1" data-testid="menu-item-save">
              {isSaving ? (
                <>
                  <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                  Saving
                </>
              ) : initialItem ? (
                'Save changes'
              ) : (
                'Save item'
              )}
            </Button>
          </div>
        </div>
      </SheetContent>

      {categoryModalOpen && (
        <CategoryFormModal
          isOpen={categoryModalOpen}
          onClose={() => setCategoryModalOpen(false)}
          onSuccess={(newCat) => { setCategoryId(newCat.id); clearError('category'); }}
        />
      )}
    </Sheet>
  );
}
