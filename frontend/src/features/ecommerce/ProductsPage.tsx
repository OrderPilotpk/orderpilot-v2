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

export function ProductsPage() {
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
    <div className="space-y-6 sm:space-y-8">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Products Catalog
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              {products.length} Products
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Manage your store catalog, pricing, variants, and AI knowledge for WhatsApp inquiries.
          </p>
        </div>

        {/* Action Buttons */}
        <div className="flex items-center gap-2.5 flex-wrap">
          <Button
            variant="outline"
            onClick={() => setProductCSVImportModalOpen(true)}
            className="text-xs h-11 px-4 gap-1.5 font-semibold rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50"
          >
            <Upload className="w-3.5 h-3.5 text-slate-400" />
            <span>Import CSV</span>
          </Button>

          <Button
            onClick={() => {
              setEditingProduct(null);
              setAddProductModalOpen(true);
            }}
            className="text-xs h-11 px-4 gap-1.5 font-semibold rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white shadow-xs"
          >
            <Plus className="w-3.5 h-3.5" />
            <span>Add Product</span>
          </Button>
        </div>
      </div>

      {/* Filter Controls Ribbon */}
      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
        {/* Category Pills */}
        <div className="flex items-center gap-2 overflow-x-auto pb-1 max-w-full">
          {categoryList.map((cat) => (
            <button
              key={cat}
              onClick={() => setSelectedCategory(cat)}
              className={`px-3.5 py-1.5 rounded-xl text-xs font-semibold uppercase tracking-wider whitespace-nowrap transition-all border ${
                selectedCategory === cat
                  ? 'bg-slate-900 text-white border-slate-900 shadow-xs'
                  : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 hover:text-slate-900'
              }`}
            >
              {cat}
            </button>
          ))}
        </div>

        {/* Status Filter & Search */}
        <div className="flex items-center gap-2.5 shrink-0">
          <select
            value={statusFilter}
            onChange={(e) => setStatusFilter(e.target.value as any)}
            className="h-11 px-3 rounded-xl border border-slate-200 text-xs bg-white text-slate-700 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
          >
            <option value="all">All Status</option>
            <option value="active">Active Only</option>
            <option value="inactive">Inactive Only</option>
          </select>

          <div className="w-full sm:w-60">
            <SearchInput
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Search products or SKU..."
            />
          </div>
        </div>
      </div>

      {/* Products Table */}
      <div className="border border-slate-200/80 rounded-2xl bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="border-b border-slate-200/80 bg-slate-50/70">
              <TableHead className="w-[80px] text-[11px] font-bold uppercase tracking-wider text-slate-400">Image</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Product</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Category</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Price (PKR)</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Stock</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">WhatsApp AI</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Status</TableHead>
              <TableHead className="w-[100px] text-right text-[11px] font-bold uppercase tracking-wider text-slate-400">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredProducts.length === 0 ? (
              <TableRow>
                <TableCell colSpan={8} className="h-36 text-center text-slate-400 text-sm">
                  No products found matching the criteria.
                </TableCell>
              </TableRow>
            ) : (
              filteredProducts.map((prod) => (
                <TableRow key={prod.id} className="hover:bg-slate-50/60 border-b border-slate-100">
                  {/* Image */}
                  <TableCell>
                    <div className="w-12 h-12 rounded-xl bg-slate-100 border border-slate-200/80 overflow-hidden flex items-center justify-center shrink-0">
                      {prod.imageUrl ? (
                        <img
                          src={prod.imageUrl}
                          alt={prod.name}
                          className="w-full h-full object-cover"
                          onError={(e) => {
                            (e.currentTarget as HTMLElement).style.display = 'none';
                          }}
                        />
                      ) : (
                        <ShoppingBag className="w-5 h-5 text-slate-400" />
                      )}
                    </div>
                  </TableCell>

                  {/* Product Details & Variants */}
                  <TableCell>
                    <div>
                      <p className="font-bold text-xs text-slate-900">{prod.name}</p>
                      {prod.sku && (
                        <span className="text-[10px] text-slate-400 font-mono block">
                          SKU: {prod.sku}
                        </span>
                      )}
                      {prod.variants && prod.variants.length > 0 && (
                        <div className="flex items-center gap-1 mt-1 flex-wrap">
                          <span className="text-[10px] font-semibold text-slate-400">Variants:</span>
                          {prod.variants.slice(0, 3).map((v) => (
                            <span
                              key={v.id}
                              className="text-[10px] bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200 text-slate-700 font-medium"
                            >
                              {v.value}
                            </span>
                          ))}
                          {prod.variants.length > 3 && (
                            <span className="text-[10px] text-slate-400">
                              +{prod.variants.length - 3} more
                            </span>
                          )}
                        </div>
                      )}
                    </div>
                  </TableCell>

                  {/* Category */}
                  <TableCell className="text-xs text-slate-600">
                    {prod.category}
                  </TableCell>

                  {/* Price */}
                  <TableCell>
                    <div>
                      <span className="font-bold text-xs text-slate-900">
                        {formatPKR(prod.price)}
                      </span>
                      {prod.compareAtPrice && prod.compareAtPrice > prod.price && (
                        <span className="block text-[10px] text-slate-400 line-through">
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
                          ? 'bg-emerald-50 text-[#16A34A] border border-emerald-200/60'
                          : (prod.stock ?? 0) > 0
                          ? 'bg-amber-50 text-amber-700 border border-amber-200'
                          : 'bg-rose-50 text-rose-700 border border-rose-200'
                      }`}
                    >
                      {prod.stock !== undefined ? `${prod.stock} in stock` : 'Unlimited'}
                    </span>
                  </TableCell>

                  {/* AI Knowledge Tag */}
                  <TableCell>
                    {prod.aiDetails?.aliases && prod.aiDetails.aliases.length > 0 ? (
                      <span className="inline-flex items-center gap-1 text-[10px] font-semibold text-[#16A34A] bg-emerald-50 px-2.5 py-0.5 rounded-full border border-emerald-200/60">
                        <Sparkles className="w-2.5 h-2.5" />
                        {prod.aiDetails.aliases.length} Aliases
                      </span>
                    ) : (
                      <span className="text-[10px] text-slate-400">Standard</span>
                    )}
                  </TableCell>

                  {/* Status Toggle */}
                  <TableCell>
                    <div className="flex items-center gap-2">
                      <Switch
                        checked={prod.isActive}
                        onCheckedChange={() => handleToggleActive(prod.id, prod.isActive)}
                      />
                      <span className="text-[11px] font-medium text-slate-500">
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
                        className="h-8 w-8 p-0 rounded-lg border-slate-200 text-slate-700 hover:bg-slate-50"
                        title="Edit Product"
                      >
                        <Edit2 className="w-3.5 h-3.5" />
                      </Button>
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => handleDeleteProduct(prod)}
                        className="h-8 w-8 p-0 rounded-lg border-rose-200 text-rose-600 hover:bg-rose-50"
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
