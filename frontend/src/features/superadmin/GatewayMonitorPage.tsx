import { Radio, RefreshCw, Loader2, CheckCircle2, AlertTriangle, Smartphone } from 'lucide-react';
import { useSuperAdminGatewaySessions } from '../../hooks/useSuperAdmin';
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

export function GatewayMonitorPage() {
  const { data: gatewayData, isLoading, refetch } = useSuperAdminGatewaySessions();

  const sessions = gatewayData?.sessions || [];
  const total = gatewayData?.total_connections || 0;
  const connected = gatewayData?.connected_count || 0;
  const disconnected = gatewayData?.disconnected_count || 0;

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              WhatsApp Gateway Monitor
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary-hover">
              Node WebSocket Service
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Monitor Baileys Node WhatsApp gateway sessions and socket connections across all tenant stores.
          </p>
        </div>

        <button
          onClick={() => refetch()}
          className="inline-flex items-center gap-2 px-4 py-2 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl transition-all border border-brand-border shadow-xs shrink-0"
        >
          <RefreshCw className="w-3.5 h-3.5 text-brand-primary" />
          Refresh Gateway
        </button>
      </div>

      {/* KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <KPIStatCard
          title="Total Connections"
          value={total}
          subtitle="Configured WhatsApp sessions"
          icon={Radio}
          iconColor="text-brand-primary"
        />

        <KPIStatCard
          title="Active Sessions"
          value={connected}
          change={`${total > 0 ? Math.round((connected / total) * 100) : 0}% Live`}
          changeType="positive"
          subtitle="Baileys sockets connected"
          icon={CheckCircle2}
          iconColor="text-emerald-600"
        />

        <KPIStatCard
          title="Disconnected"
          value={disconnected}
          subtitle="Requires reconnect or pairing"
          icon={AlertTriangle}
          iconColor="text-amber-600"
        />
      </div>

      {/* Sessions Table */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-bold text-brand-navy">Active WhatsApp Connections Matrix</h2>
          <span className="text-xs text-brand-muted font-medium">{sessions.length} Sessions</span>
        </div>

        {isLoading ? (
          <div className="flex items-center justify-center py-12">
            <Loader2 className="w-6 h-6 animate-spin text-brand-primary" />
          </div>
        ) : sessions.length === 0 ? (
          <div className="text-center py-12 space-y-2">
            <Smartphone className="w-8 h-8 text-brand-muted mx-auto" />
            <p className="text-sm font-semibold text-brand-navy">No WhatsApp sessions configured</p>
            <p className="text-xs text-brand-muted">Store owners can pair WhatsApp numbers from Settings.</p>
          </div>
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Store Name</TableHead>
                <TableHead>Phone Number</TableHead>
                <TableHead>Session Status</TableHead>
                <TableHead className="text-right">Last Sync</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {sessions.map((s) => (
                <TableRow key={s.id}>
                  <TableCell className="font-bold text-brand-navy">{s.business_name}</TableCell>
                  <TableCell className="font-mono font-semibold text-brand-slate">{s.phone || 'N/A'}</TableCell>
                  <TableCell>
                    <span
                      className={`inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-bold capitalize ${
                        s.status === 'connected'
                          ? 'bg-status-success-bg text-status-success-text border border-status-success/20'
                          : 'bg-status-warning-bg text-status-warning-text border border-status-warning/20'
                      }`}
                    >
                      <span
                        className={`w-1.5 h-1.5 rounded-full ${
                          s.status === 'connected' ? 'bg-status-success animate-pulse' : 'bg-status-warning'
                        }`}
                      />
                      {s.status}
                    </span>
                  </TableCell>
                  <TableCell className="text-right text-brand-muted">
                    {s.last_ping_at ? new Date(s.last_ping_at).toLocaleTimeString() : 'N/A'}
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
