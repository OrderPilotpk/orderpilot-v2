import { useState } from 'react';
import { useClinic } from '../../hooks/useClinic';
import { useUIStore } from '../../store/ui.store';
import { Button } from '../../components/ui/button';
import { SearchInput } from '../../components/shared/SearchInput';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';
import { formatPKR } from '../../lib/utils';
import {
  CalendarDays,
  Clock,
  User,
  UserCheck,
  CheckCircle2,
  XCircle,
  Plus,
  RefreshCw,
  Sparkles,
} from 'lucide-react';
import { ClinicAppointment, ClinicAppointmentStatus } from '../../types';

export function AppointmentsPage() {
  const { appointments, updateAppointmentStatus, rescheduleAppointment, createAppointment, staff, services } = useClinic();
  const { openAppointmentDetail } = useUIStore();

  const [activeTab, setActiveTab] = useState<'today' | 'upcoming' | 'completed' | 'cancelled'>('today');
  const [searchQuery, setSearchQuery] = useState('');

  // Reschedule dialog state
  const [rescheduleTarget, setRescheduleTarget] = useState<ClinicAppointment | null>(null);
  const [newDate, setNewDate] = useState('2026-03-09');
  const [newTime, setNewTime] = useState('04:00 PM');

  // Quick New Appointment dialog state
  const [isAddModalOpen, setIsAddModalOpen] = useState(false);
  const [newPatientName, setNewPatientName] = useState('');
  const [newPatientPhone, setNewPatientPhone] = useState('');
  const [newArea, setNewArea] = useState('Qasimabad');
  const [newServiceId, setNewServiceId] = useState(services[0]?.id || 'srv_cl_1');
  const [newStaffId, setNewStaffId] = useState(staff[0]?.id || 'doc_1');
  const [newApptTime, setNewApptTime] = useState('05:00 PM');

  const filteredAppointments = appointments.filter((a) => {
    // Tab filter
    if (activeTab === 'today') {
      if (a.status === 'completed' || a.status === 'cancelled') return false;
    } else if (activeTab === 'upcoming') {
      if (a.status === 'completed' || a.status === 'cancelled') return false;
    } else if (activeTab === 'completed') {
      if (a.status !== 'completed') return false;
    } else if (activeTab === 'cancelled') {
      if (a.status !== 'cancelled') return false;
    }

    // Search filter
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      a.customerName.toLowerCase().includes(q) ||
      a.customerPhone.includes(q) ||
      a.serviceName.toLowerCase().includes(q) ||
      a.staffName.toLowerCase().includes(q) ||
      a.appointmentNumber.toLowerCase().includes(q)
    );
  });

  const handleStatusChange = async (e: React.MouseEvent, id: string, status: ClinicAppointmentStatus) => {
    e.stopPropagation();
    await updateAppointmentStatus({ id, status });
  };

  const handleOpenReschedule = (e: React.MouseEvent, apt: ClinicAppointment) => {
    e.stopPropagation();
    setRescheduleTarget(apt);
    setNewTime(apt.time);
  };

  const handleConfirmReschedule = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!rescheduleTarget) return;
    await rescheduleAppointment({
      id: rescheduleTarget.id,
      date: newDate,
      time: newTime,
    });
    setRescheduleTarget(null);
  };

  const handleCreateAppointmentSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!newPatientName.trim() || !newPatientPhone.trim()) return;

    const selectedService = services.find((s) => s.id === newServiceId) || services[0];
    const selectedDoctor = staff.find((s) => s.id === newStaffId) || staff[0];

    await createAppointment({
      customerId: `cust_${Date.now()}`,
      customerName: newPatientName,
      customerPhone: newPatientPhone,
      area: newArea,
      serviceId: selectedService.id,
      serviceName: selectedService.name,
      staffId: selectedDoctor.id,
      staffName: selectedDoctor.name,
      date: '2026-03-08',
      time: newApptTime,
      durationMinutes: selectedService.durationMinutes,
      price: selectedService.price,
      status: 'confirmed',
      notes: 'Walk-in / Phone reservation',
      source: 'manual',
    });

    setIsAddModalOpen(false);
    setNewPatientName('');
    setNewPatientPhone('');
  };

  const statusBadges: Record<ClinicAppointmentStatus, { bg: string; text: string; label: string }> = {
    pending: { bg: 'bg-blue-50 text-blue-700 border-blue-200', text: 'text-blue-700', label: 'Pending' },
    confirmed: { bg: 'bg-emerald-50 text-emerald-700 border-emerald-200', text: 'text-emerald-700', label: 'Confirmed' },
    checked_in: { bg: 'bg-purple-50 text-purple-700 border-purple-200', text: 'text-purple-700', label: 'Checked In' },
    completed: { bg: 'bg-slate-100 text-slate-700 border-slate-200', text: 'text-slate-700', label: 'Completed' },
    cancelled: { bg: 'bg-rose-50 text-rose-700 border-rose-200', text: 'text-rose-700', label: 'Cancelled' },
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Appointments
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary">
              {appointments.length} Total
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Manage consultations, check in patients, and coordinate doctor schedules.
          </p>
        </div>

        <Button
          size="sm"
          onClick={() => setIsAddModalOpen(true)}
          className="gap-1.5 font-bold text-xs bg-brand-primary hover:bg-brand-primary-hover text-white self-start sm:self-auto shadow-sm"
        >
          <Plus className="w-4 h-4" />
          <span>New Appointment</span>
        </Button>
      </div>

      {/* Filter Tabs & Search Bar */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div className="flex items-center gap-1.5 p-1 bg-brand-bg rounded-xl border border-brand-border self-start">
          <button
            onClick={() => setActiveTab('today')}
            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
              activeTab === 'today'
                ? 'bg-white text-brand-navy shadow-sm'
                : 'text-brand-muted hover:text-brand-navy'
            }`}
          >
            Today's Visits
          </button>
          <button
            onClick={() => setActiveTab('upcoming')}
            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
              activeTab === 'upcoming'
                ? 'bg-white text-brand-navy shadow-sm'
                : 'text-brand-muted hover:text-brand-navy'
            }`}
          >
            Upcoming
          </button>
          <button
            onClick={() => setActiveTab('completed')}
            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
              activeTab === 'completed'
                ? 'bg-white text-brand-navy shadow-sm'
                : 'text-brand-muted hover:text-brand-navy'
            }`}
          >
            Completed
          </button>
          <button
            onClick={() => setActiveTab('cancelled')}
            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
              activeTab === 'cancelled'
                ? 'bg-white text-brand-navy shadow-sm'
                : 'text-brand-muted hover:text-brand-navy'
            }`}
          >
            Cancelled
          </button>
        </div>

        <div className="w-full sm:w-72">
          <SearchInput
            placeholder="Search patient, phone, service, doctor..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
          />
        </div>
      </div>

      {/* Desktop Table View */}
      <div className="hidden md:block bg-white border border-brand-border rounded-xl shadow-subtle overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="bg-brand-bg/60">
              <TableHead className="w-28 text-xs font-semibold uppercase tracking-wider text-brand-muted">Time</TableHead>
              <TableHead className="text-xs font-semibold uppercase tracking-wider text-brand-muted">Patient</TableHead>
              <TableHead className="text-xs font-semibold uppercase tracking-wider text-brand-muted">Treatment / Service</TableHead>
              <TableHead className="text-xs font-semibold uppercase tracking-wider text-brand-muted">Doctor</TableHead>
              <TableHead className="text-xs font-semibold uppercase tracking-wider text-brand-muted">Fee</TableHead>
              <TableHead className="text-xs font-semibold uppercase tracking-wider text-brand-muted">Status</TableHead>
              <TableHead className="text-right text-xs font-semibold uppercase tracking-wider text-brand-muted">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredAppointments.length === 0 ? (
              <TableRow>
                <TableCell colSpan={7} className="h-32 text-center text-xs text-brand-muted">
                  No appointments found for this filter.
                </TableCell>
              </TableRow>
            ) : (
              filteredAppointments.map((apt) => {
                const badge = statusBadges[apt.status] || statusBadges.pending;
                return (
                  <TableRow
                    key={apt.id}
                    onClick={() => openAppointmentDetail(apt.id)}
                    className="cursor-pointer hover:bg-brand-bg/50 transition-colors"
                  >
                    <TableCell className="font-mono text-xs font-bold text-brand-navy">
                      <div className="flex items-center gap-1.5">
                        <Clock className="w-3.5 h-3.5 text-brand-primary" />
                        <span>{apt.time}</span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <div>
                        <span className="font-bold text-xs text-brand-navy block">
                          {apt.customerName}
                        </span>
                        <span className="text-[11px] text-brand-muted">
                          {apt.customerPhone}
                        </span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <div>
                        <span className="font-semibold text-xs text-brand-navy block">
                          {apt.serviceName}
                        </span>
                        <span className="text-[11px] text-brand-muted">
                          {apt.durationMinutes} mins
                        </span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <span className="text-xs text-brand-slate flex items-center gap-1">
                        <UserCheck className="w-3.5 h-3.5 text-brand-primary" />
                        {apt.staffName}
                      </span>
                    </TableCell>

                    <TableCell className="font-bold text-xs text-brand-navy">
                      {formatPKR(apt.price)}
                    </TableCell>

                    <TableCell>
                      <span className={`inline-flex items-center text-[10px] font-bold px-2.5 py-0.5 rounded-full border ${badge.bg}`}>
                        {badge.label}
                      </span>
                    </TableCell>

                    <TableCell className="text-right">
                      <div className="flex items-center justify-end gap-1.5" onClick={(e) => e.stopPropagation()}>
                        {apt.status === 'pending' && (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleStatusChange(e, apt.id, 'confirmed')}
                            className="text-xs h-7 px-2 font-semibold text-brand-primary hover:bg-brand-primary-light"
                          >
                            Confirm
                          </Button>
                        )}

                        {apt.status === 'confirmed' && (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleStatusChange(e, apt.id, 'checked_in')}
                            className="text-xs h-7 px-2 font-semibold text-purple-700 hover:bg-purple-50"
                          >
                            Check In
                          </Button>
                        )}

                        {apt.status === 'checked_in' && (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleStatusChange(e, apt.id, 'completed')}
                            className="text-xs h-7 px-2 font-semibold text-status-success hover:bg-status-success/10"
                          >
                            Complete
                          </Button>
                        )}

                        {apt.status !== 'completed' && apt.status !== 'cancelled' && (
                          <Button
                            size="sm"
                            variant="ghost"
                            onClick={(e) => handleOpenReschedule(e, apt)}
                            className="text-xs h-7 px-2 text-brand-muted hover:text-brand-navy"
                          >
                            Reschedule
                          </Button>
                        )}
                      </div>
                    </TableCell>
                  </TableRow>
                );
              })
            )}
          </TableBody>
        </Table>
      </div>

      {/* Mobile Card View */}
      <div className="md:hidden space-y-3">
        {filteredAppointments.length === 0 ? (
          <div className="p-8 text-center text-xs text-brand-muted bg-white border border-brand-border rounded-xl">
            No appointments found.
          </div>
        ) : (
          filteredAppointments.map((apt) => {
            const badge = statusBadges[apt.status] || statusBadges.pending;
            return (
              <div
                key={apt.id}
                onClick={() => openAppointmentDetail(apt.id)}
                className="p-4 bg-white border border-brand-border rounded-xl space-y-3 cursor-pointer"
              >
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-1.5 font-bold text-xs text-brand-navy">
                    <Clock className="w-3.5 h-3.5 text-brand-primary" />
                    <span>{apt.time}</span>
                  </div>
                  <span className={`text-[10px] font-bold px-2.5 py-0.5 rounded-full border ${badge.bg}`}>
                    {badge.label}
                  </span>
                </div>

                <div>
                  <h4 className="font-bold text-sm text-brand-navy">{apt.customerName}</h4>
                  <p className="text-xs text-brand-muted">{apt.serviceName} • {apt.staffName}</p>
                </div>

                <div className="flex items-center justify-between pt-2 border-t border-brand-border/70 text-xs">
                  <span className="font-bold text-brand-navy">{formatPKR(apt.price)}</span>
                  <span className="text-[11px] text-brand-muted font-mono">{apt.appointmentNumber}</span>
                </div>
              </div>
            );
          })
        )}
      </div>

      {/* Reschedule Modal */}
      <Dialog open={!!rescheduleTarget} onOpenChange={(open) => !open && setRescheduleTarget(null)}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>Reschedule Appointment</DialogTitle>
          </DialogHeader>

          {rescheduleTarget && (
            <form onSubmit={handleConfirmReschedule} className="space-y-4">
              <p className="text-xs text-brand-muted">
                Updating schedule for <strong className="text-brand-navy">{rescheduleTarget.customerName}</strong> ({rescheduleTarget.serviceName}).
              </p>

              <div className="space-y-1">
                <label className="text-xs font-semibold text-brand-navy">New Date</label>
                <input
                  type="date"
                  required
                  value={newDate}
                  onChange={(e) => setNewDate(e.target.value)}
                  className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
                />
              </div>

              <div className="space-y-1">
                <label className="text-xs font-semibold text-brand-navy">New Time</label>
                <input
                  type="text"
                  required
                  placeholder="e.g. 04:30 PM"
                  value={newTime}
                  onChange={(e) => setNewTime(e.target.value)}
                  className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
                />
              </div>

              <div className="flex justify-end gap-2 pt-2">
                <Button size="sm" variant="outline" type="button" onClick={() => setRescheduleTarget(null)}>
                  Cancel
                </Button>
                <Button size="sm" type="submit" className="font-bold">
                  Confirm Reschedule
                </Button>
              </div>
            </form>
          )}
        </DialogContent>
      </Dialog>

      {/* New Appointment Modal */}
      <Dialog open={isAddModalOpen} onOpenChange={setIsAddModalOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>Create New Appointment</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleCreateAppointmentSubmit} className="space-y-3">
            <div className="space-y-1">
              <label className="text-xs font-semibold text-brand-navy">Patient Name</label>
              <input
                type="text"
                required
                placeholder="e.g. Tariq Mehmood"
                value={newPatientName}
                onChange={(e) => setNewPatientName(e.target.value)}
                className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
              />
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold text-brand-navy">WhatsApp Phone</label>
              <input
                type="tel"
                required
                placeholder="e.g. +92 300 1234567"
                value={newPatientPhone}
                onChange={(e) => setNewPatientPhone(e.target.value)}
                className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
              />
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold text-brand-navy">Treatment / Service</label>
              <select
                value={newServiceId}
                onChange={(e) => setNewServiceId(e.target.value)}
                className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
              >
                {services.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name} ({formatPKR(s.price)} • {s.durationMinutes}m)
                  </option>
                ))}
              </select>
            </div>

            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <label className="text-xs font-semibold text-brand-navy">Doctor</label>
                <select
                  value={newStaffId}
                  onChange={(e) => setNewStaffId(e.target.value)}
                  className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
                >
                  {staff.map((doc) => (
                    <option key={doc.id} value={doc.id}>
                      {doc.name}
                    </option>
                  ))}
                </select>
              </div>

              <div className="space-y-1">
                <label className="text-xs font-semibold text-brand-navy">Time Slot</label>
                <input
                  type="text"
                  required
                  placeholder="e.g. 05:00 PM"
                  value={newApptTime}
                  onChange={(e) => setNewApptTime(e.target.value)}
                  className="w-full text-xs h-9 px-3 rounded-lg border border-brand-border bg-white"
                />
              </div>
            </div>

            <div className="flex justify-end gap-2 pt-2">
              <Button size="sm" variant="outline" type="button" onClick={() => setIsAddModalOpen(false)}>
                Cancel
              </Button>
              <Button size="sm" type="submit" className="font-bold">
                Book Appointment
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
