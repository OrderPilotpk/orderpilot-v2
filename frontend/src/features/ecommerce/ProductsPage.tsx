import { useState } from 'react';
import { useEcommerce } from '../../hooks/useEcommerce';
import { useUIStore } from '../../store/ui.store';
import { Product } from '../../types';
import { SearchInput } from '../../components/shared/SearchInput';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';
import { Button } from '../../components/ui/button';
import { Switch } from '../../components/ui/switch';
import { formatPKR } from '../../lib/utils';
import {
  Plus,
  Upload,
  ShoppingBag,
  Edit2,
  Trash2,
  Sparkles,
} from 'lucide-react';
import { ProductFormModal } from './ProductFormModal';
import { ProductCsvImportModal } from './ProductCsvImportModal';
import { toast } from 'sonner';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';
import { useInAppShell } from '../../components/layout/appShellContext';

export function ProductsPage() {
  const inAppShell = useInAppShell();
  const { products, categories, updateProduct, deleteProduct } = useEcommerce();
  const categoryList = categories.length > 0
    ? categories
    : ['All Products', 'Hoodies & Sweatshirts', 'T-Shirts & Tops', 'Jackets & Outerwear', 'Pants & Joggers', 'Caps & Accessories'];

  const {
    isAddProductModalOpen,
    setAddProductModalOpen,
    isProductCSVImportModalOpen,
    setProductCSVImportModalOpen,
  } = useUIStore();

  const [selectedCategory, setSelectedCategory] = useState('All Products');
  const [statusFilter, setStatusFilter] = useState<'all' | 'active' | 'inactive'>('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [hiddenProductIds, setHiddenProductIds] = useState<string[]>([]);
  const [editingProduct, setEditingProduct] = useState<Product | null>(null);

  // Filter products
  const filteredProducts = products.filter((p) => {
    if (hiddenProductIds.includes(p.id)) return false;
    // Category
    if (selectedCategory !== 'All Products' && p.category !== selectedCategory) {
      return false;
    }
    // Status
    if (statusFilter === 'active' && !p.isActive) return false;
    if (statusFilter === 'inactive' && p.isActive) return false;

    // Search
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      p.name.toLowerCase().includes(q) ||
      (p.sku && p.sku.toLowerCase().includes(q)) ||
      p.description.toLowerCase().includes(q) ||
      (p.aiDetails?.aliases && p.aiDetails.aliases.some((a) => a.toLowerCase().includes(q)))
    );
  });

  const handleDeleteProduct = (prod: Product) => {
    // 1. Optimistic removal
    setHiddenProductIds((prev) => [...prev, prod.id]);

    // 2. 10-second countdown undo toaster
    showDeleteUndoToast({
      itemName: prod.name,
      itemType: 'Product',
      onUndo: () => {
        setHiddenProductIds((prev) => prev.filter((i) => i !== prod.id));
      },
      onCommit: async () => {
        try {
          await deleteProduct(prod.id);
        } catch (err) {
          console.error('Failed to delete product:', err);
          setHiddenProductIds((prev) => prev.filter((i) => i !== prod.id));
          toast.error(`Failed to delete "${prod.name}". Restored.`);
        }
      },
    });
  };

  const handleEditProduct = (prod: Product) => {
    setEditingProduct(prod);
    setAddProductModalOpen(true);
  };

  const handleCloseModal = () => {
    setEditingProduct(null);
    setAddProductModalOpen(false);
  };

  const handleToggleActive = async (id: string, current: boolean) => {
    await updateProduct({ id, updates: { isActive: !current } });
  };

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6 sm:space-y-8'}>
      {/* Standalone header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <div className="flex items-center gap-2.5">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                Products Catalog
              </h1>
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
                {products.length} Products
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Manage your store catalog, pricing, variants, and AI knowledge for WhatsApp inquiries.
            </p>
          </div>

          {/* Action Buttons */}
          <div className="flex items-center gap-2.5 flex-wrap">
            <Button
              variant="outline"
              onClick={() => setProductCSVImportModalOpen(true)}
              className="text-xs h-11 px-4 gap-1.5 font-semibold rounded-lg border-line text-ink hover:bg-counter"
            >
              <Upload className="w-3.5 h-3.5 text-ink-subtle" />
              <span>Import CSV</span>
            </Button>

            <Button
              onClick={() => {
                setEditingProduct(null);
                setAddProductModalOpen(true);
              }}
              className="text-xs h-11 px-4 gap-1.5 font-semibold rounded-lg bg-accent hover:bg-accent-strong text-white shadow-subtle"
            >
              <Plus className="w-3.5 h-3.5" />
              <span>Add Product</span>
            </Button>
          </div>
        </div>
      )}

      {/* Unified Filter & Action Ribbon */}
      <div className="flex flex-wrap items-center justify-between gap-2.5">
        {/* Category Pills */}
        <div className="flex items-center gap-2 overflow-x-auto pb-1 max-w-full">
          {categoryList.map((cat) => (
            <button
              key={cat}
              onClick={() => setSelectedCategory(cat)}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold uppercase tracking-wider whitespace-nowrap transition-all border ${
                selectedCategory === cat
                  ? 'bg-slate-900 text-white border-slate-900 shadow-subtle'
                  : 'bg-paper text-ink-muted border-line hover:bg-counter hover:text-ink'
              }`}
            >
              {cat}
            </button>
          ))}
        </div>

        {/* Status Filter, Search & Inline Actions */}
        <div className="flex flex-wrap items-center gap-2 shrink-0">
          <select
            value={statusFilter}
            onChange={(e) => setStatusFilter(e.target.value as any)}
            className="h-11 px-3 rounded-xl border border-line text-xs bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
          >
            <option value="all">All Status</option>
            <option value="active">Active Only</option>
            <option value="inactive">Inactive Only</option>
          </select>

          <div className="w-full sm:w-52">
            <SearchInput
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Search products or SKU..."
            />
          </div>

          {inAppShell && (
            <>
              <Button
                variant="outline"
                onClick={() => setProductCSVImportModalOpen(true)}
                className="text-xs h-11 px-3.5 gap-1.5 font-semibold rounded-lg border-line text-ink hover:bg-counter"
              >
                <Upload className="w-3.5 h-3.5 text-ink-subtle" />
                <span>Import CSV</span>
              </Button>

              <Button
                onClick={() => {
                  setEditingProduct(null);
                  setAddProductModalOpen(true);
                }}
                className="text-xs h-11 px-3.5 gap-1.5 font-semibold rounded-lg bg-accent hover:bg-accent-strong text-white shadow-subtle"
              >
                <Plus className="w-3.5 h-3.5" />
                <span>Add Product</span>
              </Button>
            </>
          )}
        </div>
      </div>

      {/* Products Mobile Cards */}
      <div className="md:hidden space-y-3">
        {filteredProducts.length === 0 ? (
          <div className="rounded-xl border border-line bg-paper p-8 text-center text-sm text-ink-subtle">
            No products found matching the criteria.
          </div>
        ) : (
          filteredProducts.map((prod) => (
            <div key={prod.id} className="rounded-xl border border-line bg-paper p-3.5 space-y-3">
              <div className="flex items-start gap-3">
                <div className="w-12 h-12 rounded-lg bg-counter border border-line overflow-hidden flex items-center justify-center shrink-0">
                  {prod.imageUrl ? (
                    <img
                      loading="lazy"
                      decoding="async"
                      src={prod.imageUrl}
                      alt={prod.name}
                      className="w-full h-full object-cover"
                      onError={(e) => { (e.currentTarget as HTMLElement).style.display = 'none'; }}
                    />
                  ) : (
                    <ShoppingBag className="w-5 h-5 text-ink-subtle stroke-[1.75]" />
                  )}
                </div>
                <div className="min-w-0 flex-1">
                  <div className="flex items-start justify-between gap-2">
                    <p className="font-bold text-sm text-ink truncate">{prod.name}</p>
                    <span className="font-bold text-sm text-ink tabular-nums shrink-0">{formatPKR(prod.price)}</span>
                  </div>
                  <p className="text-xs text-ink-muted mt-0.5">
                    {prod.category}{prod.sku ? ` · SKU: ${prod.sku}` : ''}
                  </p>
                </div>
              </div>
              <div className="flex items-center justify-between gap-2 pt-2 border-t border-line">
                <div className="flex items-center gap-2">
                  <Switch checked={prod.isActive} onCheckedChange={() => handleToggleActive(prod.id, prod.isActive)} />
                  <span className="text-xs font-medium text-ink-muted">{prod.isActive ? 'Active' : 'Inactive'}</span>
                </div>
                <div className="flex items-center gap-1.5">
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => handleEditProduct(prod)}
                    className="h-11 w-11 p-0 rounded-lg border-line text-ink hover:bg-counter"
                    title="Edit Product"
                    aria-label={`Edit ${prod.name}`}
                  >
                    <Edit2 className="w-4 h-4 stroke-[1.75]" />
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => handleDeleteProduct(prod)}
                    className="h-11 w-11 p-0 rounded-lg border-danger/30 text-danger hover:bg-danger-soft"
                    title="Delete Product"
                    aria-label={`Delete ${prod.name}`}
                  >
                    <Trash2 className="w-4 h-4 stroke-[1.75]" />
                  </Button>
                </div>
              </div>
            </div>
          ))
        )}
      </div>

      {/* Products Table */}
      <div className="hidden md:block border border-line rounded-2xl bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="border-b border-line bg-counter">
              <TableHead className="w-[80px] text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Image</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Product</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Category</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Price (PKR)</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Stock</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">WhatsApp AI</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Status</TableHead>
              <TableHead className="w-[100px] text-right text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredProducts.length === 0 ? (
              <TableRow>
                <TableCell colSpan={8} className="h-36 text-center text-ink-subtle text-sm">
                  No products found matching the criteria.
                </TableCell>
              </TableRow>
            ) : (
              filteredProducts.map((prod) => (
                <TableRow key={prod.id} className="hover:bg-counter border-b border-line">
                  {/* Image */}
                  <TableCell>
                    <div className="w-12 h-12 rounded-xl bg-counter border border-line overflow-hidden flex items-center justify-center shrink-0">
                      {prod.imageUrl ? (
                        <img
                          loading="lazy"
                          decoding="async"
                          src={prod.imageUrl}
                          alt={prod.name}
                          className="w-full h-full object-cover"
                          onError={(e) => {
                            (e.currentTarget as HTMLElement).style.display = 'none';
                          }}
                        />
                      ) : (
                        <ShoppingBag className="w-5 h-5 text-ink-subtle" />
                      )}
                    </div>
                  </TableCell>

                  {/* Product Details & Variants */}
                  <TableCell>
                    <div>
                      <p className="font-bold text-xs text-ink">{prod.name}</p>
                      {prod.sku && (
                        <span className="text-[10px] text-ink-subtle font-mono block">
                          SKU: {prod.sku}
                        </span>
                      )}
                      {prod.variants && prod.variants.length > 0 && (
                        <div className="flex items-center gap-1 mt-1 flex-wrap">
                          <span className="text-[10px] font-semibold text-ink-subtle">Variants:</span>
                          {prod.variants.slice(0, 3).map((v) => (
                            <span
                              key={v.id}
                              className="text-[10px] bg-counter px-1.5 py-0.5 rounded border border-line text-ink font-medium"
                            >
                              {v.value}
                            </span>
                          ))}
                          {prod.variants.length > 3 && (
                            <span className="text-[10px] text-ink-subtle">
                              +{prod.variants.length - 3} more
                            </span>
                          )}
                        </div>
                      )}
                    </div>
                  </TableCell>

                  {/* Category */}
                  <TableCell className="text-xs text-ink-muted">
                    {prod.category}
                  </TableCell>

                  {/* Price */}
                  <TableCell>
                    <div>
                      <span className="font-bold text-xs text-ink">
                        {formatPKR(prod.price)}
                      </span>
                      {prod.compareAtPrice && prod.compareAtPrice > prod.price && (
                        <span className="block text-[10px] text-ink-subtle line-through">
                          {formatPKR(prod.compareAtPrice)}
                        </span>
                      )}
                    </div>
                  </TableCell>

                  {/* Stock */}
                  <TableCell>
                    <span
                      className={`text-xs font-semibold px-2.5 py-0.5 rounded-full ${
                        (prod.stock ?? 0) > 10
                          ? 'bg-accent-soft text-accent border border-accent/30'
                          : (prod.stock ?? 0) > 0
                          ? 'bg-warning-soft text-warning border border-warning/30'
                          : 'bg-danger-soft text-danger border border-danger/30'
                      }`}
                    >
                      {prod.stock !== undefined ? `${prod.stock} in stock` : 'Unlimited'}
                    </span>
                  </TableCell>

                  {/* AI Knowledge Tag */}
                  <TableCell>
                    {prod.aiDetails?.aliases && prod.aiDetails.aliases.length > 0 ? (
                      <span className="inline-flex items-center gap-1 text-[10px] font-semibold text-accent bg-accent-soft px-2.5 py-0.5 rounded-full border border-accent/30">
                        <Sparkles className="w-2.5 h-2.5" />
                        {prod.aiDetails.aliases.length} Aliases
                      </span>
                    ) : (
                      <span className="text-[10px] text-ink-subtle">Standard</span>
                    )}
                  </TableCell>

                  {/* Status Toggle */}
                  <TableCell>
                    <div className="flex items-center gap-2">
                      <Switch
                        checked={prod.isActive}
                        onCheckedChange={() => handleToggleActive(prod.id, prod.isActive)}
                      />
                      <span className="text-[11px] font-medium text-ink-muted">
                        {prod.isActive ? 'Active' : 'Inactive'}
                      </span>
                    </div>
                  </TableCell>

                  {/* Actions */}
                  <TableCell className="text-right">
                    <div className="flex items-center justify-end gap-1">
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => handleEditProduct(prod)}
                        className="h-8 w-8 p-0 rounded-lg border-line text-ink hover:bg-counter"
                        title="Edit Product"
                      >
                        <Edit2 className="w-3.5 h-3.5" />
                      </Button>
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => handleDeleteProduct(prod)}
                        className="h-8 w-8 p-0 rounded-lg border-danger/30 text-danger hover:bg-danger-soft"
                        title="Delete Product"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </Button>
                    </div>
                  </TableCell>
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>
      </div>

      {/* Modals */}
      <ProductFormModal
        isOpen={isAddProductModalOpen}
        onClose={handleCloseModal}
        productToEdit={editingProduct}
      />

      <ProductCsvImportModal
        isOpen={isProductCSVImportModalOpen}
        onClose={() => setProductCSVImportModalOpen(false)}
      />
    </div>
  );
}
