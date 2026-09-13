import { useState } from 'react';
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
  Clock,
  User,
  Scissors,
  UserCheck,
  CheckCircle2,
  XCircle,
  MessageSquare,
  DollarSign,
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
        <div className="p-6 border-b border-brand-border bg-brand-bg/40">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2">
              <span className="font-mono text-sm font-bold text-brand-navy">
                {booking.bookingNumber}
              </span>
              <span className="text-xs text-brand-muted">•</span>
              <span className="text-xs text-brand-muted capitalize">
                Via {booking.source}
              </span>
            </div>

            <span
              className={`text-xs font-bold px-3 py-1 rounded-full capitalize ${
                booking.status === 'completed'
                  ? 'bg-status-success-bg text-status-success-text'
                  : booking.status === 'in_progress'
                  ? 'bg-purple-100 text-purple-800'
                  : booking.status === 'confirmed'
                  ? 'bg-amber-100 text-amber-800'
                  : booking.status === 'pending'
                  ? 'bg-blue-100 text-blue-800'
                  : 'bg-rose-100 text-rose-800'
              }`}
            >
              {booking.status.replace('_', ' ')}
            </span>
          </div>

          <h2 className="text-xl font-bold text-brand-navy">
            {booking.serviceName}
          </h2>
          <p className="text-xs text-brand-muted mt-1">
            {booking.date} at {booking.time} • {booking.durationMinutes} mins slot
          </p>
        </div>

        {/* Body */}
        <div className="p-6 space-y-6">
          {/* Customer Card */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-xs font-semibold uppercase text-brand-muted tracking-wider flex items-center gap-1.5">
                <User className="w-3.5 h-3.5 text-brand-primary" />
                Client Profile
              </span>
              <button
                onClick={() => {
                  closeBookingDetail();
                  navigate(`/inbox?phone=${booking.customerPhone}`);
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-status-success-bg text-status-success-text text-xs font-semibold hover:bg-status-success/20 transition-colors"
              >
                <MessageSquare className="w-3.5 h-3.5" />
                <span>WhatsApp Client</span>
              </button>
            </div>

            <div>
              <h4 className="font-bold text-sm text-brand-navy">
                {booking.customerName}
              </h4>
              <p className="text-xs text-brand-muted mt-0.5">
                {booking.customerPhone}
              </p>
              <p className="text-xs text-brand-slate flex items-center gap-1 mt-1">
                <MapPin className="w-3.5 h-3.5 text-brand-muted" />
                {booking.area}
              </p>
            </div>
          </div>

          {/* Appointment Breakdown */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-3 text-xs">
            <span className="text-xs font-semibold uppercase text-brand-muted tracking-wider flex items-center gap-1.5">
              <CalendarDays className="w-3.5 h-3.5 text-brand-primary" />
              Appointment Details
            </span>

            <div className="divide-y divide-brand-border/60">
              <div className="py-2 flex items-center justify-between">
                <span className="text-brand-muted">Assigned Barber / Stylist:</span>
                <span className="font-bold text-brand-navy flex items-center gap-1">
                  <UserCheck className="w-3.5 h-3.5 text-brand-primary" />
                  {booking.staffName}
                </span>
              </div>
              <div className="py-2 flex items-center justify-between">
                <span className="text-brand-muted">Scheduled Slot:</span>
                <span className="font-semibold text-brand-navy">
                  {booking.date}, {booking.time}
                </span>
              </div>
              <div className="py-2 flex items-center justify-between">
                <span className="text-brand-muted">Estimated Duration:</span>
                <span className="font-semibold text-brand-navy">
                  {booking.durationMinutes} Minutes
                </span>
              </div>
              <div className="py-2 flex items-center justify-between">
                <span className="text-brand-muted">Service Fee:</span>
                <span className="text-sm font-bold text-brand-navy">
                  {formatPKR(booking.price)}
                </span>
              </div>
            </div>
          </div>

          {/* Client Notes */}
          {booking.notes && (
            <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/50 space-y-1">
              <span className="text-[11px] font-bold uppercase text-brand-muted flex items-center gap-1">
                <FileText className="w-3 h-3 text-brand-primary" />
                Styling & Preference Notes
              </span>
              <p className="text-xs text-brand-slate leading-relaxed">
                "{booking.notes}"
              </p>
            </div>
          )}

          {/* Actions & Lifecycle Progress */}
          <div className="pt-2 space-y-2">
            {booking.status === 'pending' && (
              <Button
                onClick={() => handleStatusAdvance('confirmed')}
                className="w-full font-bold text-xs h-10"
              >
                Confirm Appointment & Lock Slot
              </Button>
            )}

            {booking.status === 'confirmed' && (
              <Button
                onClick={() => handleStatusAdvance('in_progress')}
                className="w-full font-bold text-xs h-10 bg-brand-primary hover:bg-brand-primary-hover"
              >
                Check In Client (Start Service)
              </Button>
            )}

            {booking.status === 'in_progress' && (
              <Button
                onClick={() => handleStatusAdvance('completed')}
                className="w-full font-bold text-xs h-10 bg-emerald-600 hover:bg-emerald-700"
              >
                Mark Service Completed
              </Button>
            )}

            {booking.status !== 'cancelled' && booking.status !== 'completed' && (
              <Button
                variant="outline"
                onClick={() => handleStatusAdvance('cancelled')}
                className="w-full text-xs h-9 text-status-danger hover:bg-rose-50 border-rose-200"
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
