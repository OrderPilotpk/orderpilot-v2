import { useNavigate } from 'react-router-dom';
import { useClinic } from '../../hooks/useClinic';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { formatPKR } from '../../lib/utils';
import {
  CalendarDays,
  Users,
  CheckCircle2,
  Clock,
  Sparkles,
  ArrowUpRight,
  MessageSquare,
  Bot,
  UserCheck,
  Plus,
  Phone,
} from 'lucide-react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';

export function ClinicDashboard() {
  const navigate = useNavigate();
  const { appointments, staff, isLoading } = useClinic();
  const { openAppointmentDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();

  const confirmedAppointments = appointments.filter((a) => a.status === 'confirmed');
  const checkedInAppointments = appointments.filter((a) => a.status === 'checked_in');
  const completedAppointments = appointments.filter((a) => a.status === 'completed');
  const pendingAppointments = appointments.filter((a) => a.status === 'pending');

  const nextAppointment = appointments.find(
    (a) => a.status === 'confirmed' || a.status === 'pending'
  ) || appointments[0];

  return (
    <div className="space-y-6">
      {/* Header Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              {currentWorkspace.name}
            </h1>
            <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary">
              <Sparkles className="w-3 h-3" />
              Clinic Operations
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Dental consultations, patient scheduling & automated WhatsApp bookings in {currentWorkspace.city}.
          </p>
        </div>

        <div className="flex items-center gap-2">
          <Button
            size="sm"
            onClick={() => navigate('/appointments')}
            className="gap-1.5 font-bold text-xs bg-brand-primary hover:bg-brand-primary-hover text-white shadow-sm"
          >
            <CalendarDays className="w-3.5 h-3.5" />
            <span>Manage Schedule</span>
          </Button>
        </div>
      </div>

      {/* 1. KPIs */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="Appointments Today"
          value={appointments.length}
          change="+15% vs last week"
          changeType="positive"
          subtitle="Scheduled visits"
          icon={CalendarDays}
          iconColor="text-brand-primary"
        />

        <KPIStatCard
          title="Patients Today"
          value={new Set(appointments.map((a) => a.customerId)).size}
          change="+8% new patients"
          changeType="positive"
          subtitle="Unique individuals"
          icon={Users}
          iconColor="text-brand-navy"
        />

        <KPIStatCard
          title="Completed Today"
          value={completedAppointments.length}
          change="On schedule"
          changeType="positive"
          subtitle="Treated & discharged"
          icon={CheckCircle2}
          iconColor="text-status-success"
        />

        <KPIStatCard
          title="Upcoming Today"
          value={confirmedAppointments.length + pendingAppointments.length}
          change="Next at 4:30 PM"
          changeType="neutral"
          subtitle="Awaiting arrival"
          icon={Clock}
          iconColor="text-amber-500"
        />
      </div>

      {/* 2. Main Grid: Next Appointment Hero & WhatsApp AI Live Activity */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Left 2 Cols: Next Appointment Hero & Schedule Overview */}
        <div className="lg:col-span-2 space-y-6">
          {/* Next Up Hero Card */}
          {nextAppointment && (
            <Card className="p-5 bg-gradient-to-br from-white to-brand-bg/60 border-brand-primary/30 shadow-subtle relative overflow-hidden">
              <div className="absolute top-0 right-0 w-32 h-32 bg-brand-primary/5 rounded-full -mr-10 -mt-10 blur-xl pointer-events-none" />
              <div className="flex items-center justify-between pb-3 border-b border-brand-border/80">
                <div className="flex items-center gap-2">
                  <span className="relative flex h-2.5 w-2.5">
                    <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-brand-primary opacity-75"></span>
                    <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-brand-primary"></span>
                  </span>
                  <span className="text-xs font-bold uppercase tracking-wider text-brand-navy">
                    Next Patient Up
                  </span>
                </div>
                <span className="text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 capitalize">
                  {nextAppointment.status}
                </span>
              </div>

              <div className="mt-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                  <h3 className="text-lg font-bold text-brand-navy">
                    {nextAppointment.customerName}
                  </h3>
                  <p className="text-xs text-brand-slate font-medium mt-0.5">
                    {nextAppointment.serviceName} • {nextAppointment.durationMinutes} mins
                  </p>
                  <div className="flex items-center gap-3 mt-2 text-xs text-brand-muted">
                    <span className="flex items-center gap-1 font-semibold text-brand-navy">
                      <Clock className="w-3.5 h-3.5 text-brand-primary" />
                      {nextAppointment.time}
                    </span>
                    <span>•</span>
                    <span className="flex items-center gap-1">
                      <UserCheck className="w-3.5 h-3.5 text-brand-primary" />
                      {nextAppointment.staffName}
                    </span>
                  </div>
                </div>

                <div className="flex items-center gap-2">
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => openAppointmentDetail(nextAppointment.id)}
                    className="text-xs bg-white h-9"
                  >
                    View Details
                  </Button>
                </div>
              </div>
            </Card>
          )}

          {/* Today's Schedule Timeline */}
          <Card className="p-5 space-y-4">
            <div className="flex items-center justify-between pb-2 border-b border-brand-border">
              <div className="flex items-center gap-2">
                <CalendarDays className="w-4 h-4 text-brand-primary" />
                <CardTitle className="text-sm">Today's Appointment Schedule</CardTitle>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/appointments')}
                className="text-xs text-brand-primary hover:text-brand-primary-hover p-0 h-auto font-semibold flex items-center gap-1"
              >
                <span>View all</span>
                <ArrowUpRight className="w-3.5 h-3.5" />
              </Button>
            </div>

            <div className="divide-y divide-brand-border/70">
              {appointments.slice(0, 4).map((apt) => (
                <div
                  key={apt.id}
                  onClick={() => openAppointmentDetail(apt.id)}
                  className="py-3 flex items-center justify-between hover:bg-brand-bg/60 px-2 rounded-lg transition-colors cursor-pointer text-xs"
                >
                  <div className="flex items-center gap-3">
                    <div className="w-16 font-mono font-bold text-brand-navy">
                      {apt.time}
                    </div>
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="font-bold text-brand-navy">{apt.customerName}</span>
                        <span className="text-[10px] text-brand-muted">({apt.appointmentNumber})</span>
                      </div>
                      <p className="text-[11px] text-brand-muted mt-0.5">
                        {apt.serviceName} • {apt.staffName}
                      </p>
                    </div>
                  </div>

                  <div className="flex items-center gap-2">
                    <span
                      className={`text-[10px] font-bold px-2 py-0.5 rounded-full capitalize ${
                        apt.status === 'completed'
                          ? 'bg-status-success-bg text-status-success-text'
                          : apt.status === 'checked_in'
                          ? 'bg-purple-100 text-purple-800'
                          : apt.status === 'confirmed'
                          ? 'bg-amber-100 text-amber-800'
                          : 'bg-blue-100 text-blue-800'
                      }`}
                    >
                      {apt.status.replace('_', ' ')}
                    </span>
                  </div>
                </div>
              ))}
            </div>
          </Card>
        </div>

        {/* Right Col: WhatsApp AI Live Activity & On-duty Doctors */}
        <div className="space-y-6">
          {/* WhatsApp AI Activity Box */}
          <Card className="p-5 space-y-3 bg-white">
            <div className="flex items-center justify-between pb-2 border-b border-brand-border">
              <div className="flex items-center gap-2">
                <Bot className="w-4 h-4 text-brand-primary" />
                <CardTitle className="text-sm">WhatsApp AI Booking Assistant</CardTitle>
              </div>
              <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
                Live
              </span>
            </div>

            <p className="text-xs text-brand-muted leading-relaxed">
              OrderPilot AI automatically handles dental queries, checks doctor availability, and reserves appointment slots.
            </p>

            {/* Conversation Snippet */}
            <div className="p-3 rounded-xl bg-brand-bg/80 border border-brand-border space-y-2 text-xs">
              <div className="flex items-center justify-between">
                <span className="font-bold text-brand-navy">Sara Ahmed</span>
                <span className="text-[10px] text-brand-muted">Just now</span>
              </div>
              <p className="text-brand-slate text-[11px] bg-white p-2 rounded-lg border border-brand-border/60">
                "kal evening Teeth Cleaning ke liye appointment mil sakti hai?"
              </p>
              <p className="text-brand-primary text-[11px] font-medium bg-brand-primary-light/40 p-2 rounded-lg border border-brand-primary/20">
                "Done! Kal 04:30 PM Dr. Ahmed Raza ke saath Teeth Cleaning confirm kar di gayi hai."
              </p>
            </div>

            <Button
              variant="outline"
              size="sm"
              onClick={() => navigate('/inbox')}
              className="w-full text-xs font-semibold gap-1.5 h-8"
            >
              <MessageSquare className="w-3.5 h-3.5 text-brand-primary" />
              <span>Open WhatsApp Inbox</span>
            </Button>
          </Card>

          {/* On-Duty Doctors / Staff Card */}
          <Card className="p-5 space-y-3">
            <div className="flex items-center justify-between pb-2 border-b border-brand-border">
              <div className="flex items-center gap-2">
                <UserCheck className="w-4 h-4 text-brand-primary" />
                <CardTitle className="text-sm">Doctors & Staff On Duty</CardTitle>
              </div>
            </div>

            <div className="divide-y divide-brand-border/60">
              {staff.map((doc) => (
                <div key={doc.id} className="py-2.5 flex items-center justify-between text-xs">
                  <div>
                    <h5 className="font-bold text-brand-navy">{doc.name}</h5>
                    <p className="text-[11px] text-brand-muted">{doc.role}</p>
                  </div>
                  <span className="inline-flex items-center gap-1 text-[10px] font-semibold text-status-success-text px-2 py-0.5 rounded-full bg-status-success-bg">
                    <span className="w-1.5 h-1.5 rounded-full bg-status-success" />
                    Available
                  </span>
                </div>
              ))}
            </div>
          </Card>
        </div>
      </div>
    </div>
  );
}
