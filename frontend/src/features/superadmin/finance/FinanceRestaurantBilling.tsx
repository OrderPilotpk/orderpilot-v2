import React, { useState, useEffect, useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import {
  AlertCircle,
  ArrowUpDown,
  Building2,
  Calendar,
  CheckCircle2,
  ChevronDown,
  Eye,
  Filter,
  Loader2,
  Percent,
  RefreshCw,
  Search,
  SlidersHorizontal,
} from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import {
  commercialBillingAdminApi,
  type CommercialBusiness,
} from '../api/commercialBillingAdminApi';
import { getFinancePeriodRange } from './financePeriod';
import { RestaurantBillingDetailSheet } from './RestaurantBillingDetailSheet';

export function FinanceRestaurantBilling() {
  const [searchParams, setSearchParams] = useSearchParams();

  // Period from URL
  const period = searchParams.get('period') || 'current';
  const urlStart = searchParams.get('start') || '';
  const urlEnd = searchParams.get('end') || '';

  const range = useMemo(() => {
    return getFinancePeriodRange(period, urlStart, urlEnd);
  }, [period, urlStart, urlEnd]);

  // Filters state
  const [search, setSearch] = useState(searchParams.get('search') || '');
  const [debouncedSearch, setDebouncedSearch] = useState(search);
  const [billingStatus, setBillingStatus] = useState(searchParams.get('billing_status') || '');
  const [pricing, setPricing] = useState(searchParams.get('pricing') || '');
  const [balanceFilter, setBalanceFilter] = useState<'all' | 'amount_due' | 'overdue'>(
    (searchParams.get('balance') as 'all' | 'amount_due' | 'overdue') || 'all'
  );
  const [sort, setSort] = useState(searchParams.get('sort') || 'name');
  const [direction, setDirection] = useState<'asc' | 'desc'>((searchParams.get('dir') as 'asc' | 'desc') || 'asc');
  const [page, setPage] = useState(1);

  // Selected Business for Detail Sheet (synced with URL business_id)
  const selectedBusinessId = searchParams.get('business_id');

  // Debounce search input
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(search);
      setPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [search]);

  // When balance filter changes from parent (e.g. from Needs Attention button in Overview)
  useEffect(() => {
    const urlBalance = searchParams.get('balance');
    if (urlBalance && ['all', 'amount_due', 'overdue'].includes(urlBalance)) {
      setBalanceFilter(urlBalance as 'all' | 'amount_due' | 'overdue');
    }
  }, [searchParams]);

  // Construct query filters
  const queryFilters = useMemo(() => {
    return {
      page,
      per_page: 15,
      search: debouncedSearch.trim() || undefined,
      billing_status: billingStatus || undefined,
      pricing: pricing || undefined,
      amount_due_only: balanceFilter === 'amount_due' ? true : undefined,
      overdue_only: balanceFilter === 'overdue' ? true : undefined,
      sort,
      direction,
      period_start: range.period_start,
      period_end: range.period_end,
    };
  }, [page, debouncedSearch, billingStatus, pricing, balanceFilter, sort, direction, range]);

  const businessesQuery = useQuery({
    queryKey: ['admin-commercial-businesses', queryFilters],
    queryFn: () => commercialBillingAdminApi.businesses(queryFilters),
  });

  const businesses = businessesQuery.data?.data || [];
  const meta = businessesQuery.data?.meta;

  const handleSelectBusiness = (businessId: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('business_id', businessId);
    if (!next.has('detail_tab')) {
      next.set('detail_tab', 'overview');
    }
    setSearchParams(next);
  };

  const handleCloseDetail = () => {
    const next = new URLSearchParams(searchParams);
    next.delete('business_id');
    next.delete('detail_tab');
    setSearchParams(next);
  };

  const handleSortChange = (newSort: string) => {
    if (sort === newSort) {
      setDirection(direction === 'asc' ? 'desc' : 'asc');
    } else {
      setSort(newSort);
      setDirection(newSort === 'name' ? 'asc' : 'desc');
    }
    setPage(1);
  };

  return (
    <div className="space-y-5">
      {/* Activity Period Indicator */}
      <div className="flex items-center justify-between rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
        <div className="flex items-center gap-2 text-xs">
          <Calendar className="h-4 w-4 text-slate-500" />
          <span className="font-semibold text-slate-700">Activity Period:</span>
          <span className="text-slate-900 font-medium">{range.label}</span>
          <span className="text-slate-400">·</span>
          <span className="text-slate-500">Activity columns reflect this period</span>
        </div>
      </div>

      {/* Filter Bar */}
      <div className="flex flex-wrap items-center gap-2.5 rounded-xl border border-slate-200 bg-white p-3.5 shadow-sm">
        {/* Search */}
        <div className="relative min-w-56 flex-1">
          <Search className="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search restaurant name, slug..."
            className="pl-9 h-9 text-xs"
          />
        </div>

        {/* Billing Status */}
        <select
          aria-label="Billing Status"
          value={billingStatus}
          onChange={(e) => { setBillingStatus(e.target.value); setPage(1); }}
          className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-700"
        >
          <option value="">All billing statuses</option>
          <option value="active">Active</option>
          <option value="paused">Paused</option>
        </select>

        {/* Pricing Configured */}
        <select
          aria-label="Pricing Status"
          value={pricing}
          onChange={(e) => { setPricing(e.target.value); setPage(1); }}
          className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-700"
        >
          <option value="">All pricing configs</option>
          <option value="configured">Pricing configured</option>
          <option value="missing">Pricing missing</option>
        </select>

        {/* Balance Filter */}
        <select
          aria-label="Balance Filter"
          value={balanceFilter}
          onChange={(e) => {
            const val = e.target.value as 'all' | 'amount_due' | 'overdue';
            setBalanceFilter(val);
            setPage(1);
            const next = new URLSearchParams(searchParams);
            if (val !== 'all') {
              next.set('balance', val);
            } else {
              next.delete('balance');
            }
            setSearchParams(next, { replace: true });
          }}
          className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-700"
        >
          <option value="all">All balances</option>
          <option value="amount_due">Has amount due</option>
          <option value="overdue">Overdue only</option>
        </select>

        {/* Sort Select */}
        <select
          aria-label="Sort By"
          value={sort}
          onChange={(e) => handleSortChange(e.target.value)}
          className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-700"
        >
          <option value="name">Sort by Name</option>
          <option value="accrued_fee">Sort by Fees</option>
          <option value="amount_due">Sort by Amount Due</option>
          <option value="outstanding">Sort by Outstanding</option>
          <option value="overdue">Sort by Overdue</option>
          <option value="billable_orders">Sort by Orders</option>
          <option value="eligible_value">Sort by Sales</option>
        </select>

        <Button
          type="button"
          size="sm"
          variant="outline"
          onClick={() => setDirection(direction === 'asc' ? 'desc' : 'asc')}
          className="h-9 px-2.5 text-xs text-slate-700"
          title="Toggle sort direction"
        >
          <ArrowUpDown className="h-3.5 w-3.5 mr-1" />
          {direction.toUpperCase()}
        </Button>
      </div>

      {/* Operational Table */}
      <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
        <table className="w-full text-left text-xs" data-testid="restaurant-billing-table">
          <thead className="border-b border-slate-200 bg-slate-50 font-semibold text-slate-500">
            <tr>
              <th className="p-3.5">Restaurant</th>
              <th className="p-3.5">Billing Status</th>
              <th className="p-3.5">Fee Rate</th>
              <th className="p-3.5 text-right">Billable Orders</th>
              <th className="p-3.5 text-right">Billable Sales</th>
              <th className="p-3.5 text-right">OrderPilot Fees</th>
              <th className="p-3.5 text-right">Amount Due</th>
              <th className="p-3.5 text-right">Overdue</th>
              <th className="p-3.5 text-right">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {businessesQuery.isLoading ? (
              <tr>
                <td colSpan={9} className="p-12 text-center text-slate-500">
                  <Loader2 className="mx-auto h-6 w-6 animate-spin text-slate-400" />
                  <p className="mt-2 text-xs">Loading restaurant billing records...</p>
                </td>
              </tr>
            ) : businessesQuery.isError ? (
              <tr>
                <td colSpan={9} className="p-10 text-center text-rose-600">
                  <AlertCircle className="mx-auto h-6 w-6 mb-2" />
                  <p className="font-semibold">Unable to load restaurants.</p>
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => businessesQuery.refetch()}
                    className="mt-3 text-xs"
                  >
                    <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
                  </Button>
                </td>
              </tr>
            ) : businesses.length === 0 ? (
              <tr>
                <td colSpan={9} className="p-12 text-center text-slate-500">
                  <Building2 className="mx-auto h-8 w-8 text-slate-300 mb-2" />
                  <p className="font-medium text-slate-700">No restaurants match current filters.</p>
                  <p className="mt-1 text-xs text-slate-400">Try adjusting your search or balance filter.</p>
                </td>
              </tr>
            ) : (
              businesses.map((biz) => {
                const amountDue = biz.receivables?.amount_due?.formatted || 'Rs. 0.00';
                const overdue = biz.receivables?.overdue?.formatted || 'Rs. 0.00';
                const overdueMinor = biz.receivables?.overdue?.minor ?? 0;
                const accruedFee = biz.accrued_gross_fee?.formatted || 'Rs. 0.00';

                return (
                  <tr
                    key={biz.id}
                    onClick={() => handleSelectBusiness(biz.id)}
                    className="cursor-pointer transition hover:bg-slate-50/80"
                    data-testid={`restaurant-row-${biz.id}`}
                  >
                    <td className="p-3.5">
                      <div className="font-semibold text-slate-900">{biz.name}</div>
                      <div className="text-[10px] text-slate-400 font-mono">{biz.slug}</div>
                    </td>
                    <td className="p-3.5">
                      <Badge
                        variant="outline"
                        className={
                          biz.billing_status === 'active'
                            ? 'border-emerald-300 bg-emerald-50 text-emerald-700 text-[10px]'
                            : 'border-slate-200 bg-slate-100 text-slate-600 text-[10px]'
                        }
                      >
                        {biz.billing_status === 'active' ? 'Active' : 'Paused'}
                      </Badge>
                    </td>
                    <td className="p-3.5 font-medium text-slate-700">
                      {biz.current_rate?.percent || (
                        <span className="text-amber-600 font-normal">Missing</span>
                      )}
                    </td>
                    <td className="p-3.5 text-right font-medium text-slate-900">
                      {biz.billable_orders}
                    </td>
                    <td className="p-3.5 text-right font-medium text-slate-900">
                      {biz.eligible_order_value.formatted}
                    </td>
                    <td className="p-3.5 text-right font-semibold text-emerald-700">
                      {accruedFee}
                    </td>
                    <td className="p-3.5 text-right font-bold text-slate-900">
                      {amountDue}
                    </td>
                    <td className="p-3.5 text-right">
                      {overdueMinor > 0 ? (
                        <span className="font-bold text-rose-600">{overdue}</span>
                      ) : (
                        <span className="text-slate-400">Rs. 0.00</span>
                      )}
                    </td>
                    <td className="p-3.5 text-right" onClick={(e) => e.stopPropagation()}>
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => handleSelectBusiness(biz.id)}
                        className="h-7 px-2.5 text-xs font-medium"
                      >
                        <Eye className="h-3 w-3 mr-1" /> View
                      </Button>
                    </td>
                  </tr>
                );
              })
            )}
          </tbody>
        </table>
      </div>

      {/* Pagination */}
      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-xs text-slate-500 pt-1">
          <span>
            Showing page {meta.current_page} of {meta.last_page} ({meta.total} restaurants)
          </span>
          <div className="flex gap-1.5">
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page <= 1}
              onClick={() => setPage(page - 1)}
              className="h-8 text-xs"
            >
              Previous
            </Button>
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page >= meta.last_page}
              onClick={() => setPage(page + 1)}
              className="h-8 text-xs"
            >
              Next
            </Button>
          </div>
        </div>
      )}

      {/* Finance-native Restaurant Detail Sheet */}
      <RestaurantBillingDetailSheet
        businessId={selectedBusinessId}
        onClose={handleCloseDetail}
      />
    </div>
  );
}
