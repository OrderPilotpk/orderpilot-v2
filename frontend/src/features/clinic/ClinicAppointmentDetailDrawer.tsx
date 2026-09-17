import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useClinic } from '../../hooks/useClinic';
import {
  Sheet,
  SheetContent,
} from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { formatPKR } from '../../lib/utils';
import {
  CalendarDays,
  Clock,
  User,
  UserCheck,
  CheckCircle2,
  MessageSquare,
  DollarSign,
  FileText,
  MapPin,
} from 'lucide-react';
import { ClinicAppointmentStatus } from '../../types';

export function ClinicAppointmentDetailDrawer() {
  const navigate = useNavigate();
  const { appointmentDetailOpen, selectedAppointmentId, closeAppointmentDetail } = useUIStore();
  const { appointments, updateAppointmentStatus, rescheduleAppointment } = useClinic();

  const [isRescheduling, setIsRescheduling] = useState(false);
  const [rescheduleDate, setRescheduleDate] = useState('');
  const [rescheduleTime, setRescheduleTime] = useState('');

  const appointment = appointments.find((a) => a.id === selectedAppointmentId);

  if (!appointment) return null;

  const handleStatusAdvance = async (nextStatus: ClinicAppointmentStatus) => {
    await updateAppointmentStatus({ id: appointment.id, status: nextStatus });
  };

  const handleRescheduleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!rescheduleDate || !rescheduleTime) return;
    await rescheduleAppointment({
      id: appointment.id,
      date: rescheduleDate,
      time: rescheduleTime,
    });
    setIsRescheduling(false);
  };

  const statusStyles: Record<ClinicAppointmentStatus, { bg: string; text: string; border: string; label: string }> = {
    pending: { bg: 'bg-blue-50', text: 'text-blue-700', border: 'border-blue-200', label: 'Pending' },
    confirmed: { bg: 'bg-emerald-50', text: 'text-[#16A34A]', border: 'border-emerald-200/60', label: 'Confirmed' },
    checked_in: { bg: 'bg-purple-50', text: 'text-purple-700', border: 'border-purple-200', label: 'Checked In' },
    completed: { bg: 'bg-slate-100', text: 'text-slate-700', border: 'border-slate-200', label: 'Completed' },
    cancelled: { bg: 'bg-rose-50', text: 'text-rose-700', border: 'border-rose-200', label: 'Cancelled' },
  };

  const currentStatus = statusStyles[appointment.status] || statusStyles.pending;

  return (
    <Sheet open={appointmentDetailOpen} onOpenChange={(open) => !open && closeAppointmentDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Header */}
        <div className="p-6 border-b border-slate-200/80 bg-slate-50/70">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2">
              <span className="font-mono text-sm font-bold text-slate-900">
                {appointment.appointmentNumber}
              </span>
              <span className="text-xs text-slate-300">•</span>
              <span className="text-xs text-slate-500 capitalize">
                Via {appointment.source}
              </span>
            </div>

            <span className={`text-xs font-bold px-3 py-1 rounded-full border ${currentStatus.bg} ${currentStatus.text} ${currentStatus.border}`}>
              {currentStatus.label}
            </span>
          </div>

          <h2 className="text-xl font-bold text-slate-900">
            {appointment.serviceName}
          </h2>
          <p className="text-xs text-slate-500 mt-1">
            {appointment.date} at {appointment.time} • {appointment.durationMinutes} mins slot
          </p>
        </div>

        {/* Body */}
        <div className="p-6 space-y-6">
          {/* Customer Profile Card */}
          <div className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-[11px] font-bold uppercase text-slate-400 tracking-wider flex items-center gap-1.5">
                <User className="w-3.5 h-3.5 text-[#16A34A]" />
                Patient Profile
              </span>
              <button
                onClick={() => {
                  closeAppointmentDetail();
                  navigate(`/inbox?phone=${appointment.customerPhone}`);
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-emerald-50 border border-emerald-200/60 text-[#16A34A] text-xs font-semibold hover:bg-emerald-100/60 transition-colors"
              >
                <MessageSquare className="w-3.5 h-3.5" />
                <span>WhatsApp Patient</span>
              </button>
            </div>

            <div>
              <h4 className="font-bold text-sm text-slate-900">
                {appointment.customerName}
              </h4>
              <p className="text-xs text-slate-500 mt-0.5">
                {appointment.customerPhone}
              </p>
            </div>

            <div className="pt-2 border-t border-slate-100 flex items-center gap-1.5 text-xs text-slate-600">
              <MapPin className="w-3.5 h-3.5 text-slate-400 shrink-0" />
              <span>{appointment.area}, Hyderabad</span>
            </div>
          </div>

          {/* Appointment Specs Card */}
          <div className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3 text-xs">
            <div className="flex items-center justify-between pb-2.5 border-b border-slate-100">
              <span className="text-slate-500 flex items-center gap-1.5">
                <UserCheck className="w-3.5 h-3.5 text-[#16A34A]" />
                Assigned Doctor:
              </span>
              <span className="font-bold text-slate-900">{appointment.staffName}</span>
            </div>

            <div className="flex items-center justify-between pb-2.5 border-b border-slate-100">
              <span className="text-slate-500 flex items-center gap-1.5">
                <Clock className="w-3.5 h-3.5 text-[#16A34A]" />
                Duration:
              </span>
              <span className="font-bold text-slate-900">{appointment.durationMinutes} Minutes</span>
            </div>

            <div className="flex items-center justify-between pb-2.5 border-b border-slate-100">
              <span className="text-slate-500 flex items-center gap-1.5">
                <DollarSign className="w-3.5 h-3.5 text-[#16A34A]" />
                Service Fee:
              </span>
              <span className="font-bold text-slate-900">{formatPKR(appointment.price)}</span>
            </div>

            <div className="flex items-center justify-between">
              <span className="text-slate-500 flex items-center gap-1.5">
                <CalendarDays className="w-3.5 h-3.5 text-[#16A34A]" />
                Date & Time:
              </span>
              <span className="font-bold text-slate-900">{appointment.date} • {appointment.time}</span>
            </div>
          </div>

          {/* Customer-provided Booking Notes */}
          {appointment.notes && (
            <div className="p-4 rounded-xl border border-slate-200/80 bg-slate-50/80 space-y-1.5">
              <span className="text-[11px] font-bold uppercase text-slate-400 tracking-wider flex items-center gap-1.5">
                <FileText className="w-3.5 h-3.5 text-[#16A34A]" />
                Patient Booking Notes
              </span>
              <p className="text-xs text-slate-700 leading-relaxed bg-white p-3 rounded-lg border border-slate-200/70">
                "{appointment.notes}"
              </p>
            </div>
          )}

          {/* Reschedule Form (Toggleable) */}
          {isRescheduling && (
            <form onSubmit={handleRescheduleSubmit} className="p-4 rounded-xl border border-emerald-200/80 bg-emerald-50/40 space-y-3">
              <span className="text-xs font-bold text-slate-900 block">
                Reschedule Appointment
              </span>
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="text-[10px] font-bold uppercase text-slate-500">New Date</label>
                  <input
                    type="date"
                    required
                    value={rescheduleDate}
                    onChange={(e) => setRescheduleDate(e.target.value)}
                    className="w-full text-xs h-9 px-2 rounded-lg border border-slate-200 bg-white"
                  />
                </div>
                <div>
                  <label className="text-[10px] font-bold uppercase text-slate-500">New Time</label>
                  <input
                    type="text"
                    required
                    placeholder="e.g. 05:00 PM"
                    value={rescheduleTime}
                    onChange={(e) => setRescheduleTime(e.target.value)}
                    className="w-full text-xs h-9 px-2 rounded-lg border border-slate-200 bg-white"
                  />
                </div>
              </div>
              <div className="flex justify-end gap-2">
                <Button size="sm" variant="ghost" onClick={() => setIsRescheduling(false)} className="text-xs h-8 rounded-lg">
                  Cancel
                </Button>
                <Button size="sm" type="submit" className="text-xs h-8 rounded-lg bg-[#16A34A] hover:bg-[#15803D] text-white font-bold">
                  Save Reschedule
                </Button>
              </div>
            </form>
          )}

          {/* Status Progression Workflow Actions */}
          <div className="space-y-2 pt-2 border-t border-slate-100">
            <span className="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">
              Appointment Actions
            </span>

            <div className="flex flex-col gap-2">
              {appointment.status === 'pending' && (
                <Button
                  onClick={() => handleStatusAdvance('confirmed')}
                  className="w-full text-xs gap-1.5 font-bold rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white h-11"
                >
                  <CheckCircle2 className="w-4 h-4" />
                  <span>Confirm Appointment</span>
                </Button>
              )}

              {appointment.status === 'confirmed' && (
                <Button
                  onClick={() => handleStatusAdvance('checked_in')}
                  className="w-full text-xs gap-1.5 font-bold rounded-xl bg-purple-600 hover:bg-purple-700 text-white h-11"
                >
                  <UserCheck className="w-4 h-4" />
                  <span>Check In Patient</span>
                </Button>
              )}

              {appointment.status === 'checked_in' && (
                <Button
                  onClick={() => handleStatusAdvance('completed')}
                  className="w-full text-xs gap-1.5 font-bold rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white h-11"
                >
                  <CheckCircle2 className="w-4 h-4" />
                  <span>Mark Completed</span>
                </Button>
              )}

              {appointment.status !== 'completed' && appointment.status !== 'cancelled' && (
                <div className="flex items-center gap-2 pt-1">
                  <Button
                    variant="outline"
                    onClick={() => setIsRescheduling(!isRescheduling)}
                    className="flex-1 text-xs h-9 rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50"
                  >
                    Reschedule
                  </Button>
                  <Button
                    variant="outline"
                    onClick={() => handleStatusAdvance('cancelled')}
                    className="text-xs text-rose-600 hover:bg-rose-50 border-rose-200 h-9 rounded-xl"
                  >
                    Cancel Appointment
                  </Button>
                </div>
              )}
            </div>
          </div>
        </div>
      </SheetContent>
    </Sheet>
  );
}
