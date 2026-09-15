import { useState } from 'react';
import {
  Building2,
  Power,
  Bot,
  UserCheck,
  Radio,
  Loader2,
  Check,
} from 'lucide-react';
import { useSuperAdminBusinesses, useSuperAdminMutations } from '../../hooks/useSuperAdmin';
import { SearchInput } from '../../components/shared/SearchInput';
import { Card } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';

export function TenantsManagementPage() {
  const [search, setSearch] = useState('');
  const [verticalFilter, setVerticalFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [page, setPage] = useState(1);
  const [actionMessage, setActionMessage] = useState<string | null>(null);

  const { data: response, isLoading, refetch } = useSuperAdminBusinesses({
    search,
    vertical: verticalFilter,
    status: statusFilter,
    page,
  });

  const { toggleStatus, toggleAi, impersonate, isTogglingStatus, isTogglingAi, isImpersonating } =
    useSuperAdminMutations();

  const businesses: any[] = Array.isArray(response?.data)
    ? response.data
    : (Array.isArray(response) ? response : []);

  const handleToggleStatus = async (id: string) => {
    try {
      const res = await toggleStatus(id);
      setActionMessage(res.message);
      setTimeout(() => setActionMessage(null), 3000);
      refetch();
    } catch (err: any) {
      setActionMessage('Failed to update business status.');
    }
  };

  const handleToggleAi = async (id: string) => {
    try {
      const res = await toggleAi(id);
      setActionMessage(res.message);
      setTimeout(() => setActionMessage(null), 3000);
      refetch();
    } catch (err: any) {
      setActionMessage('Failed to update AI state.');
    }
  };

  const handleImpersonate = async (id: string) => {
    try {
      const res = await impersonate(id);
      if (res.business?.id) {
        localStorage.setItem('orderpilot_business_id', res.business.id);
        setActionMessage(`Impersonation active for ${res.business.name}. Reloading...`);
        setTimeout(() => {
          window.location.href = '/dashboard';
        }, 1000);
      }
    } catch (err) {
      setActionMessage('Failed to impersonate business store.');
    }
  };

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Tenant Stores Directory
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary-hover">
              {businesses.length} Stores Listed
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Activate or suspend stores, toggle AI bot replies, or impersonate store accounts for support.
          </p>
        </div>
      </div>

      {actionMessage && (
        <div className="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold flex items-center gap-2">
          <Check className="w-4 h-4 text-emerald-600" />
          {actionMessage}
        </div>
      )}

      {/* Filter Ribbon & Search */}
      <Card className="p-4 flex flex-col md:flex-row items-center gap-3">
        <div className="flex-1 w-full">
          <SearchInput
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search by store name or phone..."
          />
        </div>

        <div className="flex items-center gap-2 w-full md:w-auto">
          <select
            value={verticalFilter}
            onChange={(e) => setVerticalFilter(e.target.value)}
            className="px-3 py-2 text-xs font-medium bg-brand-bg rounded-xl border border-brand-border text-brand-navy focus:outline-none"
          >
            <option value="">All Verticals</option>
            <option value="restaurant">Restaurant</option>
            <option value="ecommerce">Ecommerce</option>
            <option value="clinic">Clinic</option>
            <option value="salon">Salon</option>
          </select>

          <select
            value={statusFilter}
            onChange={(e) => setStatusFilter(e.target.value)}
            className="px-3 py-2 text-xs font-medium bg-brand-bg rounded-xl border border-brand-border text-brand-navy focus:outline-none"
          >
            <option value="">All Statuses</option>
            <option value="active">Active Only</option>
            <option value="suspended">Suspended Only</option>
          </select>
        </div>
      </Card>

      {/* Businesses Directory Table */}
      <Card className="p-5 space-y-4">
        {isLoading ? (
          <div className="flex items-center justify-center py-12">
            <Loader2 className="w-6 h-6 animate-spin text-brand-primary" />
          </div>
        ) : businesses.length === 0 ? (
          <div className="text-center py-12 space-y-2">
            <Building2 className="w-8 h-8 text-brand-muted mx-auto" />
            <p className="text-sm font-semibold text-brand-navy">No tenant stores found</p>
            <p className="text-xs text-brand-muted">Try clearing search query or changing category filters.</p>
          </div>
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Store / Business</TableHead>
                <TableHead>Owner / Contact</TableHead>
                <TableHead>WhatsApp Connection</TableHead>
                <TableHead>Orders & LTV</TableHead>
                <TableHead>Status & AI</TableHead>
                <TableHead className="text-right">Actions</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {businesses.map((b) => (
                <TableRow key={b.id}>
                  <TableCell>
                    <div className="font-bold text-brand-navy">{b.name}</div>
                    <span className="text-[11px] capitalize font-medium text-brand-muted">{b.type} vertical</span>
                  </TableCell>

                  <TableCell>
                    <div className="font-semibold text-brand-navy">{b.owner?.name || 'N/A'}</div>
                    <div className="text-[11px] text-brand-muted">{b.owner?.email || b.phone || 'No email'}</div>
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-1.5">
                      <Radio
                        className={`w-3.5 h-3.5 ${
                          b.whatsapp?.status === 'connected' ? 'text-status-success' : 'text-brand-muted'
                        }`}
                      />
                      <span className="font-medium text-brand-navy capitalize">{b.whatsapp?.status || 'disconnected'}</span>
                    </div>
                    <div className="text-[11px] text-brand-muted">{b.whatsapp?.phone || b.phone || 'Not connected'}</div>
                  </TableCell>

                  <TableCell>
                    <div className="font-bold text-brand-navy">{b.stats?.orders_count || 0} orders</div>
                    <div className="text-[11px] text-status-success-text font-semibold">
                      PKR {(b.stats?.revenue || 0).toLocaleString()}
                    </div>
                  </TableCell>

                  <TableCell>
                    <div className="flex items-center gap-1.5">
                      <span
                        className={`px-2 py-0.5 rounded-full text-[11px] font-bold ${
                          b.is_active
                            ? 'bg-status-success-bg text-status-success-text border border-status-success/20'
                            : 'bg-status-danger-bg text-status-danger-text border border-status-danger/20'
                        }`}
                      >
                        {b.is_active ? 'Active' : 'Suspended'}
                      </span>

                      <span
                        className={`px-2 py-0.5 rounded-full text-[11px] font-bold ${
                          b.ai_enabled
                            ? 'bg-brand-primary-light text-brand-primary-hover'
                            : 'bg-brand-bg text-brand-muted border border-brand-border'
                        }`}
                      >
                        {b.ai_enabled ? 'AI On' : 'AI Off'}
                      </span>
                    </div>
                  </TableCell>

                  <TableCell className="text-right space-x-1.5">
                    <Button
                      variant="ghost"
                      size="sm"
                      onClick={() => handleToggleAi(b.id)}
                      disabled={isTogglingAi}
                      title="Toggle AI Bot Auto-Replies"
                      className="text-xs font-semibold text-brand-primary bg-brand-primary-light hover:bg-brand-primary/10"
                    >
                      <Bot className="w-3.5 h-3.5 mr-1" />
                      AI Bot
                    </Button>

                    <Button
                      variant="ghost"
                      size="sm"
                      onClick={() => handleToggleStatus(b.id)}
                      disabled={isTogglingStatus}
                      title={b.is_active ? 'Suspend Store' : 'Activate Store'}
                      className={
                        b.is_active
                          ? 'text-xs font-semibold text-status-danger-text bg-status-danger-bg hover:bg-red-100'
                          : 'text-xs font-semibold text-status-success-text bg-status-success-bg hover:bg-emerald-100'
                      }
                    >
                      <Power className="w-3.5 h-3.5 mr-1" />
                      {b.is_active ? 'Suspend' : 'Activate'}
                    </Button>

                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => handleImpersonate(b.id)}
                      disabled={isImpersonating}
                      title="Impersonate Store View"
                      className="text-xs font-semibold"
                    >
                      <UserCheck className="w-3.5 h-3.5 mr-1 text-brand-primary" />
                      Login As
                    </Button>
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
