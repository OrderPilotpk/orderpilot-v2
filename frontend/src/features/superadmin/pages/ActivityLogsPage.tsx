import { useState, useEffect } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { RefreshCw, Loader2 } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { useSuperAdminActivityLogs, useSuperAdminBusinesses } from '../../../hooks/useSuperAdmin';

const TYPE_LABEL: Record<string, string> = {
  ai: 'AI reply',
  whatsapp: 'WhatsApp',
  user: 'Order',
  order: 'Order',
  business: 'Business',
};

const TYPE_FILTER_LABEL: Record<string, string> = {
  ai: 'AI replies',
  whatsapp: 'WhatsApp messages and connection',
  user: 'Orders',
  business: 'Business sign-ups and changes',
};

const selectClass =
  'min-h-11 rounded-lg border border-line-strong bg-paper px-3 text-base text-ink focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30 sm:min-h-10 sm:text-sm';

export function ActivityLogsPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const initialBusinessId = searchParams.get('businessId') || 'all';

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedType, setSelectedType] = useState<string>('all');
  const [selectedBusinessId, setSelectedBusinessId] = useState<string>(initialBusinessId);
  const [currentPage, setCurrentPage] = useState(1);

  // The business list for the filter.
  const { data: businessesData } = useSuperAdminBusinesses();
  const storesList = businessesData?.data || [];

  useEffect(() => {
    const param = searchParams.get('businessId');
    if (param) {
      setSelectedBusinessId(param);
    }
  }, [searchParams]);

  const { data, isLoading, refetch, isRefetching } = useSuperAdminActivityLogs({
    search: searchQuery,
    type: selectedType,
    businessId: selectedBusinessId,
  });

  const logs = data?.activities || [];

  const isFiltered = searchQuery !== '' || selectedType !== 'all' || selectedBusinessId !== 'all';

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedType('all');
    setSelectedBusinessId('all');
    setSearchParams({});
  };

  const handleBusinessChange = (newBizId: string) => {
    setSelectedBusinessId(newBizId);
    if (newBizId !== 'all') {
      setSearchParams({ businessId: newBizId });
    } else {
      setSearchParams({});
    }
  };

  const columns = [
    { key: 'time', label: 'Time' },
    { key: 'type', label: 'Kind' },
    { key: 'actor', label: 'Who' },
    { key: 'action', label: 'What happened' },
    { key: 'business', label: 'Business' },
    { key: 'details', label: 'Details' },
  ];

  const selectedStoreName = storesList.find((s: any) => (s.id || s.businessId) === selectedBusinessId)?.name;
  const activeSummary = [
    selectedBusinessId !== 'all' ? selectedStoreName || 'One business' : null,
    selectedType !== 'all' ? TYPE_FILTER_LABEL[selectedType] ?? selectedType : null,
    searchQuery ? `"${searchQuery}"` : null,
  ].filter(Boolean).join(' · ');

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Activity logs"
        subtitle={
          selectedBusinessId !== 'all' && selectedStoreName
            ? `What happened at ${selectedStoreName}, newest first.`
            : 'What happened across the platform, newest first: AI replies, WhatsApp, orders and business changes.'
        }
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

      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={setSearchQuery}
        searchPlaceholder="Search by who, what, business or details…"
        isFiltered={isFiltered}
        activeSummary={activeSummary}
        onClearFilters={handleClearFilters}
        filters={
          <>
            <label className="flex flex-col gap-1 text-sm font-medium text-ink">
              Business
              <select value={selectedBusinessId} onChange={(e) => handleBusinessChange(e.target.value)} className={selectClass}>
                <option value="all">All businesses</option>
                {storesList.map((store: any) => (
                  <option key={store.id} value={store.id}>
                    {store.name}
                    {store.type ? ` (${store.type})` : ''}
                  </option>
                ))}
              </select>
            </label>
            <label className="flex flex-col gap-1 text-sm font-medium text-ink">
              Kind
              <select value={selectedType} onChange={(e) => setSelectedType(e.target.value)} className={selectClass}>
                <option value="all">Everything</option>
                <option value="ai">{TYPE_FILTER_LABEL.ai}</option>
                <option value="whatsapp">{TYPE_FILTER_LABEL.whatsapp}</option>
                <option value="user">{TYPE_FILTER_LABEL.user}</option>
                <option value="business">{TYPE_FILTER_LABEL.business}</option>
              </select>
            </label>
          </>
        }
      />

      {isLoading ? (
        <div role="status" className="flex items-center justify-center gap-2 rounded-xl border border-line bg-paper p-12 text-sm text-ink-muted">
          <Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />
          Loading activity…
        </div>
      ) : (
        <AdminDataTable
          columns={columns}
          isEmpty={logs.length === 0}
          emptyMessage={isFiltered ? 'Nothing matches these filters.' : 'No activity has been recorded yet.'}
          totalItems={logs.length}
          currentPage={currentPage}
          totalPages={1}
          onPageChange={setCurrentPage}
        >
          {logs.map((log: any) => (
            <tr key={log.id} className="hover:bg-counter">
              <td className="whitespace-nowrap px-4 py-3 text-ink-muted">{log.timestamp}</td>
              <td className="px-4 py-3">{TYPE_LABEL[log.actionType] ?? 'System'}</td>
              <td className="px-4 py-3">
                <span className="block font-medium text-ink">{log.actorName}</span>
                {log.actorRole && <span className="block text-xs text-ink-muted">{log.actorRole}</span>}
              </td>
              <td className="px-4 py-3 font-medium text-ink">{log.action}</td>
              <td className="px-4 py-3">
                {log.businessName && log.businessName !== 'Global Platform' && log.businessId ? (
                  <Link to={`/admin/businesses/${log.businessId}`} className="inline-flex min-h-11 items-center sm:min-h-0 font-medium text-ink hover:text-accent hover:underline">
                    {log.businessName}
                  </Link>
                ) : (
                  <span className="text-ink-muted">{log.businessName && log.businessName !== 'Global Platform' ? log.businessName : 'Platform'}</span>
                )}
              </td>
              <td className="px-4 py-3 text-ink-muted">
                <span className="break-words">{log.details}</span>
              </td>
            </tr>
          ))}
        </AdminDataTable>
      )}
    </div>
  );
}
