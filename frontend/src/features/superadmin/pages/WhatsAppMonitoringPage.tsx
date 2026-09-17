import { useState, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import { MessageSquare, Radio, AlertTriangle, RefreshCw, CheckCircle2, ArrowRight, Loader2 } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { AdminStatCard } from '../components/AdminStatCard';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { WhatsAppConnection, BusinessType, WhatsAppStatus } from '../mock/mockAdminData';
import { useSuperAdminGatewaySessions } from '../../../hooks/useSuperAdmin';

export function WhatsAppMonitoringPage() {
  const navigate = useNavigate();
  const { data, isLoading, refetch, isRefetching } = useSuperAdminGatewaySessions();

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedStatus, setSelectedStatus] = useState<WhatsAppStatus | 'all'>('all');
  const [selectedType, setSelectedType] = useState<BusinessType | 'all'>('all');
  const [currentPage, setCurrentPage] = useState(1);

  // Map dynamic API session items to WhatsAppConnection format
  const connections: WhatsAppConnection[] = useMemo(() => {
    if (!data?.sessions || !Array.isArray(data.sessions)) return [];
    return data.sessions.map((s) => ({
      id: s.id,
      businessId: s.businessId || s.business_id,
      businessName: s.businessName || s.business_name,
      businessType: (s.businessType || s.business_type || 'restaurant') as BusinessType,
      number: s.number || s.phone || 'Not Configured',
      status: (s.status || 'setup_pending') as WhatsAppStatus,
      connectionMethod: (s.connectionMethod || 'QR Code') as any,
      connectedSince: s.connectedSince || 'N/A',
      lastSyncAt: s.lastSyncAt || 'Never',
      lastIncomingAt: s.lastIncomingAt || 'Never',
      lastOutgoingAt: s.lastOutgoingAt || 'Never',
      incomingCount: s.incomingCount || 0,
      outgoingCount: s.outgoingCount || 0,
      aiRepliesCount: s.aiRepliesCount || 0,
      humanRepliesCount: s.humanRepliesCount || 0,
      failedCount: s.failedCount || 0,
      recentErrors: (s.recentErrors || []).map((err) => ({
        id: err.id,
        timestamp: err.timestamp,
        type: err.type || 'session_disconnected',
        message: err.message,
        details: err.details,
      })),
    }));
  }, [data]);

  // Top KPI calculations from live database backend
  const connectedCount = data?.connected_count ?? connections.filter((c) => c.status === 'connected').length;
  const disconnectedCount = data?.disconnected_count ?? connections.filter((c) => c.status === 'disconnected').length;
  const pendingCount = data?.pending_count ?? connections.filter((c) => c.status === 'setup_pending').length;
  const totalMessagesToday = data?.messages_today ?? 0;
  const totalFailedMessages = data?.failed_messages_today ?? 0;

  // Filter logic
  const filteredConnections = useMemo(() => {
    return connections.filter((c) => {
      const q = searchQuery.toLowerCase().trim();
      if (q) {
        const matches =
          c.businessName.toLowerCase().includes(q) ||
          c.number.toLowerCase().includes(q) ||
          c.businessId.toLowerCase().includes(q);
        if (!matches) return false;
      }

      if (selectedStatus !== 'all' && c.status !== selectedStatus) return false;
      if (selectedType !== 'all' && c.businessType !== selectedType) return false;

      return true;
    });
  }, [connections, searchQuery, selectedStatus, selectedType]);

  const isFiltered = searchQuery !== '' || selectedStatus !== 'all' || selectedType !== 'all';

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedStatus('all');
    setSelectedType('all');
  };

  // Connection Problem Focus List
  const problematicConnections = connections.filter((c) => c.status === 'disconnected' || c.failedCount > 0);

  const columns = [
    { key: 'business', label: 'Business' },
    { key: 'number', label: 'WhatsApp Number' },
    { key: 'method', label: 'Connection Method' },
    { key: 'status', label: 'Status' },
    { key: 'last_msg', label: 'Last Incoming' },
    { key: 'last_sync', label: 'Last Sync' },
    { key: 'actions', label: 'Actions', align: 'right' as const },
  ];

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <AdminHeader
          title="WhatsApp Gateway Health"
          subtitle="Platform-wide WhatsApp transport monitoring and session management."
        />
        <button
          onClick={() => refetch()}
          disabled={isLoading || isRefetching}
          className="flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg border border-brand-border rounded-xl shadow-xs transition-all disabled:opacity-50"
        >
          <RefreshCw className={`w-3.5 h-3.5 ${isLoading || isRefetching ? 'animate-spin text-brand-primary' : ''}`} />
          <span>{isLoading || isRefetching ? 'Refreshing...' : 'Refresh Health'}</span>
        </button>
      </div>

      {/* Top 5 KPI Cards */}
      <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
        <AdminStatCard
          title="Connected"
          value={connectedCount}
          subtitle="Live WhatsApp Sockets"
          icon={CheckCircle2}
          iconColor="text-emerald-600"
        />

        <AdminStatCard
          title="Disconnected"
          value={disconnectedCount}
          subtitle="Requires QR re-pair"
          icon={AlertTriangle}
          iconColor="text-rose-600"
        />

        <AdminStatCard
          title="Pending Setup"
          value={pendingCount}
          subtitle="Onboarding businesses"
          icon={Radio}
          iconColor="text-amber-600"
        />

        <AdminStatCard
          title="Messages Today"
          value={totalMessagesToday.toLocaleString()}
          subtitle="Inbound & Outbound"
          icon={MessageSquare}
          iconColor="text-blue-600"
        />

        <AdminStatCard
          title="Failed Messages"
          value={totalFailedMessages}
          subtitle="Network / format errors"
          icon={AlertTriangle}
          iconColor="text-rose-600"
        />
      </div>

      {/* Connection Issues Focused Section */}
      {problematicConnections.length > 0 && (
        <div className="bg-rose-50/70 border border-rose-200 rounded-2xl p-5 shadow-xs space-y-3">
          <div className="flex items-center gap-2 text-rose-800 font-bold text-sm">
            <AlertTriangle className="w-4 h-4 text-rose-600" />
            Attention Required: Businesses with Connection Issues ({problematicConnections.length})
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
            {problematicConnections.map((pc) => (
              <div
                key={pc.id}
                onClick={() => navigate(`/admin/businesses/${pc.businessId}?tab=whatsapp`)}
                className="bg-white p-3.5 rounded-xl border border-rose-200 hover:border-rose-400 cursor-pointer transition-all shadow-xs space-y-1.5"
              >
                <div className="flex items-center justify-between">
                  <span className="font-bold text-xs text-brand-navy">{pc.businessName}</span>
                  <StatusBadge status={pc.status} />
                </div>
                <div className="text-[11px] text-brand-muted font-mono">{pc.number}</div>
                <p className="text-[11px] text-rose-700 font-medium flex items-center justify-between pt-1 border-t border-rose-100">
                  <span>Last active: {pc.lastIncomingAt}</span>
                  <ArrowRight className="w-3.5 h-3.5 text-rose-600" />
                </p>
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Search & Filter Bar */}
      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={setSearchQuery}
        searchPlaceholder="Search by business name, number, or ID..."
        isFiltered={isFiltered}
        onClearFilters={handleClearFilters}
        filters={
          <>
            <select
              value={selectedStatus}
              onChange={(e) => setSelectedStatus(e.target.value as any)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy capitalize"
            >
              <option value="all">Status: All</option>
              <option value="connected">Connected</option>
              <option value="disconnected">Disconnected</option>
              <option value="setup_pending">Setup Pending</option>
            </select>

            <select
              value={selectedType}
              onChange={(e) => setSelectedType(e.target.value as any)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy capitalize"
            >
              <option value="all">Type: All</option>
              <option value="restaurant">Restaurant</option>
              <option value="salon">Salon</option>
              <option value="clinic">Clinic</option>
              <option value="ecommerce">Ecommerce</option>
              <option value="agency">Agency</option>
              <option value="other">Other</option>
            </select>
          </>
        }
      />

      {/* Connections Table */}
      {isLoading ? (
        <div className="flex flex-col items-center justify-center p-12 bg-white rounded-2xl border border-brand-border space-y-3">
          <Loader2 className="w-8 h-8 animate-spin text-brand-primary" />
          <p className="text-xs font-semibold text-brand-muted">Fetching live WhatsApp gateway sessions...</p>
        </div>
      ) : (
        <AdminDataTable
          columns={columns}
          isEmpty={filteredConnections.length === 0}
          totalItems={filteredConnections.length}
          currentPage={currentPage}
          totalPages={1}
          onPageChange={setCurrentPage}
        >
          {filteredConnections.map((conn) => (
            <tr key={conn.id} className="hover:bg-brand-bg/50 transition-colors">
              <td className="px-4 py-3 font-semibold text-brand-navy">
                <div
                  onClick={() => navigate(`/admin/businesses/${conn.businessId}?tab=whatsapp`)}
                  className="hover:text-brand-primary cursor-pointer font-bold flex items-center gap-2"
                >
                  <span>{conn.businessName}</span>
                  <BusinessTypeBadge type={conn.businessType} />
                </div>
              </td>

              <td className="px-4 py-3 font-mono text-brand-slate">{conn.number}</td>

              <td className="px-4 py-3 text-brand-muted font-medium">{conn.connectionMethod}</td>

              <td className="px-4 py-3">
                <StatusBadge status={conn.status} />
              </td>

              <td className="px-4 py-3 text-brand-muted">{conn.lastIncomingAt}</td>

              <td className="px-4 py-3 text-brand-muted">{conn.lastSyncAt}</td>

              <td className="px-4 py-3 text-right">
                <button
                  onClick={() => navigate(`/admin/businesses/${conn.businessId}?tab=whatsapp`)}
                  className="px-2.5 py-1 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-lg border border-brand-border shadow-xs"
                >
                  Manage Session
                </button>
              </td>
            </tr>
          ))}
        </AdminDataTable>
      )}
    </div>
  );
}

