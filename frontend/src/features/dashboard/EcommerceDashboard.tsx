import { useNavigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Button } from '../../components/ui/button';
import { Card, CardTitle } from '../../components/ui/card';
import { formatPKR } from '../../lib/utils';
import { useInAppShell } from '../../components/layout/appShellContext';
import {
  ShoppingBag,
  Clock,
  Settings,
  MessageSquare,
  Sparkles,
  AlertCircle,
  Package,
  Users,
} from 'lucide-react';

export function EcommerceDashboard() {
  const inAppShell = useInAppShell();
  const navigate = useNavigate();
  const { currentWorkspace } = useWorkspaceStore();

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6'}>
      {/* Standalone header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-2 border-b border-line">
          <div>
            <div className="flex items-center gap-2.5">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                {currentWorkspace.name}
              </h1>
              <span className="text-xs font-bold px-2.5 py-0.5 rounded-md bg-counter text-ink border border-line">
                <Sparkles className="w-3 h-3 inline-block mr-1 text-ink-muted" />
                Ecommerce Preview
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Store operations in {currentWorkspace.city || 'Pakistan'}.
            </p>
          </div>

          <div className="flex items-center gap-2.5">
            <Button
              size="sm"
              variant="outline"
              onClick={() => navigate('/settings')}
              className="rounded-lg border-line text-ink hover:bg-counter text-xs font-semibold gap-1.5"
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
              E-Commerce Backend Operations Not Active
            </h3>
            <p className="text-xs text-warning mt-0.5 leading-relaxed">
              Product inventory tracking, cart management, and courier dispatch integrations are currently in preview mode for this vertical. Production operations are active for Restaurant workspaces.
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

      {/* 1. KPIs Grid - Honest Zero Metrics */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="Revenue Today"
          value={formatPKR(0)}
          subtitle="Realized orders"
          icon={ShoppingBag}
          iconColor="text-ink-subtle"
        />

        <KPIStatCard
          title="Total Orders"
          value={0}
          subtitle="Orders placed today"
          icon={Package}
          iconColor="text-ink-subtle"
        />

        <KPIStatCard
          title="Customers"
          value={0}
          subtitle="Unique buyers"
          icon={Users}
          iconColor="text-ink-subtle"
        />

        <KPIStatCard
          title="Pending Fulfillment"
          value={0}
          subtitle="Awaiting dispatch"
          icon={Clock}
          iconColor="text-ink-subtle"
        />
      </div>

      {/* 2. Honest Orders & Activity State */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2">
          <Card className="p-6 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-line">
              <div className="flex items-center gap-2">
                <Package className="w-4 h-4 text-ink-subtle" />
                <CardTitle className="text-base font-bold text-ink">Recent Store Orders</CardTitle>
              </div>
            </div>
            <div className="py-12 text-center text-ink-subtle text-xs">
              <Package className="w-8 h-8 text-ink-subtle mx-auto mb-2" />
              <p className="font-semibold text-ink-muted">No Store Orders Recorded</p>
              <p className="text-ink-subtle text-[11px] mt-1">Incoming ecommerce orders will appear here once the vertical backend is activated.</p>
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
              <p className="text-ink-subtle text-[11px] mt-1">Customer shopping queries will display here in real-time.</p>
            </div>
          </Card>
        </div>
      </div>
    </div>
  );
}
