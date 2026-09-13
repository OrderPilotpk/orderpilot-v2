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
import { FolderPlus } from 'lucide-react';
import { MenuCategory } from '../../types';

interface CategoryFormModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSuccess?: (newCategory: MenuCategory) => void;
}

export function CategoryFormModal({ isOpen, onClose, onSuccess }: CategoryFormModalProps) {
  const { createCategory } = useCatalog();
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!name.trim()) return;

    setIsSubmitting(true);
    try {
      const created = await createCategory({
        name: name.trim(),
        description: description.trim() || undefined,
      });

      setName('');
      setDescription('');
      onClose();
      if (onSuccess && created) {
        onSuccess(created);
      }
    } catch {
      // Fallback close
      onClose();
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <div className="flex items-center gap-2">
            <div className="w-8 h-8 rounded-lg bg-brand-primary/10 flex items-center justify-center text-brand-primary">
              <FolderPlus className="w-4 h-4" />
            </div>
            <div>
              <DialogTitle className="text-lg font-bold text-brand-navy">
                Add New Category
              </DialogTitle>
              <p className="text-xs text-brand-muted mt-0.5">
                Create a new category to group your menu items.
              </p>
            </div>
          </div>
        </DialogHeader>

        <form onSubmit={handleSubmit} className="space-y-4 pt-2">
          <div className="space-y-1.5">
            <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate block">
              Category Name *
            </label>
            <Input
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="e.g. Charcoal BBQ, Beverages, Karahi"
              required
              autoFocus
            />
          </div>

          <div className="space-y-1.5">
            <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate block">
              Description (Optional)
            </label>
            <textarea
              rows={2}
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              placeholder="Short description for this menu category..."
              className="w-full text-xs p-3 rounded-lg border border-brand-border focus:border-brand-primary focus:ring-2 focus:ring-brand-primary/15 outline-none font-sans"
            />
          </div>

          <div className="pt-3 border-t border-brand-border flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={onClose} disabled={isSubmitting}>
              Cancel
            </Button>
            <Button type="submit" disabled={isSubmitting || !name.trim()} className="font-bold">
              {isSubmitting ? 'Creating...' : 'Create Category'}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
