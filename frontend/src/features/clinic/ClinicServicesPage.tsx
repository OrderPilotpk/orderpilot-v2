import { useState } from 'react';
import { useClinic } from '../../hooks/useClinic';
import { Button } from '../../components/ui/button';
import { SearchInput } from '../../components/shared/SearchInput';
import { Switch } from '../../components/ui/switch';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { formatPKR } from '../../lib/utils';
import {
  Plus,
  Clock,
  UserCheck,
  Edit2,
  Trash2,
} from 'lucide-react';
import { ClinicService } from '../../types';
import { toast } from 'sonner';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';
import { useInAppShell } from '../../components/layout/appShellContext';

export function ClinicServicesPage() {
  const inAppShell = useInAppShell();
  const { services, staff, createService, updateService, deleteService } = useClinic();

  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [hiddenServiceIds, setHiddenServiceIds] = useState<string[]>([]);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [serviceToEdit, setServiceToEdit] = useState<ClinicService | null>(null);

  // Form State
  const [formName, setFormName] = useState('');
  const [formCategory, setFormCategory] = useState('General');
  const [formPrice, setFormPrice] = useState('2000');
  const [formDuration, setFormDuration] = useState('30');
  const [formDescription, setFormDescription] = useState('');
  const [formStaffIds, setFormStaffIds] = useState<string[]>([]);

  const categories = [
    { id: 'all', label: 'All Services' },
    { id: 'General', label: 'General Services' },
    { id: 'Preventative', label: 'Preventative Care' },
    { id: 'Cosmetic', label: 'Cosmetic Care' },
  ];

  const filteredServices = services.filter((s) => {
    if (hiddenServiceIds.includes(s.id)) return false;
    if (selectedCategory !== 'all' && s.category !== selectedCategory) return false;
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      s.name.toLowerCase().includes(q) ||
      s.description.toLowerCase().includes(q) ||
      s.category.toLowerCase().includes(q)
    );
  });

  const handleOpenAdd = () => {
    setServiceToEdit(null);
    setFormName('');
    setFormCategory('General');
    setFormPrice('2000');
    setFormDuration('30');
    setFormDescription('');
    setFormStaffIds(staff.map((doc) => doc.id));
    setIsModalOpen(true);
  };

  const handleOpenEdit = (service: ClinicService) => {
    setServiceToEdit(service);
    setFormName(service.name);
    setFormCategory(service.category);
    setFormPrice(service.price.toString());
    setFormDuration(service.durationMinutes.toString());
    setFormDescription(service.description);
    setFormStaffIds(service.staffIds);
    setIsModalOpen(true);
  };

  const handleToggleActive = async (id: string, currentActive: boolean) => {
    await updateService({ id, updates: { isActive: !currentActive } });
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
    if (!formName || !formPrice) return;

    if (serviceToEdit) {
      await updateService({
        id: serviceToEdit.id,
        updates: {
          name: formName,
          category: formCategory,
          price: Number(formPrice) || 0,
          durationMinutes: Number(formDuration) || 30,
          description: formDescription,
          staffIds: formStaffIds,
        },
      });
    } else {
      await createService({
        name: formName,
        category: formCategory,
        price: Number(formPrice) || 0,
        durationMinutes: Number(formDuration) || 30,
        description: formDescription,
        staffIds: formStaffIds,
        isActive: true,
      });
    }

    setIsModalOpen(false);
  };

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6 sm:space-y-8'}>
      {/* Standalone header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <div className="flex items-center gap-2">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                Clinic Services
              </h1>
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
                {services.length} Total
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Configure clinical offerings, fees, standard procedure times, and doctor assignments.
            </p>
          </div>

          <Button
            size="sm"
            onClick={handleOpenAdd}
            className="gap-1.5 font-semibold text-xs rounded-lg bg-accent hover:bg-accent-strong text-white shadow-subtle self-start sm:self-auto"
          >
            <Plus className="w-4 h-4" />
            <span>Add Service</span>
          </Button>
        </div>
      )}

      {/* Category Pills, Search & Inline Action */}
      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
        <div className="flex items-center gap-2 overflow-x-auto pb-1 lg:pb-0 max-w-full">
          {categories.map((cat) => (
            <button
              key={cat.id}
              onClick={() => setSelectedCategory(cat.id)}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold uppercase tracking-wider whitespace-nowrap transition-all border ${
                selectedCategory === cat.id
                  ? 'bg-slate-900 text-white border-slate-900 shadow-subtle'
                  : 'bg-paper text-ink-muted border-line hover:bg-counter hover:text-ink'
              }`}
            >
              {cat.label}
            </button>
          ))}
        </div>

        <div className="flex flex-wrap items-center gap-2.5 lg:shrink-0">
          <div className="w-full sm:w-64">
            <SearchInput
              placeholder="Search clinic services..."
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
            />
          </div>
          {inAppShell && (
            <Button
              size="sm"
              onClick={handleOpenAdd}
              className="gap-1.5 font-semibold text-xs rounded-lg bg-accent hover:bg-accent-strong text-white shadow-subtle shrink-0"
            >
              <Plus className="w-4 h-4" />
              <span>Add Service</span>
            </Button>
          )}
        </div>
      </div>

      {/* Services Grid */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        {filteredServices.map((service) => {
          const assignedDocs = staff.filter((doc) => service.staffIds.includes(doc.id));
          return (
            <div
              key={service.id}
              className={`p-6 rounded-2xl border transition-all flex flex-col justify-between ${
                service.isActive
                  ? 'bg-paper border-line shadow-[0_1px_3px_rgba(0,0,0,0.02)] hover:border-line-strong'
                  : 'bg-counter border-dashed border-line opacity-70'
              }`}
            >
              <div className="space-y-3">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <span className="text-[10px] font-bold uppercase tracking-wider text-ink-muted block">
                      {service.category}
                    </span>
                    <h3 className="font-bold text-base text-ink mt-1">
                      {service.name}
                    </h3>
                  </div>

                  <Switch
                    checked={service.isActive}
                    onCheckedChange={() => handleToggleActive(service.id, service.isActive)}
                  />
                </div>

                <p className="text-xs text-ink-muted leading-relaxed line-clamp-2">
                  {service.description}
                </p>

                <div className="flex items-center gap-4 text-xs font-semibold text-ink-muted pt-2 border-t border-line">
                  <span className="text-sm font-bold text-ink">
                    {formatPKR(service.price)}
                  </span>
                  <span className="text-ink-subtle">•</span>
                  <span className="flex items-center gap-1 text-ink-muted">
                    <Clock className="w-3.5 h-3.5 text-accent" />
                    {service.durationMinutes} mins
                  </span>
                </div>
              </div>

              {/* Assigned Doctors Footer */}
              <div className="mt-4 pt-3 border-t border-line flex items-center justify-between">
                <div className="flex items-center gap-1 text-[11px] text-ink-muted truncate max-w-[200px]">
                  <UserCheck className="w-3.5 h-3.5 text-accent shrink-0" />
                  <span className="truncate">
                    {assignedDocs.length > 0
                      ? assignedDocs.map((d) => d.name.replace('Dr. ', '')).join(', ')
                      : 'All Doctors'}
                  </span>
                </div>

                <div className="flex items-center gap-1">
                  <button
                    onClick={() => handleOpenEdit(service)}
                    className="p-1.5 rounded-lg text-ink-subtle hover:text-ink hover:bg-counter transition-colors"
                    title="Edit Service"
                  >
                    <Edit2 className="w-3.5 h-3.5" />
                  </button>
                  <button
                    onClick={() => handleDelete(service.id)}
                    className="p-1.5 rounded-lg text-ink-subtle hover:text-danger hover:bg-danger-soft transition-colors"
                    title="Delete Service"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </button>
                </div>
              </div>
            </div>
          );
        })}
      </div>

      {/* Add / Edit Treatment Modal */}
      <Dialog open={isModalOpen} onOpenChange={setIsModalOpen}>
        <DialogContent className="max-w-md rounded-2xl p-6 sm:p-8">
          <DialogHeader>
            <DialogTitle className="text-lg font-bold text-ink">
              {serviceToEdit ? 'Edit Treatment' : 'Add New Treatment'}
            </DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSubmit} className="space-y-4 pt-2">
            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Treatment Name</label>
              <input
                type="text"
                required
                placeholder="e.g. Ultrasonic Scaling & Polishing"
                value={formName}
                onChange={(e) => setFormName(e.target.value)}
                className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
              />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Category</label>
                <select
                  value={formCategory}
                  onChange={(e) => setFormCategory(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                >
                  <option value="General">General Dentistry</option>
                  <option value="Preventative">Preventative Care</option>
                  <option value="Cosmetic">Cosmetic & Whitening</option>
                </select>
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Consultation / Fee (PKR)</label>
                <input
                  type="number"
                  required
                  value={formPrice}
                  onChange={(e) => setFormPrice(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>
            </div>

            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Estimated Duration (Minutes)</label>
              <input
                type="number"
                required
                value={formDuration}
                onChange={(e) => setFormDuration(e.target.value)}
                className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
              />
            </div>

            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Description & Notes</label>
              <textarea
                rows={2}
                placeholder="Brief summary of procedure..."
                value={formDescription}
                onChange={(e) => setFormDescription(e.target.value)}
                className="w-full text-xs p-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
              />
            </div>

            <div className="flex justify-end gap-2 pt-2">
              <Button size="sm" variant="outline" type="button" onClick={() => setIsModalOpen(false)} className="rounded-lg border-line text-ink hover:bg-counter">
                Cancel
              </Button>
              <Button size="sm" type="submit" className="rounded-lg bg-accent hover:bg-accent-strong text-white font-semibold">
                {serviceToEdit ? 'Save Changes' : 'Create Treatment'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
