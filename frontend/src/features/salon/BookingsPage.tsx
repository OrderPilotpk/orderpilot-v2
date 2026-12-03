import { useState } from 'react';
import { useSalon } from '../../hooks/useSalon';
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
  Scissors,
  UserCheck,
} from 'lucide-react';
import { SalonBooking, SalonBookingStatus } from '../../types';
import { useInAppShell } from '../../components/layout/appShellContext';

export function BookingsPage() {
  const inAppShell = useInAppShell();
  const { bookings, updateBookingStatus, rescheduleBooking } = useSalon();
  const { openBookingDetail } = useUIStore();

  const [activeTab, setActiveTab] = useState<'today' | 'upcoming' | 'completed' | 'cancelled'>('today');
  const [searchQuery, setSearchQuery] = useState('');

  // Reschedule dialog state
  const [rescheduleBookingTarget, setRescheduleBookingTarget] = useState<SalonBooking | null>(null);
  const [newDate, setNewDate] = useState('Tomorrow');
  const [newTime, setNewTime] = useState('03:00 PM');

  const filteredBookings = bookings.filter((b) => {
    // Tab filter
    if (activeTab === 'today') {
      if (b.date !== 'Today') return false;
    } else if (activeTab === 'upcoming') {
      if (b.date === 'Today' || b.status === 'completed' || b.status === 'cancelled') return false;
    } else if (activeTab === 'completed') {
      if (b.status !== 'completed') return false;
    } else if (activeTab === 'cancelled') {
      if (b.status !== 'cancelled') return false;
    }

    // Search filter
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      b.customerName.toLowerCase().includes(q) ||
      b.customerPhone.includes(q) ||
      b.serviceName.toLowerCase().includes(q) ||
      b.staffName.toLowerCase().includes(q) ||
      b.bookingNumber.toLowerCase().includes(q)
    );
  });

  const handleStatusChange = async (e: React.MouseEvent, id: string, status: SalonBookingStatus) => {
    e.stopPropagation();
    await updateBookingStatus({ id, status });
  };

  const handleOpenReschedule = (e: React.MouseEvent, booking: SalonBooking) => {
    e.stopPropagation();
    setRescheduleBookingTarget(booking);
    setNewTime(booking.time);
  };

  const handleConfirmReschedule = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!rescheduleBookingTarget) return;
    await rescheduleBooking({
      id: rescheduleBookingTarget.id,
      date: newDate,
      time: newTime,
    });
    setRescheduleBookingTarget(null);
  };

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6 sm:space-y-8'}>
      {/* Page Header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <div className="flex items-center gap-2.5">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                Bookings Management
              </h1>
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
                {bookings.length} Total Bookings
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Track appointments, confirm incoming slots, and assign barber chairs.
            </p>
          </div>
        </div>
      )}

      {/* Tabs & Search Ribbon */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        {/* 4 Tabs: Today, Upcoming, Completed, Cancelled */}
        <div className="flex items-center gap-1.5 p-1 rounded-xl bg-counter border border-line overflow-x-auto">
          {(['today', 'upcoming', 'completed', 'cancelled'] as const).map((tab) => {
            const count = bookings.filter((b) => {
              if (tab === 'today') return b.date === 'Today';
              if (tab === 'upcoming') return b.date !== 'Today' && b.status !== 'completed' && b.status !== 'cancelled';
              if (tab === 'completed') return b.status === 'completed';
              if (tab === 'cancelled') return b.status === 'cancelled';
              return true;
            }).length;

            return (
              <button
                key={tab}
                onClick={() => setActiveTab(tab)}
                className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold capitalize tracking-wide transition-all whitespace-nowrap ${
                  activeTab === tab
                    ? 'bg-paper text-ink shadow-subtle'
                    : 'text-ink-muted hover:text-ink'
                }`}
              >
                <span>{tab}</span>
                <span className="ml-1.5 text-[10px] px-1.5 py-0.5 rounded-full bg-slate-200/80 text-ink font-bold">
                  {count}
                </span>
              </button>
            );
          })}
        </div>

        {/* Search */}
        <div className="w-full sm:w-72">
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search by client, service, staff..."
          />
        </div>
      </div>

      {/* Bookings Mobile Cards */}
      <div className="md:hidden space-y-3">
        {filteredBookings.length === 0 ? (
          <div className="rounded-xl border border-line bg-paper p-8 text-center text-sm text-ink-subtle">
            No bookings found in this view.
          </div>
        ) : (
          filteredBookings.map((booking) => (
            <div
              key={booking.id}
              onClick={() => openBookingDetail(booking.id)}
              className="rounded-xl border border-line bg-paper p-3.5 space-y-2.5 cursor-pointer hover:border-line-strong"
            >
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <div className="flex items-center gap-1.5 text-xs font-bold text-ink">
                    <Clock className="w-3.5 h-3.5 text-accent stroke-[1.75]" />
                    <span>{booking.time} · {booking.date}</span>
                  </div>
                  <p className="font-semibold text-sm text-ink truncate mt-1">{booking.customerName}</p>
                  <p className="text-xs text-ink-muted truncate">{booking.serviceName} · {booking.staffName}</p>
                </div>
                <div className="text-right shrink-0">
                  <span className="font-bold text-sm text-ink tabular-nums block">{formatPKR(booking.price)}</span>
                  <span
                    className={`mt-1 inline-block text-[11px] font-bold px-2 py-0.5 rounded-full capitalize ${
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
              </div>
              {booking.status !== 'completed' && booking.status !== 'cancelled' && (
                <div className="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-line" onClick={(e) => e.stopPropagation()}>
                  {booking.status === 'pending' && (
                    <Button size="sm" onClick={(e) => handleStatusChange(e, booking.id, 'confirmed')} className="rounded-lg text-xs font-semibold">
                      Confirm
                    </Button>
                  )}
                  {booking.status === 'confirmed' && (
                    <Button size="sm" onClick={(e) => handleStatusChange(e, booking.id, 'in_progress')} className="rounded-lg text-xs font-semibold">
                      Check In
                    </Button>
                  )}
                  {booking.status === 'in_progress' && (
                    <Button size="sm" onClick={(e) => handleStatusChange(e, booking.id, 'completed')} className="rounded-lg text-xs font-semibold">
                      Complete
                    </Button>
                  )}
                  <Button size="sm" variant="outline" onClick={(e) => handleOpenReschedule(e, booking)} className="rounded-lg text-xs">
                    Reschedule
                  </Button>
                  <Button size="sm" variant="outline" onClick={(e) => handleStatusChange(e, booking.id, 'cancelled')} className="rounded-lg border-danger/30 text-danger hover:bg-danger-soft text-xs">
                    Cancel
                  </Button>
                </div>
              )}
            </div>
          ))
        )}
      </div>

      {/* Bookings Table */}
      <div className="hidden md:block border border-line rounded-2xl bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="border-b border-line bg-counter">
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Time & Date</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Customer</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Service</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Staff</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Duration</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Price</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Status</TableHead>
              <TableHead className="text-right text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredBookings.length === 0 ? (
              <TableRow>
                <TableCell colSpan={8} className="text-center py-12 text-ink-subtle text-xs">
                  No bookings found in this view.
                </TableCell>
              </TableRow>
            ) : (
              filteredBookings.map((booking) => (
                <TableRow
                  key={booking.id}
                  onClick={() => openBookingDetail(booking.id)}
                  className="cursor-pointer hover:bg-counter transition-colors border-b border-line"
                >
                  <TableCell>
                    <div className="space-y-0.5">
                      <span className="font-bold text-xs text-ink flex items-center gap-1.5">
                        <Clock className="w-3.5 h-3.5 text-accent" />
                        {booking.time}
                      </span>
                      <span className="text-[11px] text-ink-subtle block">
                        {booking.date}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div>
                      <span className="font-semibold text-xs text-ink block">
                        {booking.customerName}
                      </span>
                      <span className="text-[11px] text-ink-subtle">
                        {booking.customerPhone} • {booking.area}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-1.5">
                      <Scissors className="w-3.5 h-3.5 text-ink-subtle shrink-0" />
                      <span className="text-xs font-medium text-ink">
                        {booking.serviceName}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-1.5">
                      <UserCheck className="w-3.5 h-3.5 text-accent shrink-0" />
                      <span className="text-xs font-semibold text-ink">
                        {booking.staffName}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <span className="text-xs text-ink-muted font-mono">
                      {booking.durationMinutes} mins
                    </span>
                  </TableCell>

                  <TableCell>
                    <span className="text-xs font-bold text-ink">
                      {formatPKR(booking.price)}
                    </span>
                  </TableCell>

                  <TableCell>
                    <span
                      className={`text-[10px] font-bold px-2.5 py-1 rounded-full capitalize ${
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
                  </TableCell>

                  <TableCell className="text-right">
                    <div className="flex items-center justify-end gap-1.5">
                      {booking.status === 'pending' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'confirmed')}
                          className="rounded-lg text-[11px] h-7 px-2.5 font-bold bg-accent hover:bg-accent-strong text-white"
                        >
                          Confirm
                        </Button>
                      )}

                      {booking.status === 'confirmed' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'in_progress')}
                          className="rounded-lg text-[11px] h-7 px-2.5 font-bold bg-accent hover:bg-accent-strong text-white"
                        >
                          Check In
                        </Button>
                      )}

                      {booking.status === 'in_progress' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'completed')}
                          className="rounded-lg text-[11px] h-7 px-2.5 font-bold bg-accent hover:bg-accent-strong text-white"
                        >
                          Complete
                        </Button>
                      )}

                      {booking.status !== 'completed' && booking.status !== 'cancelled' && (
                        <>
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleOpenReschedule(e, booking)}
                            className="rounded-lg border-line text-ink hover:bg-counter text-[11px] h-7 px-2"
                            title="Reschedule"
                          >
                            Reschedule
                          </Button>
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleStatusChange(e, booking.id, 'cancelled')}
                            className="rounded-lg border-danger/30 text-danger hover:bg-danger-soft text-[11px] h-7 px-2"
                            title="Cancel Booking"
                          >
                            Cancel
                          </Button>
                        </>
                      )}
                    </div>
                  </TableCell>
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>
      </div>

      {/* Reschedule Modal */}
      <Dialog open={!!rescheduleBookingTarget} onOpenChange={(open) => !open && setRescheduleBookingTarget(null)}>
        <DialogContent className="max-w-md rounded-2xl p-6 sm:p-8">
          <DialogHeader>
            <DialogTitle className="text-lg font-bold text-ink">Reschedule Appointment</DialogTitle>
          </DialogHeader>

          {rescheduleBookingTarget && (
            <form onSubmit={handleConfirmReschedule} className="space-y-4 pt-2">
              <div className="p-3.5 rounded-xl bg-counter border border-line text-xs space-y-1">
                <span className="font-bold text-ink block">
                  {rescheduleBookingTarget.customerName} ({rescheduleBookingTarget.bookingNumber})
                </span>
                <p className="text-ink-muted">
                  Service: {rescheduleBookingTarget.serviceName} with {rescheduleBookingTarget.staffName}
                </p>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1.5">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">
                    New Date
                  </label>
                  <select
                    value={newDate}
                    onChange={(e) => setNewDate(e.target.value)}
                    className="w-full text-xs h-11 rounded-xl border border-line bg-paper px-3 outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                  >
                    <option value="Today">Today</option>
                    <option value="Tomorrow">Tomorrow</option>
                    <option value="Sep 10, 2026">Sep 10, 2026</option>
                    <option value="Sep 11, 2026">Sep 11, 2026</option>
                  </select>
                </div>

                <div className="space-y-1.5">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block">
                    New Time Slot
                  </label>
                  <select
                    value={newTime}
                    onChange={(e) => setNewTime(e.target.value)}
                    className="w-full text-xs h-11 rounded-xl border border-line bg-paper px-3 outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                  >
                    <option value="11:30 AM">11:30 AM</option>
                    <option value="01:00 PM">01:00 PM</option>
                    <option value="02:30 PM">02:30 PM</option>
                    <option value="03:30 PM">03:30 PM</option>
                    <option value="05:00 PM">05:00 PM</option>
                    <option value="06:30 PM">06:30 PM</option>
                    <option value="08:00 PM">08:00 PM</option>
                  </select>
                </div>
              </div>

              <div className="pt-3 flex justify-end gap-2">
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => setRescheduleBookingTarget(null)}
                  className="rounded-lg border-line text-ink hover:bg-counter"
                >
                  Cancel
                </Button>
                <Button type="submit" className="rounded-lg bg-accent hover:bg-accent-strong text-white font-semibold">
                  Save & Notify Client
                </Button>
              </div>
            </form>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}
