import { useState } from 'react';
import { useCatalog } from '../../hooks/useCatalog';
import { MenuItemForm } from './MenuItemForm';
import { CSVImportDialog } from './CSVImportDialog';
import { MenuFlyerUploader } from './MenuFlyerUploader';
import { CategoryFormModal } from './CategoryFormModal';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import { Switch } from '../../components/ui/switch';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';
import { formatPKR } from '../../lib/utils';
import { Plus, Upload, Edit, Trash2, Sparkles, Image as ImageIcon, FileText, FolderPlus } from 'lucide-react';
import { MenuItem } from '../../types';
import { cn } from '../../lib/utils';

export function MenuPage() {
  const { items, categories, toggleAvailability, deleteItem } = useCatalog();
  const [selectedCategory, setSelectedCategory] = useState<string>('cat_all');
  const [searchQuery, setSearchQuery] = useState('');
  const [showFlyerSection, setShowFlyerSection] = useState(false);

  const [formOpen, setFormOpen] = useState(false);
  const [editingItem, setEditingItem] = useState<MenuItem | null>(null);
  const [csvOpen, setCsvOpen] = useState(false);
  const [categoryModalOpen, setCategoryModalOpen] = useState(false);

  const filteredItems = items.filter((item) => {
    if (
      selectedCategory !== 'cat_all' &&
      item.categoryId !== selectedCategory &&
      item.categoryName?.toLowerCase() !== categories.find((c) => c.id === selectedCategory)?.name?.toLowerCase()
    ) {
      return false;
    }
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      item.name.toLowerCase().includes(q) ||
      item.description.toLowerCase().includes(q) ||
      item.aiDetails?.aliases.some((a) => a.toLowerCase().includes(q))
    );
  });

  const handleEdit = (item: MenuItem) => {
    setEditingItem(item);
    setFormOpen(true);
  };

  const handleNew = () => {
    setEditingItem(null);
    setFormOpen(true);
  };

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
            Menu Catalog
          </h1>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Manage your dishes, availability toggles, pricing, and WhatsApp AI ground-truth knowledge.
          </p>
        </div>

        <div className="flex items-center gap-2.5 shrink-0 flex-wrap">
          <Button variant="outline" onClick={() => setCategoryModalOpen(true)} className="gap-2">
            <FolderPlus className="w-4 h-4 text-brand-primary" />
            <span>Add Category</span>
          </Button>

          <Button variant="outline" onClick={() => setCsvOpen(true)} className="gap-2">
            <Upload className="w-4 h-4" />
            <span>Import CSV</span>
          </Button>

          <Button
            variant="outline"
            onClick={() => setShowFlyerSection(!showFlyerSection)}
            className={cn(
              'gap-2 transition-all',
              showFlyerSection
                ? 'bg-brand-navy text-white border-brand-navy hover:bg-brand-navy/90 hover:text-white'
                : 'border-brand-border text-brand-navy hover:bg-brand-bg'
            )}
          >
            <FileText className="w-4 h-4" />
            <span>Upload Flyer</span>
          </Button>

          <Button onClick={handleNew} className="gap-1.5 font-bold">
            <Plus className="w-4 h-4" />
            <span>Add Menu Item</span>
          </Button>
        </div>
      </div>

      {/* Menu Flyer Image & Document Uploader - Conditionally visible */}
      {showFlyerSection && (
        <MenuFlyerUploader onClose={() => setShowFlyerSection(false)} />
      )}

      {/* Category Pills & Search */}
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
        {/* Category Pills */}
        <div className="flex items-center gap-2 overflow-x-auto pb-1 max-w-2xl">
          {categories.map((cat) => (
            <button
              key={cat.id}
              onClick={() => setSelectedCategory(cat.id)}
              className={cn(
                'px-3.5 py-1.5 rounded-xl text-xs font-semibold whitespace-nowrap transition-colors border',
                selectedCategory === cat.id
                  ? 'bg-brand-navy text-white border-brand-navy shadow-sm'
                  : 'bg-white text-brand-muted border-brand-border hover:border-brand-border-dark hover:text-brand-slate'
              )}
            >
              {cat.name}
            </button>
          ))}
        </div>

        {/* Search */}
        <div className="w-full md:w-72 shrink-0">
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search items or aliases..."
          />
        </div>
      </div>

      {/* Menu Items Table */}
      <div className="border border-brand-border rounded-xl bg-white shadow-subtle overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead className="w-[80px]">Item</TableHead>
              <TableHead>Details & AI Aliases</TableHead>
              <TableHead>Category</TableHead>
              <TableHead>Price (PKR)</TableHead>
              <TableHead>In Stock</TableHead>
              <TableHead className="w-[100px] text-right">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredItems.length === 0 ? (
              <TableRow>
                <TableCell colSpan={6} className="h-32 text-center text-brand-muted text-sm">
                  No menu items found in this category.
                </TableCell>
              </TableRow>
            ) : (
              filteredItems.map((item) => (
                <TableRow key={item.id} className="hover:bg-brand-bg/50 transition-colors">
                  <TableCell>
                    {item.imageUrl ? (
                      <img
                        src={item.imageUrl}
                        alt={item.name}
                        className="w-12 h-12 rounded-lg object-cover border border-brand-border"
                      />
                    ) : (
                      <div className="w-12 h-12 rounded-lg bg-brand-bg border border-brand-border flex items-center justify-center text-brand-muted">
                        <ImageIcon className="w-5 h-5" />
                      </div>
                    )}
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-2">
                      <h4 className="font-semibold text-brand-navy text-sm">
                        {item.name}
                      </h4>
                      {item.aiDetails && (
                        <span
                          className="inline-flex items-center p-0.5 text-brand-primary"
                          title="AI Ground Truth Structured"
                        >
                          <Sparkles className="w-3.5 h-3.5" />
                        </span>
                      )}
                    </div>
                    <p className="text-xs text-brand-muted line-clamp-1 mt-0.5">
                      {item.description}
                    </p>
                    {item.aiDetails?.aliases && item.aiDetails.aliases.length > 0 && (
                      <div className="flex items-center gap-1.5 mt-1.5 flex-wrap">
                        <span className="text-[10px] uppercase font-bold text-brand-muted">
                          Aliases:
                        </span>
                        {item.aiDetails.aliases.slice(0, 3).map((al, idx) => (
                          <span
                            key={idx}
                            className="px-1.5 py-0.2 rounded bg-brand-bg border border-brand-border text-[10px] text-brand-slate"
                          >
                            {al}
                          </span>
                        ))}
                      </div>
                    )}
                  </TableCell>

                  <TableCell className="text-xs font-medium text-brand-slate">
                    {item.categoryName}
                  </TableCell>

                  <TableCell className="font-bold text-sm text-brand-navy">
                    {formatPKR(item.price)}
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-2">
                      <Switch
                        checked={item.isAvailable}
                        onCheckedChange={() => toggleAvailability(item.id)}
                      />
                      <span className="text-xs text-brand-muted font-medium">
                        {item.isAvailable ? 'Available' : 'Sold Out'}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell className="text-right">
                    <div className="flex items-center justify-end gap-1">
                      <button
                        onClick={() => handleEdit(item)}
                        className="p-1.5 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg transition-colors"
                        title="Edit Item"
                      >
                        <Edit className="w-4 h-4" />
                      </button>
                      <button
                        onClick={() => deleteItem(item.id)}
                        className="p-1.5 rounded-lg text-brand-muted hover:text-status-danger hover:bg-status-danger-bg transition-colors"
                        title="Delete Item"
                      >
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </div>
                  </TableCell>
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>
      </div>

      {/* Add / Edit Dialog */}
      <MenuItemForm
        initialItem={editingItem}
        isOpen={formOpen}
        onClose={() => {
          setFormOpen(false);
          setEditingItem(null);
        }}
      />

      {/* CSV Import Wizard */}
      <CSVImportDialog isOpen={csvOpen} onClose={() => setCsvOpen(false)} />

      {/* Category Creation Modal */}
      <CategoryFormModal isOpen={categoryModalOpen} onClose={() => setCategoryModalOpen(false)} />
    </div>
  );
}
