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
    confirmed: { bg: 'bg-emerald-50 text-[#16A34A] border-emerald-200/60', text: 'text-[#16A34A]', label: 'Confirmed' },
    checked_in: { bg: 'bg-purple-50 text-purple-700 border-purple-200', text: 'text-purple-700', label: 'Checked In' },
    completed: { bg: 'bg-slate-100 text-slate-700 border-slate-200', text: 'text-slate-700', label: 'Completed' },
    cancelled: { bg: 'bg-rose-50 text-rose-700 border-rose-200', text: 'text-rose-700', label: 'Cancelled' },
  };

  return (
    <div className="space-y-6 sm:space-y-8">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Appointments
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              {appointments.length} Total
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Manage consultations, check in patients, and coordinate doctor schedules.
          </p>
        </div>

        <Button
          size="sm"
          onClick={() => setIsAddModalOpen(true)}
          className="gap-1.5 font-semibold text-xs rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white self-start sm:self-auto shadow-xs"
        >
          <Plus className="w-4 h-4" />
          <span>New Appointment</span>
        </Button>
      </div>

      {/* Filter Tabs & Search Bar */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div className="flex items-center gap-1.5 p-1 bg-slate-100/90 rounded-xl border border-slate-200/80 self-start">
          <button
            onClick={() => setActiveTab('today')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
              activeTab === 'today'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            Today's Visits
          </button>
          <button
            onClick={() => setActiveTab('upcoming')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
              activeTab === 'upcoming'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            Upcoming
          </button>
          <button
            onClick={() => setActiveTab('completed')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
              activeTab === 'completed'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            Completed
          </button>
          <button
            onClick={() => setActiveTab('cancelled')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
              activeTab === 'cancelled'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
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
      <div className="hidden md:block bg-white border border-slate-200/80 rounded-2xl shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="border-b border-slate-200/80 bg-slate-50/70">
              <TableHead className="w-28 text-[11px] font-bold uppercase tracking-wider text-slate-400">Time</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Patient</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Treatment / Service</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Doctor</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Fee</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Status</TableHead>
              <TableHead className="text-right text-[11px] font-bold uppercase tracking-wider text-slate-400">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredAppointments.length === 0 ? (
              <TableRow>
                <TableCell colSpan={7} className="h-32 text-center text-xs text-slate-400">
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
                    className="cursor-pointer hover:bg-slate-50/60 transition-colors border-b border-slate-100"
                  >
                    <TableCell className="font-mono text-xs font-bold text-slate-900">
                      <div className="flex items-center gap-1.5">
                        <Clock className="w-3.5 h-3.5 text-[#16A34A]" />
                        <span>{apt.time}</span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <div>
                        <span className="font-bold text-xs text-slate-900 block">
                          {apt.customerName}
                        </span>
                        <span className="text-[11px] text-slate-400">
                          {apt.customerPhone}
                        </span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <div>
                        <span className="font-semibold text-xs text-slate-900 block">
                          {apt.serviceName}
                        </span>
                        <span className="text-[11px] text-slate-400">
                          {apt.durationMinutes} mins
                        </span>
                      </div>
                    </TableCell>

                    <TableCell>
                      <span className="text-xs text-slate-700 flex items-center gap-1">
                        <UserCheck className="w-3.5 h-3.5 text-[#16A34A]" />
                        {apt.staffName}
                      </span>
                    </TableCell>

                    <TableCell className="font-bold text-xs text-slate-900">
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
                            className="rounded-lg text-xs h-7 px-2.5 font-semibold text-[#16A34A] border-emerald-200 hover:bg-emerald-50"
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
                            className="rounded-lg text-xs h-7 px-2.5 font-semibold text-[#16A34A] border-emerald-200 hover:bg-emerald-50"
                          >
                            Complete
                          </Button>
                        )}

                        {apt.status !== 'completed' && apt.status !== 'cancelled' && (
                          <Button
                            size="sm"
                            variant="ghost"
                            onClick={(e) => handleOpenReschedule(e, apt)}
                            className="rounded-lg text-xs h-7 px-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100"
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
          <div className="p-8 text-center text-xs text-slate-400 bg-white border border-slate-200/80 rounded-2xl">
            No appointments found.
          </div>
        ) : (
          filteredAppointments.map((apt) => {
            const badge = statusBadges[apt.status] || statusBadges.pending;
            return (
              <div
                key={apt.id}
                onClick={() => openAppointmentDetail(apt.id)}
                className="p-5 bg-white border border-slate-200/80 rounded-2xl shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3 cursor-pointer"
              >
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-1.5 font-bold text-xs text-slate-900">
                    <Clock className="w-3.5 h-3.5 text-[#16A34A]" />
                    <span>{apt.time}</span>
                  </div>
                  <span className={`text-[10px] font-bold px-2.5 py-0.5 rounded-full border ${badge.bg}`}>
                    {badge.label}
                  </span>
                </div>

                <div>
                  <h4 className="font-bold text-sm text-slate-900">{apt.customerName}</h4>
                  <p className="text-xs text-slate-500">{apt.serviceName} • {apt.staffName}</p>
                </div>

                <div className="flex items-center justify-between pt-2 border-t border-slate-100 text-xs">
                  <span className="font-bold text-slate-900">{formatPKR(apt.price)}</span>
                  <span className="text-[11px] text-slate-400 font-mono">{apt.appointmentNumber}</span>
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
            <DialogTitle className="text-lg font-bold text-slate-900">Reschedule Appointment</DialogTitle>
          </DialogHeader>

          {rescheduleTarget && (
            <form onSubmit={handleConfirmReschedule} className="space-y-4 pt-2">
              <p className="text-xs text-slate-500">
                Updating schedule for <strong className="text-slate-900">{rescheduleTarget.customerName}</strong> ({rescheduleTarget.serviceName}).
              </p>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">New Date</label>
                <input
                  type="date"
                  required
                  value={newDate}
                  onChange={(e) => setNewDate(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-slate-200 bg-white outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">New Time</label>
                <input
                  type="text"
                  required
                  placeholder="e.g. 04:30 PM"
                  value={newTime}
                  onChange={(e) => setNewTime(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-slate-200 bg-white outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                />
              </div>

              <div className="flex justify-end gap-2 pt-2">
                <Button size="sm" variant="outline" type="button" onClick={() => setRescheduleTarget(null)} className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50">
                  Cancel
                </Button>
                <Button size="sm" type="submit" className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold">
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
            <DialogTitle className="text-lg font-bold text-slate-900">Create New Appointment</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleCreateAppointmentSubmit} className="space-y-3 pt-2">
            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">Patient Name</label>
              <input
                type="text"
                required
                placeholder="e.g. Tariq Mehmood"
                value={newPatientName}
                onChange={(e) => setNewPatientName(e.target.value)}
                className="w-full text-xs h-11 px-3 rounded-xl border border-slate-200 bg-white outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>

            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">WhatsApp Phone</label>
              <input
                type="tel"
                required
                placeholder="e.g. +92 300 1234567"
                value={newPatientPhone}
                onChange={(e) => setNewPatientPhone(e.target.value)}
                className="w-full text-xs h-11 px-3 rounded-xl border border-slate-200 bg-white outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>

            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">Treatment / Service</label>
              <select
                value={newServiceId}
                onChange={(e) => setNewServiceId(e.target.value)}
                className="w-full text-xs h-11 px-3 rounded-xl border border-slate-200 bg-white outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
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
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">Doctor</label>
                <select
                  value={newStaffId}
                  onChange={(e) => setNewStaffId(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-slate-200 bg-white outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                >
                  {staff.map((doc) => (
                    <option key={doc.id} value={doc.id}>
                      {doc.name}
                    </option>
                  ))}
                </select>
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">Time Slot</label>
                <input
                  type="text"
                  required
                  placeholder="e.g. 05:00 PM"
                  value={newApptTime}
                  onChange={(e) => setNewApptTime(e.target.value)}
                  className="w-full text-xs h-11 px-3 rounded-xl border border-slate-200 bg-white outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                />
              </div>
            </div>

            <div className="flex justify-end gap-2 pt-3">
              <Button size="sm" variant="outline" type="button" onClick={() => setIsAddModalOpen(false)} className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50">
                Cancel
              </Button>
              <Button size="sm" type="submit" className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold">
                Book Appointment
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
