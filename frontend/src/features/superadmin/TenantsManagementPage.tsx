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
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Tenant Stores Directory
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              {businesses.length} Stores Listed
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Activate or suspend stores, toggle AI bot replies, or impersonate store accounts for support.
          </p>
        </div>
      </div>

      {actionMessage && (
        <div className="p-4 rounded-xl bg-emerald-50 border border-emerald-200/80 text-[#16A34A] text-xs font-semibold flex items-center gap-2">
          <Check className="w-4 h-4 text-[#16A34A]" />
          {actionMessage}
        </div>
      )}

      {/* Filter Ribbon & Search */}
      <Card className="p-4 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] flex flex-col md:flex-row items-center gap-3">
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
            className="px-3.5 py-2 text-xs font-medium bg-white rounded-xl border border-slate-200 text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none h-10"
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
            className="px-3.5 py-2 text-xs font-medium bg-white rounded-xl border border-slate-200 text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none h-10"
          >
            <option value="">All Statuses</option>
            <option value="active">Active Only</option>
            <option value="suspended">Suspended Only</option>
          </select>
        </div>
      </Card>

      {/* Businesses Directory Table */}
      <Card className="p-6 sm:p-7 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-5 overflow-hidden">
        {isLoading ? (
          <div className="flex items-center justify-center py-12">
            <Loader2 className="w-6 h-6 animate-spin text-[#16A34A]" />
          </div>
        ) : businesses.length === 0 ? (
          <div className="text-center py-12 space-y-2">
            <Building2 className="w-8 h-8 text-slate-400 mx-auto" />
            <p className="text-sm font-semibold text-slate-900">No tenant stores found</p>
            <p className="text-xs text-slate-400">Try clearing search query or changing category filters.</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow className="border-b border-slate-200/80 bg-slate-50/70">
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">Store / Business</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">Owner / Contact</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">WhatsApp Connection</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">Orders & LTV</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6">Status & AI</TableHead>
                  <TableHead className="text-[11px] font-bold uppercase text-slate-400 py-3.5 px-6 text-right">Actions</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody className="divide-y divide-slate-100">
                {businesses.map((b) => (
                  <TableRow key={b.id} className="hover:bg-slate-50/70 transition-colors">
                    <TableCell className="py-4 px-6">
                      <div className="font-bold text-slate-900">{b.name}</div>
                      <span className="text-[11px] capitalize font-medium text-slate-400">{b.type} vertical</span>
                    </TableCell>

                    <TableCell className="py-4 px-6">
                      <div className="font-semibold text-slate-900">{b.owner?.name || 'N/A'}</div>
                      <div className="text-[11px] text-slate-400">{b.owner?.email || b.phone || 'No email'}</div>
                    </TableCell>

                    <TableCell className="py-4 px-6">
                      <div className="flex items-center gap-1.5">
                        <Radio
                          className={`w-3.5 h-3.5 ${
                            b.whatsapp?.status === 'connected' ? 'text-[#16A34A]' : 'text-slate-400'
                          }`}
                        />
                        <span className="font-medium text-slate-900 capitalize">{b.whatsapp?.status || 'disconnected'}</span>
                      </div>
                      <div className="text-[11px] text-slate-400">{b.whatsapp?.phone || b.phone || 'Not connected'}</div>
                    </TableCell>

                    <TableCell className="py-4 px-6">
                      <div className="font-bold text-slate-900">{b.stats?.orders_count || 0} orders</div>
                      <div className="text-[11px] text-[#16A34A] font-semibold">
                        PKR {(b.stats?.revenue || 0).toLocaleString()}
                      </div>
                    </TableCell>

                    <TableCell className="py-4 px-6">
                      <div className="flex items-center gap-1.5">
                        <span
                          className={`px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${
                            b.is_active
                              ? 'bg-emerald-50 text-[#16A34A] border-emerald-200/60'
                              : 'bg-rose-50 text-rose-700 border-rose-200/80'
                          }`}
                        >
                          {b.is_active ? 'Active' : 'Suspended'}
                        </span>

                        <span
                          className={`px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${
                            b.ai_enabled
                              ? 'bg-emerald-50 text-[#16A34A] border-emerald-200/60'
                              : 'bg-slate-50 text-slate-600 border-slate-200/80'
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
                        className="text-xs font-semibold text-[#16A34A] bg-emerald-50 hover:bg-emerald-100 rounded-xl h-8 px-3"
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
                        className={`text-xs font-semibold rounded-xl h-8 px-3 ${
                          b.is_active
                            ? 'text-rose-700 bg-rose-50 hover:bg-rose-100'
                            : 'text-[#16A34A] bg-emerald-50 hover:bg-emerald-100'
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
                        className="text-xs font-semibold rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 h-8 px-3"
                      >
                        <UserCheck className="w-3.5 h-3.5 mr-1 text-[#16A34A]" />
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
