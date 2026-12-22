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
import { Pencil, Trash2, Search, X, Check, Loader2, AlertCircle } from 'lucide-react';
import { MenuCategory } from '../../types';
import { toast } from 'sonner';
import { ConfirmModal } from '../../components/ui/confirm-modal';

interface CategoryFormModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSuccess?: (newCategory: MenuCategory) => void;
}

export function CategoryFormModal({ isOpen, onClose, onSuccess }: CategoryFormModalProps) {
  const { categories, items, createCategory, updateCategory, deleteCategoryAsync, bulkDeleteCategories } = useCatalog();
  const [pendingDelete, setPendingDelete] = useState<string[] | null>(null);

  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [editingCategory, setEditingCategory] = useState<MenuCategory | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [deletingId, setDeletingId] = useState<string | null>(null);
  const [isBulkDeleting, setIsBulkDeleting] = useState(false);
  const [selectedCatIds, setSelectedCatIds] = useState<string[]>([]);
  const [hiddenCatIds, setHiddenCatIds] = useState<string[]>([]);
  const [searchQuery, setSearchQuery] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [notification, setNotification] = useState<string | null>(null);

  // Filter out system 'cat_all' and optimistically hidden categories
  const customCategories = categories.filter((c) => c.id !== 'cat_all' && !hiddenCatIds.includes(c.id));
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
    setDescription(cat.description || '');
    setError(null);
  };

  // The items in a category: dishes, and add-on items (hidden from the dish list, so a category of add-ons looked empty).
  const itemsIn = (cat: MenuCategory) =>
    items.filter((i) => i.categoryId === cat.id || (!i.categoryId && i.categoryName?.toLowerCase() === cat.name.toLowerCase()));
  const countText = (cat: MenuCategory) => {
    const inCat = itemsIn(cat);
    const addOns = inCat.filter((i) => i.is_addon).length;
    const dishes = inCat.length - addOns;
    const parts = [`${dishes} ${dishes === 1 ? 'dish' : 'dishes'}`];
    if (addOns > 0) parts.push(`${addOns} ${addOns === 1 ? 'add-on' : 'add-ons'}`);
    return parts.join(' · ');
  };

  // Asks first, then deletes at once (it used to wait ten seconds for an undo; a refresh in those seconds cancelled it). The server
  // keeps a category that still holds items, so that is said up front with the items' names instead of a delete that comes back.
  const askDelete = (ids: string[]) => {
    const blocking = categories.filter((c) => ids.includes(c.id)).flatMap((c) => itemsIn(c));
    if (blocking.length > 0) {
      const names = blocking.slice(0, 4).map((i) => `${i.name}${i.is_addon ? ' (add-on)' : ''}`).join(', ');
      const more = blocking.length > 4 ? ` and ${blocking.length - 4} more` : '';
      setError(null);
      toast.error(`Delete or move the items in it first: ${names}${more}. Add-ons are under More, Add-ons.`);
      return;
    }
    setPendingDelete(ids);
  };

  const handleDeleteClick = (id: string) => askDelete([id]);

  const handleBulkDelete = () => {
    if (selectedCatIds.length > 0) askDelete([...selectedCatIds]);
  };

  const confirmDelete = async () => {
    const ids = pendingDelete;
    if (!ids) return;
    if (ids.length === 1) setDeletingId(ids[0]);
    else setIsBulkDeleting(true);
    try {
      if (ids.length === 1) await deleteCategoryAsync(ids[0]);
      else await bulkDeleteCategories(ids);
      setHiddenCatIds((prev) => [...prev, ...ids]);
      setSelectedCatIds((prev) => prev.filter((i) => !ids.includes(i)));
      if (editingCategory && ids.includes(editingCategory.id)) resetForm();
      toast.success(ids.length === 1 ? 'Category deleted.' : `${ids.length} categories deleted.`);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || err?.message || 'The category could not be deleted. Please try again.');
    } finally {
      setDeletingId(null);
      setIsBulkDeleting(false);
      setPendingDelete(null);
    }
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
    <>
    <Dialog open={isOpen} onOpenChange={(open) => !open && handleClose()}>
      <DialogContent className="max-w-3xl gap-0 overflow-hidden p-0" data-testid="category-manager">
        <div className="border-b border-line px-5 py-4 pr-16 sm:px-6">
          <DialogTitle className="text-xl font-bold text-ink">Categories</DialogTitle>
          <p className="mt-1 text-sm text-ink-muted">Group your dishes the way your menu reads, such as Burgers, Karahi or Drinks.</p>
        </div>

        {notification && (
          <div className="flex items-center gap-2 border-b border-line bg-success-soft px-5 py-2.5 text-sm text-success sm:px-6" role="status">
            <Check className="h-4 w-4" aria-hidden="true" />
            <span>{notification}</span>
          </div>
        )}

        <div className="grid max-h-[calc(100dvh-10rem)] grid-cols-1 overflow-y-auto md:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] md:divide-x md:divide-line">
          {/* Add or edit */}
          <div className="space-y-4 border-b border-line p-5 sm:p-6 md:border-b-0">
            <div className="flex items-center justify-between gap-2">
              <h3 className="text-base font-semibold text-ink">{editingCategory ? `Edit ${editingCategory.name}` : 'New category'}</h3>
              {editingCategory && (
                <Button type="button" variant="ghost" size="sm" onClick={resetForm}>
                  <X className="h-4 w-4" aria-hidden="true" />
                  Cancel edit
                </Button>
              )}
            </div>

            <form id="category-form" onSubmit={handleSubmit} className="space-y-4">
              <div>
                <label htmlFor="category-name" className="mb-1.5 block text-sm font-medium text-ink">Name</label>
                <Input
                  id="category-name"
                  value={name}
                  onChange={(e) => {
                    setName(e.target.value);
                    if (error) setError(null);
                  }}
                  placeholder="e.g. Charcoal BBQ, Beverages, Karahi"
                  required
                  autoFocus
                  aria-invalid={Boolean(error)}
                  aria-describedby={error ? 'category-name-error' : undefined}
                  className={error ? 'border-danger' : undefined}
                />
                {error && (
                  <p id="category-name-error" className="mt-1.5 flex items-center gap-1 text-sm text-danger">
                    <AlertCircle className="h-4 w-4" aria-hidden="true" />
                    {error}
                  </p>
                )}
              </div>

              <div>
                <label htmlFor="category-description" className="mb-1.5 block text-sm font-medium text-ink">
                  Description <span className="font-normal text-ink-muted">(optional)</span>
                </label>
                <textarea
                  id="category-description"
                  rows={3}
                  value={description}
                  onChange={(e) => setDescription(e.target.value)}
                  placeholder="A short line shown under the category"
                  className="control mt-0 h-auto resize-none py-2.5"
                />
              </div>
            </form>

            <div className="flex items-center justify-end gap-2 border-t border-line pt-4">
              <Button type="button" variant="outline" onClick={handleClose} disabled={isSubmitting}>
                Close
              </Button>
              <Button type="submit" form="category-form" disabled={isSubmitting || !name.trim()}>
                {isSubmitting ? (
                  <>
                    <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                    Saving
                  </>
                ) : editingCategory ? (
                  'Save changes'
                ) : (
                  'Add category'
                )}
              </Button>
            </div>
            {!editingCategory && !name.trim() && (
              <p className="text-right text-sm text-ink-muted">Type a name to add the category.</p>
            )}
          </div>

          {/* The list */}
          <div className="flex min-h-0 flex-col p-5 sm:p-6">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
              <h3 className="text-base font-semibold text-ink">
                Your categories <span className="font-normal tabular-nums text-ink-muted">{customCategories.length}</span>
              </h3>
              {customCategories.length > 3 && (
                <div className="relative w-full sm:w-48">
                  <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
                  <input
                    type="text"
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder="Search"
                    aria-label="Search categories"
                    className="control mt-0 pl-9"
                  />
                </div>
              )}
            </div>

            {filteredCategories.length > 0 && (
              <div className="flex min-h-11 items-center justify-between gap-2 border-b border-line text-sm text-ink-muted">
                <label className="flex min-h-11 cursor-pointer items-center gap-3">
                  <input
                    type="checkbox"
                    checked={selectedCatIds.length === filteredCategories.length && filteredCategories.length > 0}
                    onChange={toggleSelectAll}
                    className="h-5 w-5 rounded border-line-strong text-accent focus:ring-accent"
                    aria-label="Select all categories"
                  />
                  <span>Select all</span>
                </label>
                {selectedCatIds.length > 0 && (
                  <Button size="sm" variant="destructive" onClick={handleBulkDelete} disabled={isBulkDeleting}>
                    {isBulkDeleting ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Trash2 className="h-4 w-4" aria-hidden="true" />}
                    Delete {selectedCatIds.length}
                  </Button>
                )}
              </div>
            )}

            {filteredCategories.length === 0 ? (
              <div className="flex flex-col items-start gap-1 py-6" data-testid="category-empty">
                <p className="text-sm font-semibold text-ink">{searchQuery ? 'No category matches your search' : 'No categories yet'}</p>
                <p className="text-sm text-ink-muted">
                  {searchQuery ? 'Check the spelling, or clear the search.' : 'Add your first category with the form. Dishes are grouped under it on your menu.'}
                </p>
              </div>
            ) : (
              <ul className="divide-y divide-line" data-testid="category-list">
                {filteredCategories.map((cat) => {
                  const isEditing = editingCategory?.id === cat.id;
                  const isDeleting = deletingId === cat.id;
                  const isChecked = selectedCatIds.includes(cat.id);
                  return (
                    <li
                      key={cat.id}
                      className={`flex items-center gap-3 py-1.5 ${isDeleting ? 'pointer-events-none opacity-40' : ''} ${isEditing ? 'bg-accent-soft' : ''}`}
                    >
                      <label className="flex h-11 w-11 shrink-0 cursor-pointer items-center justify-center">
                        <input
                          type="checkbox"
                          checked={isChecked}
                          onChange={() => toggleSelectCat(cat.id)}
                          className="h-5 w-5 rounded border-line-strong text-accent focus:ring-accent"
                          aria-label={`Select ${cat.name}`}
                        />
                      </label>
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-semibold text-ink">{cat.name}</p>
                        <p className="text-sm text-ink-muted">
                          {countText(cat)}
                        </p>
                      </div>
                      <Button type="button" size="icon" variant="ghost" onClick={() => handleEditClick(cat)} aria-label={`Edit ${cat.name}`}>
                        <Pencil className="h-4 w-4" aria-hidden="true" />
                      </Button>
                      <Button
                        type="button"
                        size="icon"
                        variant="ghost"
                        onClick={() => handleDeleteClick(cat.id)}
                        disabled={isDeleting || isBulkDeleting}
                        aria-label={`Delete ${cat.name}`}
                        className="hover:text-danger"
                      >
                        {isDeleting ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Trash2 className="h-4 w-4" aria-hidden="true" />}
                      </Button>
                    </li>
                  );
                })}
              </ul>
            )}
          </div>
        </div>
      </DialogContent>
    </Dialog>
    <ConfirmModal
      isOpen={pendingDelete !== null}
      onClose={() => setPendingDelete(null)}
      onConfirm={confirmDelete}
      title={
        pendingDelete && pendingDelete.length === 1
          ? `Delete the category "${categories.find((c) => c.id === pendingDelete[0])?.name ?? ''}"?`
          : `Delete ${pendingDelete?.length ?? 0} categories?`
      }
      description="This deletes permanently. It cannot be brought back; you would have to add it again."
      confirmText="Delete permanently"
      loadingText="Deleting..."
      isLoading={deletingId !== null || isBulkDeleting}
    />
    </>
  );
}
