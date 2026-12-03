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
  Clock,
  UserCheck,
  Plus,
} from 'lucide-react';
import { ClinicAppointment, ClinicAppointmentStatus } from '../../types';
import { useInAppShell } from '../../components/layout/appShellContext';

export function AppointmentsPage() {
  const inAppShell = useInAppShell();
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
    confirmed: { bg: 'bg-accent-soft text-accent border-accent/30', text: 'text-accent', label: 'Confirmed' },
    checked_in: { bg: 'bg-purple-50 text-purple-700 border-purple-200', text: 'text-purple-700', label: 'Checked In' },
    completed: { bg: 'bg-counter text-ink border-line', text: 'text-ink', label: 'Completed' },
    cancelled: { bg: 'bg-danger-soft text-danger border-danger/30', text: 'text-danger', label: 'Cancelled' },
  };

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6 sm:space-y-8'}>
      {/* Standalone header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <div className="flex items-center gap-2">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                Appointments
              </h1>
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
                {appointments.length} Total
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Manage consultations, check in patients, and coordinate doctor schedules.
            </p>
          </div>

          <Button
            size="sm"
            onClick={() => setIsAddModalOpen(true)}
            className="gap-1.5 font-semibold text-xs rounded-lg bg-accent hover:bg-accent-strong text-white self-start sm:self-auto shadow-subtle"
          >
            <Plus className="w-4 h-4" />
            <span>New Appointment</span>
          </Button>
        </div>
      )}

      {/* Filter Tabs, Search Bar & Inline Action */}
      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
        <div className="flex items-center gap-1.5 p-1 bg-counter rounded-xl border border-line self-start">
          <button
            onClick={() => setActiveTab('today')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
              activeTab === 'today'
                ? 'bg-paper text-ink shadow-subtle'
                : 'text-ink-muted hover:text-ink'
            }`}
          >
            Today's Visits
          </button>
          <button
            onClick={() => setActiveTab('upcoming')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
              activeTab === 'upcoming'
                ? 'bg-paper text-ink shadow-subtle'
                : 'text-ink-muted hover:text-ink'
            }`}
          >
            Upcoming
          </button>
          <button
            onClick={() => setActiveTab('completed')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
              activeTab === 'completed'
                ? 'bg-paper text-ink shadow-subtle'
                : 'text-ink-muted hover:text-ink'
            }`}
          >
            Completed
          </button>
          <button
            onClick={() => setActiveTab('cancelled')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
              activeTab === 'cancelled'
                ? 'bg-paper text-ink shadow-subtle'
                : 'text-ink-muted hover:text-ink'
            }`}
          >
            Cancelled
          </button>
        </div>

        <div className="flex flex-wrap items-center gap-2.5 lg:shrink-0">
          <div className="w-full sm:w-64">
            <SearchInput
              placeholder="Search patient, phone, service, doctor..."
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
            />
          </div>
          {inAppShell && (
            <Button
              size="sm"
              onClick={() => setIsAddModalOpen(true)}
              className="gap-1.5 font-semibold text-xs rounded-lg bg-accent hover:bg-accent-strong text-white shadow-subtle shrink-0"
            >
              <Plus className="w-4 h-4" />
              <span>New Appointment</span>
            </Button>
          )}
        </div>
      </div>

      {/* Desktop Table View */}
      <div className="hidden md:block bg-paper border border-line rounded-2xl shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="border-b border-line bg-counter">
              <TableHead className="w-28 text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Time</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Patient</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Treatment / Service</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Doctor</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Fee</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Status</TableHead>
              <TableHead className="text-right text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredAppointments.length === 0 ? (
              <TableRow>
                <TableCell colSpan={7} className="h-32 text-center text-xs text-ink-subtle">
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
                    className="cursor-pointer hover:bg-counter transition-colors border-b border-line"
                  >
                    <TableCell className="font-mono text-xs font-bold text-ink">
                      <div className="flex items-center gap-1.5">
                        <Clock className="w-3.5 h-3.5 text-accent" />
                        <span>{apt.time}</span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <div>
                        <span className="font-bold text-xs text-ink block">
                          {apt.customerName}
                        </span>
                        <span className="text-[11px] text-ink-subtle">
                          {apt.customerPhone}
                        </span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <div>
                        <span className="font-semibold text-xs text-ink block">
                          {apt.serviceName}
                        </span>
                        <span className="text-[11px] text-ink-subtle">
                          {apt.durationMinutes} mins
                        </span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <span className="text-xs text-ink flex items-center gap-1">
                        <UserCheck className="w-3.5 h-3.5 text-accent" />
                        {apt.staffName}
                      </span>
                    </TableCell>

                    <TableCell className="font-bold text-xs text-ink">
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
                            className="rounded-lg text-xs h-7 px-2.5 font-semibold text-accent border-accent/30 hover:bg-accent-soft"
                          >
                            Confirm
                          </Button>
                        )}

                        {apt.status === 'confirmed' && (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleStatusChange(e, apt.id, 'checked_in')}
                            className="rounded-lg text-xs h-7 px-2.5 font-semibold text-purple-700 border-purple-200 hover:bg-purple-50"
                          >
                            Check In
                          </Button>
                        )}

                        {apt.status === 'checked_in' && (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleStatusChange(e, apt.id, 'completed')}
                            className="rounded-lg text-xs h-7 px-2.5 font-semibold text-accent border-accent/30 hover:bg-accent-soft"
                          >
                            Complete
                          </Button>
                        )}

                        {apt.status !== 'completed' && apt.status !== 'cancelled' && (
                          <Button
                            size="sm"
                            variant="ghost"
                            onClick={(e) => handleOpenReschedule(e, apt)}
                            className="rounded-lg text-xs h-7 px-2 text-ink-muted hover:text-ink hover:bg-counter"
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
          <div className="p-8 text-center text-xs text-ink-subtle bg-paper border border-line rounded-2xl">
            No appointments found.
          </div>
        ) : (
          filteredAppointments.map((apt) => {
            const badge = statusBadges[apt.status] || statusBadges.pending;
            return (
              <div
                key={apt.id}
                onClick={() => openAppointmentDetail(apt.id)}
                className="p-5 bg-paper border border-line rounded-2xl shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3 cursor-pointer"
              >
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-1.5 font-bold text-xs text-ink">
                    <Clock className="w-3.5 h-3.5 text-accent" />
                    <span>{apt.time}</span>
                  </div>
                  <span className={`text-[10px] font-bold px-2.5 py-0.5 rounded-full border ${badge.bg}`}>
                    {badge.label}
                  </span>
                </div>

                <div>
                  <h4 className="font-bold text-sm text-ink">{apt.customerName}</h4>
                  <p className="text-xs text-ink-muted">{apt.serviceName} • {apt.staffName}</p>
                </div>

                <div className="flex items-center justify-between pt-2 border-t border-line text-xs">
                  <span className="font-bold text-ink">{formatPKR(apt.price)}</span>
                  <span className="text-[11px] text-ink-subtle font-mono">{apt.appointmentNumber}</span>
                </div>
              </div>
            );
          })
        )}
      </div>

      {/* Reschedule Modal */}
      <Dialog open={!!rescheduleTarget} onOpenChange={(open) => !open && setRescheduleTarget(null)}>
        <DialogContent className="max-w-md rounded-2xl p-6 sm:p-8">
          <DialogHeader>
            <DialogTitle className="text-lg font-bold text-ink">Reschedule Appointment</DialogTitle>
          </DialogHeader>

          {rescheduleTarget && (
            <form onSubmit={handleConfirmReschedule} className="space-y-4 pt-2">
              <p className="text-xs text-ink-muted">
                Updating schedule for <strong className="text-ink">{rescheduleTarget.customerName}</strong> ({rescheduleTarget.serviceName}).
              </p>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">New Date</label>
                <input
                  type="date"
                  required
                  value={newDate}
                  onChange={(e) => setNewDate(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">New Time</label>
                <input
                  type="text"
                  required
                  placeholder="e.g. 04:30 PM"
                  value={newTime}
                  onChange={(e) => setNewTime(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="flex justify-end gap-2 pt-2">
                <Button size="sm" variant="outline" type="button" onClick={() => setRescheduleTarget(null)} className="rounded-lg border-line text-ink hover:bg-counter">
                  Cancel
                </Button>
                <Button size="sm" type="submit" className="rounded-lg bg-accent hover:bg-accent-strong text-white font-semibold">
                  Confirm Reschedule
                </Button>
              </div>
            </form>
          )}
        </DialogContent>
      </Dialog>

      {/* New Appointment Modal */}
      <Dialog open={isAddModalOpen} onOpenChange={setIsAddModalOpen}>
        <DialogContent className="max-w-md rounded-2xl p-6 sm:p-8">
          <DialogHeader>
            <DialogTitle className="text-lg font-bold text-ink">Create New Appointment</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleCreateAppointmentSubmit} className="space-y-3 pt-2">
            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Patient Name</label>
              <input
                type="text"
                required
                placeholder="e.g. Tariq Mehmood"
                value={newPatientName}
                onChange={(e) => setNewPatientName(e.target.value)}
                className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
              />
            </div>

            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">WhatsApp Phone</label>
              <input
                type="tel"
                required
                placeholder="e.g. +92 300 1234567"
                value={newPatientPhone}
                onChange={(e) => setNewPatientPhone(e.target.value)}
                className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
              />
            </div>

            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Treatment / Service</label>
              <select
                value={newServiceId}
                onChange={(e) => setNewServiceId(e.target.value)}
                className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
              >
                {services.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name} ({formatPKR(s.price)} • {s.durationMinutes}m)
                  </option>
                ))}
              </select>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Doctor</label>
                <select
                  value={newStaffId}
                  onChange={(e) => setNewStaffId(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                >
                  {staff.map((doc) => (
                    <option key={doc.id} value={doc.id}>
                      {doc.name}
                    </option>
                  ))}
                </select>
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">Time Slot</label>
                <input
                  type="text"
                  required
                  placeholder="e.g. 05:00 PM"
                  value={newApptTime}
                  onChange={(e) => setNewApptTime(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-line bg-paper outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>
            </div>

            <div className="flex justify-end gap-2 pt-3">
              <Button size="sm" variant="outline" type="button" onClick={() => setIsAddModalOpen(false)} className="rounded-lg border-line text-ink hover:bg-counter">
                Cancel
              </Button>
              <Button size="sm" type="submit" className="rounded-lg bg-accent hover:bg-accent-strong text-white font-semibold">
                Book Appointment
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
