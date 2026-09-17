import { useState } from 'react';
import { useCatalog } from '../../hooks/useCatalog';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { FolderPlus, Pencil, Trash2, Search, Tag, X, Check, Loader2, AlertCircle } from 'lucide-react';
import { MenuCategory } from '../../types';
import { ConfirmModal } from '../../components/ui/confirm-modal';

interface CategoryFormModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSuccess?: (newCategory: MenuCategory) => void;
}

export function CategoryFormModal({ isOpen, onClose, onSuccess }: CategoryFormModalProps) {
  const { categories, createCategory, updateCategory, deleteCategoryAsync, bulkDeleteCategories } = useCatalog();

  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [editingCategory, setEditingCategory] = useState<MenuCategory | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [deletingId, setDeletingId] = useState<string | null>(null);
  const [isBulkDeleting, setIsBulkDeleting] = useState(false);
  const [selectedCatIds, setSelectedCatIds] = useState<string[]>([]);
  const [searchQuery, setSearchQuery] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [notification, setNotification] = useState<string | null>(null);

  // Custom Confirmation Dialog State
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

  // Filter out system 'cat_all' for category management list
  const customCategories = categories.filter((c) => c.id !== 'cat_all');
  const filteredCategories = customCategories.filter((c) =>
    c.name.toLowerCase().includes(searchQuery.toLowerCase())
  );

  const resetForm = () => {
    setName('');
    setDescription('');
    setEditingCategory(null);
    setError(null);
  };

  const handleEditClick = (cat: MenuCategory) => {
    setEditingCategory(cat);
    setName(cat.name);
    setDescription('');
    setError(null);
  };

  const handleDeleteClick = (id: string, catName: string) => {
    if (deletingId || isBulkDeleting) return;
    setConfirmModal({
      isOpen: true,
      title: 'Delete Menu Category',
      description: `Are you sure you want to delete category "${catName}"? Menu items in this category will remain available.`,
      confirmText: 'Delete Category',
      onConfirm: async () => {
        setDeletingId(id);
        setNotification(`Deleting category "${catName}"...`);
        try {
          await deleteCategoryAsync(id);
          setSelectedCatIds((prev) => prev.filter((i) => i !== id));
          if (editingCategory?.id === id) {
            resetForm();
          }
          setNotification(`Category "${catName}" deleted successfully.`);
          setTimeout(() => setNotification(null), 3000);
        } catch (err) {
          console.error('Failed to delete category:', err);
          setError('Failed to delete category. Please try again.');
        } finally {
          setDeletingId(null);
          setConfirmModal((prev) => ({ ...prev, isOpen: false }));
        }
      },
    });
  };

  const handleBulkDelete = () => {
    if (selectedCatIds.length === 0 || isBulkDeleting) return;
    const count = selectedCatIds.length;
    setConfirmModal({
      isOpen: true,
      title: `Delete ${count} Categories`,
      description: `Are you sure you want to delete ${count} selected menu categories? This action cannot be undone.`,
      confirmText: `Delete ${count} Categories`,
      onConfirm: async () => {
        setIsBulkDeleting(true);
        setNotification(`Deleting ${count} categories...`);
        try {
          await bulkDeleteCategories(selectedCatIds);
          setSelectedCatIds([]);
          setNotification(`Successfully deleted ${count} categories.`);
          setTimeout(() => setNotification(null), 3000);
        } catch (err) {
          console.error('Failed bulk category delete:', err);
          setError('Failed to delete selected categories.');
        } finally {
          setIsBulkDeleting(false);
          setConfirmModal((prev) => ({ ...prev, isOpen: false }));
        }
      },
    });
  };

  const toggleSelectCat = (id: string) => {
    setSelectedCatIds((prev) =>
      prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id]
    );
  };

  const toggleSelectAll = () => {
    if (selectedCatIds.length === filteredCategories.length) {
      setSelectedCatIds([]);
    } else {
      setSelectedCatIds(filteredCategories.map((c) => c.id));
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const trimmedName = name.trim();
    if (!trimmedName) return;

    const isDuplicate = customCategories.some(
      (c) => c.name.toLowerCase() === trimmedName.toLowerCase() && c.id !== editingCategory?.id
    );

    if (isDuplicate) {
      setError('A category with this name already exists.');
      return;
    }

    setError(null);
    setIsSubmitting(true);
    try {
      if (editingCategory) {
        const updated = await updateCategory({
          id: editingCategory.id,
          updates: {
            name: trimmedName,
            description: description.trim() || undefined,
          },
        });
        resetForm();
        setNotification(`Category updated successfully.`);
        setTimeout(() => setNotification(null), 3000);
        if (onSuccess && updated) {
          onSuccess(updated);
        }
      } else {
        const created = await createCategory({
          name: trimmedName,
          description: description.trim() || undefined,
        });
        resetForm();
        setNotification(`Category created successfully.`);
        setTimeout(() => setNotification(null), 3000);
        if (onSuccess && created) {
          onSuccess(created);
        }
      }
    } catch (err: any) {
      setError(err?.message || 'A category with this name already exists.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleClose = () => {
    resetForm();
    setSelectedCatIds([]);
    setNotification(null);
    onClose();
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && handleClose()}>
      <DialogContent className="max-w-4xl p-0 overflow-hidden rounded-2xl border border-slate-200/80 shadow-2xl">
        {/* Header */}
        <div className="px-6 py-4 border-b border-slate-100 bg-slate-50/50 flex items-center justify-between">
          <div className="flex items-center gap-3">
            <div className="w-10 h-10 rounded-xl bg-emerald-50 text-[#16A34A] border border-emerald-100 flex items-center justify-center">
              <FolderPlus className="w-5 h-5" />
            </div>
            <div>
              <DialogTitle className="text-lg font-bold text-slate-900">
                Category Management
              </DialogTitle>
              <p className="text-xs text-slate-500 mt-0.5">
                Add new categories or view, edit, and bulk-delete menu categories.
              </p>
            </div>
          </div>
        </div>

        {notification && (
          <div className="bg-emerald-50 border-b border-emerald-200/60 px-6 py-2.5 text-xs font-semibold text-[#16A34A] flex items-center gap-2">
            <Check className="w-4 h-4 text-[#16A34A]" />
            <span>{notification}</span>
          </div>
        )}

        {/* Body Grid: Left = Form, Right = Category List */}
        <div className="grid grid-cols-1 md:grid-cols-12 divide-y md:divide-y-0 md:divide-x divide-slate-100 bg-white min-h-[420px]">
          {/* Left Column: Add/Edit Form */}
          <div className="md:col-span-5 p-6 flex flex-col justify-between">
            <div>
              <div className="flex items-center justify-between mb-4">
                <span className="text-[11px] font-bold uppercase tracking-wider text-slate-700">
                  {editingCategory ? 'Edit Category' : 'Add New Category'}
                </span>
                {editingCategory && (
                  <button
                    type="button"
                    onClick={resetForm}
                    className="text-xs font-medium text-[#16A34A] hover:underline flex items-center gap-1"
                  >
                    <X className="w-3.5 h-3.5" /> Cancel Edit
                  </button>
                )}
              </div>

              <form id="category-form" onSubmit={handleSubmit} className="space-y-4">
                <div className="space-y-1.5">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    Category Name <span className="text-rose-500">*</span>
                  </label>
                  <Input
                    value={name}
                    onChange={(e) => {
                      setName(e.target.value);
                      if (error) setError(null);
                    }}
                    placeholder="e.g. Charcoal BBQ, Beverages, Karahi"
                    required
                    autoFocus
                    className={`w-full text-xs h-11 px-3.5 rounded-xl border-slate-200 ${
                      error ? 'border-rose-500 focus:ring-rose-500/20' : ''
                    }`}
                  />
                  {error && (
                    <p className="text-xs font-semibold text-rose-600 flex items-center gap-1 mt-1">
                      <AlertCircle className="w-3.5 h-3.5" />
                      {error}
                    </p>
                  )}
                </div>

                <div className="space-y-1.5">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    Description (Optional)
                  </label>
                  <textarea
                    rows={3}
                    value={description}
                    onChange={(e) => setDescription(e.target.value)}
                    placeholder="Short description for this menu category..."
                    className="w-full text-xs p-3.5 rounded-xl border border-slate-200 bg-white focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none font-sans resize-none"
                  />
                </div>
              </form>
            </div>

            <div className="pt-4 mt-6 border-t border-slate-100 flex items-center justify-end gap-2.5">
              <Button
                type="button"
                variant="outline"
                onClick={handleClose}
                disabled={isSubmitting}
                className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
              >
                Cancel
              </Button>
              <Button
                type="submit"
                form="category-form"
                disabled={isSubmitting || !name.trim()}
                className="font-semibold flex items-center gap-1.5 rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white h-10 px-4 text-xs shadow-xs"
              >
                {isSubmitting ? (
                  <>
                    <Loader2 className="w-4 h-4 animate-spin" />
                    Saving...
                  </>
                ) : editingCategory ? (
                  <>
                    <Check className="w-4 h-4" /> Save Changes
                  </>
                ) : (
                  <>
                    <FolderPlus className="w-4 h-4" /> Create Category
                  </>
                )}
              </Button>
            </div>
          </div>

          {/* Right Column: Existing Categories List */}
          <div className="md:col-span-7 p-6 bg-slate-50/50 flex flex-col">
            <div className="flex items-center justify-between mb-3 gap-2 flex-wrap">
              <div>
                <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                  <Tag className="w-3.5 h-3.5 text-[#16A34A]" />
                  Created Categories ({customCategories.length})
                </h4>
              </div>

              <div className="flex items-center gap-2">
                {selectedCatIds.length > 0 && (
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={handleBulkDelete}
                    disabled={isBulkDeleting}
                    className="h-8 text-xs px-3 rounded-xl bg-rose-50 text-rose-700 border-rose-200 hover:bg-rose-100 font-semibold gap-1"
                  >
                    {isBulkDeleting ? (
                      <Loader2 className="w-3.5 h-3.5 animate-spin text-rose-600" />
                    ) : (
                      <Trash2 className="w-3.5 h-3.5 text-rose-600" />
                    )}
                    <span>Delete ({selectedCatIds.length})</span>
                  </Button>
                )}

                {/* Search filter input */}
                {customCategories.length > 3 && (
                  <div className="relative w-40">
                    <Search className="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                    <input
                      type="text"
                      value={searchQuery}
                      onChange={(e) => setSearchQuery(e.target.value)}
                      placeholder="Search..."
                      className="w-full pl-8 pr-3 py-1.5 text-xs rounded-xl border border-slate-200 bg-white focus:border-[#16A34A] outline-none"
                    />
                  </div>
                )}
              </div>
            </div>

            {filteredCategories.length > 0 && (
              <div className="flex items-center justify-between py-2 px-1 mb-2 text-xs text-slate-500 font-medium border-b border-slate-200/60">
                <label className="flex items-center gap-2 cursor-pointer">
                  <input
                    type="checkbox"
                    checked={selectedCatIds.length === filteredCategories.length && filteredCategories.length > 0}
                    onChange={toggleSelectAll}
                    className="rounded border-slate-300 text-[#16A34A] focus:ring-[#16A34A]"
                  />
                  <span>Select All</span>
                </label>
                {selectedCatIds.length > 0 && (
                  <span className="font-semibold text-slate-700">{selectedCatIds.length} selected</span>
                )}
              </div>
            )}

            {/* Categories List */}
            <div className="flex-1 overflow-y-auto max-h-[340px] pr-1 space-y-2.5">
              {filteredCategories.length === 0 ? (
                <div className="h-full min-h-[220px] flex flex-col items-center justify-center text-center p-6 border-2 border-dashed border-slate-200 rounded-2xl bg-white">
                  <div className="w-10 h-10 rounded-2xl bg-slate-100 flex items-center justify-center text-slate-400 mb-2">
                    <Tag className="w-5 h-5" />
                  </div>
                  <p className="text-xs font-semibold text-slate-900">
                    {searchQuery ? 'No matching categories' : 'No Categories Created Yet'}
                  </p>
                  <p className="text-xs text-slate-400 mt-1 max-w-[220px]">
                    {searchQuery
                      ? 'Try adjusting your search query.'
                      : 'Use the form on the left to add your first menu category.'}
                  </p>
                </div>
              ) : (
                filteredCategories.map((cat) => {
                  const isEditing = editingCategory?.id === cat.id;
                  const isDeleting = deletingId === cat.id;
                  const isChecked = selectedCatIds.includes(cat.id);

                  return (
                    <div
                      key={cat.id}
                      className={`p-3.5 rounded-2xl border transition-all duration-150 flex items-center justify-between gap-3 bg-white ${
                        isDeleting ? 'opacity-40 pointer-events-none bg-rose-50/50' : ''
                      } ${
                        isEditing
                          ? 'border-[#16A34A] shadow-xs ring-1 ring-[#16A34A]/20'
                          : 'border-slate-200/80 hover:border-slate-300 shadow-[0_1px_3px_rgba(0,0,0,0.02)]'
                      }`}
                    >
                      <div className="flex items-center gap-3 min-w-0 flex-1">
                        <input
                          type="checkbox"
                          checked={isChecked}
                          onChange={() => toggleSelectCat(cat.id)}
                          className="rounded border-slate-300 text-[#16A34A] focus:ring-[#16A34A] shrink-0"
                        />
                        <div className="min-w-0 flex-1">
                          <div className="flex items-center gap-2">
                            <span className="font-semibold text-xs text-slate-900 truncate">
                              {cat.name}
                            </span>
                            <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 shrink-0">
                              {cat.itemCount} {cat.itemCount === 1 ? 'item' : 'items'}
                            </span>
                          </div>
                        </div>
                      </div>

                      {/* Actions: Edit & Delete */}
                      <div className="flex items-center gap-1 shrink-0">
                        <button
                          type="button"
                          onClick={() => handleEditClick(cat)}
                          title="Edit category"
                          className="p-1.5 rounded-lg text-slate-400 hover:text-slate-900 hover:bg-slate-100 transition-colors"
                        >
                          <Pencil className="w-3.5 h-3.5" />
                        </button>
                        <button
                          type="button"
                          onClick={() => handleDeleteClick(cat.id, cat.name)}
                          disabled={isDeleting || isBulkDeleting}
                          title="Delete category"
                          className="p-1.5 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition-colors disabled:opacity-50"
                        >
                          {isDeleting ? (
                            <Loader2 className="w-3.5 h-3.5 animate-spin text-rose-600" />
                          ) : (
                            <Trash2 className="w-3.5 h-3.5" />
                          )}
                        </button>
                      </div>
                    </div>
                  );
                })
              )}
            </div>
          </div>
        </div>

        {/* Custom Confirmation Dialog */}
        <ConfirmModal
          isOpen={confirmModal.isOpen}
          onClose={() => setConfirmModal((prev) => ({ ...prev, isOpen: false }))}
          onConfirm={confirmModal.onConfirm}
          title={confirmModal.title}
          description={confirmModal.description}
          confirmText={confirmModal.confirmText}
          variant="danger"
          isLoading={deletingId !== null || isBulkDeleting}
        />
      </DialogContent>
    </Dialog>
  );
}
