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
      category: '',
      price: '' as any,
      compareAtPrice: '',
      sku: '',
      stock: '' as any,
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
        category: categories[1] || 'Hoodies & Sweatshirts',
        price: '' as any,
        compareAtPrice: '',
        sku: '',
        stock: '' as any,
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
      setVariants([]);
    }
  }, [productToEdit, reset, categories]);

  const addVariantRow = () => {
    setVariants((prev) => [
      ...prev,
      {
        id: `var_${Date.now()}`,
        name: 'Size',
        value: '',
        priceAdjustment: 0,
        available: true,
      },
    ]);
  };

  const removeVariantRow = (id: string) => {
    setVariants((prev) => prev.filter((v) => v.id !== id));
  };

  const updateVariant = (id: string, field: keyof ProductVariant, val: any) => {
    setVariants((prev) =>
      prev.map((v) => (v.id === id ? { ...v, [field]: val } : v))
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
      stock: data.stock !== '' ? Number(data.stock) : undefined,
      description: data.description,
      imageUrl: data.imageUrl || undefined,
      isActive: data.isActive,
      variants: variants.filter((v) => v.value.trim().length > 0),
      aiDetails,
    };

    if (productToEdit) {
      await updateProduct({
        id: productToEdit.id,
        updates: payload,
      });
    } else {
      await createProduct(payload);
    }

    onClose();
  };

  return (
    <Dialog open={isOpen} onOpenChange={onClose}>
      <DialogContent className="max-w-2xl max-h-[90vh] overflow-y-auto rounded-2xl p-6 sm:p-8">
        <DialogHeader>
          <DialogTitle className="text-xl font-bold text-slate-900">
            {productToEdit ? 'Edit Product' : 'Add New Product'}
          </DialogTitle>
        </DialogHeader>

        <form onSubmit={handleSubmit(onSubmit)} className="space-y-5 pt-2">
          {/* Core Info */}
          <div className="space-y-4">
            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                Product Name <span className="text-rose-500">*</span>
              </label>
              <Input
                {...register('name')}
                placeholder="e.g. Heavyweight Oversized Fleece Hoodie"
              />
              {errors.name && (
                <p className="text-[11px] text-rose-500 mt-1">{errors.name.message}</p>
              )}
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  Category <span className="text-rose-500">*</span>
                </label>
                <select
                  {...register('category')}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-slate-200 bg-white text-slate-700 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                >
                  <option value="">Select a category</option>
                  {(categories.length > 0 ? categories : ['Hoodies & Sweatshirts', 'T-Shirts & Tops', 'Jackets & Outerwear', 'Pants & Joggers', 'Caps & Accessories'])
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
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  Retail Price (PKR) <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="number"
                  {...register('price')}
                  placeholder="3490"
                />
                {errors.price && (
                  <p className="text-[11px] text-rose-500 mt-1">{errors.price.message}</p>
                )}
              </div>
            </div>

            <div className="grid grid-cols-3 gap-3">
              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  Compare-at (PKR)
                </label>
                <Input
                  type="number"
                  {...register('compareAtPrice')}
                  placeholder="4200"
                />
              </div>

              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  SKU (Optional)
                </label>
                <Input
                  {...register('sku')}
                  placeholder="UC-HD-BLK"
                />
              </div>

              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  Stock Units
                </label>
                <Input
                  type="number"
                  {...register('stock')}
                  placeholder="45"
                />
              </div>
            </div>

            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                Description <span className="text-rose-500">*</span>
              </label>
              <textarea
                {...register('description')}
                rows={3}
                placeholder="Product fabrication details, fit notes, and styling instructions..."
                className="w-full text-xs p-3 rounded-xl border border-slate-200 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none text-slate-900"
              />
              {errors.description && (
                <p className="text-[11px] text-rose-500 mt-1">{errors.description.message}</p>
              )}
            </div>

            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                Product Image URL (Optional)
              </label>
              <Input
                {...register('imageUrl')}
                placeholder="https://..."
              />
            </div>

            <div className="flex items-center justify-between p-3.5 rounded-xl border border-slate-200/80 bg-slate-50/80">
              <div>
                <p className="text-xs font-bold text-slate-900">Publish in WhatsApp Catalog</p>
                <p className="text-[11px] text-slate-500">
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
          <div className="p-4 rounded-xl border border-slate-200/80 bg-white space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                <Tag className="w-3.5 h-3.5 text-[#16A34A]" />
                Product Variants (Size / Color)
              </span>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={addVariantRow}
                className="text-xs h-7 px-2.5 gap-1 rounded-lg border-slate-200 text-slate-700 hover:bg-slate-50"
              >
                <Plus className="w-3 h-3" />
                Add Option
              </Button>
            </div>
            {variants.length === 0 ? (
              <p className="text-xs text-slate-400 italic py-1">
                No variants configured. Product sells as a single standard option.
              </p>
            ) : (
              <div className="space-y-2">
                {variants.map((variant) => (
                  <div key={variant.id} className="flex items-center gap-2">
                    <select
                      value={variant.name}
                      onChange={(e) => updateVariant(variant.id, 'name', e.target.value)}
                      className="w-24 h-9 px-2 rounded-lg border border-slate-200 text-xs bg-white text-slate-700 outline-none"
                    >
                      <option value="Size">Size</option>
                      <option value="Color">Color</option>
                      <option value="Material">Material</option>
                    </select>
                    <Input
                      value={variant.value}
                      onChange={(e) => updateVariant(variant.id, 'value', e.target.value)}
                      placeholder="Option value (e.g. L, Black)"
                      className="h-9 text-xs flex-1"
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
                      className="w-28 h-9 text-xs"
                    />
                    <button
                      type="button"
                      onClick={() => removeVariantRow(variant.id)}
                      className="p-1.5 text-slate-400 hover:text-rose-600 rounded-lg hover:bg-rose-50"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                    </button>
                  </div>
                ))}
              </div>
            )}
          </div>

          {/* AI Details Collapsed Section */}
          <Accordion type="single" collapsible className="border border-slate-200/80 rounded-xl bg-slate-50/50">
            <AccordionItem value="ai-details" className="border-none">
              <AccordionTrigger className="px-4 py-3 text-xs font-bold text-slate-900 hover:no-underline">
                <span className="flex items-center gap-2">
                  <Sparkles className="w-4 h-4 text-[#16A34A]" />
                  AI Details (Optional Knowledge for WhatsApp Bot)
                </span>
              </AccordionTrigger>
              <AccordionContent className="px-4 pb-4 space-y-3 text-xs">
                <div>
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                    Customer Aliases (comma-separated terms used in WhatsApp)
                  </label>
                  <Input
                    {...register('aliases')}
                    placeholder="black hoodie, hoodie, fleece hoodie, winter top"
                  />
                </div>

                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                      Material / Fabric
                    </label>
                    <Input
                      {...register('material')}
                      placeholder="100% Combed Fleece 380 GSM"
                    />
                  </div>

                  <div>
                    <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                      Available Colors
                    </label>
                    <Input
                      {...register('colors')}
                      placeholder="Jet Black, Heather Grey"
                    />
                  </div>
                </div>

                <div>
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                    Key Facts / Bullets
                  </label>
                  <Input
                    {...register('keyFacts')}
                    placeholder="Pre-shrunk, double lined hood, kangaroo pocket"
                  />
                </div>

                <div>
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1">
                    Sizing & FAQ Advice for AI
                  </label>
                  <textarea
                    {...register('faqNotes')}
                    rows={2}
                    placeholder="Streetwear boxy drop. For regular fit, recommend clients order one size down."
                    className="w-full text-xs p-3 rounded-xl border border-slate-200 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none text-slate-900"
                  />
                </div>
              </AccordionContent>
            </AccordionItem>
          </Accordion>

          {/* Form Actions */}
          <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-100">
            <Button
              type="button"
              variant="outline"
              onClick={onClose}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50"
            >
              Cancel
            </Button>
            <Button
              type="submit"
              disabled={isSubmitting}
              className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold px-5 shadow-xs"
            >
              {isSubmitting ? 'Saving...' : productToEdit ? 'Update Product' : 'Add Product'}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
