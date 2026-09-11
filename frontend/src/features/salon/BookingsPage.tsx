import { useState } from 'react';
import { useSalon } from '../../hooks/useSalon';
import { useUIStore } from '../../store/ui.store';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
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
  Scissors,
  UserCheck,
  CheckCircle2,
  XCircle,
  AlertCircle,
  MoreHorizontal,
  Phone,
  RefreshCw,
} from 'lucide-react';
import { SalonBooking, SalonBookingStatus } from '../../types';

export function BookingsPage() {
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
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Bookings Management
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary-hover">
              {bookings.length} Total Bookings
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Track appointments, confirm incoming slots, and assign barber chairs.
          </p>
        </div>
      </div>

      {/* Tabs & Search Ribbon */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        {/* 4 Tabs: Today, Upcoming, Completed, Cancelled */}
        <div className="flex items-center gap-1.5 p-1 rounded-xl bg-slate-100 border border-brand-border/60 overflow-x-auto">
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
                className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold uppercase tracking-wider transition-all whitespace-nowrap ${
                  activeTab === tab
                    ? 'bg-white text-brand-navy shadow-sm'
                    : 'text-brand-muted hover:text-brand-navy'
                }`}
              >
                <span>{tab}</span>
                <span className="ml-1.5 text-[10px] px-1.5 py-0.2 rounded-full bg-slate-200 text-slate-700">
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

      {/* Bookings Table */}
      <div className="border border-brand-border rounded-xl bg-white shadow-subtle overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Time & Date</TableHead>
              <TableHead>Customer</TableHead>
              <TableHead>Service</TableHead>
              <TableHead>Staff</TableHead>
              <TableHead>Duration</TableHead>
              <TableHead>Price</TableHead>
              <TableHead>Status</TableHead>
              <TableHead className="text-right">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredBookings.length === 0 ? (
              <TableRow>
                <TableCell colSpan={8} className="text-center py-12 text-brand-muted text-xs">
                  No bookings found in this view.
                </TableCell>
              </TableRow>
            ) : (
              filteredBookings.map((booking) => (
                <TableRow
                  key={booking.id}
                  onClick={() => openBookingDetail(booking.id)}
                  className="cursor-pointer hover:bg-brand-bg/50 transition-colors"
                >
                  <TableCell>
                    <div className="space-y-0.5">
                      <span className="font-bold text-xs text-brand-navy flex items-center gap-1.5">
                        <Clock className="w-3.5 h-3.5 text-brand-primary" />
                        {booking.time}
                      </span>
                      <span className="text-[11px] text-brand-muted block">
                        {booking.date}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div>
                      <span className="font-semibold text-xs text-brand-navy block">
                        {booking.customerName}
                      </span>
                      <span className="text-[11px] text-brand-muted">
                        {booking.customerPhone} • {booking.area}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-1.5">
                      <Scissors className="w-3.5 h-3.5 text-brand-muted shrink-0" />
                      <span className="text-xs font-medium text-brand-slate">
                        {booking.serviceName}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-1.5">
                      <UserCheck className="w-3.5 h-3.5 text-brand-primary shrink-0" />
                      <span className="text-xs font-semibold text-brand-navy">
                        {booking.staffName}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <span className="text-xs text-brand-muted font-mono">
                      {booking.durationMinutes} mins
                    </span>
                  </TableCell>

                  <TableCell>
                    <span className="text-xs font-bold text-brand-navy">
                      {formatPKR(booking.price)}
                    </span>
                  </TableCell>

                  <TableCell>
                    <span
                      className={`text-[10px] font-bold px-2 py-0.5 rounded-full capitalize ${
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
                  </TableCell>

                  <TableCell className="text-right">
                    <div className="flex items-center justify-end gap-1.5">
                      {booking.status === 'pending' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'confirmed')}
                          className="text-[11px] h-7 px-2.5 font-bold"
                        >
                          Confirm
                        </Button>
                      )}

                      {booking.status === 'confirmed' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'in_progress')}
                          className="text-[11px] h-7 px-2.5 font-bold"
                        >
                          Check In
                        </Button>
                      )}

                      {booking.status === 'in_progress' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'completed')}
                          className="text-[11px] h-7 px-2.5 font-bold bg-emerald-600 hover:bg-emerald-700"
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
                            className="text-[11px] h-7 px-2"
                            title="Reschedule"
                          >
                            Reschedule
                          </Button>
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleStatusChange(e, booking.id, 'cancelled')}
                            className="text-[11px] h-7 px-2 text-status-danger hover:bg-rose-50"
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
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>Reschedule Appointment</DialogTitle>
          </DialogHeader>

          {rescheduleBookingTarget && (
            <form onSubmit={handleConfirmReschedule} className="space-y-4">
              <div className="p-3 rounded-xl bg-brand-bg border border-brand-border text-xs space-y-1">
                <span className="font-bold text-brand-navy block">
                  {rescheduleBookingTarget.customerName} ({rescheduleBookingTarget.bookingNumber})
                </span>
                <p className="text-brand-muted">
                  Service: {rescheduleBookingTarget.serviceName} with {rescheduleBookingTarget.staffName}
                </p>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1.5">
                  <label className="text-xs font-semibold uppercase text-brand-slate">
                    New Date
                  </label>
                  <select
                    value={newDate}
                    onChange={(e) => setNewDate(e.target.value)}
                    className="w-full text-xs h-9 rounded-lg border border-brand-border bg-white px-2.5 outline-none"
                  >
                    <option value="Today">Today</option>
                    <option value="Tomorrow">Tomorrow</option>
                    <option value="Sep 10, 2026">Sep 10, 2026</option>
                    <option value="Sep 11, 2026">Sep 11, 2026</option>
                  </select>
                </div>

                <div className="space-y-1.5">
                  <label className="text-xs font-semibold uppercase text-brand-slate">
                    New Time Slot
                  </label>
                  <select
                    value={newTime}
                    onChange={(e) => setNewTime(e.target.value)}
                    className="w-full text-xs h-9 rounded-lg border border-brand-border bg-white px-2.5 outline-none"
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
                >
                  Cancel
                </Button>
                <Button type="submit" className="font-bold">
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
