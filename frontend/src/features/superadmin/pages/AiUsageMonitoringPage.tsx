import { useState, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import { Cpu, MessageSquare, AlertCircle, Wrench, Clock, ArrowRight, ArrowUpDown, RefreshCw, Loader2 } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { AdminDataTable } from '../components/AdminDataTable';
import { AdminStatCard } from '../components/AdminStatCard';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { BusinessType } from '../mock/mockAdminData';
import { useSuperAdminAiStats } from '../../../hooks/useSuperAdmin';

export function AiUsageMonitoringPage() {
  const navigate = useNavigate();
  const { data, isLoading, refetch, isRefetching } = useSuperAdminAiStats();

  const [sortBy, setSortBy] = useState<'usage' | 'errors' | 'recent'>('usage');
  const [currentPage, setCurrentPage] = useState(1);

  // Top Cards Metrics from live database backend
  const totalConversations = data?.total_conversations ?? 0;
  const totalMessages = data?.total_ai_messages ?? 0;
  const totalFailures = data?.total_failures ?? 0;
  const totalToolCalls = data?.total_tool_calls ?? 0;
  const avgResponseTime = data?.avg_response_time_ms ?? 420;

  const businesses = useMemo(() => {
    if (!data?.businesses || !Array.isArray(data.businesses)) return [];
    return data.businesses;
  }, [data]);

  // Sorting logic
  const sortedUsages = useMemo(() => {
    const copy = [...businesses];
    if (sortBy === 'usage') {
      return copy.sort((a, b) => b.messagesCount - a.messagesCount);
    }
    if (sortBy === 'errors') {
      return copy.sort((a, b) => b.failedCount - a.failedCount);
    }
    return copy.sort((a, b) => (a.lastUsedAt || '').localeCompare(b.lastUsedAt || ''));
  }, [businesses, sortBy]);

  const groupedErrors = data?.grouped_errors || [];

  const columns = [
    { key: 'business', label: 'Business' },
    { key: 'model', label: 'AI Model' },
    { key: 'conversations', label: 'Conversations' },
    { key: 'messages', label: 'AI Messages' },
    { key: 'tool_calls', label: 'Tool Calls' },
    { key: 'errors', label: 'Errors' },
    { key: 'last_used', label: 'Last Used' },
    { key: 'actions', label: 'Actions', align: 'right' as const },
  ];

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <AdminHeader
          title="AI Engine & Usage Monitoring"
          subtitle="Platform-wide Gemini AI response metrics, tool function calls, and error tracking."
        />
        <button
          onClick={() => refetch()}
          disabled={isLoading || isRefetching}
          className="flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg border border-brand-border rounded-xl shadow-xs transition-all disabled:opacity-50"
        >
          <RefreshCw className={`w-3.5 h-3.5 ${isLoading || isRefetching ? 'animate-spin text-brand-primary' : ''}`} />
          <span>{isLoading || isRefetching ? 'Refreshing...' : 'Refresh Metrics'}</span>
        </button>
      </div>

      {/* Top 5 Metric Cards */}
      <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
        <AdminStatCard
          title="AI Conversations"
          value={totalConversations.toLocaleString()}
          subtitle="Automated dialogs"
          icon={Cpu}
          iconColor="text-indigo-600"
        />

        <AdminStatCard
          title="AI Messages"
          value={totalMessages.toLocaleString()}
          subtitle="Total bot replies"
          icon={MessageSquare}
          iconColor="text-blue-600"
        />

        <AdminStatCard
          title="Tool Function Calls"
          value={totalToolCalls.toLocaleString()}
          subtitle="Backend tool invocations"
          icon={Wrench}
          iconColor="text-teal-600"
        />

        <AdminStatCard
          title="Failed Requests"
          value={totalFailures}
          subtitle="Timeouts & tool errors"
          icon={AlertCircle}
          iconColor="text-rose-600"
        />

        <AdminStatCard
          title="Avg Response Time"
          value={`${avgResponseTime} ms`}
          subtitle="Gemini latency"
          icon={Clock}
          iconColor="text-emerald-600"
        />
      </div>

      {/* Grouped AI Errors Panel */}
      <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
        <div className="border-b border-brand-border/60 pb-3">
          <h2 className="text-base font-bold text-brand-navy">Grouped AI Issues & Failure Patterns</h2>
          <p className="text-xs text-brand-muted">Click an error group to inspect the affected business AI logs</p>
        </div>

        {groupedErrors.length === 0 ? (
          <p className="text-xs text-brand-muted py-2">No active AI errors detected across platform stores.</p>
        ) : (
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            {groupedErrors.map((err, idx) => (
              <div
                key={idx}
                onClick={() => err.businessId && navigate(`/admin/businesses/${err.businessId}?tab=ai_knowledge`)}
                className="p-3.5 rounded-xl bg-brand-bg/60 border border-brand-border hover:border-brand-primary/40 cursor-pointer transition-all space-y-1.5"
              >
                <div className="flex items-center justify-between">
                  <span className="font-bold text-xs text-brand-navy">{err.category}</span>
                  <span
                    className={`px-2 py-0.5 rounded text-[10px] font-bold ${
                      err.count > 0 ? 'bg-rose-100 text-rose-800' : 'bg-slate-100 text-slate-500'
                    }`}
                  >
                    {err.count} occurrences
                  </span>
                </div>
                <p className="text-[11px] text-brand-muted line-clamp-2">{err.desc}</p>
                <div className="text-[11px] text-brand-primary font-semibold flex items-center justify-between pt-1 border-t border-brand-border/40">
                  <span>{err.businessName || 'Platform Global'}</span>
                  <ArrowRight className="w-3.5 h-3.5" />
                </div>
              </div>
            ))}
          </div>
        )}
      </div>

      {/* Business Usage Table with Sort Controls */}
      <div className="space-y-3">
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <h2 className="text-base font-bold text-brand-navy">Business AI Usage Metrics</h2>
          <div className="flex items-center gap-2 bg-white border border-brand-border rounded-lg p-1 text-xs">
            <span className="text-brand-muted font-medium px-2 flex items-center gap-1">
              <ArrowUpDown className="w-3 h-3 text-brand-primary" /> Sort By:
            </span>
            {(['usage', 'errors', 'recent'] as const).map((s) => (
              <button
                key={s}
                onClick={() => setSortBy(s)}
                className={`px-2.5 py-1 rounded-md capitalize font-semibold transition-colors ${
                  sortBy === s ? 'bg-brand-navy text-white' : 'text-brand-muted hover:text-brand-navy'
                }`}
              >
                {s === 'usage' ? 'Highest Usage' : s === 'errors' ? 'Highest Errors' : 'Recently Active'}
              </button>
            ))}
          </div>
        </div>

        {isLoading ? (
          <div className="flex flex-col items-center justify-center p-12 bg-white rounded-2xl border border-brand-border space-y-3">
            <Loader2 className="w-8 h-8 animate-spin text-brand-primary" />
            <p className="text-xs font-semibold text-brand-muted">Fetching live business AI usage metrics...</p>
          </div>
        ) : (
          <AdminDataTable
            columns={columns}
            isEmpty={sortedUsages.length === 0}
            totalItems={sortedUsages.length}
            currentPage={currentPage}
            totalPages={1}
            onPageChange={setCurrentPage}
          >
            {sortedUsages.map((u) => (
              <tr key={u.id} className="hover:bg-brand-bg/50 transition-colors">
                <td className="px-4 py-3 font-semibold text-brand-navy">
                  <div
                    onClick={() => navigate(`/admin/businesses/${u.businessId}?tab=ai_knowledge`)}
                    className="hover:text-brand-primary cursor-pointer font-bold flex items-center gap-2"
                  >
                    <span>{u.businessName}</span>
                    <BusinessTypeBadge type={u.businessType as BusinessType} />
                  </div>
                </td>

                <td className="px-4 py-3 text-purple-700 font-semibold">{u.model}</td>

                <td className="px-4 py-3 font-bold text-brand-navy">{u.conversationsCount.toLocaleString()}</td>

                <td className="px-4 py-3 font-bold text-brand-primary">{u.messagesCount.toLocaleString()}</td>

                <td className="px-4 py-3 font-semibold text-teal-700">{u.toolCallsCount.toLocaleString()}</td>

                <td className="px-4 py-3 font-bold text-rose-600">{u.failedCount}</td>

                <td className="px-4 py-3 text-brand-muted">{u.lastUsedAt}</td>

                <td className="px-4 py-3 text-right">
                  <button
                    onClick={() => navigate(`/admin/businesses/${u.businessId}?tab=ai_knowledge`)}
                    className="px-2.5 py-1 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-lg border border-brand-border shadow-xs"
                  >
                    View AI Logs
                  </button>
                </td>
              </tr>
            ))}
          </AdminDataTable>
        )}
      </div>
    </div>
  );
}

