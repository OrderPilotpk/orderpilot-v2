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
  FileText,
  Sparkles,
} from 'lucide-react';
import { AgencyService } from '../../types';

export function AgencyServicesPage() {
  const { services, createService, updateService, deleteService } = useAgency();

  const [searchQuery, setSearchQuery] = useState('');
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [serviceToEdit, setServiceToEdit] = useState<AgencyService | null>(null);

  // Form State
  const [formName, setFormName] = useState('');
  const [formDescription, setFormDescription] = useState('');
  const [formStartingPrice, setFormStartingPrice] = useState('75000');
  const [formTurnaroundTime, setFormTurnaroundTime] = useState('2-3 weeks');
  const [formFaqNotes, setFormFaqNotes] = useState('');

  const filteredServices = services.filter((s) => {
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

  const handleDelete = async (id: string) => {
    if (confirm('Are you sure you want to remove this service from the agency catalog?')) {
      await deleteService(id);
    }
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
          <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
            Agency Services
          </h1>
          <p className="text-xs sm:text-sm text-brand-muted mt-0.5">
            Manage your service offerings, turnaround expectations, and starting pricing for WhatsApp AI intake.
          </p>
        </div>

        <Button
          size="sm"
          onClick={handleOpenAdd}
          className="bg-brand-primary hover:bg-brand-primary-hover text-white text-xs font-bold gap-1.5 shadow-sm"
        >
          <Plus className="w-3.5 h-3.5" />
          <span>Add Service</span>
        </Button>
      </div>

      {/* Search Bar */}
      <div className="flex items-center justify-between gap-4">
        <div className="w-full sm:w-72">
          <SearchInput
            placeholder="Search agency services..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
          />
        </div>
        <span className="text-xs text-brand-muted font-medium">
          {filteredServices.length} {filteredServices.length === 1 ? 'service' : 'services'} available
        </span>
      </div>

      {/* Services Grid / Cards */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        {filteredServices.map((srv) => (
          <div
            key={srv.id}
            className={`p-5 rounded-2xl border transition-all ${
              srv.isActive
                ? 'bg-white border-brand-border hover:border-brand-primary/40 shadow-subtle'
                : 'bg-brand-bg/40 border-brand-border/60 opacity-70'
            }`}
          >
            {/* Top row */}
            <div className="flex items-start justify-between gap-2 mb-3">
              <div>
                <h3 className="text-base font-bold text-brand-navy">{srv.name}</h3>
                <span className="text-xs font-bold text-brand-primary mt-0.5 inline-block">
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
            <p className="text-xs text-brand-slate leading-relaxed mb-4 min-h-[36px]">
              {srv.description}
            </p>

            {/* Turnaround & FAQ Badges */}
            <div className="pt-3 border-t border-brand-border/60 flex items-center justify-between text-xs text-brand-muted">
              <span className="flex items-center gap-1 font-medium text-brand-navy">
                <Clock className="w-3.5 h-3.5 text-brand-primary" />
                {srv.turnaroundTime || 'Flexible timeline'}
              </span>

              <div className="flex items-center gap-1">
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => handleOpenEdit(srv)}
                  className="h-7 w-7 p-0 text-brand-muted hover:text-brand-navy"
                  title="Edit Service"
                >
                  <Edit2 className="w-3.5 h-3.5" />
                </Button>
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => handleDelete(srv.id)}
                  className="h-7 w-7 p-0 text-brand-muted hover:text-rose-600"
                  title="Delete Service"
                >
                  <Trash2 className="w-3.5 h-3.5" />
                </Button>
              </div>
            </div>

            {/* FAQ note if present */}
            {srv.faqNotes && (
              <div className="mt-3 p-2.5 rounded-lg bg-brand-bg/60 border border-brand-border/50 text-[11px] text-brand-slate">
                <span className="font-semibold text-brand-navy">Scope note: </span>
                {srv.faqNotes}
              </div>
            )}
          </div>
        ))}
      </div>

      {/* Add / Edit Dialog */}
      <Dialog open={isModalOpen} onOpenChange={setIsModalOpen}>
        <DialogContent className="max-w-md p-6">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-brand-navy flex items-center gap-2">
              <Briefcase className="w-4 h-4 text-brand-primary" />
              {serviceToEdit ? 'Edit Agency Service' : 'Add New Agency Service'}
            </DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSubmit} className="space-y-4 mt-2">
            <div>
              <label className="text-xs font-semibold text-brand-navy">Service Name</label>
              <input
                required
                value={formName}
                onChange={(e) => setFormName(e.target.value)}
                placeholder="e.g. Website Development"
                className="mt-1 w-full text-xs h-9 px-3 rounded-lg border border-brand-border focus:ring-1 focus:ring-brand-primary focus:outline-none"
              />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="text-xs font-semibold text-brand-navy">Starting Price (PKR)</label>
                <input
                  required
                  type="number"
                  value={formStartingPrice}
                  onChange={(e) => setFormStartingPrice(e.target.value)}
                  placeholder="75000"
                  className="mt-1 w-full text-xs h-9 px-3 rounded-lg border border-brand-border focus:ring-1 focus:ring-brand-primary focus:outline-none"
                />
              </div>

              <div>
                <label className="text-xs font-semibold text-brand-navy">Typical Turnaround</label>
                <input
                  value={formTurnaroundTime}
                  onChange={(e) => setFormTurnaroundTime(e.target.value)}
                  placeholder="e.g. 2-3 weeks"
                  className="mt-1 w-full text-xs h-9 px-3 rounded-lg border border-brand-border focus:ring-1 focus:ring-brand-primary focus:outline-none"
                />
              </div>
            </div>

            <div>
              <label className="text-xs font-semibold text-brand-navy">Description</label>
              <textarea
                required
                rows={3}
                value={formDescription}
                onChange={(e) => setFormDescription(e.target.value)}
                placeholder="Clear description of deliverables and tech stack..."
                className="mt-1 w-full text-xs p-3 rounded-lg border border-brand-border focus:ring-1 focus:ring-brand-primary focus:outline-none resize-none"
              />
            </div>

            <div>
              <label className="text-xs font-semibold text-brand-navy">FAQ / Scope Guidance</label>
              <input
                value={formFaqNotes}
                onChange={(e) => setFormFaqNotes(e.target.value)}
                placeholder="e.g. Includes hosting setup, SEO basics, and 3 rounds of revisions"
                className="mt-1 w-full text-xs h-9 px-3 rounded-lg border border-brand-border focus:ring-1 focus:ring-brand-primary focus:outline-none"
              />
            </div>

            <div className="pt-2 flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setIsModalOpen(false)}
                className="text-xs font-semibold"
              >
                Cancel
              </Button>
              <Button
                type="submit"
                size="sm"
                className="text-xs font-bold bg-brand-primary hover:bg-brand-primary-hover text-white"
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
