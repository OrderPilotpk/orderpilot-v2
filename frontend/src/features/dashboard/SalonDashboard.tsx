import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useSalon } from '../../hooks/useSalon';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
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
  AlertCircle,
  Plus,
  Phone,
  UserCheck,
} from 'lucide-react';

interface KPIStatCardProps {
  title: string;
  value: string | number;
  change: string;
  changeType: 'positive' | 'negative' | 'neutral';
  subtitle: string;
  icon: any;
  iconColor: string;
}

function KPIStatCard({
  title,
  value,
  change,
  changeType,
  subtitle,
  icon: Icon,
  iconColor,
}: KPIStatCardProps) {
  return (
    <Card className="p-5 relative overflow-hidden transition-all duration-150 hover:shadow-subtle">
      <div className="flex items-center justify-between">
        <span className="text-xs font-semibold uppercase tracking-wider text-brand-muted">
          {title}
        </span>
        <div className={`p-2 rounded-xl bg-brand-bg ${iconColor}`}>
          <Icon className="w-5 h-5" />
        </div>
      </div>
      <div className="mt-3 flex items-baseline gap-2">
        <span className="text-2xl sm:text-3xl font-bold tracking-tight text-brand-navy">
          {value}
        </span>
        <span
          className={`inline-flex items-center text-xs font-semibold ${
            changeType === 'positive'
              ? 'text-status-success-text'
              : changeType === 'negative'
              ? 'text-status-danger-text'
              : 'text-brand-muted'
          }`}
        >
          {change}
        </span>
      </div>
      <p className="text-xs text-brand-muted mt-1">{subtitle}</p>
    </Card>
  );
}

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
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              {currentWorkspace.name}
            </h1>
            <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-status-success-bg text-status-success-text text-xs font-semibold">
              <span className="w-1.5 h-1.5 rounded-full bg-status-success animate-ping" />
              WhatsApp Booking AI Active
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            {currentWorkspace.area}, {currentWorkspace.city} • Live chair occupancy & WhatsApp appointment stream.
          </p>
        </div>

        <div className="flex items-center gap-2.5 shrink-0">
          <Button
            onClick={() => navigate('/bookings')}
            variant="outline"
            className="text-xs font-semibold gap-1.5"
          >
            <CalendarDays className="w-4 h-4 text-brand-primary" />
            <span>View All Bookings</span>
          </Button>
          <Button
            onClick={() => navigate('/services')}
            className="text-xs font-bold gap-1.5"
          >
            <Scissors className="w-4 h-4" />
            <span>Manage Services</span>
          </Button>
        </div>
      </div>

      {/* 4 KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="Bookings Today"
          value={todayBookings.length}
          change="+3 vs yesterday"
          changeType="positive"
          subtitle="6 slots scheduled"
          icon={CalendarDays}
          iconColor="text-brand-primary"
        />
        <KPIStatCard
          title="Revenue Today"
          value={formatPKR(totalRevenueToday || 14800)}
          change="+18% vs avg"
          changeType="positive"
          subtitle="Grooming & Treatments"
          icon={DollarSign}
          iconColor="text-emerald-600"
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
            <Card className="p-5 border-l-4 border-l-brand-primary bg-gradient-to-r from-emerald-50/40 via-white to-white">
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div className="space-y-1.5">
                  <div className="flex items-center gap-2">
                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-brand-primary-light text-brand-primary-hover">
                      Next Up in Studio
                    </span>
                    <span className="text-xs text-brand-muted font-mono">
                      {nextBooking.bookingNumber}
                    </span>
                  </div>
                  <h3 className="text-lg font-bold text-brand-navy">
                    {nextBooking.time} — {nextBooking.customerName}
                  </h3>
                  <div className="flex flex-wrap items-center gap-3 text-xs text-brand-slate">
                    <span className="font-semibold text-brand-navy flex items-center gap-1">
                      <Scissors className="w-3.5 h-3.5 text-brand-primary" />
                      {nextBooking.serviceName}
                    </span>
                    <span>•</span>
                    <span className="flex items-center gap-1">
                      <UserCheck className="w-3.5 h-3.5 text-brand-muted" />
                      Staff: <strong className="font-semibold text-brand-navy">{nextBooking.staffName}</strong>
                    </span>
                    <span>•</span>
                    <span className="font-bold text-brand-navy">
                      {formatPKR(nextBooking.price)}
                    </span>
                  </div>
                  {nextBooking.notes && (
                    <p className="text-xs text-brand-muted italic mt-1">
                      Note: "{nextBooking.notes}"
                    </p>
                  )}
                </div>

                <div className="flex sm:flex-col items-center sm:items-end gap-2 shrink-0">
                  <span className="capitalize text-xs font-semibold px-2.5 py-1 rounded-full bg-status-success-bg text-status-success-text">
                    {nextBooking.status.replace('_', ' ')}
                  </span>
                  <div className="flex items-center gap-2">
                    <Button
                      size="sm"
                      onClick={() => handleQuickAdvance(nextBooking.id, nextBooking.status)}
                      className="text-xs font-semibold"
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
                      className="text-xs"
                    >
                      Details
                    </Button>
                  </div>
                </div>
              </div>
            </Card>
          )}

          {/* Today's Schedule Table Card */}
          <Card className="overflow-hidden">
            <CardHeader className="p-4 border-b border-brand-border bg-white flex flex-row items-center justify-between">
              <div>
                <CardTitle className="text-sm font-bold text-brand-navy flex items-center gap-2">
                  <CalendarDays className="w-4 h-4 text-brand-primary" />
                  Today's Appointment Schedule ({todayBookings.length})
                </CardTitle>
                <p className="text-xs text-brand-muted mt-0.5">
                  Sequential timeline of clients scheduled at {currentWorkspace.name} today.
                </p>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/bookings')}
                className="text-xs text-brand-primary hover:text-brand-primary-hover gap-1"
              >
                <span>Full Bookings</span>
                <ArrowUpRight className="w-3.5 h-3.5" />
              </Button>
            </CardHeader>

            <CardContent className="p-0">
              <div className="divide-y divide-brand-border/70 overflow-x-auto">
                {todayBookings.map((b) => (
                  <div
                    key={b.id}
                    onClick={() => openBookingDetail(b.id)}
                    className="p-3.5 hover:bg-brand-bg/60 transition-colors flex items-center justify-between gap-4 cursor-pointer"
                  >
                    <div className="flex items-center gap-3.5 min-w-0">
                      <div className="w-14 text-center shrink-0">
                        <span className="font-bold text-xs text-brand-navy block">
                          {b.time}
                        </span>
                        <span className="text-[10px] text-brand-muted block">
                          {b.durationMinutes}m
                        </span>
                      </div>

                      <div className="min-w-0">
                        <div className="flex items-center gap-2">
                          <h4 className="font-semibold text-xs text-brand-navy truncate">
                            {b.customerName}
                          </h4>
                          <span className="text-[10px] text-brand-muted truncate">
                            {b.customerPhone}
                          </span>
                        </div>
                        <p className="text-xs text-brand-slate truncate">
                          {b.serviceName}
                        </p>
                      </div>
                    </div>

                    <div className="flex items-center gap-4 shrink-0 text-right">
                      <div>
                        <span className="font-bold text-xs text-brand-navy block">
                          {formatPKR(b.price)}
                        </span>
                        <span className="text-[10px] text-brand-muted block">
                          {b.staffName}
                        </span>
                      </div>

                      <span
                        className={`text-[10px] font-bold px-2 py-0.5 rounded-full capitalize ${
                          b.status === 'completed'
                            ? 'bg-status-success-bg text-status-success-text'
                            : b.status === 'in_progress'
                            ? 'bg-purple-100 text-purple-800'
                            : b.status === 'confirmed'
                            ? 'bg-amber-100 text-amber-800'
                            : 'bg-blue-100 text-blue-800'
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
          <Card className="p-4 space-y-3">
            <div className="flex items-center justify-between pb-2 border-b border-brand-border">
              <div className="flex items-center gap-2">
                <Sparkles className="w-4 h-4 text-brand-primary" />
                <CardTitle className="text-xs font-bold uppercase tracking-wider text-brand-navy">
                  AI Booking Stream
                </CardTitle>
              </div>
              <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
                Live
              </span>
            </div>

            <p className="text-xs text-brand-muted leading-relaxed">
              Real-time WhatsApp conversations handled by OrderPilot AI for {currentWorkspace.name}.
            </p>

            <div className="space-y-2.5 pt-1">
              <div className="p-2.5 rounded-xl bg-brand-bg/70 border border-brand-border space-y-1 text-xs">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-brand-navy">Hamza Khan</span>
                  <span className="text-[10px] text-brand-muted">5m ago</span>
                </div>
                <p className="text-brand-slate text-[11px] leading-snug">
                  "Kya Kashif Ali 4:30 PM pe free hain combo cut ke liye?"
                </p>
                <span className="text-[10px] font-semibold text-brand-primary flex items-center gap-1 mt-1">
                  <CheckCircle2 className="w-3 h-3" />
                  AI confirmed appointment & slot locked
                </span>
              </div>

              <div className="p-2.5 rounded-xl bg-brand-bg/70 border border-brand-border space-y-1 text-xs">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-brand-navy">Danial Sheikh</span>
                  <span className="text-[10px] text-brand-muted">18m ago</span>
                </div>
                <p className="text-brand-slate text-[11px] leading-snug">
                  "Haircut ke sath charcoal detox wash ka package rate kya hai?"
                </p>
                <span className="text-[10px] font-semibold text-brand-primary flex items-center gap-1 mt-1">
                  <CheckCircle2 className="w-3 h-3" />
                  AI quoted PKR 850 combo deal
                </span>
              </div>

              <div className="p-2.5 rounded-xl bg-brand-bg/70 border border-brand-border space-y-1 text-xs">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-brand-navy">Kamran Akram</span>
                  <span className="text-[10px] text-brand-muted">42m ago</span>
                </div>
                <p className="text-brand-slate text-[11px] leading-snug">
                  "Traffic jam hai Saddar me, appointment kal shift kardein."
                </p>
                <span className="text-[10px] font-semibold text-status-warning-text flex items-center gap-1 mt-1">
                  <CheckCircle2 className="w-3 h-3" />
                  AI processed cancellation politely
                </span>
              </div>
            </div>

            <div className="pt-2 border-t border-brand-border">
              <Button
                variant="outline"
                onClick={() => navigate('/inbox')}
                className="w-full text-xs font-semibold gap-1.5"
              >
                <MessageSquare className="w-3.5 h-3.5 text-brand-primary" />
                <span>Open WhatsApp Inbox</span>
              </Button>
            </div>
          </Card>
        </div>
      </div>
    </div>
  );
}
