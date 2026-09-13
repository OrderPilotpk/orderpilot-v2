import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useCustomers } from '../../hooks/useCustomers';
import { useUIStore } from '../../store/ui.store';
import { SearchInput } from '../../components/shared/SearchInput';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';
import { formatPKR } from '../../lib/utils';
import { Users, Star, MessageSquare, Eye } from 'lucide-react';
import { cn } from '../../lib/utils';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';

export function CustomersPage() {
  const navigate = useNavigate();
  const { customers } = useCustomers();
  const { openCustomerDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const config = getVerticalConfig(currentWorkspace.vertical);
  const [searchQuery, setSearchQuery] = useState('');
  const [filterTag, setFilterTag] = useState<'all' | 'vip' | 'frequent'>('all');

  const filteredCustomers = customers.filter((c) => {
    if (filterTag === 'vip' && !c.isVip) return false;
    if (filterTag === 'frequent' && c.totalOrders < 5) return false;
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      c.name.toLowerCase().includes(q) ||
      c.phone.includes(q) ||
      c.area.toLowerCase().includes(q)
    );
  });

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Customers Directory
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary-hover">
              {customers.length} Profiles Saved
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Automated customer records captured from incoming WhatsApp conversations and {config.terminology.operationsLabel.toLowerCase()}.
          </p>
        </div>
      </div>

      {/* Filter Ribbon & Search */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div className="flex items-center gap-2">
          {(['all', 'vip', 'frequent'] as const).map((tag) => (
            <button
              key={tag}
              onClick={() => setFilterTag(tag)}
              className={cn(
                'px-3.5 py-1.5 rounded-xl text-xs font-semibold uppercase tracking-wider transition-colors border',
                filterTag === tag
                  ? 'bg-brand-navy text-white border-brand-navy shadow-sm'
                  : 'bg-white text-brand-muted border-brand-border hover:bg-brand-bg'
              )}
            >
              {tag === 'all' && 'All Customers'}
              {tag === 'vip' && '⭐ VIP Buyers'}
              {tag === 'frequent' && `Repeat (5+ ${config.terminology.operationsLabel})`}
            </button>
          ))}
        </div>

        <div className="w-full sm:w-72">
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search by name, phone or area..."
          />
        </div>
      </div>

      {/* Customers Table */}
      <div className="border border-brand-border rounded-xl bg-white shadow-subtle overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Customer</TableHead>
              <TableHead>WhatsApp Phone</TableHead>
              <TableHead>Location Area</TableHead>
              <TableHead>{config.terminology.operationsLabel} Count</TableHead>
              <TableHead>Total Spent (LTV)</TableHead>
              <TableHead>Last Active</TableHead>
              <TableHead className="w-[100px] text-right">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredCustomers.length === 0 ? (
              <TableRow>
                <TableCell colSpan={7} className="h-32 text-center text-brand-muted text-sm">
                  No customers match your search criteria.
                </TableCell>
              </TableRow>
            ) : (
              filteredCustomers.map((cust) => (
                <TableRow
                  key={cust.id}
                  onClick={() => openCustomerDetail(cust.id)}
                  className="cursor-pointer hover:bg-brand-bg/50 transition-colors"
                >
                  <TableCell>
                    <div className="flex items-center gap-2.5">
                      <div className="w-8 h-8 rounded-full bg-brand-navy flex items-center justify-center text-white font-bold text-xs">
                        {cust.name
                          .split(' ')
                          .map((n) => n[0])
                          .join('')}
                      </div>
                      <div>
                        <div className="flex items-center gap-1.5">
                          <span className="font-semibold text-brand-navy text-sm">
                            {cust.name}
                          </span>
                          {cust.isVip && (
                            <Star className="w-3 h-3 fill-amber-500 text-amber-500" />
                          )}
                        </div>
                        {cust.tags.length > 0 && (
                          <span className="text-[10px] text-brand-muted">
                            {cust.tags[0]}
                          </span>
                        )}
                      </div>
                    </div>
                  </TableCell>

                  <TableCell className="font-mono text-xs text-brand-slate">
                    {cust.phone}
                  </TableCell>

                  <TableCell className="text-xs text-brand-slate">
                    {cust.area}
                  </TableCell>

                  <TableCell className="font-bold text-xs text-brand-navy">
                    {cust.totalOrders} {config.terminology.operationsLabel}
                  </TableCell>

                  <TableCell className="font-bold text-xs text-brand-primary">
                    {formatPKR(cust.totalSpent)}
                  </TableCell>

                  <TableCell className="text-xs text-brand-muted">
                    {cust.lastOrderDate}
                  </TableCell>

                  <TableCell className="text-right">
                    <div className="flex items-center justify-end gap-1">
                      <button
                        onClick={(e) => {
                          e.stopPropagation();
                          navigate(`/inbox?customer=${cust.id}`);
                        }}
                        className="p-1.5 rounded-lg text-brand-muted hover:text-status-success hover:bg-brand-bg transition-colors"
                        title="Open Chat in System Inbox"
                      >
                        <MessageSquare className="w-4 h-4" />
                      </button>
                      <button
                        onClick={(e) => {
                          e.stopPropagation();
                          openCustomerDetail(cust.id);
                        }}
                        className="p-1.5 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg"
                        title="View Profile Drawer"
                      >
                        <Eye className="w-4 h-4" />
                      </button>
                    </div>
                  </TableCell>
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>
      </div>
    </div>
  );
}
