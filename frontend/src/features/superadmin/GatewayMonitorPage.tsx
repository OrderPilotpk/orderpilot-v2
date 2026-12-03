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
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
              WhatsApp Gateway Monitor
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
              Node WebSocket Service
            </span>
          </div>
          <p className="text-sm text-ink-muted mt-1">
            Monitor Baileys Node WhatsApp gateway sessions and socket connections across all tenant stores.
          </p>
        </div>

        <button
          onClick={() => refetch()}
          className="inline-flex items-center gap-2 px-4 py-2.5 text-xs font-semibold text-ink bg-paper hover:bg-counter rounded-lg transition-all border border-line shadow-subtle shrink-0"
        >
          <RefreshCw className="w-3.5 h-3.5 text-accent" />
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
          iconColor="text-accent"
        />

        <KPIStatCard
          title="Active Sessions"
          value={connected}
          change={`${total > 0 ? Math.round((connected / total) * 100) : 0}% Live`}
          changeType="positive"
          subtitle="Baileys sockets connected"
          icon={CheckCircle2}
          iconColor="text-accent"
        />

        <KPIStatCard
          title="Disconnected"
          value={disconnected}
          subtitle="Requires reconnect or pairing"
          icon={AlertTriangle}
          iconColor="text-warning"
        />
      </div>

      {/* Sessions Table */}
      <Card className="p-6 sm:p-7 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-5 overflow-hidden">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-bold text-ink">Active WhatsApp Connections Matrix</h2>
          <span className="text-xs text-ink-subtle font-medium">{sessions.length} Sessions</span>
        </div>

        {isLoading ? (
          <div className="flex items-center justify-center py-12">
            <Loader2 className="w-6 h-6 animate-spin text-accent" />
          </div>
        ) : sessions.length === 0 ? (
          <div className="text-center py-12 space-y-2">
            <Smartphone className="w-8 h-8 text-ink-subtle mx-auto" />
            <p className="text-sm font-semibold text-ink">No WhatsApp sessions configured</p>
            <p className="text-xs text-ink-subtle">Store owners can pair WhatsApp numbers from Settings.</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow className="border-b border-line bg-counter">
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Store Name</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Phone Number</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Session Status</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6 text-right">Last Sync</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody className="divide-y divide-line">
                {sessions.map((s) => (
                  <TableRow key={s.id} className="hover:bg-counter transition-colors">
                    <TableCell className="font-bold text-ink py-4 px-6">{s.business_name}</TableCell>
                    <TableCell className="font-mono font-semibold text-ink py-4 px-6">{s.phone || 'N/A'}</TableCell>
                    <TableCell className="py-4 px-6">
                      <span
                        className={`inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[10px] font-semibold capitalize border ${
                          s.status === 'connected'
                            ? 'bg-accent-soft text-accent border-accent/30'
                            : 'bg-warning-soft text-warning border-warning/30'
                        }`}
                      >
                        <span
                          className={`w-1.5 h-1.5 rounded-full ${
                            s.status === 'connected' ? 'bg-accent animate-pulse' : 'bg-amber-500'
                          }`}
                        />
                        {s.status}
                      </span>
                    </TableCell>
                    <TableCell className="text-right text-ink-subtle text-xs py-4 px-6">
                      {s.last_ping_at ? new Date(s.last_ping_at).toLocaleTimeString() : 'N/A'}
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
