import { useState, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import { MessageSquare, Radio, AlertTriangle, RefreshCw, CheckCircle2, ArrowRight } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { AdminStatCard } from '../components/AdminStatCard';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { MOCK_WHATSAPP_CONNECTIONS, WhatsAppConnection, BusinessType, WhatsAppStatus } from '../mock/mockAdminData';

export function WhatsAppMonitoringPage() {
  const navigate = useNavigate();
  const [connections, setConnections] = useState<WhatsAppConnection[]>(MOCK_WHATSAPP_CONNECTIONS);

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedStatus, setSelectedStatus] = useState<WhatsAppStatus | 'all'>('all');
  const [selectedType, setSelectedType] = useState<BusinessType | 'all'>('all');
  const [currentPage, setCurrentPage] = useState(1);

  // Top KPI calculations
  const connectedCount = connections.filter((c) => c.status === 'connected').length;
  const disconnectedCount = connections.filter((c) => c.status === 'disconnected').length;
  const pendingCount = connections.filter((c) => c.status === 'setup_pending').length;
  const totalMessagesToday = 18450;
  const totalFailedMessages = 15;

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
      <AdminHeader
        title="WhatsApp Gateway Health"
        subtitle="Platform-wide Baileys WebSocket transport monitoring and session management."
      />

      {/* Top 5 KPI Cards */}
      <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
        <AdminStatCard
          title="Connected"
          value={connectedCount}
          subtitle="Live Baileys WebSockets"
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
    </div>
  );
}
