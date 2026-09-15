import { useState, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import { History, Shield, Clock, ExternalLink } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { MOCK_ACTIVITY_LOGS, ActivityLog } from '../mock/mockAdminData';

export function ActivityLogsPage() {
  const navigate = useNavigate();
  const [logs, setLogs] = useState<ActivityLog[]>(MOCK_ACTIVITY_LOGS);

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedType, setSelectedType] = useState<string>('all');
  const [currentPage, setCurrentPage] = useState(1);

  const filteredLogs = useMemo(() => {
    return logs.filter((l) => {
      const q = searchQuery.toLowerCase().trim();
      if (q) {
        const matches =
          l.actorName.toLowerCase().includes(q) ||
          l.action.toLowerCase().includes(q) ||
          l.details.toLowerCase().includes(q) ||
          (l.businessName && l.businessName.toLowerCase().includes(q));
        if (!matches) return false;
      }

      if (selectedType !== 'all' && l.actionType !== selectedType) return false;

      return true;
    });
  }, [logs, searchQuery, selectedType]);

  const isFiltered = searchQuery !== '' || selectedType !== 'all';

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedType('all');
  };

  const columns = [
    { key: 'time', label: 'Time' },
    { key: 'actor', label: 'Actor' },
    { key: 'action', label: 'Action' },
    { key: 'business', label: 'Target Business' },
    { key: 'details', label: 'Details' },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Platform Activity Logs"
        subtitle="Immutable audit trail of super admin actions, owner configuration changes, and system events."
      />

      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={setSearchQuery}
        searchPlaceholder="Search audit logs by actor, action, business, or details..."
        isFiltered={isFiltered}
        onClearFilters={handleClearFilters}
        filters={
          <select
            value={selectedType}
            onChange={(e) => setSelectedType(e.target.value)}
            className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy capitalize"
          >
            <option value="all">Action Type: All</option>
            <option value="business">Business Settings</option>
            <option value="subscription">Subscription</option>
            <option value="whatsapp">WhatsApp Transport</option>
            <option value="ai">AI Engine</option>
            <option value="user">User Account</option>
          </select>
        }
      />

      <AdminDataTable
        columns={columns}
        isEmpty={filteredLogs.length === 0}
        totalItems={filteredLogs.length}
        currentPage={currentPage}
        totalPages={1}
        onPageChange={setCurrentPage}
      >
        {filteredLogs.map((log) => (
          <tr key={log.id} className="hover:bg-brand-bg/50 transition-colors">
            <td className="px-4 py-3 font-mono text-brand-muted text-[11px] whitespace-nowrap">{log.timestamp}</td>

            <td className="px-4 py-3 font-semibold text-brand-navy">
              <div>
                <span>{log.actorName}</span>
                <span className="text-[10px] text-brand-muted block font-normal">{log.actorRole}</span>
              </div>
            </td>

            <td className="px-4 py-3 font-bold text-brand-primary">{log.action}</td>

            <td className="px-4 py-3 font-medium text-brand-slate">
              {log.businessName ? (
                <div
                  onClick={() => log.businessId && navigate(`/admin/businesses/${log.businessId}`)}
                  className="hover:text-brand-primary cursor-pointer font-semibold flex items-center gap-1"
                >
                  {log.businessName} <ExternalLink className="w-3 h-3 text-brand-muted" />
                </div>
              ) : (
                <span className="text-slate-400">Global Platform</span>
              )}
            </td>

            <td className="px-4 py-3 text-brand-muted leading-relaxed">{log.details}</td>
          </tr>
        ))}
      </AdminDataTable>
    </div>
  );
}
