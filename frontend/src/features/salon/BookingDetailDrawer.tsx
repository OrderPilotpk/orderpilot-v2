import { useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useSalon } from '../../hooks/useSalon';
import {
  Sheet,
  SheetContent,
} from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { formatPKR } from '../../lib/utils';
import {
  CalendarDays,
  User,
  UserCheck,
  MessageSquare,
  FileText,
  MapPin,
} from 'lucide-react';
import { SalonBookingStatus } from '../../types';

export function BookingDetailDrawer() {
  const navigate = useNavigate();
  const { bookingDetailOpen, selectedBookingId, closeBookingDetail } = useUIStore();
  const { bookings, updateBookingStatus } = useSalon();

  const booking = bookings.find((b) => b.id === selectedBookingId);

  if (!booking) return null;

  const handleStatusAdvance = async (nextStatus: SalonBookingStatus) => {
    await updateBookingStatus({ id: booking.id, status: nextStatus });
  };

  return (
    <Sheet open={bookingDetailOpen} onOpenChange={(open) => !open && closeBookingDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Header */}
        <div className="p-6 border-b border-line bg-counter">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2">
              <span className="font-mono text-sm font-bold text-ink">
                {booking.bookingNumber}
              </span>
              <span className="text-xs text-ink-subtle">•</span>
              <span className="text-xs text-ink-muted capitalize">
                Via {booking.source}
              </span>
            </div>

            <span
              className={`text-xs font-bold px-3 py-1 rounded-full capitalize ${
                booking.status === 'completed'
                  ? 'bg-accent-soft text-accent border border-accent/30'
                  : booking.status === 'in_progress'
                  ? 'bg-purple-50 text-purple-700 border border-purple-200'
                  : booking.status === 'confirmed'
                  ? 'bg-warning-soft text-warning border border-warning/30'
                  : booking.status === 'pending'
                  ? 'bg-blue-50 text-blue-700 border border-blue-200'
                  : 'bg-danger-soft text-danger border border-danger/30'
              }`}
            >
              {booking.status.replace('_', ' ')}
            </span>
          </div>

          <h2 className="text-xl font-bold text-ink">
            {booking.serviceName}
          </h2>
          <p className="text-xs text-ink-muted mt-1">
            {booking.date} at {booking.time} • {booking.durationMinutes} mins slot
          </p>
        </div>

        {/* Body */}
        <div className="p-6 space-y-6">
          {/* Customer Card */}
          <div className="p-6 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-[11px] font-bold uppercase text-ink-subtle tracking-wider flex items-center gap-1.5">
                <User className="w-3.5 h-3.5 text-accent" />
                Client Profile
              </span>
              <button
                onClick={() => {
                  closeBookingDetail();
                  navigate(`/inbox?phone=${booking.customerPhone}`);
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-accent-soft border border-accent/30 text-accent text-xs font-semibold hover:bg-accent-soft/60 transition-colors"
              >
                <MessageSquare className="w-3.5 h-3.5" />
                <span>WhatsApp Client</span>
              </button>
            </div>

            <div>
              <h4 className="font-bold text-sm text-ink">
                {booking.customerName}
              </h4>
              <p className="text-xs text-ink-muted mt-0.5">
                {booking.customerPhone}
              </p>
              <p className="text-xs text-ink-muted flex items-center gap-1 mt-1">
                <MapPin className="w-3.5 h-3.5 text-ink-subtle" />
                {booking.area}
              </p>
            </div>
          </div>

          {/* Appointment Breakdown */}
          <div className="p-6 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3 text-xs">
            <span className="text-[11px] font-bold uppercase text-ink-subtle tracking-wider flex items-center gap-1.5">
              <CalendarDays className="w-3.5 h-3.5 text-accent" />
              Appointment Details
            </span>

            <div className="divide-y divide-line">
              <div className="py-2.5 flex items-center justify-between">
                <span className="text-ink-muted">Assigned Barber / Stylist:</span>
                <span className="font-bold text-ink flex items-center gap-1">
                  <UserCheck className="w-3.5 h-3.5 text-accent" />
                  {booking.staffName}
                </span>
              </div>
              <div className="py-2.5 flex items-center justify-between">
                <span className="text-ink-muted">Scheduled Slot:</span>
                <span className="font-semibold text-ink">
                  {booking.date}, {booking.time}
                </span>
              </div>
              <div className="py-2.5 flex items-center justify-between">
                <span className="text-ink-muted">Estimated Duration:</span>
                <span className="font-semibold text-ink">
                  {booking.durationMinutes} Minutes
                </span>
              </div>
              <div className="py-2.5 flex items-center justify-between">
                <span className="text-ink-muted">Service Fee:</span>
                <span className="text-sm font-bold text-ink">
                  {formatPKR(booking.price)}
                </span>
              </div>
            </div>
          </div>

          {/* Client Notes */}
          {booking.notes && (
            <div className="p-4 rounded-xl border border-line bg-counter space-y-1">
              <span className="text-[11px] font-bold uppercase text-ink-subtle flex items-center gap-1 tracking-wider">
                <FileText className="w-3 h-3 text-accent" />
                Styling & Preference Notes
              </span>
              <p className="text-xs text-ink leading-relaxed">
                "{booking.notes}"
              </p>
            </div>
          )}

          {/* Actions & Lifecycle Progress */}
          <div className="pt-2 space-y-2">
            {booking.status === 'pending' && (
              <Button
                onClick={() => handleStatusAdvance('confirmed')}
                className="w-full font-bold text-xs h-11 rounded-lg bg-accent hover:bg-accent-strong text-white"
              >
                Confirm Appointment & Lock Slot
              </Button>
            )}

            {booking.status === 'confirmed' && (
              <Button
                onClick={() => handleStatusAdvance('in_progress')}
                className="w-full font-bold text-xs h-11 rounded-lg bg-accent hover:bg-accent-strong text-white"
              >
                Check In Client (Start Service)
              </Button>
            )}

            {booking.status === 'in_progress' && (
              <Button
                onClick={() => handleStatusAdvance('completed')}
                className="w-full font-bold text-xs h-11 rounded-lg bg-accent hover:bg-accent-strong text-white"
              >
                Mark Service Completed
              </Button>
            )}

            {booking.status !== 'cancelled' && booking.status !== 'completed' && (
              <Button
                variant="outline"
                onClick={() => handleStatusAdvance('cancelled')}
                className="w-full text-xs h-10 rounded-lg text-danger hover:bg-danger-soft border-danger/30"
              >
                Cancel Appointment
              </Button>
            )}
          </div>
        </div>
      </SheetContent>
    </Sheet>
  );
}
