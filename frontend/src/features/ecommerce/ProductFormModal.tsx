import { useState, useEffect } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import * as z from 'zod';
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
import { Product, ProductVariant } from '../../types';
import { useEcommerce } from '../../hooks/useEcommerce';
import { Sparkles, Plus, Trash2, Tag } from 'lucide-react';

const productSchema = z.object({
  name: z.string().min(2, 'Product name must be at least 2 characters'),
  category: z.string().min(1, 'Category is required'),
  price: z.coerce.number().min(0, 'Price must be 0 or higher'),
  compareAtPrice: z.coerce.number().min(0).optional().or(z.literal('')),
  sku: z.string().optional(),
  stock: z.coerce.number().min(0, 'Stock cannot be negative').optional().or(z.literal('')),
  description: z.string().min(3, 'Description is required'),
  imageUrl: z.string().optional(),
  isActive: z.boolean().default(true),
  // AI fields
  aliases: z.string().optional(),
  material: z.string().optional(),
  sizes: z.string().optional(),
  colors: z.string().optional(),
  keyFacts: z.string().optional(),
  faqNotes: z.string().optional(),
});

type ProductFormData = z.infer<typeof productSchema>;

interface ProductFormModalProps {
  isOpen: boolean;
  onClose: () => void;
  productToEdit?: Product | null;
}

export function ProductFormModal({
  isOpen,
  onClose,
  productToEdit,
}: ProductFormModalProps) {
  const { createProduct, updateProduct, categories } = useEcommerce();

  // Variants state (lightweight list of options)
  const [variants, setVariants] = useState<ProductVariant[]>([]);

  const {
    register,
    handleSubmit,
    setValue,
    watch,
    reset,
    formState: { errors, isSubmitting },
  } = useForm<ProductFormData>({
    resolver: zodResolver(productSchema),
    defaultValues: {
      name: '',
      category: 'Hoodies & Sweatshirts',
      price: 1990,
      compareAtPrice: '',
      sku: '',
      stock: 20,
      description: '',
      imageUrl: '',
      isActive: true,
      aliases: '',
      material: '',
      sizes: '',
      colors: '',
      keyFacts: '',
      faqNotes: '',
    },
  });

  const isActive = watch('isActive');

  useEffect(() => {
    if (productToEdit) {
      reset({
        name: productToEdit.name,
        category: productToEdit.category,
        price: productToEdit.price,
        compareAtPrice: productToEdit.compareAtPrice || '',
        sku: productToEdit.sku || '',
        stock: productToEdit.stock ?? 0,
        description: productToEdit.description,
        imageUrl: productToEdit.imageUrl || '',
        isActive: productToEdit.isActive,
        aliases: productToEdit.aiDetails?.aliases?.join(', ') || '',
        material: productToEdit.aiDetails?.material || '',
        sizes: productToEdit.aiDetails?.sizes?.join(', ') || '',
        colors: productToEdit.aiDetails?.colors?.join(', ') || '',
        keyFacts: productToEdit.aiDetails?.keyFacts?.join(', ') || '',
        faqNotes: productToEdit.aiDetails?.faqNotes || '',
      });
      setVariants(productToEdit.variants || []);
    } else {
      reset({
        name: '',
        category: 'Hoodies & Sweatshirts',
        price: 1990,
        compareAtPrice: '',
        sku: '',
        stock: 20,
        description: '',
        imageUrl: '',
        isActive: true,
        aliases: '',
        material: '',
        sizes: '',
        colors: '',
        keyFacts: '',
        faqNotes: '',
      });
      setVariants([
        { id: 'v_1', name: 'Size', value: 'M', priceAdjustment: 0, isAvailable: true },
        { id: 'v_2', name: 'Size', value: 'L', priceAdjustment: 0, isAvailable: true },
      ]);
    }
  }, [productToEdit, reset]);

  // Variant Helpers
  const addVariantRow = () => {
    setVariants([
      ...variants,
      {
        id: `v_${Date.now()}`,
        name: 'Size',
        value: '',
        priceAdjustment: 0,
        isAvailable: true,
      },
    ]);
  };

  const removeVariantRow = (id: string) => {
    setVariants(variants.filter((v) => v.id !== id));
  };

  const updateVariant = (id: string, field: keyof ProductVariant, val: any) => {
    setVariants(
      variants.map((v) => (v.id === id ? { ...v, [field]: val } : v))
    );
  };

  const onSubmit = async (data: ProductFormData) => {
    const aiDetails = {
      aliases: data.aliases ? data.aliases.split(',').map((s) => s.trim()).filter(Boolean) : [],
      material: data.material || undefined,
      sizes: data.sizes ? data.sizes.split(',').map((s) => s.trim()).filter(Boolean) : [],
      colors: data.colors ? data.colors.split(',').map((s) => s.trim()).filter(Boolean) : [],
      keyFacts: data.keyFacts ? data.keyFacts.split(',').map((s) => s.trim()).filter(Boolean) : [],
      faqNotes: data.faqNotes || undefined,
    };

    const payload = {
      name: data.name,
      category: data.category,
      price: Number(data.price),
      compareAtPrice: data.compareAtPrice ? Number(data.compareAtPrice) : undefined,
      sku: data.sku || undefined,
      stock: data.stock !== '' && data.stock !== undefined ? Number(data.stock) : undefined,
      description: data.description,
      imageUrl: data.imageUrl || 'https://images.unsplash.com/photo-1556905055-8f358a7a47b2?w=400&auto=format&fit=crop&q=80',
      isActive: data.isActive,
      variants: variants.filter((v) => v.value.trim() !== ''),
      aiDetails,
    };

    if (productToEdit) {
      await updateProduct({ id: productToEdit.id, updates: payload });
    } else {
      await createProduct(payload);
    }
    onClose();
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto p-0">
        <DialogHeader className="p-6 pb-4 border-b border-brand-border sticky top-0 bg-white z-10">
          <DialogTitle className="text-xl font-bold text-brand-navy">
            {productToEdit ? 'Edit Product' : 'Add New Product'}
          </DialogTitle>
          <p className="text-xs text-brand-muted">
            Configure product catalog details, pricing, inventory, and AI knowledge.
          </p>
        </DialogHeader>

        <form onSubmit={handleSubmit(onSubmit)} className="p-6 space-y-6">
          {/* Main Info */}
          <div className="space-y-4">
            <div>
              <label className="text-xs font-semibold text-brand-navy block mb-1">
                Product Title <span className="text-rose-500">*</span>
              </label>
              <Input
                {...register('name')}
                placeholder="e.g. Heavyweight Oversized Fleece Hoodie"
                className="h-10"
              />
              {errors.name && (
                <p className="text-[11px] text-rose-500 mt-1">{errors.name.message}</p>
              )}
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="text-xs font-semibold text-brand-navy block mb-1">
                  Category <span className="text-rose-500">*</span>
                </label>
                <select
                  {...register('category')}
                  className="w-full h-10 px-3 rounded-xl border border-brand-border text-xs bg-white focus:border-brand-primary outline-none"
                >
                  {(categories.length > 0
                    ? categories
                    : ['Hoodies & Sweatshirts', 'T-Shirts & Tops', 'Jackets & Outerwear', 'Pants & Joggers', 'Caps & Accessories']
                  )
                    .filter((c) => c !== 'All Products')
                    .map((cat) => (
                      <option key={cat} value={cat}>
                        {cat}
                      </option>
                    ))}
                </select>
                {errors.category && (
                  <p className="text-[11px] text-rose-500 mt-1">{errors.category.message}</p>
                )}
              </div>

              <div>
                <label className="text-xs font-semibold text-brand-navy block mb-1">
                  Price (PKR) <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="number"
                  {...register('price')}
                  placeholder="3490"
                  className="h-10"
                />
                {errors.price && (
                  <p className="text-[11px] text-rose-500 mt-1">{errors.price.message}</p>
                )}
              </div>
            </div>

            <div className="grid grid-cols-3 gap-3">
              <div>
                <label className="text-xs font-semibold text-brand-navy block mb-1">
                  Compare-at (PKR)
                </label>
                <Input
                  type="number"
                  {...register('compareAtPrice')}
                  placeholder="4200"
                  className="h-10 text-xs"
                />
              </div>

              <div>
                <label className="text-xs font-semibold text-brand-navy block mb-1">
                  SKU (Optional)
                </label>
                <Input
                  {...register('sku')}
                  placeholder="UC-HD-BLK"
                  className="h-10 text-xs"
                />
              </div>

              <div>
                <label className="text-xs font-semibold text-brand-navy block mb-1">
                  Stock Units
                </label>
                <Input
                  type="number"
                  {...register('stock')}
                  placeholder="45"
                  className="h-10 text-xs"
                />
              </div>
            </div>

            <div>
              <label className="text-xs font-semibold text-brand-navy block mb-1">
                Description <span className="text-rose-500">*</span>
              </label>
              <textarea
                {...register('description')}
                rows={3}
                placeholder="Product fabrication details, fit notes, and styling instructions..."
                className="w-full text-xs p-3 rounded-xl border border-brand-border focus:border-brand-primary outline-none"
              />
              {errors.description && (
                <p className="text-[11px] text-rose-500 mt-1">{errors.description.message}</p>
              )}
            </div>

            <div>
              <label className="text-xs font-semibold text-brand-navy block mb-1">
                Product Image URL (Optional)
              </label>
              <Input
                {...register('imageUrl')}
                placeholder="https://..."
                className="h-10 text-xs"
              />
            </div>

            <div className="flex items-center justify-between p-3.5 rounded-xl border border-brand-border bg-slate-50">
              <div>
                <p className="text-xs font-bold text-brand-navy">Publish in WhatsApp Catalog</p>
                <p className="text-[11px] text-brand-muted">
                  Allow AI to answer inquiries and generate order selections for this item.
                </p>
              </div>
              <Switch
                checked={isActive}
                onCheckedChange={(checked) => setValue('isActive', checked)}
              />
            </div>
          </div>

          {/* Variants Section */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold uppercase tracking-wider text-brand-navy flex items-center gap-1.5">
                <Tag className="w-3.5 h-3.5 text-brand-primary" />
                Product Variants (Size / Color)
              </span>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={addVariantRow}
                className="text-xs h-7 px-2.5 gap-1"
              >
                <Plus className="w-3 h-3" />
                Add Option
              </Button>
            </div>
            {variants.length === 0 ? (
              <p className="text-xs text-brand-muted italic py-1">
                No variants configured. Product sells as a single standard option.
              </p>
            ) : (
              <div className="space-y-2">
                {variants.map((variant) => (
                  <div key={variant.id} className="flex items-center gap-2">
                    <select
                      value={variant.name}
                      onChange={(e) => updateVariant(variant.id, 'name', e.target.value)}
                      className="w-24 h-8 px-2 rounded-lg border border-brand-border text-xs bg-white"
                    >
                      <option value="Size">Size</option>
                      <option value="Color">Color</option>
                      <option value="Material">Material</option>
                    </select>
                    <Input
                      value={variant.value}
                      onChange={(e) => updateVariant(variant.id, 'value', e.target.value)}
                      placeholder="Option value (e.g. L, Black)"
                      className="h-8 text-xs flex-1"
                    />
                    <Input
                      type="number"
                      value={variant.priceAdjustment || ''}
                      onChange={(e) =>
                        updateVariant(
                          variant.id,
                          'priceAdjustment',
                          e.target.value ? Number(e.target.value) : 0
                        )
                      }
                      placeholder="+PKR adjustment"
                      className="w-28 h-8 text-xs"
                    />
                    <button
                      type="button"
                      onClick={() => removeVariantRow(variant.id)}
                      className="p-1.5 text-brand-muted hover:text-rose-600 rounded"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                    </button>
                  </div>
                ))}
              </div>
            )}
          </div>

          {/* AI Details Collapsed Section */}
          <Accordion type="single" collapsible className="border border-brand-border rounded-xl bg-brand-bg/30">
            <AccordionItem value="ai-details" className="border-none">
              <AccordionTrigger className="px-4 py-3 text-xs font-bold text-brand-navy hover:no-underline">
                <span className="flex items-center gap-2">
                  <Sparkles className="w-4 h-4 text-brand-primary" />
                  AI Details (Optional Knowledge for WhatsApp Bot)
                </span>
              </AccordionTrigger>
              <AccordionContent className="px-4 pb-4 space-y-3 text-xs">
                <div>
                  <label className="text-[11px] font-semibold text-brand-muted block mb-1">
                    Customer Aliases (comma-separated terms used in WhatsApp)
                  </label>
                  <Input
                    {...register('aliases')}
                    placeholder="black hoodie, hoodie, fleece hoodie, winter top"
                    className="h-9 text-xs"
                  />
                </div>

                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <label className="text-[11px] font-semibold text-brand-muted block mb-1">
                      Material / Fabric
                    </label>
                    <Input
                      {...register('material')}
                      placeholder="100% Combed Fleece 380 GSM"
                      className="h-9 text-xs"
                    />
                  </div>

                  <div>
                    <label className="text-[11px] font-semibold text-brand-muted block mb-1">
                      Available Colors
                    </label>
                    <Input
                      {...register('colors')}
                      placeholder="Jet Black, Heather Grey"
                      className="h-9 text-xs"
                    />
                  </div>
                </div>

                <div>
                  <label className="text-[11px] font-semibold text-brand-muted block mb-1">
                    Key Facts / Bullets
                  </label>
                  <Input
                    {...register('keyFacts')}
                    placeholder="Pre-shrunk, double lined hood, kangaroo pocket"
                    className="h-9 text-xs"
                  />
                </div>

                <div>
                  <label className="text-[11px] font-semibold text-brand-muted block mb-1">
                    Sizing & FAQ Advice for AI
                  </label>
                  <textarea
                    {...register('faqNotes')}
                    rows={2}
                    placeholder="Streetwear boxy drop. For regular fit, recommend clients order one size down."
                    className="w-full text-xs p-2.5 rounded-lg border border-brand-border focus:border-brand-primary outline-none"
                  />
                </div>
              </AccordionContent>
            </AccordionItem>
          </Accordion>

          {/* Form Actions */}
          <div className="flex items-center justify-end gap-3 pt-4 border-t border-brand-border">
            <Button
              type="button"
              variant="outline"
              onClick={onClose}
              className="text-xs"
            >
              Cancel
            </Button>
            <Button
              type="submit"
              disabled={isSubmitting}
              className="text-xs bg-brand-primary hover:bg-brand-primary-hover text-white font-semibold px-5"
            >
              {isSubmitting ? 'Saving...' : productToEdit ? 'Update Product' : 'Add Product'}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
