import {
  Building2,
  Users,
  CircleDollarSign,
  MessageSquare,
  ShieldCheck,
  Radio,
  Cpu,
  CheckCircle2,
  Loader2,
  RefreshCw,
} from 'lucide-react';
import { useSuperAdminOverview, useSuperAdminHealth } from '../../hooks/useSuperAdmin';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card } from '../../components/ui/card';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';

export function SuperAdminDashboard() {
  const { data: overview, isLoading: isOverviewLoading, refetch: refetchOverview } = useSuperAdminOverview();
  const { data: health, isLoading: isHealthLoading, refetch: refetchHealth } = useSuperAdminHealth();

  const kpis = overview?.kpis;
  const recentBusinesses = overview?.recent_businesses || [];

  const handleRefresh = () => {
    refetchOverview();
    refetchHealth();
  };

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Platform Overview
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              Control Tower
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Real-time analytics for multi-tenant businesses, system revenue, message volume, and infrastructure services.
          </p>
        </div>

        <button
          onClick={handleRefresh}
          className="inline-flex items-center gap-2 px-4 py-2.5 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 rounded-xl transition-all border border-slate-200 shadow-xs shrink-0"
        >
          <RefreshCw className="w-3.5 h-3.5 text-[#16A34A]" />
          Refresh Stats
        </button>
      </div>

      {/* KPI Stat Cards Grid */}
      {isOverviewLoading ? (
        <Card className="flex items-center justify-center py-12 rounded-2xl border border-slate-200/80 bg-white">
          <Loader2 className="w-6 h-6 animate-spin text-[#16A34A]" />
        </Card>
      ) : (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <KPIStatCard
            title="Total Tenants"
            value={kpis?.total_businesses || 0}
            change={`${kpis?.active_businesses || 0} Active`}
            changeType="positive"
            subtitle={`${kpis?.suspended_businesses || 0} suspended`}
            icon={Building2}
            iconColor="text-[#16A34A]"
          />

          <KPIStatCard
            title="Platform Revenue"
            value={`PKR ${(kpis?.total_revenue || 0).toLocaleString()}`}
            subtitle={`${kpis?.total_orders || 0} completed orders`}
            icon={CircleDollarSign}
            iconColor="text-emerald-600"
          />

          <KPIStatCard
            title="Messages Processed"
            value={(kpis?.total_messages || 0).toLocaleString()}
            change={`${kpis?.ai_automation_rate || 0}% AI`}
            changeType="positive"
            subtitle={`${kpis?.ai_messages || 0} bot | ${kpis?.human_messages || 0} staff`}
            icon={MessageSquare}
            iconColor="text-blue-600"
          />

          <KPIStatCard
            title="Registered Users"
            value={kpis?.total_users || 0}
            subtitle="User accounts"
            icon={Users}
            iconColor="text-amber-600"
          />
        </div>
      )}

      {/* Infrastructure Services Health Board */}
      <Card className="p-6 sm:p-7 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-5">
        <div className="flex items-center justify-between border-b border-slate-100 pb-4">
          <div className="flex items-center gap-2">
            <ShieldCheck className="w-5 h-5 text-[#16A34A]" />
            <h2 className="text-base font-bold text-slate-900">Infrastructure Services Health</h2>
          </div>
          <span className="text-xs font-medium text-slate-400">
            Updated: {health?.timestamp ? new Date(health.timestamp).toLocaleTimeString() : 'Just now'}
          </span>
        </div>

        {isHealthLoading ? (
          <div className="flex items-center justify-center py-8">
            <Loader2 className="w-5 h-5 animate-spin text-[#16A34A]" />
          </div>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div className="p-4 rounded-2xl bg-slate-50/70 border border-slate-100 space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-slate-900">Backend API</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#16A34A] bg-emerald-50 px-2.5 py-0.5 rounded-full border border-emerald-200/60">
                  <CheckCircle2 className="w-3 h-3" /> Healthy
                </span>
              </div>
              <p className="text-xs text-slate-400">PHP {health?.services?.backend_api?.php_version || '8.2'}</p>
            </div>

            <div className="p-4 rounded-2xl bg-slate-50/70 border border-slate-100 space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-slate-900">Database Engine</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#16A34A] bg-emerald-50 px-2.5 py-0.5 rounded-full border border-emerald-200/60">
                  <CheckCircle2 className="w-3 h-3" /> Healthy
                </span>
              </div>
              <p className="text-xs text-slate-400">Driver: {health?.services?.database?.driver || 'sqlite'}</p>
            </div>

            <div className="p-4 rounded-2xl bg-slate-50/70 border border-slate-100 space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-slate-900">Baileys Gateway</span>
                <span
                  className={`inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full border ${
                    health?.services?.wa_gateway?.status === 'healthy'
                      ? 'bg-emerald-50 text-[#16A34A] border-emerald-200/60'
                      : 'bg-amber-50 text-amber-700 border-amber-200/80'
                  }`}
                >
                  <Radio className="w-3 h-3" /> {health?.services?.wa_gateway?.status || 'Active'}
                </span>
              </div>
              <p className="text-xs text-slate-400">Node WebSocket Port 3001</p>
            </div>

            <div className="p-4 rounded-2xl bg-slate-50/70 border border-slate-100 space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-slate-900">Gemini AI Engine</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#16A34A] bg-emerald-50 px-2.5 py-0.5 rounded-full border border-emerald-200/60">
                  <Cpu className="w-3 h-3" /> Operational
                </span>
              </div>
              <p className="text-xs text-slate-400">Model: {health?.services?.ai_engine?.model || 'gemini-3.6-flash'}</p>
            </div>
          </div>
        )}
      </Card>

      {/* Recently Onboarded Businesses Table */}
      <Card className="p-6 sm:p-7 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-5">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-bold text-slate-900">Recently Onboarded Tenant Stores</h2>
          <span className="text-xs text-slate-400 font-medium">{recentBusinesses.length} Recent Stores</span>
        </div>

        {recentBusinesses.length === 0 ? (
          <p className="text-xs text-slate-400 py-8 text-center">No tenant businesses onboarded yet.</p>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow className="border-b border-slate-200/80 bg-slate-50/70">
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">Store Name</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">Vertical</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">Status</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">AI Bot</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6 text-right">Created Date</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody className="divide-y divide-slate-100">
                {recentBusinesses.map((b) => (
                  <TableRow key={b.id} className="hover:bg-slate-50/70 transition-colors">
                    <TableCell className="font-semibold text-slate-900 py-4 px-6">{b.name}</TableCell>
                    <TableCell className="capitalize text-slate-600 font-medium py-4 px-6">{b.type}</TableCell>
                    <TableCell className="py-4 px-6">
                      <span
                        className={`inline-flex px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${
                          b.is_active
                            ? 'bg-emerald-50 text-[#16A34A] border-emerald-200/60'
                            : 'bg-rose-50 text-rose-700 border-rose-200/80'
                        }`}
                      >
                        {b.is_active ? 'Active' : 'Suspended'}
                      </span>
                    </TableCell>
                    <TableCell className="py-4 px-6">
                      <span
                        className={`inline-flex px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${
                          b.ai_enabled
                            ? 'bg-emerald-50 text-[#16A34A] border-emerald-200/60'
                            : 'bg-slate-50 text-slate-600 border-slate-200/80'
                        }`}
                      >
                        {b.ai_enabled ? 'Enabled' : 'Disabled'}
                      </span>
                    </TableCell>
                    <TableCell className="text-right text-slate-400 text-xs py-4 px-6">
                      {b.created_at ? new Date(b.created_at).toLocaleDateString() : 'N/A'}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )}
      </Card>
    </div>
  );
}
