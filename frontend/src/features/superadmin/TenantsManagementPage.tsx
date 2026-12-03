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
  const [page] = useState(1);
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
        localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
        if (res.business.name) {
          localStorage.setItem('orderpilot_impersonated_business_name', res.business.name);
        }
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
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
              Tenant Stores Directory
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
              {businesses.length} Stores Listed
            </span>
          </div>
          <p className="text-sm text-ink-muted mt-1">
            Activate or suspend stores, toggle AI bot replies, or impersonate store accounts for support.
          </p>
        </div>
      </div>

      {actionMessage && (
        <div className="p-4 rounded-xl bg-accent-soft border border-accent/30 text-accent text-xs font-semibold flex items-center gap-2">
          <Check className="w-4 h-4 text-accent" />
          {actionMessage}
        </div>
      )}

      {/* Filter Ribbon & Search */}
      <Card className="p-4 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] flex flex-col md:flex-row items-center gap-3">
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
            className="px-3.5 py-2 text-xs font-medium bg-paper rounded-xl border border-line text-ink focus:border-accent focus:ring-1 focus:ring-accent outline-none h-10"
          >
            <option value="">All Verticals</option>
            <option value="restaurant">Restaurant</option>
            <option value="ecommerce">Ecommerce</option>
            <option value="clinic">Clinic</option>
            <option value="salon">Salon</option>
            <option value="agency">Agency</option>
            <option value="other">Other</option>
          </select>

          <select
            value={statusFilter}
            onChange={(e) => setStatusFilter(e.target.value)}
            className="px-3.5 py-2 text-xs font-medium bg-paper rounded-xl border border-line text-ink focus:border-accent focus:ring-1 focus:ring-accent outline-none h-10"
          >
            <option value="">All Statuses</option>
            <option value="active">Active Only</option>
            <option value="suspended">Suspended Only</option>
          </select>
        </div>
      </Card>

      {/* Businesses Directory Table */}
      <Card className="p-6 sm:p-7 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-5 overflow-hidden">
        {isLoading ? (
          <div className="flex items-center justify-center py-12">
            <Loader2 className="w-6 h-6 animate-spin text-accent" />
          </div>
        ) : businesses.length === 0 ? (
          <div className="text-center py-12 space-y-2">
            <Building2 className="w-8 h-8 text-ink-subtle mx-auto" />
            <p className="text-sm font-semibold text-ink">No tenant stores found</p>
            <p className="text-xs text-ink-subtle">Try clearing search query or changing category filters.</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow className="border-b border-line bg-counter">
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Store / Business</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Owner / Contact</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">WhatsApp Connection</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Orders & LTV</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6">Status & AI</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-ink-subtle py-3.5 px-6 text-right">Actions</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody className="divide-y divide-line">
                {businesses.map((b) => (
                  <TableRow key={b.id} className="hover:bg-counter transition-colors">
                    <TableCell className="py-4 px-6">
                      <div className="font-bold text-ink">{b.name}</div>
                      <span className="text-[11px] capitalize font-medium text-ink-subtle">{b.type} vertical</span>
                    </TableCell>

                    <TableCell className="py-4 px-6">
                      <div className="font-semibold text-ink">{b.owner?.name || 'N/A'}</div>
                      <div className="text-[11px] text-ink-subtle">{b.owner?.email || b.phone || 'No email'}</div>
                    </TableCell>

                    <TableCell className="py-4 px-6">
                      <div className="flex items-center gap-1.5">
                        <Radio
                          className={`w-3.5 h-3.5 ${
                            b.whatsapp?.status === 'connected' ? 'text-accent' : 'text-ink-subtle'
                          }`}
                        />
                        <span className="font-medium text-ink capitalize">{b.whatsapp?.status || 'disconnected'}</span>
                      </div>
                      <div className="text-[11px] text-ink-subtle">{b.whatsapp?.phone || b.phone || 'Not connected'}</div>
                    </TableCell>

                    <TableCell className="py-4 px-6">
                      <div className="font-bold text-ink">{b.stats?.orders_count || 0} orders</div>
                      <div className="text-[11px] text-accent font-semibold">
                        PKR {(b.stats?.revenue || 0).toLocaleString()}
                      </div>
                    </TableCell>

                    <TableCell className="py-4 px-6">
                      <div className="flex items-center gap-1.5">
                        <span
                          className={`px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${
                            b.is_active
                              ? 'bg-accent-soft text-accent border-accent/30'
                              : 'bg-danger-soft text-danger border-danger/30'
                          }`}
                        >
                          {b.is_active ? 'Active' : 'Suspended'}
                        </span>

                        <span
                          className={`px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${
                            b.ai_enabled
                              ? 'bg-accent-soft text-accent border-accent/30'
                              : 'bg-counter text-ink-muted border-line'
                          }`}
                        >
                          {b.ai_enabled ? 'AI On' : 'AI Off'}
                        </span>
                      </div>
                    </TableCell>

                    <TableCell className="py-4 px-6 text-right space-x-1.5 whitespace-nowrap">
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => handleToggleAi(b.id)}
                        disabled={isTogglingAi}
                        title="Toggle AI Bot Auto-Replies"
                        className="text-xs font-semibold text-accent bg-accent-soft hover:bg-accent-soft rounded-lg h-8 px-3"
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
                        className={`text-xs font-semibold rounded-lg h-8 px-3 ${
                          b.is_active
                            ? 'text-danger bg-danger-soft hover:bg-danger-soft'
                            : 'text-accent bg-accent-soft hover:bg-accent-soft'
                        }`}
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
                        className="text-xs font-semibold rounded-lg border-line text-ink hover:bg-counter h-8 px-3"
                      >
                        <UserCheck className="w-3.5 h-3.5 mr-1 text-accent" />
                        Login As
                      </Button>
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
