import { useState, useMemo } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { RefreshCw, Loader2 } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { WhatsAppConnection, BusinessType, WhatsAppStatus } from '../mock/mockAdminData';
import { useSuperAdminGatewaySessions } from '../../../hooks/useSuperAdmin';

const selectClass =
  'min-h-11 rounded-lg border border-line-strong bg-paper px-3 text-base text-ink focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30 sm:min-h-10 sm:text-sm';

const STATUS_LABEL: Record<string, string> = { connected: 'Connected', disconnected: 'Disconnected', setup_pending: 'Setup pending' };
const TYPE_LABEL: Record<string, string> = { restaurant: 'Restaurant', salon: 'Salon', clinic: 'Clinic', ecommerce: 'Ecommerce', agency: 'Agency', other: 'Other' };

export function WhatsAppMonitoringPage() {
  const navigate = useNavigate();
  const { data, isLoading, refetch, isRefetching } = useSuperAdminGatewaySessions();

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedStatus, setSelectedStatus] = useState<WhatsAppStatus | 'all'>('all');
  const [selectedType, setSelectedType] = useState<BusinessType | 'all'>('all');
  const [currentPage, setCurrentPage] = useState(1);

  const connections: WhatsAppConnection[] = useMemo(() => {
    if (!data?.sessions || !Array.isArray(data.sessions)) return [];
    return data.sessions.map((s) => ({
      id: s.id,
      businessId: s.businessId || s.business_id,
      businessName: s.businessName || s.business_name,
      businessType: (s.businessType || s.business_type || 'restaurant') as BusinessType,
      number: s.number || s.phone || 'Not set up',
      status: (s.status || 'setup_pending') as WhatsAppStatus,
      // Shown as given; an unknown method is not guessed.
      connectionMethod: (s.connectionMethod || 'Not recorded') as any,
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

  const connectedCount = data?.connected_count ?? connections.filter((c) => c.status === 'connected').length;
  const disconnectedCount = data?.disconnected_count ?? connections.filter((c) => c.status === 'disconnected').length;
  const pendingCount = data?.pending_count ?? connections.filter((c) => c.status === 'setup_pending').length;
  const totalMessagesToday = data?.messages_today ?? 0;
  const totalFailedMessages = data?.failed_messages_today ?? 0;

  const filteredConnections = useMemo(
    () =>
      connections.filter((c) => {
        const q = searchQuery.toLowerCase().trim();
        if (q) {
          const matches = c.businessName.toLowerCase().includes(q) || c.number.toLowerCase().includes(q) || c.businessId.toLowerCase().includes(q);
          if (!matches) return false;
        }
        if (selectedStatus !== 'all' && c.status !== selectedStatus) return false;
        if (selectedType !== 'all' && c.businessType !== selectedType) return false;
        return true;
      }),
    [connections, searchQuery, selectedStatus, selectedType],
  );

  const isFiltered = searchQuery !== '' || selectedStatus !== 'all' || selectedType !== 'all';
  const activeSummary = [
    selectedStatus !== 'all' ? STATUS_LABEL[selectedStatus] ?? selectedStatus : null,
    selectedType !== 'all' ? TYPE_LABEL[selectedType] ?? selectedType : null,
    searchQuery ? `"${searchQuery}"` : null,
  ].filter(Boolean).join(' · ');

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedStatus('all');
    setSelectedType('all');
  };

  const problematicConnections = connections.filter((c) => c.status === 'disconnected' || c.failedCount > 0);

  const columns = [
    { key: 'business', label: 'Business' },
    { key: 'number', label: 'WhatsApp number' },
    { key: 'method', label: 'Connected with' },
    { key: 'status', label: 'Status' },
    { key: 'last_msg', label: 'Last message in' },
    { key: 'last_sync', label: 'Last sync' },
    { key: 'actions', label: 'Actions', align: 'right' as const },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title="WhatsApp"
        subtitle="Which businesses are connected, which are not, and what failed today."
        primaryAction={
          <button
            type="button"
            onClick={() => refetch()}
            disabled={isLoading || isRefetching}
            className="inline-flex min-h-11 items-center gap-2 rounded-lg border border-line-strong bg-paper px-4 text-sm font-medium text-ink hover:bg-counter disabled:opacity-50 sm:min-h-10"
          >
            <RefreshCw className={`h-4 w-4 ${isLoading || isRefetching ? 'animate-spin' : ''}`} aria-hidden="true" />
            {isLoading || isRefetching ? 'Refreshing…' : 'Refresh'}
          </button>
        }
      />

      {problematicConnections.length > 0 && (
        <section aria-labelledby="wa-attention" className="space-y-3">
          <h2 id="wa-attention" className="text-lg font-semibold text-ink">
            Needs attention <span className="font-normal text-ink-muted">({problematicConnections.length})</span>
          </h2>
          <ul className="divide-y divide-line overflow-hidden rounded-xl border border-line bg-paper" data-testid="wa-attention-list">
            {problematicConnections.map((pc) => (
              <li key={pc.id} className="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                  <p className="font-medium text-ink">
                    {pc.businessName} <span className="font-normal text-ink-muted">· {pc.number}</span>
                  </p>
                  <p className="text-sm text-ink-muted">
                    {pc.status === 'disconnected' ? 'Disconnected' : `${pc.failedCount} failed message${pc.failedCount === 1 ? '' : 's'}`} · Last message: {pc.lastIncomingAt}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => navigate(`/admin/businesses/${pc.businessId}?tab=whatsapp`)}
                  className="inline-flex min-h-11 shrink-0 items-center justify-center rounded-lg border border-line-strong bg-paper px-4 text-sm font-semibold text-ink hover:bg-counter sm:min-h-10"
                >
                  Open connection
                </button>
              </li>
            ))}
          </ul>
        </section>
      )}

      <dl className="grid grid-cols-2 divide-x divide-y divide-line overflow-hidden rounded-xl border border-line bg-paper sm:grid-cols-5 sm:divide-y-0">
        {[
          ['Connected', connectedCount, 'Live now'],
          ['Disconnected', disconnectedCount, 'Need to reconnect'],
          ['Setup pending', pendingCount, 'Not finished connecting'],
          ['Messages today', totalMessagesToday.toLocaleString(), 'In and out'],
          ['Failed today', totalFailedMessages, 'Not delivered'],
        ].map(([label, value, hint]) => (
          <div key={String(label)} className="p-4">
            <dt className="text-sm text-ink-muted">{label}</dt>
            <dd className="mt-1 text-2xl font-semibold tabular-nums text-ink">{value}</dd>
            <dd className="text-xs text-ink-muted">{hint}</dd>
          </div>
        ))}
      </dl>

      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={setSearchQuery}
        searchPlaceholder="Search by business, number or ID…"
        isFiltered={isFiltered}
        activeSummary={activeSummary}
        onClearFilters={handleClearFilters}
        filters={
          <>
            <label className="flex flex-col gap-1 text-sm font-medium text-ink">
              Status
              <select value={selectedStatus} onChange={(e) => setSelectedStatus(e.target.value as any)} className={selectClass}>
                <option value="all">All statuses</option>
                <option value="connected">Connected</option>
                <option value="disconnected">Disconnected</option>
                <option value="setup_pending">Setup pending</option>
              </select>
            </label>
            <label className="flex flex-col gap-1 text-sm font-medium text-ink">
              Type
              <select value={selectedType} onChange={(e) => setSelectedType(e.target.value as any)} className={selectClass}>
                <option value="all">All types</option>
                <option value="restaurant">Restaurant</option>
                <option value="salon">Salon</option>
                <option value="clinic">Clinic</option>
                <option value="ecommerce">Ecommerce</option>
                <option value="agency">Agency</option>
                <option value="other">Other</option>
              </select>
            </label>
          </>
        }
      />

      {isLoading ? (
        <div role="status" className="flex items-center justify-center gap-2 rounded-xl border border-line bg-paper p-12 text-sm text-ink-muted">
          <Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />
          Loading WhatsApp connections…
        </div>
      ) : (
        <AdminDataTable
          columns={columns}
          isEmpty={filteredConnections.length === 0}
          emptyMessage={isFiltered ? 'No connection matches these filters.' : 'No business has connected WhatsApp yet.'}
          totalItems={filteredConnections.length}
          currentPage={currentPage}
          totalPages={1}
          onPageChange={setCurrentPage}
        >
          {filteredConnections.map((conn) => (
            <tr key={conn.id} className="hover:bg-counter">
              <td className="px-4 py-3">
                <Link to={`/admin/businesses/${conn.businessId}?tab=whatsapp`} className="flex min-h-11 items-center font-semibold text-ink hover:text-accent hover:underline sm:block sm:min-h-0">
                  {conn.businessName}
                </Link>
                <BusinessTypeBadge type={conn.businessType} showIcon={false} className="text-xs" />
              </td>
              <td className="px-4 py-3 tabular-nums">{conn.number}</td>
              <td className="px-4 py-3 text-ink-muted">{conn.connectionMethod}</td>
              <td className="px-4 py-3"><StatusBadge status={conn.status} /></td>
              <td className="px-4 py-3 text-ink-muted">{conn.lastIncomingAt}</td>
              <td className="px-4 py-3 text-ink-muted">{conn.lastSyncAt}</td>
              <td className="px-4 py-3 text-right">
                <button
                  type="button"
                  onClick={() => navigate(`/admin/businesses/${conn.businessId}?tab=whatsapp`)}
                  aria-label={`Manage the WhatsApp connection of ${conn.businessName}`}
                  className="inline-flex min-h-11 items-center rounded-lg border border-line-strong bg-paper px-3 text-sm font-medium text-ink hover:bg-counter sm:min-h-9"
                >
                  Manage
                </button>
              </td>
            </tr>
          ))}
        </AdminDataTable>
      )}
    </div>
  );
}
