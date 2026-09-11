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
  Sparkles,
  Plus,
  Clock,
  UserCheck,
  Edit2,
  Trash2,
} from 'lucide-react';
import { ClinicService } from '../../types';

export function ClinicServicesPage() {
  const { services, staff, createService, updateService, deleteService } = useClinic();

  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [searchQuery, setSearchQuery] = useState('');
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

  const handleDelete = async (id: string) => {
    if (confirm('Are you sure you want to remove this service from the active clinic catalog?')) {
      await deleteService(id);
    }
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
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Clinic Services
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary">
              {services.length} Total
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Configure clinical offerings, fees, standard procedure times, and doctor assignments.
          </p>
        </div>

        <Button
          size="sm"
          onClick={handleOpenAdd}
          className="gap-1.5 font-bold text-xs bg-brand-primary hover:bg-brand-primary-hover text-white shadow-sm self-start sm:self-auto"
        >
          <Plus className="w-4 h-4" />
          <span>Add Service</span>
        </Button>
      </div>

      {/* Category Pills & Search */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div className="flex items-center gap-1.5 p-1 bg-brand-bg rounded-xl border border-brand-border self-start overflow-x-auto max-w-full">
          {categories.map((cat) => (
            <button
              key={cat.id}
              onClick={() => setSelectedCategory(cat.id)}
              className={`px-3 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap transition-colors ${
                selectedCategory === cat.id
                  ? 'bg-white text-brand-navy shadow-sm'
                  : 'text-brand-muted hover:text-brand-navy'
              }`}
            >
              {cat.label}
            </button>
          ))}
        </div>

        <div className="w-full sm:w-72">
          <SearchInput
            placeholder="Search clinic services..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
          />
        </div>
      </div>

      {/* Services Grid */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        {filteredServices.map((service) => {
          const assignedDocs = staff.filter((doc) => service.staffIds.includes(doc.id));
          return (
            <div
              key={service.id}
              className={`p-5 rounded-xl border transition-all duration-150 flex flex-col justify-between ${
                service.isActive
                  ? 'bg-white border-brand-border shadow-subtle hover:border-brand-border-dark'
                  : 'bg-brand-bg/40 border-dashed border-brand-border opacity-70'
              }`}
            >
              <div className="space-y-3">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted block">
                      {service.category}
                    </span>
                    <h3 className="font-bold text-base text-brand-navy mt-0.5">
                      {service.name}
                    </h3>
                  </div>

                  <Switch
                    checked={service.isActive}
                    onCheckedChange={() => handleToggleActive(service.id, service.isActive)}
                  />
                </div>

                <p className="text-xs text-brand-muted leading-relaxed line-clamp-2">
                  {service.description}
                </p>

                <div className="flex items-center gap-4 text-xs font-semibold text-brand-slate pt-1">
                  <span className="text-sm font-bold text-brand-navy">
                    {formatPKR(service.price)}
                  </span>
                  <span>•</span>
                  <span className="flex items-center gap-1 text-brand-muted">
                    <Clock className="w-3.5 h-3.5 text-brand-primary" />
                    {service.durationMinutes} mins
                  </span>
                </div>
              </div>

              {/* Assigned Doctors Footer */}
              <div className="mt-4 pt-3 border-t border-brand-border/70 flex items-center justify-between">
                <div className="flex items-center gap-1 text-[11px] text-brand-muted truncate max-w-[200px]">
                  <UserCheck className="w-3.5 h-3.5 text-brand-primary shrink-0" />
                  <span className="truncate">
                    {assignedDocs.length > 0
                      ? assignedDocs.map((d) => d.name.replace('Dr. ', '')).join(', ')
                      : 'All Doctors'}
                  </span>
                </div>

                <div className="flex items-center gap-1">
                  <button
                    onClick={() => handleOpenEdit(service)}
                    className="p-1.5 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg transition-colors"
                    title="Edit Service"
                  >
                    <Edit2 className="w-3.5 h-3.5" />
                  </button>
                  <button
                    onClick={() => handleDelete(service.id)}
                    className="p-1.5 rounded-lg text-brand-muted hover:text-status-danger hover:bg-rose-50 transition-colors"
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
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>
              {serviceToEdit ? 'Edit Treatment' : 'Add New Treatment'}
            </DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSubmit} className="space-y-3">
            <div className="space-y-1">
              <label className="text-xs font-semibold text-brand-navy">Treatment Name</label>
              <input
                type="text"
                required
                placeholder="e.g. Ultrasonic Scaling & Polishing"
                value={formName}
                onChange={(e) => setFormName(e.target.value)}
                className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
              />
            </div>

            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <label className="text-xs font-semibold text-brand-navy">Category</label>
                <select
                  value={formCategory}
                  onChange={(e) => setFormCategory(e.target.value)}
                  className="w-full text-xs h-9 px-2 rounded-lg border border-brand-border bg-white"
                >
                  <option value="General">General Dentistry</option>
                  <option value="Preventative">Preventative Care</option>
                  <option value="Cosmetic">Cosmetic & Whitening</option>
                </select>
              </div>

              <div className="space-y-1">
                <label className="text-xs font-semibold text-brand-navy">Consultation / Fee (PKR)</label>
                <input
                  type="number"
                  required
                  value={formPrice}
                  onChange={(e) => setFormPrice(e.target.value)}
                  className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
                />
              </div>
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold text-brand-navy">Estimated Duration (Minutes)</label>
              <input
                type="number"
                required
                value={formDuration}
                onChange={(e) => setFormDuration(e.target.value)}
                className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
              />
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold text-brand-navy">Description & Preparation Notes</label>
              <textarea
                rows={2}
                placeholder="Brief summary of procedure..."
                value={formDescription}
                onChange={(e) => setFormDescription(e.target.value)}
                className="w-full text-xs p-2 rounded-lg border border-brand-border bg-white outline-none"
              />
            </div>

            <div className="flex justify-end gap-2 pt-2">
              <Button size="sm" variant="outline" type="button" onClick={() => setIsModalOpen(false)}>
                Cancel
              </Button>
              <Button size="sm" type="submit" className="font-bold">
                {serviceToEdit ? 'Save Changes' : 'Create Treatment'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
