import { useState } from 'react';
import { useSalon } from '../../hooks/useSalon';
import { Button } from '../../components/ui/button';
import { SearchInput } from '../../components/shared/SearchInput';
import { Switch } from '../../components/ui/switch';
import { ServiceModal } from './ServiceModal';
import { formatPKR } from '../../lib/utils';
import {
  Scissors,
  Plus,
  Clock,
  UserCheck,
  Edit2,
  Trash2,
  Sparkles,
} from 'lucide-react';
import { SalonService } from '../../types';

export function ServicesPage() {
  const { services, staff, updateService, deleteService } = useSalon();

  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [searchQuery, setSearchQuery] = useState('');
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

  const handleToggleActive = async (id: string, currentActive: boolean) => {
    await updateService({ id, updates: { isActive: !currentActive } });
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Services & Grooming Catalog
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary-hover">
              {services.length} Services Configured
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Grooming packages, haircut pricing, and barber chair allocations.
          </p>
        </div>

        <Button onClick={handleOpenAdd} className="gap-1.5 font-bold shrink-0">
          <Plus className="w-4 h-4" />
          <span>Add Service</span>
        </Button>
      </div>

      {/* Category Pills & Search */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div className="flex items-center gap-2 overflow-x-auto pb-1 sm:pb-0">
          {categories.map((cat) => (
            <button
              key={cat.id}
              onClick={() => setSelectedCategory(cat.id)}
              className={`px-3.5 py-1.5 rounded-xl text-xs font-semibold uppercase tracking-wider transition-colors border whitespace-nowrap ${
                selectedCategory === cat.id
                  ? 'bg-brand-navy text-white border-brand-navy shadow-sm'
                  : 'bg-white text-brand-muted border-brand-border hover:bg-brand-bg'
              }`}
            >
              {cat.label}
            </button>
          ))}
        </div>

        <div className="w-full sm:w-72">
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search services, packages..."
          />
        </div>
      </div>

      {/* Service Grid */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        {filteredServices.map((service) => {
          const assignedStaff = staff.filter((st) => service.staffIds.includes(st.id));

          return (
            <div
              key={service.id}
              className={`p-5 rounded-xl border bg-white shadow-subtle flex flex-col justify-between transition-all ${
                service.isActive
                  ? 'border-brand-border hover:border-brand-border-dark'
                  : 'border-dashed border-brand-border/70 opacity-70 bg-slate-50/50'
              }`}
            >
              <div className="space-y-3">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <span className="text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-brand-bg text-brand-slate border border-brand-border">
                      {service.category}
                    </span>
                    <h3 className="font-bold text-base text-brand-navy mt-1.5 leading-snug">
                      {service.name}
                    </h3>
                  </div>

                  <Switch
                    checked={service.isActive}
                    onCheckedChange={() => handleToggleActive(service.id, service.isActive)}
                  />
                </div>

                <p className="text-xs text-brand-muted leading-relaxed line-clamp-2">
                  {service.description || 'Professional grooming service crafted for King’s Barber Studio.'}
                </p>

                <div className="flex items-center gap-3 text-xs text-brand-slate pt-1 border-t border-brand-border/60">
                  <span className="flex items-center gap-1 font-mono text-brand-muted">
                    <Clock className="w-3.5 h-3.5 text-brand-primary" />
                    {service.durationMinutes} mins
                  </span>
                  <span>•</span>
                  <span className="font-bold text-sm text-brand-navy">
                    {formatPKR(service.price)}
                  </span>
                </div>

                {/* Assigned Barbers */}
                <div className="space-y-1 pt-1">
                  <span className="text-[10px] uppercase font-bold text-brand-muted flex items-center gap-1">
                    <UserCheck className="w-3 h-3 text-brand-primary" />
                    Assigned Barbers
                  </span>
                  <div className="flex flex-wrap gap-1">
                    {assignedStaff.length === 0 ? (
                      <span className="text-[11px] text-brand-muted italic">Any staff</span>
                    ) : (
                      assignedStaff.map((st) => (
                        <span
                          key={st.id}
                          className="text-[10px] font-semibold px-2 py-0.5 rounded-md bg-brand-bg text-brand-slate"
                        >
                          {st.name}
                        </span>
                      ))
                    )}
                  </div>
                </div>
              </div>

              {/* Card Footer Actions */}
              <div className="pt-4 mt-4 border-t border-brand-border/70 flex items-center justify-between">
                <span className="text-[11px] font-medium text-brand-muted">
                  {service.isActive ? 'Active for booking' : 'Inactive / Paused'}
                </span>

                <div className="flex items-center gap-1">
                  <button
                    type="button"
                    onClick={() => handleOpenEdit(service)}
                    className="p-1.5 text-brand-muted hover:text-brand-navy transition-colors rounded-md hover:bg-brand-bg"
                    title="Edit Service"
                  >
                    <Edit2 className="w-3.5 h-3.5" />
                  </button>
                  <button
                    type="button"
                    onClick={() => deleteService(service.id)}
                    className="p-1.5 text-brand-muted hover:text-status-danger transition-colors rounded-md hover:bg-brand-bg"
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
