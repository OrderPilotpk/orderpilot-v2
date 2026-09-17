import { useNavigate } from 'react-router-dom';
import { useSalon } from '../../hooks/useSalon';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { formatPKR } from '../../lib/utils';
import {
  CalendarDays,
  Scissors,
  Users,
  DollarSign,
  Clock,
  Sparkles,
  ArrowUpRight,
  MessageSquare,
  CheckCircle2,
  UserCheck,
} from 'lucide-react';

export function SalonDashboard() {
  const navigate = useNavigate();
  const { bookings, updateBookingStatus } = useSalon();
  const { openBookingDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();

  const todayBookings = bookings.filter((b) => b.date === 'Today');
  const nextBooking = todayBookings.find((b) => b.status === 'confirmed' || b.status === 'in_progress') || todayBookings[0];

  const totalRevenueToday = todayBookings
    .filter((b) => b.status === 'completed' || b.status === 'confirmed' || b.status === 'in_progress')
    .reduce((acc, b) => acc + b.price, 0);

  const handleQuickAdvance = async (id: string, currentStatus: string) => {
    if (currentStatus === 'pending') {
      await updateBookingStatus({ id, status: 'confirmed' });
    } else if (currentStatus === 'confirmed') {
      await updateBookingStatus({ id, status: 'in_progress' });
    } else if (currentStatus === 'in_progress') {
      await updateBookingStatus({ id, status: 'completed' });
    }
  };

  return (
    <div className="space-y-6 sm:space-y-8">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              {currentWorkspace.name}
            </h1>
            <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-emerald-50 border border-emerald-200/60 text-[#16A34A] text-xs font-semibold">
              <span className="w-1.5 h-1.5 rounded-full bg-[#16A34A] animate-ping" />
              WhatsApp Booking AI Active
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            {currentWorkspace.area}, {currentWorkspace.city} • Live chair occupancy & WhatsApp appointment stream.
          </p>
        </div>

        <div className="flex items-center gap-2.5 shrink-0">
          <Button
            onClick={() => navigate('/bookings')}
            variant="outline"
            className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-semibold gap-1.5"
          >
            <CalendarDays className="w-4 h-4 text-[#16A34A]" />
            <span>View All Bookings</span>
          </Button>
          <Button
            onClick={() => navigate('/services')}
            className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-bold gap-1.5 shadow-xs"
          >
            <Scissors className="w-4 h-4" />
            <span>Manage Services</span>
          </Button>
        </div>
      </div>

      {/* 4 KPI Cards */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4">
        <KPIStatCard
          title="Bookings Today"
          value={todayBookings.length}
          change="+3 vs yesterday"
          changeType="positive"
          subtitle="6 slots scheduled"
          icon={CalendarDays}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title="Revenue Today"
          value={formatPKR(totalRevenueToday || 14800)}
          change="+18% vs avg"
          changeType="positive"
          subtitle="Grooming & Treatments"
          icon={DollarSign}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title="Customers Today"
          value={16}
          change="+4 new clients"
          changeType="positive"
          subtitle="92% repeat clients"
          icon={Users}
          iconColor="text-blue-600"
        />
        <KPIStatCard
          title="Upcoming Bookings"
          value={5}
          change="Next 48 hrs"
          changeType="neutral"
          subtitle="Autobahn Studio"
          icon={Clock}
          iconColor="text-purple-600"
        />
      </div>

      {/* 3 Additional Cards: Next Booking, Today's Schedule, AI Activity */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {/* Left Column (8 cols): Next Booking Highlight + Today's Schedule */}
        <div className="lg:col-span-8 space-y-6">
          {/* Next Booking Highlight Card */}
          {nextBooking && (
            <Card className="p-6 rounded-2xl border border-slate-200/80 bg-gradient-to-r from-emerald-50/40 via-white to-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div className="space-y-1.5">
                  <div className="flex items-center gap-2">
                    <span className="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
                      Next Up in Studio
                    </span>
                    <span className="text-xs text-slate-400 font-mono">
                      {nextBooking.bookingNumber}
                    </span>
                  </div>
                  <h3 className="text-lg font-bold text-slate-900">
                    {nextBooking.time} — {nextBooking.customerName}
                  </h3>
                  <div className="flex flex-wrap items-center gap-3 text-xs text-slate-600">
                    <span className="font-semibold text-slate-900 flex items-center gap-1">
                      <Scissors className="w-3.5 h-3.5 text-[#16A34A]" />
                      {nextBooking.serviceName}
                    </span>
                    <span className="text-slate-300">•</span>
                    <span className="flex items-center gap-1">
                      <UserCheck className="w-3.5 h-3.5 text-slate-400" />
                      Staff: <strong className="font-semibold text-slate-900">{nextBooking.staffName}</strong>
                    </span>
                    <span className="text-slate-300">•</span>
                    <span className="font-bold text-slate-900">
                      {formatPKR(nextBooking.price)}
                    </span>
                  </div>
                  {nextBooking.notes && (
                    <p className="text-xs text-slate-400 italic mt-1">
                      Note: "{nextBooking.notes}"
                    </p>
                  )}
                </div>

                <div className="flex sm:flex-col items-center sm:items-end gap-2 shrink-0">
                  <span className="capitalize text-xs font-semibold px-2.5 py-1 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
                    {nextBooking.status.replace('_', ' ')}
                  </span>
                  <div className="flex items-center gap-2">
                    <Button
                      size="sm"
                      onClick={() => handleQuickAdvance(nextBooking.id, nextBooking.status)}
                      className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold"
                    >
                      {nextBooking.status === 'pending'
                        ? 'Confirm Booking'
                        : nextBooking.status === 'confirmed'
                        ? 'Check In'
                        : 'Mark Complete'}
                    </Button>
                    <Button
                      size="sm"
                      variant="outline"
                      onClick={() => openBookingDetail(nextBooking.id)}
                      className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs"
                    >
                      Details
                    </Button>
                  </div>
                </div>
              </div>
            </Card>
          )}

          {/* Today's Schedule Table Card */}
          <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
            <CardHeader className="p-6 border-b border-slate-100 bg-white flex flex-row items-center justify-between">
              <div>
                <CardTitle className="text-base font-bold text-slate-900 flex items-center gap-2">
                  <CalendarDays className="w-4 h-4 text-[#16A34A]" />
                  Today's Appointment Schedule ({todayBookings.length})
                </CardTitle>
                <p className="text-xs text-slate-400 mt-0.5">
                  Sequential timeline of clients scheduled at {currentWorkspace.name} today.
                </p>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/bookings')}
                className="text-xs text-[#16A34A] hover:text-[#15803D] hover:bg-emerald-50 gap-1 rounded-lg"
              >
                <span>Full Bookings</span>
                <ArrowUpRight className="w-3.5 h-3.5" />
              </Button>
            </CardHeader>

            <CardContent className="p-0">
              <div className="divide-y divide-slate-100 overflow-x-auto">
                {todayBookings.map((b) => (
                  <div
                    key={b.id}
                    onClick={() => openBookingDetail(b.id)}
                    className="p-4 hover:bg-slate-50/70 transition-colors flex items-center justify-between gap-4 cursor-pointer"
                  >
                    <div className="flex items-center gap-3.5 min-w-0">
                      <div className="w-14 text-center shrink-0">
                        <span className="font-bold text-xs text-slate-900 block">
                          {b.time}
                        </span>
                        <span className="text-[10px] text-slate-400 block">
                          {b.durationMinutes}m
                        </span>
                      </div>

                      <div className="min-w-0">
                        <div className="flex items-center gap-2">
                          <h4 className="font-semibold text-xs text-slate-900 truncate">
                            {b.customerName}
                          </h4>
                          <span className="text-[10px] text-slate-400 truncate">
                            {b.customerPhone}
                          </span>
                        </div>
                        <p className="text-xs text-slate-500 truncate">
                          {b.serviceName}
                        </p>
                      </div>
                    </div>

                    <div className="flex items-center gap-4 shrink-0 text-right">
                      <div>
                        <span className="font-bold text-xs text-slate-900 block">
                          {formatPKR(b.price)}
                        </span>
                        <span className="text-[10px] text-slate-400 block">
                          {b.staffName}
                        </span>
                      </div>

                      <span
                        className={`text-[10px] font-bold px-2.5 py-1 rounded-full capitalize ${
                          b.status === 'completed'
                            ? 'bg-emerald-50 text-[#16A34A] border border-emerald-200/60'
                            : b.status === 'in_progress'
                            ? 'bg-purple-50 text-purple-700 border border-purple-200'
                            : b.status === 'confirmed'
                            ? 'bg-amber-50 text-amber-700 border border-amber-200'
                            : 'bg-blue-50 text-blue-700 border border-blue-200'
                        }`}
                      >
                        {b.status.replace('_', ' ')}
                      </span>
                    </div>
                  </div>
                ))}
              </div>
            </CardContent>
          </Card>
        </div>

        {/* Right Column (4 cols): AI WhatsApp Activity */}
        <div className="lg:col-span-4 space-y-6">
          <Card className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div className="flex items-center gap-2">
                <Sparkles className="w-4 h-4 text-[#16A34A]" />
                <CardTitle className="text-xs font-bold uppercase tracking-wider text-slate-700">
                  AI Booking Stream
                </CardTitle>
              </div>
              <span className="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
                Live
              </span>
            </div>

            <p className="text-xs text-slate-500 leading-relaxed">
              Real-time WhatsApp conversations handled by OrderPilot AI for {currentWorkspace.name}.
            </p>

            <div className="space-y-3 pt-1">
              <div className="p-3 rounded-xl bg-slate-50/80 border border-slate-200/80 space-y-1.5 text-xs">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-slate-900">Hamza Khan</span>
                  <span className="text-[10px] text-slate-400">5m ago</span>
                </div>
                <p className="text-slate-600 text-[11px] leading-snug">
                  "Kya Kashif Ali 4:30 PM pe free hain combo cut ke liye?"
                </p>
                <span className="text-[10px] font-semibold text-[#16A34A] flex items-center gap-1 mt-1">
                  <CheckCircle2 className="w-3 h-3" />
                  AI confirmed appointment & slot locked
                </span>
              </div>

              <div className="p-3 rounded-xl bg-slate-50/80 border border-slate-200/80 space-y-1.5 text-xs">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-slate-900">Danial Sheikh</span>
                  <span className="text-[10px] text-slate-400">18m ago</span>
                </div>
                <p className="text-slate-600 text-[11px] leading-snug">
                  "Haircut ke sath charcoal detox wash ka package rate kya hai?"
                </p>
                <span className="text-[10px] font-semibold text-[#16A34A] flex items-center gap-1 mt-1">
                  <CheckCircle2 className="w-3 h-3" />
                  AI quoted PKR 850 combo deal
                </span>
              </div>

              <div className="p-3 rounded-xl bg-slate-50/80 border border-slate-200/80 space-y-1.5 text-xs">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-slate-900">Kamran Akram</span>
                  <span className="text-[10px] text-slate-400">42m ago</span>
                </div>
                <p className="text-slate-600 text-[11px] leading-snug">
                  "Traffic jam hai Saddar me, appointment kal shift kardein."
                </p>
                <span className="text-[10px] font-semibold text-amber-600 flex items-center gap-1 mt-1">
                  <CheckCircle2 className="w-3 h-3" />
                  AI processed cancellation politely
                </span>
              </div>
            </div>

            <div className="pt-3 border-t border-slate-100">
              <Button
                variant="outline"
                onClick={() => navigate('/inbox')}
                className="w-full rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-semibold gap-1.5"
              >
                <MessageSquare className="w-3.5 h-3.5 text-[#16A34A]" />
                <span>Open WhatsApp Inbox</span>
              </Button>
            </div>
          </Card>
        </div>
      </div>
    </div>
  );
}
