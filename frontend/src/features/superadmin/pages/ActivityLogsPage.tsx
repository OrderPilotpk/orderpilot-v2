import { useState, useEffect } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { ExternalLink, RefreshCw, Loader2, Sparkles, MessageSquare, ShoppingBag, Radio, Building2, Store } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { useSuperAdminActivityLogs, useSuperAdminBusinesses } from '../../../hooks/useSuperAdmin';

export function ActivityLogsPage() {
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const initialBusinessId = searchParams.get('businessId') || 'all';

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedType, setSelectedType] = useState<string>('all');
  const [selectedBusinessId, setSelectedBusinessId] = useState<string>(initialBusinessId);
  const [currentPage, setCurrentPage] = useState(1);

  // Fetch list of stores for dropdown filter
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

  const renderTypeBadge = (actionType: string) => {
    switch (actionType) {
      case 'ai':
        return (
          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-bold bg-purple-50 text-purple-700 border border-purple-200">
            <Sparkles className="w-3 h-3 text-purple-600" /> AI Engine
          </span>
        );
      case 'whatsapp':
        return (
          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
            <MessageSquare className="w-3 h-3 text-emerald-600" /> WhatsApp
          </span>
        );
      case 'user':
      case 'order':
        return (
          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
            <ShoppingBag className="w-3 h-3 text-blue-600" /> Order
          </span>
        );
      case 'business':
        return (
          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
            <Building2 className="w-3 h-3 text-amber-600" /> Business
          </span>
        );
      default:
        return (
          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200">
            <Radio className="w-3 h-3 text-slate-500" /> System
          </span>
        );
    }
  };

  const columns = [
    { key: 'time', label: 'Time' },
    { key: 'type', label: 'Event Type' },
    { key: 'actor', label: 'Actor' },
    { key: 'action', label: 'Action' },
    { key: 'business', label: 'Target Business' },
    { key: 'details', label: 'Details' },
  ];

  const selectedStoreName = storesList.find((s: any) => (s.id || s.businessId) === selectedBusinessId)?.name;

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <AdminHeader
          title="Platform Activity Logs"
          subtitle={
            selectedBusinessId !== 'all' && selectedStoreName
              ? `Filtered activity logs strictly for store: ${selectedStoreName}`
              : "Real-time unified audit stream of AI automation replies, customer WhatsApp orders, gateway events, and business registrations."
          }
        />
        <button
          onClick={() => refetch()}
          disabled={isLoading || isRefetching}
          className="flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg border border-brand-border rounded-xl shadow-xs transition-all disabled:opacity-50"
        >
          <RefreshCw className={`w-3.5 h-3.5 ${isLoading || isRefetching ? 'animate-spin text-brand-primary' : ''}`} />
          <span>{isLoading || isRefetching ? 'Refreshing...' : 'Refresh Logs'}</span>
        </button>
      </div>

      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={setSearchQuery}
        searchPlaceholder="Search live audit logs by actor, action, business, or details..."
        isFiltered={isFiltered}
        onClearFilters={handleClearFilters}
        filters={
          <div className="flex items-center gap-2">
            {/* Store Filter Dropdown */}
            <select
              value={selectedBusinessId}
              onChange={(e) => handleBusinessChange(e.target.value)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy font-medium"
            >
              <option value="all">Store Filter: All Businesses</option>
              {storesList.map((store: any) => (
                <option key={store.id} value={store.id}>
                  🏬 {store.name} ({store.type || 'store'})
                </option>
              ))}
            </select>

            {/* Action Type Dropdown */}
            <select
              value={selectedType}
              onChange={(e) => setSelectedType(e.target.value)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy capitalize font-medium"
            >
              <option value="all">Action Type: All</option>
              <option value="ai">AI Engine Auto-Replies</option>
              <option value="whatsapp">WhatsApp Transport & Messages</option>
              <option value="user">Orders & Transactions</option>
              <option value="business">Business Onboarding</option>
            </select>
          </div>
        }
      />

      {isLoading ? (
        <div className="flex flex-col items-center justify-center p-12 bg-white rounded-2xl border border-brand-border space-y-3">
          <Loader2 className="w-8 h-8 animate-spin text-brand-primary" />
          <p className="text-xs font-semibold text-brand-muted">Loading live platform audit logs...</p>
        </div>
      ) : (
        <AdminDataTable
          columns={columns}
          isEmpty={logs.length === 0}
          totalItems={logs.length}
          currentPage={currentPage}
          totalPages={1}
          onPageChange={setCurrentPage}
        >
          {logs.map((log: any) => (
            <tr key={log.id} className="hover:bg-brand-bg/50 transition-colors">
              <td className="px-4 py-3 font-mono text-brand-muted text-[11px] whitespace-nowrap">{log.timestamp}</td>

              <td className="px-4 py-3">{renderTypeBadge(log.actionType)}</td>

              <td className="px-4 py-3 font-semibold text-brand-navy">
                <div>
                  <span>{log.actorName}</span>
                  <span className="text-[10px] text-brand-muted block font-normal">{log.actorRole}</span>
                </div>
              </td>

              <td className="px-4 py-3 font-bold text-brand-primary">{log.action}</td>

              <td className="px-4 py-3 font-medium text-brand-slate">
                {log.businessName && log.businessName !== 'Global Platform' ? (
                  <div
                    onClick={() => log.businessId && navigate(`/admin/businesses/${log.businessId}`)}
                    className="hover:text-brand-primary cursor-pointer font-semibold flex items-center gap-1 text-xs"
                  >
                    <Store className="w-3.5 h-3.5 text-brand-primary" />
                    {log.businessName} <ExternalLink className="w-3 h-3 text-brand-muted" />
                  </div>
                ) : (
                  <span className="text-slate-400 text-xs">Global Platform</span>
                )}
              </td>

              <td className="px-4 py-3 text-xs text-brand-navy">
                <span className="font-mono text-[11px] text-slate-700">{log.details}</span>
              </td>
            </tr>
          ))}
        </AdminDataTable>
      )}
    </div>
  );
}
