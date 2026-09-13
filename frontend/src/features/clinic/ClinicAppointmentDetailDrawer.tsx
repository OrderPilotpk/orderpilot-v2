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
  XCircle,
  MessageSquare,
  DollarSign,
  FileText,
  MapPin,
  Sparkles,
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

  const statusStyles: Record<ClinicAppointmentStatus, { bg: string; text: string; label: string }> = {
    pending: { bg: 'bg-blue-100', text: 'text-blue-800', label: 'Pending' },
    confirmed: { bg: 'bg-amber-100', text: 'text-amber-800', label: 'Confirmed' },
    checked_in: { bg: 'bg-purple-100', text: 'text-purple-800', label: 'Checked In' },
    completed: { bg: 'bg-status-success-bg', text: 'text-status-success-text', label: 'Completed' },
    cancelled: { bg: 'bg-rose-100', text: 'text-rose-800', label: 'Cancelled' },
  };

  const currentStatus = statusStyles[appointment.status] || statusStyles.pending;

  return (
    <Sheet open={appointmentDetailOpen} onOpenChange={(open) => !open && closeAppointmentDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Header */}
        <div className="p-6 border-b border-brand-border bg-brand-bg/40">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2">
              <span className="font-mono text-sm font-bold text-brand-navy">
                {appointment.appointmentNumber}
              </span>
              <span className="text-xs text-brand-muted">•</span>
              <span className="text-xs text-brand-muted capitalize">
                Via {appointment.source}
              </span>
            </div>

            <span className={`text-xs font-bold px-3 py-1 rounded-full ${currentStatus.bg} ${currentStatus.text}`}>
              {currentStatus.label}
            </span>
          </div>

          <h2 className="text-xl font-bold text-brand-navy">
            {appointment.serviceName}
          </h2>
          <p className="text-xs text-brand-muted mt-1">
            {appointment.date} at {appointment.time} • {appointment.durationMinutes} mins slot
          </p>
        </div>

        {/* Body */}
        <div className="p-6 space-y-6">
          {/* Customer Profile Card */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-xs font-semibold uppercase text-brand-muted tracking-wider flex items-center gap-1.5">
                <User className="w-3.5 h-3.5 text-brand-primary" />
                Patient Profile
              </span>
              <button
                onClick={() => {
                  closeAppointmentDetail();
                  navigate(`/inbox?phone=${appointment.customerPhone}`);
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-status-success-bg text-status-success-text text-xs font-semibold hover:bg-status-success/20 transition-colors"
              >
                <MessageSquare className="w-3.5 h-3.5" />
                <span>WhatsApp Patient</span>
              </button>
            </div>

            <div>
              <h4 className="font-bold text-sm text-brand-navy">
                {appointment.customerName}
              </h4>
              <p className="text-xs text-brand-muted mt-0.5">
                {appointment.customerPhone}
              </p>
            </div>

            <div className="pt-2 border-t border-brand-border/60 flex items-center gap-1.5 text-xs text-brand-slate">
              <MapPin className="w-3.5 h-3.5 text-brand-primary shrink-0" />
              <span>{appointment.area}, Hyderabad</span>
            </div>
          </div>

          {/* Appointment Specs Card */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-3 text-xs">
            <div className="flex items-center justify-between pb-2 border-b border-brand-border/60">
              <span className="text-brand-muted flex items-center gap-1.5">
                <UserCheck className="w-3.5 h-3.5 text-brand-primary" />
                Assigned Doctor:
              </span>
              <span className="font-bold text-brand-navy">{appointment.staffName}</span>
            </div>

            <div className="flex items-center justify-between pb-2 border-b border-brand-border/60">
              <span className="text-brand-muted flex items-center gap-1.5">
                <Clock className="w-3.5 h-3.5 text-brand-primary" />
                Duration:
              </span>
              <span className="font-bold text-brand-navy">{appointment.durationMinutes} Minutes</span>
            </div>

            <div className="flex items-center justify-between pb-2 border-b border-brand-border/60">
              <span className="text-brand-muted flex items-center gap-1.5">
                <DollarSign className="w-3.5 h-3.5 text-brand-primary" />
                Service Fee:
              </span>
              <span className="font-bold text-brand-navy">{formatPKR(appointment.price)}</span>
            </div>

            <div className="flex items-center justify-between">
              <span className="text-brand-muted flex items-center gap-1.5">
                <CalendarDays className="w-3.5 h-3.5 text-brand-primary" />
                Date & Time:
              </span>
              <span className="font-bold text-brand-navy">{appointment.date} • {appointment.time}</span>
            </div>
          </div>

          {/* Customer-provided Booking Notes */}
          {appointment.notes && (
            <div className="p-4 rounded-xl border border-brand-border bg-white space-y-1.5">
              <span className="text-xs font-semibold uppercase text-brand-muted tracking-wider flex items-center gap-1.5">
                <FileText className="w-3.5 h-3.5 text-brand-primary" />
                Patient Booking Notes
              </span>
              <p className="text-xs text-brand-slate leading-relaxed bg-brand-bg/50 p-2.5 rounded-lg border border-brand-border/50">
                "{appointment.notes}"
              </p>
            </div>
          )}

          {/* Reschedule Form (Toggleable) */}
          {isRescheduling && (
            <form onSubmit={handleRescheduleSubmit} className="p-4 rounded-xl border border-brand-primary/40 bg-brand-primary-light/20 space-y-3">
              <span className="text-xs font-bold text-brand-navy block">
                Reschedule Appointment
              </span>
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="text-[10px] font-bold uppercase text-brand-muted">New Date</label>
                  <input
                    type="date"
                    required
                    value={rescheduleDate}
                    onChange={(e) => setRescheduleDate(e.target.value)}
                    className="w-full text-xs h-8 px-2 rounded-lg border border-brand-border bg-white"
                  />
                </div>
                <div>
                  <label className="text-[10px] font-bold uppercase text-brand-muted">New Time</label>
                  <input
                    type="text"
                    required
                    placeholder="e.g. 05:00 PM"
                    value={rescheduleTime}
                    onChange={(e) => setRescheduleTime(e.target.value)}
                    className="w-full text-xs h-8 px-2 rounded-lg border border-brand-border bg-white"
                  />
                </div>
              </div>
              <div className="flex justify-end gap-2">
                <Button size="sm" variant="ghost" onClick={() => setIsRescheduling(false)} className="text-xs h-7">
                  Cancel
                </Button>
                <Button size="sm" type="submit" className="text-xs h-7 font-bold">
                  Save Reschedule
                </Button>
              </div>
            </form>
          )}

          {/* Status Progression Workflow Actions */}
          <div className="space-y-2 pt-2 border-t border-brand-border">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted block">
              Appointment Actions
            </span>

            <div className="flex flex-col gap-2">
              {appointment.status === 'pending' && (
                <Button
                  onClick={() => handleStatusAdvance('confirmed')}
                  className="w-full text-xs gap-1.5 font-bold bg-brand-primary hover:bg-brand-primary-hover text-white h-9"
                >
                  <CheckCircle2 className="w-4 h-4" />
                  <span>Confirm Appointment</span>
                </Button>
              )}

              {appointment.status === 'confirmed' && (
                <Button
                  onClick={() => handleStatusAdvance('checked_in')}
                  className="w-full text-xs gap-1.5 font-bold bg-purple-600 hover:bg-purple-700 text-white h-9"
                >
                  <UserCheck className="w-4 h-4" />
                  <span>Check In Patient</span>
                </Button>
              )}

              {appointment.status === 'checked_in' && (
                <Button
                  onClick={() => handleStatusAdvance('completed')}
                  className="w-full text-xs gap-1.5 font-bold bg-status-success text-white hover:bg-status-success/90 h-9"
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
                    className="flex-1 text-xs h-8"
                  >
                    Reschedule
                  </Button>
                  <Button
                    variant="outline"
                    onClick={() => handleStatusAdvance('cancelled')}
                    className="text-xs text-status-danger hover:bg-rose-50 border-rose-200 h-8"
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
