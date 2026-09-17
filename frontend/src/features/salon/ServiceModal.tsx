import { useState, useEffect } from 'react';
import { useSalon } from '../../hooks/useSalon';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Switch } from '../../components/ui/switch';
import { SalonService } from '../../types';

interface ServiceModalProps {
  isOpen: boolean;
  onClose: () => void;
  serviceToEdit?: SalonService | null;
}

export function ServiceModal({ isOpen, onClose, serviceToEdit }: ServiceModalProps) {
  const { staff, createService, updateService } = useSalon();

  const [name, setName] = useState('');
  const [category, setCategory] = useState('Haircuts');
  const [price, setPrice] = useState<number | ''>('');
  const [durationMinutes, setDurationMinutes] = useState<number | ''>('');
  const [description, setDescription] = useState('');
  const [isActive, setIsActive] = useState(true);
  const [selectedStaffIds, setSelectedStaffIds] = useState<string[]>([]);

  useEffect(() => {
    if (serviceToEdit) {
      setName(serviceToEdit.name);
      setCategory(serviceToEdit.category);
      setPrice(serviceToEdit.price);
      setDurationMinutes(serviceToEdit.durationMinutes);
      setDescription(serviceToEdit.description);
      setIsActive(serviceToEdit.isActive);
      setSelectedStaffIds(serviceToEdit.staffIds);
    } else {
      setName('');
      setCategory('Haircuts');
      setPrice('');
      setDurationMinutes('');
      setDescription('');
      setIsActive(true);
      setSelectedStaffIds(staff.map((s) => s.id));
    }
  }, [serviceToEdit, staff, isOpen]);

  const toggleStaff = (id: string) => {
    if (selectedStaffIds.includes(id)) {
      setSelectedStaffIds(selectedStaffIds.filter((s) => s !== id));
    } else {
      setSelectedStaffIds([...selectedStaffIds, id]);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const numPrice = Number(price) || 0;
    const numDuration = Number(durationMinutes) || 30;
    if (!name.trim() || numPrice <= 0) return;

    if (serviceToEdit) {
      await updateService({
        id: serviceToEdit.id,
        updates: {
          name,
          category,
          price: numPrice,
          durationMinutes: numDuration,
          description,
          isActive,
          staffIds: selectedStaffIds,
        },
      });
    } else {
      await createService({
        name,
        category,
        price: numPrice,
        durationMinutes: numDuration,
        description,
        isActive,
        staffIds: selectedStaffIds,
      });
    }

    onClose();
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-md rounded-2xl p-6 sm:p-8">
        <DialogHeader>
          <DialogTitle className="text-lg font-bold text-slate-900">
            {serviceToEdit ? 'Edit Barber Service' : 'Add New Salon Service'}
          </DialogTitle>
        </DialogHeader>

        <form onSubmit={handleSubmit} className="space-y-4 pt-2">
          <div className="space-y-1.5">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Service Name
            </label>
            <Input
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="e.g. Classic Fade & Scissor Cut"
              required
            />
          </div>

          <div className="grid grid-cols-2 gap-3">
            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                Category
              </label>
              <select
                value={category}
                onChange={(e) => setCategory(e.target.value)}
                className="w-full text-xs h-11 rounded-xl border border-slate-200 bg-white px-3 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
              >
                <option value="Haircuts">Haircuts</option>
                <option value="Beard Grooming">Beard Grooming</option>
                <option value="Packages">Packages</option>
                <option value="Spa & Treatments">Spa & Treatments</option>
                <option value="Color & Treatment">Color & Treatment</option>
              </select>
            </div>

            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                Price (PKR)
              </label>
              <Input
                type="number"
                value={price}
                onChange={(e) => setPrice(Number(e.target.value))}
                min={0}
                required
              />
            </div>
          </div>

          <div className="space-y-1.5">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Estimated Duration (Minutes)
            </label>
            <div className="grid grid-cols-4 gap-2">
              {[15, 30, 45, 60].map((mins) => (
                <button
                  key={mins}
                  type="button"
                  onClick={() => setDurationMinutes(mins)}
                  className={`p-2 rounded-xl text-xs font-semibold border transition-all ${
                    durationMinutes === mins
                      ? 'bg-[#16A34A] text-white border-[#16A34A]'
                      : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'
                  }`}
                >
                  {mins} mins
                </button>
              ))}
            </div>
          </div>

          <div className="space-y-1.5">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Description
            </label>
            <textarea
              rows={2}
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              placeholder="e.g. Precision skin fade, scissor trimming, and cooling aftershave splash."
              className="w-full text-xs p-3 rounded-xl border border-slate-200 text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
            />
          </div>

          {/* Staff Assignment */}
          <div className="space-y-1.5">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Staff Assignment
            </label>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
              {staff.map((s) => {
                const isSelected = selectedStaffIds.includes(s.id);
                return (
                  <button
                    key={s.id}
                    type="button"
                    onClick={() => toggleStaff(s.id)}
                    className={`p-2.5 rounded-xl text-left border text-xs transition-colors ${
                      isSelected
                        ? 'border-[#16A34A] bg-emerald-50 text-slate-900 font-bold'
                        : 'border-slate-200 bg-white text-slate-500 hover:bg-slate-50'
                    }`}
                  >
                    <span className="block truncate">{s.name}</span>
                    <span className="text-[10px] text-slate-400 font-normal block truncate">
                      {s.role}
                    </span>
                  </button>
                );
              })}
            </div>
          </div>

          {/* Active Switch */}
          <div className="flex items-center justify-between p-3.5 rounded-xl bg-slate-50 border border-slate-200/80">
            <div>
              <span className="text-xs font-bold text-slate-900 block">
                Active for Booking
              </span>
              <span className="text-[11px] text-slate-500">
                Available for AI WhatsApp appointments and staff booking.
              </span>
            </div>
            <Switch checked={isActive} onCheckedChange={setIsActive} />
          </div>

          <div className="pt-2 flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={onClose} className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50">
              Cancel
            </Button>
            <Button type="submit" className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold">
              {serviceToEdit ? 'Save Changes' : 'Create Service'}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
