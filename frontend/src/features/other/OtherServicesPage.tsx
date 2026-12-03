import { useState } from 'react';
import { useOther } from '../../hooks/useOther';
import { Button } from '../../components/ui/button';
import { SearchInput } from '../../components/shared/SearchInput';
import { Switch } from '../../components/ui/switch';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import {
  Wrench,
  Plus,
  Clock,
  Edit2,
  Trash2,
} from 'lucide-react';
import { AgencyService as OtherService } from '../../types';
import { toast } from 'sonner';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';
import { useInAppShell } from '../../components/layout/appShellContext';

export function OtherServicesPage() {
  const inAppShell = useInAppShell();
  const { services, createService, updateService, deleteService } = useOther();

  const [searchQuery, setSearchQuery] = useState('');
  const [hiddenServiceIds, setHiddenServiceIds] = useState<string[]>([]);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [serviceToEdit, setServiceToEdit] = useState<OtherService | null>(null);

  // Form State
  const [formName, setFormName] = useState('');
  const [formDescription, setFormDescription] = useState('');
  const [formStartingPrice, setFormStartingPrice] = useState('2500');
  const [formTurnaroundTime, setFormTurnaroundTime] = useState('Same Day');
  const [formFaqNotes, setFormFaqNotes] = useState('');

  const filteredServices = services.filter((s) => {
    if (hiddenServiceIds.includes(s.id)) return false;
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      s.name.toLowerCase().includes(q) ||
      s.description.toLowerCase().includes(q) ||
      (s.turnaroundTime && s.turnaroundTime.toLowerCase().includes(q))
    );
  });

  const handleOpenAdd = () => {
    setServiceToEdit(null);
    setFormName('');
    setFormDescription('');
    setFormStartingPrice('2500');
    setFormTurnaroundTime('Same Day');
    setFormFaqNotes('');
    setIsModalOpen(true);
  };

  const handleOpenEdit = (service: OtherService) => {
    setServiceToEdit(service);
    setFormName(service.name);
    setFormDescription(service.description);
    setFormStartingPrice(service.startingPrice.toString());
    setFormTurnaroundTime(service.turnaroundTime || '');
    setFormFaqNotes(service.faqNotes || '');
    setIsModalOpen(true);
  };

  const handleToggleActive = async (id: string, currentActive: boolean) => {
    await updateService(id, { isActive: !currentActive });
  };

  const handleDelete = (id: string) => {
    const srv = services.find((s) => s.id === id);
    const serviceName = srv?.name || 'Service';

    // 1. Optimistic removal
    setHiddenServiceIds((prev) => [...prev, id]);

    // 2. 10-second countdown undo toaster
    showDeleteUndoToast({
      itemName: serviceName,
      itemType: 'Service',
      onUndo: () => {
        setHiddenServiceIds((prev) => prev.filter((i) => i !== id));
      },
      onCommit: async () => {
        try {
          await deleteService(id);
        } catch (err) {
          console.error('Failed to delete service:', err);
          setHiddenServiceIds((prev) => prev.filter((i) => i !== id));
          toast.error(`Failed to delete "${serviceName}". Restored.`);
        }
      },
    });
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!formName || !formStartingPrice) return;

    if (serviceToEdit) {
      await updateService(serviceToEdit.id, {
        name: formName,
        description: formDescription,
        startingPrice: Number(formStartingPrice) || 0,
        turnaroundTime: formTurnaroundTime,
        faqNotes: formFaqNotes,
      });
    } else {
      await createService({
        name: formName,
        description: formDescription,
        startingPrice: Number(formStartingPrice) || 0,
        turnaroundTime: formTurnaroundTime,
        faqNotes: formFaqNotes,
        isActive: true,
      });
    }

    setIsModalOpen(false);
  };

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6'}>
      {/* Standalone header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <div>
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
              Services & Offerings
            </h1>
            <p className="text-sm text-ink-muted mt-1">
              Manage your service list, estimated turnaround, and standard diagnostic or repair rates.
            </p>
          </div>

          <Button
            size="sm"
            onClick={handleOpenAdd}
            className="rounded-lg bg-accent hover:bg-accent-strong text-white text-xs font-semibold gap-2 shadow-subtle px-4 h-10"
          >
            <Plus className="w-4 h-4" />
            <span>Add Service</span>
          </Button>
        </div>
      )}

      {/* Search Bar & Inline Action */}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3 w-full sm:w-auto">
          <div className="w-full sm:w-80">
            <SearchInput
              placeholder="Search services..."
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
            />
          </div>
          <span className="text-xs text-ink-muted font-medium hidden md:inline-block shrink-0">
            {filteredServices.length} {filteredServices.length === 1 ? 'service' : 'services'} available
          </span>
        </div>

        {inAppShell && (
          <Button
            size="sm"
            onClick={handleOpenAdd}
            className="rounded-lg bg-accent hover:bg-accent-strong text-white text-xs font-semibold gap-2 shadow-subtle px-4 h-10 shrink-0"
          >
            <Plus className="w-4 h-4" />
            <span>Add Service</span>
          </Button>
        )}
      </div>

      {/* Services Grid */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
        {filteredServices.map((srv) => (
          <div
            key={srv.id}
            className={`p-6 rounded-2xl border transition-all ${
              srv.isActive
                ? 'bg-paper border-line hover:border-accent/50 shadow-[0_1px_3px_rgba(0,0,0,0.02)]'
                : 'bg-counter border-line opacity-70'
            }`}
          >
            {/* Top row */}
            <div className="flex items-start justify-between gap-2 mb-3">
              <div>
                <h3 className="text-base font-bold text-ink">{srv.name}</h3>
                <span className="text-xs font-bold text-accent mt-0.5 inline-block">
                  From PKR {srv.startingPrice.toLocaleString()}
                </span>
              </div>
              <Switch
                checked={srv.isActive}
                onCheckedChange={() => handleToggleActive(srv.id, srv.isActive)}
                aria-label="Toggle service availability"
              />
            </div>

            {/* Description */}
            <p className="text-xs text-ink-muted leading-relaxed mb-4 min-h-[36px]">
              {srv.description}
            </p>

            {/* Turnaround & Action Buttons */}
            <div className="pt-3.5 border-t border-line flex items-center justify-between text-xs text-ink-muted">
              <span className="flex items-center gap-1.5 font-medium text-ink">
                <Clock className="w-3.5 h-3.5 text-accent" />
                {srv.turnaroundTime || 'Standard turnaround'}
              </span>

              <div className="flex items-center gap-1">
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => handleOpenEdit(srv)}
                  className="h-8 w-8 p-0 text-ink-subtle hover:text-ink rounded-lg hover:bg-counter"
                  title="Edit Service"
                >
                  <Edit2 className="w-3.5 h-3.5" />
                </Button>
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => handleDelete(srv.id)}
                  className="h-8 w-8 p-0 text-ink-subtle hover:text-danger rounded-lg hover:bg-danger-soft"
                  title="Delete Service"
                >
                  <Trash2 className="w-3.5 h-3.5" />
                </Button>
              </div>
            </div>

            {/* Scope note if present */}
            {srv.faqNotes && (
              <div className="mt-3.5 p-3 rounded-xl bg-counter border border-line text-[11px] text-ink-muted">
                <span className="font-semibold text-ink">Service Note: </span>
                {srv.faqNotes}
              </div>
            )}
          </div>
        ))}
      </div>

      {/* Add / Edit Dialog */}
      <Dialog open={isModalOpen} onOpenChange={setIsModalOpen}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-lg font-bold text-ink flex items-center gap-2">
              <Wrench className="w-5 h-5 text-accent" />
              {serviceToEdit ? 'Edit Service' : 'Add New Service'}
            </DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSubmit} className="space-y-4 mt-3">
            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                Service Name
              </label>
              <input
                required
                value={formName}
                onChange={(e) => setFormName(e.target.value)}
                placeholder="e.g. AC Repair & Servicing"
                className="w-full text-xs h-11 px-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
              />
            </div>

            <div className="grid grid-cols-2 gap-3.5">
              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                  Standard Price (PKR)
                </label>
                <input
                  required
                  type="number"
                  value={formStartingPrice}
                  onChange={(e) => setFormStartingPrice(e.target.value)}
                  placeholder="2500"
                  className="w-full text-xs h-11 px-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                  Turnaround Time
                </label>
                <input
                  value={formTurnaroundTime}
                  onChange={(e) => setFormTurnaroundTime(e.target.value)}
                  placeholder="e.g. Same Day, 2-3 Hours"
                  className="w-full text-xs h-11 px-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>
            </div>

            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                Description
              </label>
              <textarea
                required
                rows={3}
                value={formDescription}
                onChange={(e) => setFormDescription(e.target.value)}
                placeholder="Details about what the service covers..."
                className="w-full text-xs p-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent resize-none"
              />
            </div>

            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                Service Notes / Warranty
              </label>
              <input
                value={formFaqNotes}
                onChange={(e) => setFormFaqNotes(e.target.value)}
                placeholder="e.g. 1-month service check warranty included"
                className="w-full text-xs h-11 px-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
              />
            </div>

            <div className="pt-3 flex justify-end gap-2.5 border-t border-line">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setIsModalOpen(false)}
                className="rounded-lg border-line text-ink hover:bg-counter font-semibold h-10 px-4 text-xs"
              >
                Cancel
              </Button>
              <Button
                type="submit"
                size="sm"
                className="rounded-lg bg-accent hover:bg-accent-strong text-white font-semibold h-10 px-4 text-xs shadow-subtle"
              >
                {serviceToEdit ? 'Save Changes' : 'Create Service'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
