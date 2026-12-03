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
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
              Platform Overview
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
              Control Tower
            </span>
          </div>
          <p className="text-sm text-ink-muted mt-1">
            Real-time analytics for multi-tenant businesses, system revenue, message volume, and infrastructure services.
          </p>
        </div>

        <button
          onClick={handleRefresh}
          className="inline-flex items-center gap-2 px-4 py-2.5 text-xs font-semibold text-ink bg-paper hover:bg-counter rounded-lg transition-all border border-line shadow-subtle shrink-0"
        >
          <RefreshCw className="w-3.5 h-3.5 text-accent" />
          Refresh Stats
        </button>
      </div>

      {/* KPI Stat Cards Grid */}
      {isOverviewLoading ? (
        <Card className="flex items-center justify-center py-12 rounded-2xl border border-line bg-paper">
          <Loader2 className="w-6 h-6 animate-spin text-accent" />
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
            iconColor="text-accent"
          />

          <KPIStatCard
            title="Platform Revenue"
            value={`PKR ${(kpis?.total_revenue || 0).toLocaleString()}`}
            subtitle={`${kpis?.total_orders || 0} completed orders`}
            icon={CircleDollarSign}
            iconColor="text-accent-strong"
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
            iconColor="text-warning"
          />
        </div>
      )}

      {/* Infrastructure Services Health Board */}
      <Card className="p-6 sm:p-7 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-5">
        <div className="flex items-center justify-between border-b border-line pb-4">
          <div className="flex items-center gap-2">
            <ShieldCheck className="w-5 h-5 text-accent" />
            <h2 className="text-base font-bold text-ink">Infrastructure Services Health</h2>
          </div>
          <span className="text-xs font-medium text-ink-subtle">
            Updated: {health?.timestamp ? new Date(health.timestamp).toLocaleTimeString() : 'Just now'}
          </span>
        </div>

        {isHealthLoading ? (
          <div className="flex items-center justify-center py-8">
            <Loader2 className="w-5 h-5 animate-spin text-accent" />
          </div>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div className="p-4 rounded-2xl bg-counter border border-line space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-ink">Backend API</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-accent bg-accent-soft px-2.5 py-0.5 rounded-full border border-accent/30">
                  <CheckCircle2 className="w-3 h-3" /> Healthy
                </span>
              </div>
              <p className="text-xs text-ink-subtle">PHP {health?.services?.backend_api?.php_version || '8.2'}</p>
            </div>

            <div className="p-4 rounded-2xl bg-counter border border-line space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-ink">Database Engine</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-accent bg-accent-soft px-2.5 py-0.5 rounded-full border border-accent/30">
                  <CheckCircle2 className="w-3 h-3" /> Healthy
                </span>
              </div>
              <p className="text-xs text-ink-subtle">Driver: {health?.services?.database?.driver || 'sqlite'}</p>
            </div>

            <div className="p-4 rounded-2xl bg-counter border border-line space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-ink">Baileys Gateway</span>
                <span
                  className={`inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full border ${
                    health?.services?.wa_gateway?.status === 'healthy'
                      ? 'bg-accent-soft text-accent border-accent/30'
                      : 'bg-warning-soft text-warning border-warning/30'
                  }`}
                >
                  <Radio className="w-3 h-3" /> {health?.services?.wa_gateway?.status || 'Active'}
                </span>
              </div>
              <p className="text-xs text-ink-subtle">Node WebSocket Port 3001</p>
            </div>

            <div className="p-4 rounded-2xl bg-counter border border-line space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-ink">Gemini AI Engine</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-accent bg-accent-soft px-2.5 py-0.5 rounded-full border border-accent/30">
                  <Cpu className="w-3 h-3" /> Operational
                </span>
              </div>
              <p className="text-xs text-ink-subtle">Model: {health?.services?.ai_engine?.model || 'gemini-3.6-flash'}</p>
            </div>
          </div>
        )}
      </Card>

      {/* Recently Onboarded Businesses Table */}
      <Card className="p-6 sm:p-7 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-5">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-bold text-ink">Recently Onboarded Tenant Stores</h2>
          <span className="text-xs text-ink-subtle font-medium">{recentBusinesses.length} Recent Stores</span>
        </div>

        {recentBusinesses.length === 0 ? (
          <p className="text-xs text-ink-subtle py-8 text-center">No tenant businesses onboarded yet.</p>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow className="border-b border-line bg-counter">
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Store Name</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Vertical</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Status</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">AI Bot</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6 text-right">Created Date</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody className="divide-y divide-line">
                {recentBusinesses.map((b) => (
                  <TableRow key={b.id} className="hover:bg-counter transition-colors">
                    <TableCell className="font-semibold text-ink py-4 px-6">{b.name}</TableCell>
                    <TableCell className="capitalize text-ink-muted font-medium py-4 px-6">{b.type}</TableCell>
                    <TableCell className="py-4 px-6">
                      <span
                        className={`inline-flex px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${
                          b.is_active
                            ? 'bg-accent-soft text-accent border-accent/30'
                            : 'bg-danger-soft text-danger border-danger/30'
                        }`}
                      >
                        {b.is_active ? 'Active' : 'Suspended'}
                      </span>
                    </TableCell>
                    <TableCell className="py-4 px-6">
                      <span
                        className={`inline-flex px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${
                          b.ai_enabled
                            ? 'bg-accent-soft text-accent border-accent/30'
                            : 'bg-counter text-ink-muted border-line'
                        }`}
                      >
                        {b.ai_enabled ? 'Enabled' : 'Disabled'}
                      </span>
                    </TableCell>
                    <TableCell className="text-right text-ink-subtle text-xs py-4 px-6">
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
