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
        <div className="p-6 border-b border-slate-200/80 bg-slate-50/70">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2">
              <span className="font-mono text-sm font-bold text-slate-900">
                {booking.bookingNumber}
              </span>
              <span className="text-xs text-slate-300">•</span>
              <span className="text-xs text-slate-500 capitalize">
                Via {booking.source}
              </span>
            </div>

            <span
              className={`text-xs font-bold px-3 py-1 rounded-full capitalize ${
                booking.status === 'completed'
                  ? 'bg-emerald-50 text-[#16A34A] border border-emerald-200/60'
                  : booking.status === 'in_progress'
                  ? 'bg-purple-50 text-purple-700 border border-purple-200'
                  : booking.status === 'confirmed'
                  ? 'bg-amber-50 text-amber-700 border border-amber-200'
                  : booking.status === 'pending'
                  ? 'bg-blue-50 text-blue-700 border border-blue-200'
                  : 'bg-rose-50 text-rose-700 border border-rose-200'
              }`}
            >
              {booking.status.replace('_', ' ')}
            </span>
          </div>

          <h2 className="text-xl font-bold text-slate-900">
            {booking.serviceName}
          </h2>
          <p className="text-xs text-slate-500 mt-1">
            {booking.date} at {booking.time} • {booking.durationMinutes} mins slot
          </p>
        </div>

        {/* Body */}
        <div className="p-6 space-y-6">
          {/* Customer Card */}
          <div className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-[11px] font-bold uppercase text-slate-400 tracking-wider flex items-center gap-1.5">
                <User className="w-3.5 h-3.5 text-[#16A34A]" />
                Client Profile
              </span>
              <button
                onClick={() => {
                  closeBookingDetail();
                  navigate(`/inbox?phone=${booking.customerPhone}`);
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-emerald-50 border border-emerald-200/60 text-[#16A34A] text-xs font-semibold hover:bg-emerald-100/60 transition-colors"
              >
                <MessageSquare className="w-3.5 h-3.5" />
                <span>WhatsApp Client</span>
              </button>
            </div>

            <div>
              <h4 className="font-bold text-sm text-slate-900">
                {booking.customerName}
              </h4>
              <p className="text-xs text-slate-500 mt-0.5">
                {booking.customerPhone}
              </p>
              <p className="text-xs text-slate-600 flex items-center gap-1 mt-1">
                <MapPin className="w-3.5 h-3.5 text-slate-400" />
                {booking.area}
              </p>
            </div>
          </div>

          {/* Appointment Breakdown */}
          <div className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3 text-xs">
            <span className="text-[11px] font-bold uppercase text-slate-400 tracking-wider flex items-center gap-1.5">
              <CalendarDays className="w-3.5 h-3.5 text-[#16A34A]" />
              Appointment Details
            </span>

            <div className="divide-y divide-slate-100">
              <div className="py-2.5 flex items-center justify-between">
                <span className="text-slate-500">Assigned Barber / Stylist:</span>
                <span className="font-bold text-slate-900 flex items-center gap-1">
                  <UserCheck className="w-3.5 h-3.5 text-[#16A34A]" />
                  {booking.staffName}
                </span>
              </div>
              <div className="py-2.5 flex items-center justify-between">
                <span className="text-slate-500">Scheduled Slot:</span>
                <span className="font-semibold text-slate-900">
                  {booking.date}, {booking.time}
                </span>
              </div>
              <div className="py-2.5 flex items-center justify-between">
                <span className="text-slate-500">Estimated Duration:</span>
                <span className="font-semibold text-slate-900">
                  {booking.durationMinutes} Minutes
                </span>
              </div>
              <div className="py-2.5 flex items-center justify-between">
                <span className="text-slate-500">Service Fee:</span>
                <span className="text-sm font-bold text-slate-900">
                  {formatPKR(booking.price)}
                </span>
              </div>
            </div>
          </div>

          {/* Client Notes */}
          {booking.notes && (
            <div className="p-4 rounded-xl border border-slate-200/80 bg-slate-50/80 space-y-1">
              <span className="text-[11px] font-bold uppercase text-slate-400 flex items-center gap-1 tracking-wider">
                <FileText className="w-3 h-3 text-[#16A34A]" />
                Styling & Preference Notes
              </span>
              <p className="text-xs text-slate-700 leading-relaxed">
                "{booking.notes}"
              </p>
            </div>
          )}

          {/* Actions & Lifecycle Progress */}
          <div className="pt-2 space-y-2">
            {booking.status === 'pending' && (
              <Button
                onClick={() => handleStatusAdvance('confirmed')}
                className="w-full font-bold text-xs h-11 rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white"
              >
                Confirm Appointment & Lock Slot
              </Button>
            )}

            {booking.status === 'confirmed' && (
              <Button
                onClick={() => handleStatusAdvance('in_progress')}
                className="w-full font-bold text-xs h-11 rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white"
              >
                Check In Client (Start Service)
              </Button>
            )}

            {booking.status === 'in_progress' && (
              <Button
                onClick={() => handleStatusAdvance('completed')}
                className="w-full font-bold text-xs h-11 rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white"
              >
                Mark Service Completed
              </Button>
            )}

            {booking.status !== 'cancelled' && booking.status !== 'completed' && (
              <Button
                variant="outline"
                onClick={() => handleStatusAdvance('cancelled')}
                className="w-full text-xs h-10 rounded-xl text-rose-600 hover:bg-rose-50 border-rose-200"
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
