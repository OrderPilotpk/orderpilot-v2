import { useState } from 'react';
import { useAgency } from '../../hooks/useAgency';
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
  Briefcase,
  Plus,
  Clock,
  Edit2,
  Trash2,
} from 'lucide-react';
import { AgencyService } from '../../types';
import { toast } from 'sonner';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';

export function AgencyServicesPage() {
  const { services, createService, updateService, deleteService } = useAgency();

  const [searchQuery, setSearchQuery] = useState('');
  const [hiddenServiceIds, setHiddenServiceIds] = useState<string[]>([]);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [serviceToEdit, setServiceToEdit] = useState<AgencyService | null>(null);

  // Form State
  const [formName, setFormName] = useState('');
  const [formDescription, setFormDescription] = useState('');
  const [formStartingPrice, setFormStartingPrice] = useState('75000');
  const [formTurnaroundTime, setFormTurnaroundTime] = useState('2-3 weeks');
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
    setFormStartingPrice('75000');
    setFormTurnaroundTime('2-3 weeks');
    setFormFaqNotes('');
    setIsModalOpen(true);
  };

  const handleOpenEdit = (service: AgencyService) => {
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
          console.error('Failed to delete agency service:', err);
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
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
            Agency Services
          </h1>
          <p className="text-sm text-slate-500 mt-1">
            Manage your service offerings, turnaround expectations, and starting pricing for WhatsApp AI intake.
          </p>
        </div>

        <Button
          size="sm"
          onClick={handleOpenAdd}
          className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold gap-2 shadow-xs px-4 h-10"
        >
          <Plus className="w-4 h-4" />
          <span>Add Service</span>
        </Button>
      </div>

      {/* Search Bar */}
      <div className="flex items-center justify-between gap-4">
        <div className="w-full sm:w-80">
          <SearchInput
            placeholder="Search agency services..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
          />
        </div>
        <span className="text-xs text-slate-500 font-medium hidden sm:inline-block">
          {filteredServices.length} {filteredServices.length === 1 ? 'service' : 'services'} available
        </span>
      </div>

      {/* Services Grid / Cards */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
        {filteredServices.map((srv) => (
          <div
            key={srv.id}
            className={`p-6 rounded-2xl border transition-all ${
              srv.isActive
                ? 'bg-white border-slate-200/80 hover:border-[#16A34A]/50 shadow-[0_1px_3px_rgba(0,0,0,0.02)]'
                : 'bg-slate-50/60 border-slate-200/60 opacity-70'
            }`}
          >
            {/* Top row */}
            <div className="flex items-start justify-between gap-2 mb-3">
              <div>
                <h3 className="text-base font-bold text-slate-900">{srv.name}</h3>
                <span className="text-xs font-bold text-[#16A34A] mt-0.5 inline-block">
                  Starting from PKR {srv.startingPrice.toLocaleString()}
                </span>
              </div>
              <Switch
                checked={srv.isActive}
                onCheckedChange={() => handleToggleActive(srv.id, srv.isActive)}
                aria-label="Toggle service availability"
              />
            </div>

            {/* Description */}
            <p className="text-xs text-slate-600 leading-relaxed mb-4 min-h-[36px]">
              {srv.description}
            </p>

            {/* Turnaround & FAQ Badges */}
            <div className="pt-3.5 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500">
              <span className="flex items-center gap-1.5 font-medium text-slate-700">
                <Clock className="w-3.5 h-3.5 text-[#16A34A]" />
                {srv.turnaroundTime || 'Flexible timeline'}
              </span>

              <div className="flex items-center gap-1">
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => handleOpenEdit(srv)}
                  className="h-8 w-8 p-0 text-slate-400 hover:text-slate-900 rounded-lg hover:bg-slate-100"
                  title="Edit Service"
                >
                  <Edit2 className="w-3.5 h-3.5" />
                </Button>
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => handleDelete(srv.id)}
                  className="h-8 w-8 p-0 text-slate-400 hover:text-rose-600 rounded-lg hover:bg-rose-50"
                  title="Delete Service"
                >
                  <Trash2 className="w-3.5 h-3.5" />
                </Button>
              </div>
            </div>

            {/* FAQ note if present */}
            {srv.faqNotes && (
              <div className="mt-3.5 p-3 rounded-xl bg-slate-50 border border-slate-100 text-[11px] text-slate-600">
                <span className="font-semibold text-slate-900">Scope note: </span>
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
            <DialogTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
              <Briefcase className="w-5 h-5 text-[#16A34A]" />
              {serviceToEdit ? 'Edit Agency Service' : 'Add New Agency Service'}
            </DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSubmit} className="space-y-4 mt-3">
            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                Service Name
              </label>
              <input
                required
                value={formName}
                onChange={(e) => setFormName(e.target.value)}
                placeholder="e.g. Website Development"
                className="w-full text-xs h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>

            <div className="grid grid-cols-2 gap-3.5">
              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  Starting Price (PKR)
                </label>
                <input
                  required
                  type="number"
                  value={formStartingPrice}
                  onChange={(e) => setFormStartingPrice(e.target.value)}
                  placeholder="75000"
                  className="w-full text-xs h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                />
              </div>

              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                  Typical Turnaround
                </label>
                <input
                  value={formTurnaroundTime}
                  onChange={(e) => setFormTurnaroundTime(e.target.value)}
                  placeholder="e.g. 2-3 weeks"
                  className="w-full text-xs h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                />
              </div>
            </div>

            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                Description
              </label>
              <textarea
                required
                rows={3}
                value={formDescription}
                onChange={(e) => setFormDescription(e.target.value)}
                placeholder="Clear description of deliverables and tech stack..."
                className="w-full text-xs p-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] resize-none"
              />
            </div>

            <div>
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                FAQ / Scope Guidance
              </label>
              <input
                value={formFaqNotes}
                onChange={(e) => setFormFaqNotes(e.target.value)}
                placeholder="e.g. Includes hosting setup, SEO basics, and 3 rounds of revisions"
                className="w-full text-xs h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>

            <div className="pt-3 flex justify-end gap-2.5 border-t border-slate-100">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setIsModalOpen(false)}
                className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
              >
                Cancel
              </Button>
              <Button
                type="submit"
                size="sm"
                className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold h-10 px-4 text-xs shadow-xs"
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
