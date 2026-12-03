import { useNavigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Card, CardTitle } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import {
  FileText,
  Users,
  CheckCircle2,
  Clock,
  Briefcase,
  Settings,
  MessageSquare,
  Sparkles,
  AlertCircle,
} from 'lucide-react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { useInAppShell } from '../../components/layout/appShellContext';

export function AgencyDashboard() {
  const inAppShell = useInAppShell();
  const navigate = useNavigate();
  const { currentWorkspace } = useWorkspaceStore();

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6'}>
      {/* Standalone header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <div>
            <div className="flex items-center gap-2.5">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                {currentWorkspace.name}
              </h1>
              <span className="inline-flex items-center gap-1.5 text-xs font-semibold px-2.5 py-0.5 rounded-full bg-counter text-ink border border-line">
                <Sparkles className="w-3.5 h-3.5 text-ink-muted" />
                Agency Preview
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Agency workspace in {currentWorkspace.city || 'Pakistan'}.
            </p>
          </div>

          <div className="flex items-center gap-2">
            <Button
              size="sm"
              variant="outline"
              onClick={() => navigate('/settings')}
              className="gap-2 font-semibold text-xs rounded-lg border-line text-ink hover:bg-counter h-9"
            >
              <Settings className="w-4 h-4" />
              <span>Workspace Settings</span>
            </Button>
          </div>
        </div>
      )}

      {/* Honest Non-Operational Notice */}
      <div className="p-4 sm:p-5 rounded-2xl bg-warning-soft/80 border border-warning/30 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div className="flex items-start gap-3">
          <div className="p-2 rounded-xl bg-warning-soft text-warning shrink-0 mt-0.5 sm:mt-0">
            <AlertCircle className="w-5 h-5 text-warning" />
          </div>
          <div>
            <h3 className="text-sm font-bold text-warning">
              Agency Backend Operations Not Active
            </h3>
            <p className="text-xs text-warning mt-0.5 leading-relaxed">
              Client proposal tracking, project pipeline, and lead scoring backend are currently in preview mode for this vertical. Production operations are active for Restaurant workspaces.
            </p>
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2 shrink-0">
          {inAppShell && (
            <Button
              size="sm"
              variant="outline"
              onClick={() => navigate('/settings')}
              className="gap-1.5 font-semibold text-xs rounded-lg border-warning/40 bg-paper text-ink hover:bg-counter h-8"
            >
              <Settings className="w-3.5 h-3.5" />
              <span>Workspace Settings</span>
            </Button>
          )}
          <Button
            size="sm"
            onClick={() => navigate('/inbox')}
            className="bg-amber-700 hover:bg-amber-800 text-white text-xs font-semibold rounded-lg h-8 gap-1.5"
          >
            <MessageSquare className="w-3.5 h-3.5" />
            <span>WhatsApp Inbox</span>
          </Button>
        </div>
      </div>

      {/* 1. KPIs - Honest Zero Metrics */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="New Inquiries"
          value={0}
          subtitle="Awaiting response"
          icon={FileText}
          iconColor="text-ink-subtle"
        />

        <KPIStatCard
          title="Customers"
          value={0}
          subtitle="Active clients"
          icon={Users}
          iconColor="text-ink-subtle"
        />

        <KPIStatCard
          title="Qualified Deals"
          value={0}
          subtitle="Proposals open"
          icon={CheckCircle2}
          iconColor="text-ink-subtle"
        />

        <KPIStatCard
          title="Avg Response Time"
          value="N/A"
          subtitle="Direct WhatsApp"
          icon={Clock}
          iconColor="text-ink-subtle"
        />
      </div>

      {/* 2. Honest Inquiries & Activity State */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2">
          <Card className="p-6 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-line">
              <div className="flex items-center gap-2">
                <FileText className="w-4 h-4 text-ink-subtle" />
                <CardTitle className="text-base font-bold text-ink">Recent Lead Inquiries</CardTitle>
              </div>
            </div>
            <div className="py-12 text-center text-ink-subtle text-xs">
              <FileText className="w-8 h-8 text-ink-subtle mx-auto mb-2" />
              <p className="font-semibold text-ink-muted">No Inquiries Recorded</p>
              <p className="text-ink-subtle text-[11px] mt-1">Client leads will appear here once the vertical backend is activated.</p>
            </div>
          </Card>
        </div>

        <div>
          <Card className="p-6 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-line">
              <div className="flex items-center gap-2">
                <MessageSquare className="w-4 h-4 text-ink-subtle" />
                <CardTitle className="text-base font-bold text-ink">Recent WhatsApp Activity</CardTitle>
              </div>
            </div>
            <div className="py-12 text-center text-ink-subtle text-xs">
              <MessageSquare className="w-8 h-8 text-ink-subtle mx-auto mb-2" />
              <p className="font-semibold text-ink-muted">No Recent Activity</p>
              <p className="text-ink-subtle text-[11px] mt-1">Inbound client messages will display here in real-time.</p>
            </div>
          </Card>
        </div>
      </div>
    </div>
  );
}
