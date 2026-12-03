import { useState } from 'react';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';
import { toast as sonnerToast } from 'sonner';
import { MenuDeal } from '../../types';
import {
  Tag,
  Pencil,
  Trash2,
  Plus,
  Search,
  Check,
  X,
  Loader2,
  AlertCircle,
  FolderEdit,
} from 'lucide-react';

interface ManageDealGroupsModalProps {
  isOpen: boolean;
  onClose: () => void;
  groups: string[];
  deals: MenuDeal[];
  onRenameGroup: (oldGroup: string, newGroup: string) => Promise<void>;
  onDeleteGroup: (groupName: string, deleteDeals: boolean) => Promise<void>;
  onGroupAdded?: (newGroup: string) => void | Promise<void>;
}

export function ManageDealGroupsModal({
  isOpen,
  onClose,
  groups,
  deals,
  onRenameGroup,
  onDeleteGroup,
  onGroupAdded,
}: ManageDealGroupsModalProps) {
  const [searchQuery, setSearchQuery] = useState('');
  const [newGroupName, setNewGroupName] = useState('');
  const [editingGroup, setEditingGroup] = useState<string | null>(null);
  const [editValue, setEditValue] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [hiddenGroups, setHiddenGroups] = useState<string[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [toast, setToast] = useState<string | null>(null);

  const showToast = (msg: string) => {
    setToast(msg);
    setTimeout(() => setToast(null), 3000);
  };

  const filteredGroups = groups.filter((g) =>
    !hiddenGroups.includes(g) && g.toLowerCase().includes(searchQuery.toLowerCase())
  );

  const handleCreateGroup = async (e: React.FormEvent) => {
    e.preventDefault();
    const trimmed = newGroupName.trim();
    if (!trimmed) return;

    if (groups.some((g) => g.toLowerCase() === trimmed.toLowerCase())) {
      setError('A group with this name already exists.');
      return;
    }

    setError(null);
    setIsSubmitting(true);
    try {
      if (onGroupAdded) {
        await onGroupAdded(trimmed);
      }
      showToast(`Added new Deal Group "${trimmed}"`);
      setNewGroupName('');
    } catch (err: any) {
      setError(err?.response?.data?.message || err?.message || 'Failed to create group');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleStartEdit = (groupName: string) => {
    setEditingGroup(groupName);
    setEditValue(groupName);
    setError(null);
  };

  const handleSaveRename = async (oldGroup: string) => {
    const trimmed = editValue.trim();
    if (!trimmed || trimmed === oldGroup) {
      setEditingGroup(null);
      return;
    }

    if (groups.some((g) => g.toLowerCase() === trimmed.toLowerCase() && g !== oldGroup)) {
      setError('A group with this name already exists.');
      return;
    }

    setIsSubmitting(true);
    setError(null);
    try {
      await onRenameGroup(oldGroup, trimmed);
      showToast(`Group "${oldGroup}" renamed to "${trimmed}"`);
      setEditingGroup(null);
    } catch {
      setError('Failed to rename group. Please try again.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeleteGroupClick = (groupName: string) => {
    // 1. Optimistic removal from UI
    setHiddenGroups((prev) => [...prev, groupName]);
    if (editingGroup === groupName) setEditingGroup(null);

    // 2. Trigger 10-second countdown undo toaster
    showDeleteUndoToast({
      itemName: groupName,
      itemType: 'Deal Group',
      onUndo: () => {
        setHiddenGroups((prev) => prev.filter((g) => g !== groupName));
      },
      onCommit: async () => {
        try {
          await onDeleteGroup(groupName, false);
        } catch (err) {
          console.error('Failed to delete group:', err);
          setHiddenGroups((prev) => prev.filter((g) => g !== groupName));
          sonnerToast.error(`Failed to delete group "${groupName}". Restored.`);
        }
      },
    });
  };

  return (
    <Dialog open={isOpen} onOpenChange={onClose}>
      <DialogContent className="max-w-2xl bg-paper border border-line p-6 sm:p-7 rounded-2xl shadow-raised space-y-5">
        <DialogHeader className="flex flex-row items-center justify-between pb-3.5 border-b border-line">
          <div>
            <DialogTitle className="text-lg font-bold text-ink flex items-center gap-2">
              <FolderEdit className="w-5 h-5 text-accent" />
              Manage Deal Groups & Categories
            </DialogTitle>
            <p className="text-xs text-ink-muted mt-1">
              Edit, rename, or remove deal group categories used across your restaurant combo offers.
            </p>
          </div>
        </DialogHeader>

        {/* Status Toast */}
        {toast && (
          <div className="p-3.5 rounded-xl bg-accent-soft border border-accent/30 text-xs font-semibold text-accent flex items-center justify-between animate-in fade-in">
            <span>{toast}</span>
            <X className="w-4 h-4 cursor-pointer" onClick={() => setToast(null)} />
          </div>
        )}

        {/* Error Alert */}
        {error && (
          <div className="p-3.5 rounded-xl bg-danger-soft border border-danger/30 text-xs font-semibold text-danger flex items-center gap-2">
            <AlertCircle className="w-4 h-4 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        {/* Quick Add Group Form */}
        <form onSubmit={handleCreateGroup} className="flex items-center gap-2.5">
          <Input
            type="text"
            placeholder="Add new group name (e.g. Midnight Deals, Mega Saver)..."
            value={newGroupName}
            onChange={(e) => setNewGroupName(e.target.value)}
            className="flex-1 text-xs h-11 px-3.5 rounded-xl border-line"
          />
          <Button type="submit" size="sm" className="bg-accent hover:bg-accent-strong text-white font-semibold text-xs gap-1.5 shrink-0 rounded-lg h-11 px-4 shadow-subtle">
            <Plus className="w-4 h-4" /> Add Group
          </Button>
        </form>

        {/* Search Bar */}
        <div className="relative">
          <Search className="w-4 h-4 text-ink-subtle absolute left-3.5 top-3.5 pointer-events-none" />
          <Input
            type="text"
            placeholder="Search deal groups..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            className="pl-9 text-xs h-10 rounded-xl border-line"
          />
        </div>

        {/* Groups List */}
        <div className="max-h-72 overflow-y-auto space-y-2.5 pr-1">
          {filteredGroups.length === 0 ? (
            <div className="text-center py-10 border border-dashed border-line rounded-2xl">
              <Tag className="w-8 h-8 text-ink-subtle mx-auto mb-1.5" />
              <p className="text-xs text-ink-subtle">No deal groups found.</p>
            </div>
          ) : (
            filteredGroups.map((group) => {
              const dealCount = deals.filter((d) => (d.group_name || 'Special Deals') === group).length;
              const isEditingThis = editingGroup === group;

              return (
                <div
                  key={group}
                  className="flex items-center justify-between p-4 rounded-2xl border border-line bg-counter hover:bg-counter transition-colors"
                >
                  {isEditingThis ? (
                    <div className="flex items-center gap-2 flex-1 mr-2">
                      <Input
                        type="text"
                        value={editValue}
                        onChange={(e) => setEditValue(e.target.value)}
                        className="text-xs h-9 rounded-xl border-line"
                        autoFocus
                      />
                      <Button
                        size="sm"
                        onClick={() => handleSaveRename(group)}
                        disabled={isSubmitting}
                        className="h-9 px-3 bg-accent hover:bg-accent-strong text-white text-xs font-semibold rounded-lg"
                      >
                        {isSubmitting ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Check className="w-3.5 h-3.5" />}
                      </Button>
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setEditingGroup(null)}
                        className="h-9 px-2.5 text-xs text-ink-muted rounded-lg"
                      >
                        <X className="w-3.5 h-3.5" />
                      </Button>
                    </div>
                  ) : (
                    <div className="flex items-center gap-3">
                      <Tag className="w-4 h-4 text-accent" />
                      <div>
                        <span className="text-sm font-bold text-ink">{group}</span>
                        <span className="ml-2 text-xs text-ink-subtle ">({dealCount} deals)</span>
                      </div>
                    </div>
                  )}

                  {!isEditingThis && (
                    <div className="flex items-center gap-1">
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => handleStartEdit(group)}
                        className="h-8 w-8 p-0 text-ink-subtle hover:text-ink hover:bg-counter rounded-lg"
                        title="Rename Group"
                      >
                        <Pencil className="w-3.5 h-3.5" />
                      </Button>
                      {group !== 'Special Deals' ? (
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={() => handleDeleteGroupClick(group)}
                          className="h-8 w-8 p-0 text-ink-subtle hover:text-danger hover:bg-danger-soft rounded-lg"
                          title="Delete Group"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                        </Button>
                      ) : (
                        <span className="text-xs text-ink-subtle font-semibold px-2 py-0.5 rounded bg-counter">
                          Default
                        </span>
                      )}
                    </div>
                  )}
                </div>
              );
            })
          )}
        </div>
      </DialogContent>
    </Dialog>
  );
}
