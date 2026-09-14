import { useState } from 'react';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { ConfirmModal } from '../../components/ui/confirm-modal';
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
  onGroupAdded?: (newGroup: string) => void;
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
  const [error, setError] = useState<string | null>(null);
  const [toast, setToast] = useState<string | null>(null);

  // Confirm Modal State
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

  const showToast = (msg: string) => {
    setToast(msg);
    setTimeout(() => setToast(null), 3000);
  };

  const filteredGroups = groups.filter((g) =>
    g.toLowerCase().includes(searchQuery.toLowerCase())
  );

  const handleCreateGroup = (e: React.FormEvent) => {
    e.preventDefault();
    const trimmed = newGroupName.trim();
    if (!trimmed) return;

    if (groups.some((g) => g.toLowerCase() === trimmed.toLowerCase())) {
      setError('A group with this name already exists.');
      return;
    }

    setError(null);
    if (onGroupAdded) {
      onGroupAdded(trimmed);
    }
    showToast(`Added new Deal Group "${trimmed}"`);
    setNewGroupName('');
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
    const dealCount = deals.filter((d) => (d.group_name || 'Special Deals') === groupName).length;

    setConfirmModal({
      isOpen: true,
      title: `Delete Deal Group "${groupName}"?`,
      description: dealCount > 0
        ? `This group contains ${dealCount} deals. Deleting this group will reassign those deals to "Special Deals".`
        : `Are you sure you want to remove the deal group "${groupName}"?`,
      confirmText: 'Delete Group',
      onConfirm: async () => {
        setIsSubmitting(true);
        try {
          await onDeleteGroup(groupName, false);
          showToast(`Group "${groupName}" deleted.`);
        } catch {
          setError('Failed to delete group.');
        } finally {
          setIsSubmitting(false);
          setConfirmModal((prev) => ({ ...prev, isOpen: false }));
        }
      },
    });
  };

  return (
    <Dialog open={isOpen} onOpenChange={onClose}>
      <DialogContent className="max-w-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 p-6 rounded-2xl shadow-2xl space-y-5">
        <DialogHeader className="flex flex-row items-center justify-between pb-3 border-b border-slate-100 dark:border-slate-800">
          <div>
            <DialogTitle className="text-lg font-bold text-slate-900 dark:text-slate-100 flex items-center gap-2">
              <FolderEdit className="w-5 h-5 text-amber-500" />
              Manage Deal Groups & Categories
            </DialogTitle>
            <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
              Edit, rename, or remove deal group categories used across your restaurant combo offers.
            </p>
          </div>
        </DialogHeader>

        {/* Status Toast */}
        {toast && (
          <div className="p-3 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-xs font-semibold text-emerald-600 flex items-center justify-between animate-in fade-in">
            <span>{toast}</span>
            <X className="w-3.5 h-3.5 cursor-pointer" onClick={() => setToast(null)} />
          </div>
        )}

        {/* Error Alert */}
        {error && (
          <div className="p-3 rounded-xl bg-rose-500/10 border border-rose-500/20 text-xs font-semibold text-rose-600 flex items-center gap-2">
            <AlertCircle className="w-4 h-4 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        {/* Quick Add Group Form */}
        <form onSubmit={handleCreateGroup} className="flex items-center gap-2">
          <Input
            type="text"
            placeholder="Add new group name (e.g. Midnight Deals, Mega Saver)..."
            value={newGroupName}
            onChange={(e) => setNewGroupName(e.target.value)}
            className="flex-1 text-xs"
          />
          <Button type="submit" size="sm" className="bg-amber-500 hover:bg-amber-600 text-white font-medium text-xs gap-1 shrink-0">
            <Plus className="w-3.5 h-3.5" /> Add Group
          </Button>
        </form>

        {/* Search Bar */}
        <div className="relative">
          <Search className="w-4 h-4 text-slate-400 absolute left-3 top-2.5" />
          <Input
            type="text"
            placeholder="Search deal groups..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            className="pl-9 text-xs"
          />
        </div>

        {/* Groups List */}
        <div className="max-h-72 overflow-y-auto space-y-2 pr-1">
          {filteredGroups.length === 0 ? (
            <div className="text-center py-8 border border-dashed border-slate-200 dark:border-slate-800 rounded-xl">
              <Tag className="w-8 h-8 text-slate-300 mx-auto mb-1" />
              <p className="text-xs text-slate-500">No deal groups found.</p>
            </div>
          ) : (
            filteredGroups.map((group) => {
              const dealCount = deals.filter((d) => (d.group_name || 'Special Deals') === group).length;
              const isEditingThis = editingGroup === group;

              return (
                <div
                  key={group}
                  className="flex items-center justify-between p-3 rounded-xl border border-slate-200 dark:border-slate-800 bg-slate-50/50 dark:bg-slate-800/40 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors"
                >
                  {isEditingThis ? (
                    <div className="flex items-center gap-2 flex-1 mr-2">
                      <Input
                        type="text"
                        value={editValue}
                        onChange={(e) => setEditValue(e.target.value)}
                        className="text-xs h-8"
                        autoFocus
                      />
                      <Button
                        size="sm"
                        onClick={() => handleSaveRename(group)}
                        disabled={isSubmitting}
                        className="h-8 px-2.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold"
                      >
                        {isSubmitting ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Check className="w-3.5 h-3.5" />}
                      </Button>
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setEditingGroup(null)}
                        className="h-8 px-2 text-xs text-slate-500"
                      >
                        <X className="w-3.5 h-3.5" />
                      </Button>
                    </div>
                  ) : (
                    <div className="flex items-center gap-2.5">
                      <Tag className="w-4 h-4 text-amber-500" />
                      <div>
                        <span className="text-sm font-semibold text-slate-800 dark:text-slate-200">{group}</span>
                        <span className="ml-2 text-xs text-slate-400 font-mono">({dealCount} deals)</span>
                      </div>
                    </div>
                  )}

                  {!isEditingThis && (
                    <div className="flex items-center gap-1">
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => handleStartEdit(group)}
                        className="h-8 w-8 p-0 text-slate-500 hover:text-amber-600 hover:bg-amber-50 dark:hover:bg-amber-900/20"
                        title="Rename Group"
                      >
                        <Pencil className="w-3.5 h-3.5" />
                      </Button>
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => handleDeleteGroupClick(group)}
                        className="h-8 w-8 p-0 text-slate-500 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-900/20"
                        title="Delete Group"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </Button>
                    </div>
                  )}
                </div>
              );
            })
          )}
        </div>

        {/* Confirm Modal */}
        <ConfirmModal
          isOpen={confirmModal.isOpen}
          title={confirmModal.title}
          description={confirmModal.description}
          confirmText={confirmModal.confirmText}
          onConfirm={confirmModal.onConfirm}
          onClose={() => setConfirmModal((prev) => ({ ...prev, isOpen: false }))}
        />
      </DialogContent>
    </Dialog>
  );
}
