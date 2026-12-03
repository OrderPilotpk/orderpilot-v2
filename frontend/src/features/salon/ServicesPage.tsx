import { useState } from 'react';
import { useSalon } from '../../hooks/useSalon';
import { Button } from '../../components/ui/button';
import { SearchInput } from '../../components/shared/SearchInput';
import { Switch } from '../../components/ui/switch';
import { ServiceModal } from './ServiceModal';
import { formatPKR } from '../../lib/utils';
import {
  Plus,
  Clock,
  UserCheck,
  Edit2,
  Trash2,
} from 'lucide-react';
import { SalonService } from '../../types';
import { toast } from 'sonner';
import { showDeleteUndoToast } from '../../components/shared/DeleteUndoToast';
import { useInAppShell } from '../../components/layout/appShellContext';

export function ServicesPage() {
  const inAppShell = useInAppShell();
  const { services, staff, updateService, deleteService } = useSalon();

  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [hiddenServiceIds, setHiddenServiceIds] = useState<string[]>([]);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [serviceToEdit, setServiceToEdit] = useState<SalonService | null>(null);

  const categories = [
    { id: 'all', label: 'All Services' },
    { id: 'Haircuts', label: 'Haircuts' },
    { id: 'Beard Grooming', label: 'Beard Grooming' },
    { id: 'Packages', label: 'Combos & Packages' },
    { id: 'Spa & Treatments', label: 'Spa & Scalp' },
    { id: 'Color & Treatment', label: 'Color & Tint' },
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
    setIsModalOpen(true);
  };

  const handleOpenEdit = (service: SalonService) => {
    setServiceToEdit(service);
    setIsModalOpen(true);
  };

  const handleDeleteService = (service: SalonService) => {
    // 1. Optimistic removal
    setHiddenServiceIds((prev) => [...prev, service.id]);

    // 2. 10-second countdown undo toaster
    showDeleteUndoToast({
      itemName: service.name,
      itemType: 'Service',
      onUndo: () => {
        setHiddenServiceIds((prev) => prev.filter((i) => i !== service.id));
      },
      onCommit: async () => {
        try {
          await deleteService(service.id);
        } catch (err) {
          console.error('Failed to delete salon service:', err);
          setHiddenServiceIds((prev) => prev.filter((i) => i !== service.id));
          toast.error(`Failed to delete "${service.name}". Restored.`);
        }
      },
    });
  };

  const handleToggleActive = async (id: string, currentActive: boolean) => {
    await updateService({ id, updates: { isActive: !currentActive } });
  };

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6 sm:space-y-8'}>
      {/* Standalone header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <div className="flex items-center gap-2.5">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                Services & Grooming Catalog
              </h1>
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
                {services.length} Services Configured
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Grooming packages, haircut pricing, and barber chair allocations.
            </p>
          </div>

          <Button
            onClick={handleOpenAdd}
            className="rounded-lg bg-accent hover:bg-accent-strong text-white font-semibold gap-1.5 shadow-subtle shrink-0"
          >
            <Plus className="w-4 h-4" />
            <span>Add Service</span>
          </Button>
        </div>
      )}

      {/* Category Pills, Search & Inline Action */}
      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
        <div className="flex items-center gap-2 overflow-x-auto pb-1 lg:pb-0">
          {categories.map((cat) => (
            <button
              key={cat.id}
              onClick={() => setSelectedCategory(cat.id)}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold uppercase tracking-wider transition-all border whitespace-nowrap ${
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
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Search services, packages..."
            />
          </div>
          {inAppShell && (
            <Button
              onClick={handleOpenAdd}
              className="rounded-lg bg-accent hover:bg-accent-strong text-white font-semibold gap-1.5 shadow-subtle shrink-0"
            >
              <Plus className="w-4 h-4" />
              <span>Add Service</span>
            </Button>
          )}
        </div>
      </div>

      {/* Service Grid */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        {filteredServices.map((service) => {
          const assignedStaff = staff.filter((st) => service.staffIds.includes(st.id));

          return (
            <div
              key={service.id}
              className={`p-6 rounded-2xl border bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] flex flex-col justify-between transition-all ${
                service.isActive
                  ? 'border-line hover:border-line-strong'
                  : 'border-dashed border-line opacity-70 bg-counter'
              }`}
            >
              <div className="space-y-3">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <span className="text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-md bg-counter text-ink-muted border border-line">
                      {service.category}
                    </span>
                    <h3 className="font-bold text-base text-ink mt-2 leading-snug">
                      {service.name}
                    </h3>
                  </div>

                  <Switch
                    checked={service.isActive}
                    onCheckedChange={() => handleToggleActive(service.id, service.isActive)}
                  />
                </div>

                <p className="text-xs text-ink-muted leading-relaxed line-clamp-2">
                  {service.description || 'Professional grooming service crafted for King’s Barber Studio.'}
                </p>

                <div className="flex items-center gap-3 text-xs text-ink-muted pt-2 border-t border-line">
                  <span className="flex items-center gap-1 font-mono text-ink-muted">
                    <Clock className="w-3.5 h-3.5 text-accent" />
                    {service.durationMinutes} mins
                  </span>
                  <span className="text-ink-subtle">•</span>
                  <span className="font-bold text-sm text-ink">
                    {formatPKR(service.price)}
                  </span>
                </div>

                {/* Assigned Barbers */}
                <div className="space-y-1.5 pt-1">
                  <span className="text-[10px] uppercase font-bold text-ink-subtle flex items-center gap-1 tracking-wider">
                    <UserCheck className="w-3 h-3 text-accent" />
                    Assigned Barbers
                  </span>
                  <div className="flex flex-wrap gap-1">
                    {assignedStaff.length === 0 ? (
                      <span className="text-[11px] text-ink-subtle italic">Any staff</span>
                    ) : (
                      assignedStaff.map((st) => (
                        <span
                          key={st.id}
                          className="text-[10px] font-semibold px-2 py-0.5 rounded-md bg-counter text-ink"
                        >
                          {st.name}
                        </span>
                      ))
                    )}
                  </div>
                </div>
              </div>

              {/* Card Footer Actions */}
              <div className="pt-4 mt-4 border-t border-line flex items-center justify-between">
                <span className="text-[11px] font-medium text-ink-subtle">
                  {service.isActive ? 'Active for booking' : 'Inactive / Paused'}
                </span>

                <div className="flex items-center gap-1">
                  <button
                    type="button"
                    onClick={() => handleOpenEdit(service)}
                    className="p-1.5 text-ink-subtle hover:text-ink transition-colors rounded-lg hover:bg-counter"
                    title="Edit Service"
                  >
                    <Edit2 className="w-3.5 h-3.5" />
                  </button>
                  <button
                    type="button"
                    onClick={() => handleDeleteService(service)}
                    className="p-1.5 text-ink-subtle hover:text-danger transition-colors rounded-lg hover:bg-danger-soft"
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

      {/* Add / Edit Service Dialog */}
      <ServiceModal
        isOpen={isModalOpen}
        onClose={() => setIsModalOpen(false)}
        serviceToEdit={serviceToEdit}
      />
    </div>
  );
}
