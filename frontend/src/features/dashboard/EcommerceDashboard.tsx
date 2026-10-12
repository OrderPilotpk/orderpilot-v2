import { useNavigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Button } from '../../components/ui/button';
import { Card, CardTitle } from '../../components/ui/card';
import { formatPKR } from '../../lib/utils';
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
  const navigate = useNavigate();
  const { currentWorkspace } = useWorkspaceStore();

  return (
    <div className="space-y-6">
      {/* Welcome & Store Identity Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-2 border-b border-slate-200/80">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              {currentWorkspace.name}
            </h1>
            <span className="text-xs font-bold px-2.5 py-0.5 rounded-md bg-slate-100 text-slate-700 border border-slate-200">
              <Sparkles className="w-3 h-3 inline-block mr-1 text-slate-500" />
              Ecommerce Preview
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Store operations in {currentWorkspace.city || 'Pakistan'}.
          </p>
        </div>

        <div className="flex items-center gap-2.5">
          <Button
            size="sm"
            variant="outline"
            onClick={() => navigate('/settings')}
            className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-semibold gap-1.5"
          >
            <Settings className="w-4 h-4" />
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
              E-Commerce Backend Operations Not Active
            </h3>
            <p className="text-xs text-amber-700 mt-0.5 leading-relaxed">
              Product inventory tracking, cart management, and courier dispatch integrations are currently in preview mode for this vertical. Production operations are active for Restaurant workspaces.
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

      {/* 1. KPIs Grid - Honest Zero Metrics */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="Revenue Today"
          value={formatPKR(0)}
          subtitle="Realized orders"
          icon={ShoppingBag}
          iconColor="text-slate-400"
        />

        <KPIStatCard
          title="Total Orders"
          value={0}
          subtitle="Orders placed today"
          icon={Package}
          iconColor="text-slate-400"
        />

        <KPIStatCard
          title="Customers"
          value={0}
          subtitle="Unique buyers"
          icon={Users}
          iconColor="text-slate-400"
        />

        <KPIStatCard
          title="Pending Fulfillment"
          value={0}
          subtitle="Awaiting dispatch"
          icon={Clock}
          iconColor="text-slate-400"
        />
      </div>

      {/* 2. Honest Orders & Activity State */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2">
          <Card className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div className="flex items-center gap-2">
                <Package className="w-4 h-4 text-slate-400" />
                <CardTitle className="text-base font-bold text-slate-900">Recent Store Orders</CardTitle>
              </div>
            </div>
            <div className="py-12 text-center text-slate-400 text-xs">
              <Package className="w-8 h-8 text-slate-300 mx-auto mb-2" />
              <p className="font-semibold text-slate-600">No Store Orders Recorded</p>
              <p className="text-slate-400 text-[11px] mt-1">Incoming ecommerce orders will appear here once the vertical backend is activated.</p>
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
              <p className="text-slate-400 text-[11px] mt-1">Customer shopping queries will display here in real-time.</p>
            </div>
          </Card>
        </div>
      </div>
    </div>
  );
}
