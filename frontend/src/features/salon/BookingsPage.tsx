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
    <div className="space-y-6 sm:space-y-8">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Bookings Management
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              {bookings.length} Total Bookings
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Track appointments, confirm incoming slots, and assign barber chairs.
          </p>
        </div>
      </div>

      {/* Tabs & Search Ribbon */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        {/* 4 Tabs: Today, Upcoming, Completed, Cancelled */}
        <div className="flex items-center gap-1.5 p-1 rounded-xl bg-slate-100/90 border border-slate-200/80 overflow-x-auto">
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
                    ? 'bg-white text-slate-900 shadow-xs'
                    : 'text-slate-500 hover:text-slate-900'
                }`}
              >
                <span>{tab}</span>
                <span className="ml-1.5 text-[10px] px-1.5 py-0.5 rounded-full bg-slate-200/80 text-slate-700 font-bold">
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
      <div className="border border-slate-200/80 rounded-2xl bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="border-b border-slate-200/80 bg-slate-50/70">
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Time & Date</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Customer</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Service</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Staff</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Duration</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Price</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Status</TableHead>
              <TableHead className="text-right text-[11px] font-bold uppercase tracking-wider text-slate-400">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredBookings.length === 0 ? (
              <TableRow>
                <TableCell colSpan={8} className="text-center py-12 text-slate-400 text-xs">
                  No bookings found in this view.
                </TableCell>
              </TableRow>
            ) : (
              filteredBookings.map((booking) => (
                <TableRow
                  key={booking.id}
                  onClick={() => openBookingDetail(booking.id)}
                  className="cursor-pointer hover:bg-slate-50/60 transition-colors border-b border-slate-100"
                >
                  <TableCell>
                    <div className="space-y-0.5">
                      <span className="font-bold text-xs text-slate-900 flex items-center gap-1.5">
                        <Clock className="w-3.5 h-3.5 text-[#16A34A]" />
                        {booking.time}
                      </span>
                      <span className="text-[11px] text-slate-400 block">
                        {booking.date}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div>
                      <span className="font-semibold text-xs text-slate-900 block">
                        {booking.customerName}
                      </span>
                      <span className="text-[11px] text-slate-400">
                        {booking.customerPhone} • {booking.area}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-1.5">
                      <Scissors className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                      <span className="text-xs font-medium text-slate-700">
                        {booking.serviceName}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-1.5">
                      <UserCheck className="w-3.5 h-3.5 text-[#16A34A] shrink-0" />
                      <span className="text-xs font-semibold text-slate-900">
                        {booking.staffName}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell>
                    <span className="text-xs text-slate-500 font-mono">
                      {booking.durationMinutes} mins
                    </span>
                  </TableCell>

                  <TableCell>
                    <span className="text-xs font-bold text-slate-900">
                      {formatPKR(booking.price)}
                    </span>
                  </TableCell>

                  <TableCell>
                    <span
                      className={`text-[10px] font-bold px-2.5 py-1 rounded-full capitalize ${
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
                  </TableCell>

                  <TableCell className="text-right">
                    <div className="flex items-center justify-end gap-1.5">
                      {booking.status === 'pending' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'confirmed')}
                          className="rounded-lg text-[11px] h-7 px-2.5 font-bold bg-[#16A34A] hover:bg-[#15803D] text-white"
                        >
                          Confirm
                        </Button>
                      )}

                      {booking.status === 'confirmed' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'in_progress')}
                          className="rounded-lg text-[11px] h-7 px-2.5 font-bold bg-[#16A34A] hover:bg-[#15803D] text-white"
                        >
                          Check In
                        </Button>
                      )}

                      {booking.status === 'in_progress' && (
                        <Button
                          size="sm"
                          onClick={(e) => handleStatusChange(e, booking.id, 'completed')}
                          className="rounded-lg text-[11px] h-7 px-2.5 font-bold bg-[#16A34A] hover:bg-[#15803D] text-white"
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
                            className="rounded-lg border-slate-200 text-slate-700 hover:bg-slate-50 text-[11px] h-7 px-2"
                            title="Reschedule"
                          >
                            Reschedule
                          </Button>
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={(e) => handleStatusChange(e, booking.id, 'cancelled')}
                            className="rounded-lg border-rose-200 text-rose-600 hover:bg-rose-50 text-[11px] h-7 px-2"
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
            <DialogTitle className="text-lg font-bold text-slate-900">Reschedule Appointment</DialogTitle>
          </DialogHeader>

          {rescheduleBookingTarget && (
            <form onSubmit={handleConfirmReschedule} className="space-y-4 pt-2">
              <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/80 text-xs space-y-1">
                <span className="font-bold text-slate-900 block">
                  {rescheduleBookingTarget.customerName} ({rescheduleBookingTarget.bookingNumber})
                </span>
                <p className="text-slate-500">
                  Service: {rescheduleBookingTarget.serviceName} with {rescheduleBookingTarget.staffName}
                </p>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1.5">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    New Date
                  </label>
                  <select
                    value={newDate}
                    onChange={(e) => setNewDate(e.target.value)}
                    className="w-full text-xs h-11 rounded-xl border border-slate-200 bg-white px-3 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                  >
                    <option value="Today">Today</option>
                    <option value="Tomorrow">Tomorrow</option>
                    <option value="Sep 10, 2026">Sep 10, 2026</option>
                    <option value="Sep 11, 2026">Sep 11, 2026</option>
                  </select>
                </div>

                <div className="space-y-1.5">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    New Time Slot
                  </label>
                  <select
                    value={newTime}
                    onChange={(e) => setNewTime(e.target.value)}
                    className="w-full text-xs h-11 rounded-xl border border-slate-200 bg-white px-3 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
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
                  className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50"
                >
                  Cancel
                </Button>
                <Button type="submit" className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold">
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
