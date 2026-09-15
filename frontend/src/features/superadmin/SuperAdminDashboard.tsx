import {
  Building2,
  Users,
  CircleDollarSign,
  MessageSquare,
  ShieldCheck,
  Radio,
  Cpu,
  CheckCircle2,
  AlertTriangle,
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
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Platform Overview
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary-hover">
              Control Tower
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Real-time analytics for multi-tenant businesses, system revenue, message volume, and infrastructure services.
          </p>
        </div>

        <button
          onClick={handleRefresh}
          className="inline-flex items-center gap-2 px-4 py-2 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl transition-all border border-brand-border shadow-xs shrink-0"
        >
          <RefreshCw className="w-3.5 h-3.5 text-brand-primary" />
          Refresh Stats
        </button>
      </div>

      {/* KPI Stat Cards Grid */}
      {isOverviewLoading ? (
        <Card className="flex items-center justify-center py-12">
          <Loader2 className="w-6 h-6 animate-spin text-brand-primary" />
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
            iconColor="text-brand-primary"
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
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
          <div className="flex items-center gap-2">
            <ShieldCheck className="w-5 h-5 text-brand-primary" />
            <h2 className="text-base font-bold text-brand-navy">Infrastructure Services Health</h2>
          </div>
          <span className="text-xs font-medium text-brand-muted">
            Updated: {health?.timestamp ? new Date(health.timestamp).toLocaleTimeString() : 'Just now'}
          </span>
        </div>

        {isHealthLoading ? (
          <div className="flex items-center justify-center py-6">
            <Loader2 className="w-5 h-5 animate-spin text-brand-primary" />
          </div>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div className="p-4 rounded-xl bg-brand-bg border border-brand-border/60 space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-brand-navy">Backend API</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-status-success-text bg-status-success-bg px-2 py-0.5 rounded-full border border-status-success/20">
                  <CheckCircle2 className="w-3 h-3" /> Healthy
                </span>
              </div>
              <p className="text-xs text-brand-muted">PHP {health?.services?.backend_api?.php_version || '8.2'}</p>
            </div>

            <div className="p-4 rounded-xl bg-brand-bg border border-brand-border/60 space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-brand-navy">Database Engine</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-status-success-text bg-status-success-bg px-2 py-0.5 rounded-full border border-status-success/20">
                  <CheckCircle2 className="w-3 h-3" /> Healthy
                </span>
              </div>
              <p className="text-xs text-brand-muted">Driver: {health?.services?.database?.driver || 'sqlite'}</p>
            </div>

            <div className="p-4 rounded-xl bg-brand-bg border border-brand-border/60 space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-brand-navy">Baileys Gateway</span>
                <span
                  className={`inline-flex items-center gap-1 text-[11px] font-semibold px-2 py-0.5 rounded-full border ${
                    health?.services?.wa_gateway?.status === 'healthy'
                      ? 'bg-status-success-bg text-status-success-text border-status-success/20'
                      : 'bg-status-warning-bg text-status-warning-text border-status-warning/20'
                  }`}
                >
                  <Radio className="w-3 h-3" /> {health?.services?.wa_gateway?.status || 'Active'}
                </span>
              </div>
              <p className="text-xs text-brand-muted">Node WebSocket Port 3001</p>
            </div>

            <div className="p-4 rounded-xl bg-brand-bg border border-brand-border/60 space-y-1.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-brand-navy">Gemini AI Engine</span>
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-brand-primary bg-brand-primary-light px-2 py-0.5 rounded-full">
                  <Cpu className="w-3 h-3" /> Operational
                </span>
              </div>
              <p className="text-xs text-brand-muted">Model: {health?.services?.ai_engine?.model || 'gemini-3.6-flash'}</p>
            </div>
          </div>
        )}
      </Card>

      {/* Recently Onboarded Businesses Table */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-bold text-brand-navy">Recently Onboarded Tenant Stores</h2>
          <span className="text-xs text-brand-muted font-medium">{recentBusinesses.length} Recent Stores</span>
        </div>

        {recentBusinesses.length === 0 ? (
          <p className="text-xs text-brand-muted py-6 text-center">No tenant businesses onboarded yet.</p>
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Store Name</TableHead>
                <TableHead>Vertical</TableHead>
                <TableHead>Status</TableHead>
                <TableHead>AI Bot</TableHead>
                <TableHead className="text-right">Created Date</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {recentBusinesses.map((b) => (
                <TableRow key={b.id}>
                  <TableCell className="font-semibold text-brand-navy">{b.name}</TableCell>
                  <TableCell className="capitalize text-brand-slate font-medium">{b.type}</TableCell>
                  <TableCell>
                    <span
                      className={`inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold ${
                        b.is_active
                          ? 'bg-status-success-bg text-status-success-text border border-status-success/20'
                          : 'bg-status-danger-bg text-status-danger-text border border-status-danger/20'
                      }`}
                    >
                      {b.is_active ? 'Active' : 'Suspended'}
                    </span>
                  </TableCell>
                  <TableCell>
                    <span
                      className={`inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold ${
                        b.ai_enabled
                          ? 'bg-brand-primary-light text-brand-primary-hover'
                          : 'bg-brand-bg text-brand-muted border border-brand-border'
                      }`}
                    >
                      {b.ai_enabled ? 'Enabled' : 'Disabled'}
                    </span>
                  </TableCell>
                  <TableCell className="text-right text-brand-muted">
                    {b.created_at ? new Date(b.created_at).toLocaleDateString() : 'N/A'}
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>
    </div>
  );
}
