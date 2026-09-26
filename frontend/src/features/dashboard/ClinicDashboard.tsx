import { useNavigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Card, CardTitle } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import {
  CalendarDays,
  Users,
  CheckCircle2,
  Clock,
  AlertCircle,
  Settings,
  MessageSquare,
  Sparkles,
} from 'lucide-react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';

export function ClinicDashboard() {
  const navigate = useNavigate();
  const { currentWorkspace } = useWorkspaceStore();

  return (
    <div className="space-y-6 sm:space-y-8">
      {/* Header Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              {currentWorkspace.name}
            </h1>
            <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 border border-slate-200">
              <Sparkles className="w-3 h-3 text-slate-500" />
              Clinic Preview
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Clinic workspace in {currentWorkspace.city || 'Pakistan'}.
          </p>
        </div>

        <div className="flex items-center gap-2">
          <Button
            size="sm"
            variant="outline"
            onClick={() => navigate('/settings')}
            className="gap-1.5 font-semibold text-xs rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50"
          >
            <Settings className="w-3.5 h-3.5" />
            <span>Workspace Settings</span>
          </Button>
        </div>
      </div>

      {/* Honest Non-Operational Notice */}
      <div className="p-4 sm:p-5 rounded-2xl bg-amber-50/80 border border-amber-200/80 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div className="flex items-start gap-3">
          <div className="p-2 rounded-xl bg-amber-100 text-amber-800 shrink-0 mt-0.5 sm:mt-0">
            <AlertCircle className="w-5 h-5 text-amber-700" />
          </div>
          <div>
            <h3 className="text-sm font-bold text-amber-900">
              Clinic Backend Operations Not Active
            </h3>
            <p className="text-xs text-amber-700 mt-0.5 leading-relaxed">
              The automated patient booking and doctor scheduling backend is currently in preview mode for this vertical. Production operational workflows are active for Restaurant workspaces.
            </p>
          </div>
        </div>
        <div className="flex items-center gap-2 shrink-0">
          <Button
            size="sm"
            onClick={() => navigate('/inbox')}
            className="bg-amber-700 hover:bg-amber-800 text-white text-xs font-semibold rounded-xl h-8 gap-1.5"
          >
            <MessageSquare className="w-3.5 h-3.5" />
            <span>WhatsApp Inbox</span>
          </Button>
        </div>
      </div>

      {/* 1. KPIs - Honest Zero/N/A Metrics */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4">
        <KPIStatCard
          title="Appointments Today"
          value={0}
          subtitle="No visits scheduled"
          icon={CalendarDays}
          iconColor="text-slate-400"
        />

        <KPIStatCard
          title="Patients Today"
          value={0}
          subtitle="Unique individuals"
          icon={Users}
          iconColor="text-slate-400"
        />

        <KPIStatCard
          title="Completed Today"
          value={0}
          subtitle="Treated & discharged"
          icon={CheckCircle2}
          iconColor="text-slate-400"
        />

        <KPIStatCard
          title="Upcoming Today"
          value={0}
          subtitle="Awaiting arrival"
          icon={Clock}
          iconColor="text-slate-400"
        />
      </div>

      {/* 2. Honest Schedule & Activity State */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2">
          <Card className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div className="flex items-center gap-2">
                <CalendarDays className="w-4 h-4 text-slate-400" />
                <CardTitle className="text-base font-bold text-slate-900">Today's Appointment Schedule</CardTitle>
              </div>
            </div>
            <div className="py-12 text-center text-slate-400 text-xs">
              <CalendarDays className="w-8 h-8 text-slate-300 mx-auto mb-2" />
              <p className="font-semibold text-slate-600">No Appointments Recorded</p>
              <p className="text-slate-400 text-[11px] mt-1">Live clinic appointments will appear here once the vertical backend is activated.</p>
            </div>
          </Card>
        </div>

        <div>
          <Card className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div className="flex items-center gap-2">
                <MessageSquare className="w-4 h-4 text-slate-400" />
                <CardTitle className="text-base font-bold text-slate-900">Recent WhatsApp Activity</CardTitle>
              </div>
            </div>
            <div className="py-12 text-center text-slate-400 text-xs">
              <MessageSquare className="w-8 h-8 text-slate-300 mx-auto mb-2" />
              <p className="font-semibold text-slate-600">No Recent Activity</p>
              <p className="text-slate-400 text-[11px] mt-1">Inbound patient chats will display here in real-time.</p>
            </div>
          </Card>
        </div>
      </div>
    </div>
  );
}
