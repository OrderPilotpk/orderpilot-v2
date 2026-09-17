import { useNavigate } from 'react-router-dom';
import { useClinic } from '../../hooks/useClinic';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Card, CardHeader, CardTitle } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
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
} from 'lucide-react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';

export function ClinicDashboard() {
  const navigate = useNavigate();
  const { appointments, staff } = useClinic();
  const { openAppointmentDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();

  const confirmedAppointments = appointments.filter((a) => a.status === 'confirmed');
  const completedAppointments = appointments.filter((a) => a.status === 'completed');
  const pendingAppointments = appointments.filter((a) => a.status === 'pending');

  const nextAppointment = appointments.find(
    (a) => a.status === 'confirmed' || a.status === 'pending'
  ) || appointments[0];

  return (
    <div className="space-y-6 sm:space-y-8">
      {/* Header Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              {currentWorkspace.name}
            </h1>
            <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              <Sparkles className="w-3 h-3" />
              Clinic Operations
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Dental consultations, patient scheduling & automated WhatsApp bookings in {currentWorkspace.city}.
          </p>
        </div>

        <div className="flex items-center gap-2">
          <Button
            size="sm"
            onClick={() => navigate('/appointments')}
            className="gap-1.5 font-semibold text-xs rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white shadow-xs"
          >
            <CalendarDays className="w-3.5 h-3.5" />
            <span>Manage Schedule</span>
          </Button>
        </div>
      </div>

      {/* 1. KPIs */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4">
        <KPIStatCard
          title="Appointments Today"
          value={appointments.length}
          change="+15% vs last week"
          changeType="positive"
          subtitle="Scheduled visits"
          icon={CalendarDays}
          iconColor="text-[#16A34A]"
        />

        <KPIStatCard
          title="Patients Today"
          value={new Set(appointments.map((a) => a.customerId)).size}
          change="+8% new patients"
          changeType="positive"
          subtitle="Unique individuals"
          icon={Users}
          iconColor="text-blue-600"
        />

        <KPIStatCard
          title="Completed Today"
          value={completedAppointments.length}
          change="On schedule"
          changeType="positive"
          subtitle="Treated & discharged"
          icon={CheckCircle2}
          iconColor="text-[#16A34A]"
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
            <Card className="p-6 rounded-2xl bg-gradient-to-br from-white to-emerald-50/20 border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] relative overflow-hidden">
              <div className="flex items-center justify-between pb-3 border-b border-slate-100">
                <div className="flex items-center gap-2">
                  <span className="relative flex h-2.5 w-2.5">
                    <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-[#16A34A] opacity-75"></span>
                    <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-[#16A34A]"></span>
                  </span>
                  <span className="text-xs font-bold uppercase tracking-wider text-slate-700">
                    Next Patient Up
                  </span>
                </div>
                <span className="text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200 capitalize">
                  {nextAppointment.status}
                </span>
              </div>

              <div className="mt-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                  <h3 className="text-lg font-bold text-slate-900">
                    {nextAppointment.customerName}
                  </h3>
                  <p className="text-xs text-slate-600 font-medium mt-0.5">
                    {nextAppointment.serviceName} • {nextAppointment.durationMinutes} mins
                  </p>
                  <div className="flex items-center gap-3 mt-2 text-xs text-slate-500">
                    <span className="flex items-center gap-1 font-semibold text-slate-900">
                      <Clock className="w-3.5 h-3.5 text-[#16A34A]" />
                      {nextAppointment.time}
                    </span>
                    <span className="text-slate-300">•</span>
                    <span className="flex items-center gap-1">
                      <UserCheck className="w-3.5 h-3.5 text-[#16A34A]" />
                      {nextAppointment.staffName}
                    </span>
                  </div>
                </div>

                <div className="flex items-center gap-2">
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => openAppointmentDetail(nextAppointment.id)}
                    className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs h-9"
                  >
                    View Details
                  </Button>
                </div>
              </div>
            </Card>
          )}

          {/* Today's Schedule Timeline */}
          <Card className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div className="flex items-center gap-2">
                <CalendarDays className="w-4 h-4 text-[#16A34A]" />
                <CardTitle className="text-base font-bold text-slate-900">Today's Appointment Schedule</CardTitle>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/appointments')}
                className="text-xs text-[#16A34A] hover:text-[#15803D] hover:bg-emerald-50 p-0 h-auto font-semibold flex items-center gap-1"
              >
                <span>View all</span>
                <ArrowUpRight className="w-3.5 h-3.5" />
              </Button>
            </div>

            <div className="divide-y divide-slate-100">
              {appointments.slice(0, 4).map((apt) => (
                <div
                  key={apt.id}
                  onClick={() => openAppointmentDetail(apt.id)}
                  className="py-3.5 flex items-center justify-between hover:bg-slate-50/70 px-3 rounded-xl transition-colors cursor-pointer text-xs"
                >
                  <div className="flex items-center gap-3">
                    <div className="w-16 font-mono font-bold text-slate-900">
                      {apt.time}
                    </div>
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="font-bold text-slate-900">{apt.customerName}</span>
                        <span className="text-[10px] text-slate-400 font-mono">({apt.appointmentNumber})</span>
                      </div>
                      <p className="text-[11px] text-slate-500 mt-0.5">
                        {apt.serviceName} • {apt.staffName}
                      </p>
                    </div>
                  </div>

                  <div className="flex items-center gap-2">
                    <span
                      className={`text-[10px] font-bold px-2.5 py-1 rounded-full capitalize ${
                        apt.status === 'completed'
                          ? 'bg-emerald-50 text-[#16A34A] border border-emerald-200/60'
                          : apt.status === 'checked_in'
                          ? 'bg-purple-50 text-purple-700 border border-purple-200'
                          : apt.status === 'confirmed'
                          ? 'bg-amber-50 text-amber-700 border border-amber-200'
                          : 'bg-blue-50 text-blue-700 border border-blue-200'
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
          <Card className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div className="flex items-center gap-2">
                <Bot className="w-4 h-4 text-[#16A34A]" />
                <CardTitle className="text-base font-bold text-slate-900">WhatsApp AI Assistant</CardTitle>
              </div>
              <span className="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
                Live
              </span>
            </div>

            <p className="text-xs text-slate-500 leading-relaxed">
              OrderPilot AI automatically handles dental queries, checks doctor availability, and reserves appointment slots.
            </p>

            {/* Conversation Snippet */}
            <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/80 space-y-2 text-xs">
              <div className="flex items-center justify-between">
                <span className="font-bold text-slate-900">Sara Ahmed</span>
                <span className="text-[10px] text-slate-400">Just now</span>
              </div>
              <p className="text-slate-600 text-[11px] bg-white p-2.5 rounded-lg border border-slate-200/70">
                "kal evening Teeth Cleaning ke liye appointment mil sakti hai?"
              </p>
              <p className="text-[#16A34A] text-[11px] font-medium bg-emerald-50 p-2.5 rounded-lg border border-emerald-200/60">
                "Done! Kal 04:30 PM Dr. Ahmed Raza ke saath Teeth Cleaning confirm kar di gayi hai."
              </p>
            </div>

            <Button
              variant="outline"
              size="sm"
              onClick={() => navigate('/inbox')}
              className="w-full rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-semibold gap-1.5 h-9"
            >
              <MessageSquare className="w-3.5 h-3.5 text-[#16A34A]" />
              <span>Open WhatsApp Inbox</span>
            </Button>
          </Card>

          {/* On-Duty Doctors / Staff Card */}
          <Card className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div className="flex items-center gap-2">
                <UserCheck className="w-4 h-4 text-[#16A34A]" />
                <CardTitle className="text-base font-bold text-slate-900">Doctors & Staff On Duty</CardTitle>
              </div>
            </div>

            <div className="divide-y divide-slate-100">
              {staff.map((doc) => (
                <div key={doc.id} className="py-2.5 flex items-center justify-between text-xs">
                  <div>
                    <h5 className="font-bold text-slate-900">{doc.name}</h5>
                    <p className="text-[11px] text-slate-400">{doc.role}</p>
                  </div>
                  <span className="inline-flex items-center gap-1 text-[10px] font-semibold text-[#16A34A] px-2.5 py-0.5 rounded-full bg-emerald-50 border border-emerald-200/60">
                    <span className="w-1.5 h-1.5 rounded-full bg-[#16A34A]" />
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
