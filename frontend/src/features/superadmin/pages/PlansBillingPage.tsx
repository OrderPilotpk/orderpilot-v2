import React, { useState, useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import {
  CreditCard,
  Plus,
  ArrowUpRight,
  Search,
  SlidersHorizontal,
  Users,
  Sparkles,
  GitCommit,
  Clock,
  AlertCircle,
  Loader2,
  RefreshCw,
  CheckCircle2,
  FileText,
  Calendar,
} from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Badge } from '../../../components/ui/badge';
import { Input } from '../../../components/ui/input';
import { AdminHeader } from '../components/AdminHeader';
import {
  subscriptionBillingAdminApi,
  groupPlanVersions,
  formatPkrMinor,
  type GroupedPlan,
  KNOWN_FEATURES,
} from '../api/subscriptionBillingAdminApi';
import { CreatePlanSheet } from '../components/CreatePlanSheet';
import { PlanManagementSheet } from '../components/PlanManagementSheet';
import { PpoPricingPanel } from '../components/PpoPricingPanel';

export function PlansBillingPage() {
  const navigate = useNavigate();

  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState<'all' | 'published' | 'draft' | 'archived'>('all');
  const [createSheetOpen, setCreateSheetOpen] = useState(false);
  const [selectedPlanId, setSelectedPlanId] = useState<string | null>(null);
  const [manageSheetOpen, setManageSheetOpen] = useState(false);
  const [billingTab, setBillingTab] = useState<'monthly' | 'ppo'>('monthly');

  // Canonical B1 Plans API Query
  const {
    data: planVersions = [],
    isLoading,
    isError,
    refetch,
    isFetching,
  } = useQuery({
    queryKey: ['superadmin', 'subscription-plans'],
    queryFn: subscriptionBillingAdminApi.plans,
  });

  // Group version rows by plan_id and evaluate active/scheduled versions accurately
  const groupedPlans = useMemo(() => {
    return groupPlanVersions(planVersions);
  }, [planVersions]);

  // Apply search and status filters
  const filteredPlans = useMemo(() => {
    return groupedPlans.filter((plan) => {
      if (statusFilter !== 'all' && plan.status !== statusFilter) {
        return false;
      }
      if (search.trim()) {
        const q = search.toLowerCase();
        const matchesName = plan.name.toLowerCase().includes(q);
        const matchesDesc = (plan.description || '').toLowerCase().includes(q);
        const matchesSlug = plan.plan_id.toLowerCase().includes(q);
        return matchesName || matchesDesc || matchesSlug;
      }
      return true;
    });
  }, [groupedPlans, statusFilter, search]);

  const handleManagePlan = (planId: string) => {
    setSelectedPlanId(planId);
    setManageSheetOpen(true);
  };

  // KPI Metrics counts
  const publishedCount = useMemo(() => groupedPlans.filter((p) => p.status === 'published').length, [groupedPlans]);
  const draftCount = useMemo(() => groupedPlans.filter((p) => p.status === 'draft').length, [groupedPlans]);
  const archivedCount = useMemo(() => groupedPlans.filter((p) => p.status === 'archived').length, [groupedPlans]);

  return (
    <div className="space-y-6">
      {/* Header */}
      <AdminHeader
        title="Plans & Pricing"
        subtitle="Manage Monthly plans and Pay Per Order pricing separately."
        primaryAction={
          billingTab === 'monthly' ? <div className="flex items-center gap-2">
            <Button
              variant="outline"
              size="sm"
              onClick={() => navigate('/admin/finance?section=monthly')}
              className="text-xs h-9 border-slate-200 text-slate-700 hover:bg-slate-50 flex items-center gap-1.5"
            >
              <span>View Monthly Finance</span>
              <ArrowUpRight className="w-3.5 h-3.5 text-slate-400" />
            </Button>

            <Button
              size="sm"
              onClick={() => setCreateSheetOpen(true)}
              className="bg-emerald-600 hover:bg-emerald-700 text-white text-xs h-9 flex items-center gap-1.5 font-medium shadow-xs"
            >
              <Plus className="w-4 h-4" />
              <span>Create Plan</span>
            </Button>
          </div> : null
        }
      />

      <div className="flex gap-2 border-b border-slate-200 pb-2" role="tablist" aria-label="Billing model">
        <button role="tab" aria-selected={billingTab === 'monthly'} className={`rounded-xl px-4 py-2 text-sm font-semibold ${billingTab === 'monthly' ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700'}`} onClick={() => setBillingTab('monthly')}>Monthly Plans</button>
        <button role="tab" aria-selected={billingTab === 'ppo'} className={`rounded-xl px-4 py-2 text-sm font-semibold ${billingTab === 'ppo' ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700'}`} onClick={() => setBillingTab('ppo')}>Pay Per Order Pricing</button>
      </div>
      {billingTab === 'ppo' ? <PpoPricingPanel /> : <>

      {/* Metrics Row */}
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
        <div className="p-3.5 rounded-2xl border border-slate-200/90 bg-white shadow-xs space-y-1">
          <span className="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Total Tiers</span>
          <p className="text-2xl font-bold text-slate-900">{groupedPlans.length}</p>
        </div>
        <div className="p-3.5 rounded-2xl border border-slate-200/90 bg-white shadow-xs space-y-1">
          <span className="text-[11px] font-semibold text-emerald-600 uppercase tracking-wider">Published</span>
          <p className="text-2xl font-bold text-slate-900">{publishedCount}</p>
        </div>
        <div className="p-3.5 rounded-2xl border border-slate-200/90 bg-white shadow-xs space-y-1">
          <span className="text-[11px] font-semibold text-amber-600 uppercase tracking-wider">Draft / Unpublished</span>
          <p className="text-2xl font-bold text-slate-900">{draftCount}</p>
        </div>
        <div className="p-3.5 rounded-2xl border border-slate-200/90 bg-white shadow-xs space-y-1">
          <span className="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Archived</span>
          <p className="text-2xl font-bold text-slate-900">{archivedCount}</p>
        </div>
      </div>

      {/* Filter and Search Bar */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 p-3 rounded-2xl border border-slate-200/80 bg-white shadow-xs">
        <div className="relative flex-1 max-w-sm">
          <Search className="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <Input
            placeholder="Search plans by name or slug..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="h-9 pl-9 text-xs border-slate-200"
          />
        </div>

        <div className="flex items-center gap-1.5 flex-wrap">
          {(['all', 'published', 'draft', 'archived'] as const).map((st) => (
            <button
              key={st}
              onClick={() => setStatusFilter(st)}
              className={`px-3 py-1.5 rounded-xl text-xs font-semibold capitalize transition-colors ${
                statusFilter === st
                  ? 'bg-slate-900 text-white shadow-xs'
                  : 'text-slate-600 hover:text-slate-900 bg-slate-100/70'
              }`}
            >
              {st === 'all' ? 'All Plans' : st}
            </button>
          ))}

          <Button
            size="sm"
            variant="ghost"
            onClick={() => refetch()}
            disabled={isFetching}
            className="h-8 px-2 text-slate-400 hover:text-slate-700"
            title="Refresh plan catalog"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${isFetching ? 'animate-spin' : ''}`} />
          </Button>
        </div>
      </div>

      {/* Plans Content Grid */}
      {isLoading ? (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
          {[1, 2, 3].map((i) => (
            <div key={i} className="p-6 rounded-2xl border border-slate-200 bg-white shadow-xs space-y-4 animate-pulse">
              <div className="h-5 bg-slate-100 rounded w-1/2" />
              <div className="h-3 bg-slate-100 rounded w-3/4" />
              <div className="h-8 bg-slate-100 rounded w-1/3" />
              <div className="h-10 bg-slate-100 rounded w-full" />
            </div>
          ))}
        </div>
      ) : isError ? (
        <div className="p-10 rounded-2xl border border-rose-200 bg-rose-50/30 text-center space-y-3">
          <AlertCircle className="w-8 h-8 text-rose-500 mx-auto" />
          <h3 className="text-base font-bold text-slate-900">Failed to load subscription plans</h3>
          <p className="text-xs text-slate-500 max-w-md mx-auto">
            Unable to connect to the canonical plan catalog API. Please verify network connectivity and permissions.
          </p>
          <Button size="sm" variant="outline" onClick={() => refetch()} className="border-rose-200 text-rose-700">
            Retry Loading
          </Button>
        </div>
      ) : filteredPlans.length === 0 ? (
        <div className="p-12 rounded-2xl border border-slate-200/80 bg-white text-center space-y-4 shadow-xs">
          <div className="w-12 h-12 rounded-2xl bg-emerald-50 border border-emerald-100 text-emerald-600 flex items-center justify-center mx-auto">
            <CreditCard className="w-6 h-6" />
          </div>
          <div className="space-y-1">
            <h3 className="text-base font-bold text-slate-900">
              {search || statusFilter !== 'all' ? 'No matching subscription plans' : 'No subscription plans configured'}
            </h3>
            <p className="text-xs text-slate-500 max-w-md mx-auto">
              {search || statusFilter !== 'all'
                ? 'Try adjusting your search terms or status filters.'
                : 'Create canonical Monthly subscription tiers with immutable pricing and staff limits.'}
            </p>
          </div>
          {search || statusFilter !== 'all' ? (
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                setSearch('');
                setStatusFilter('all');
              }}
              className="text-xs"
            >
              Clear Filters
            </Button>
          ) : (
            <Button
              size="sm"
              onClick={() => setCreateSheetOpen(true)}
              className="bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-medium"
            >
              <Plus className="w-4 h-4 mr-1.5" />
              Create First Plan
            </Button>
          )}
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
          {filteredPlans.map((plan) => {
            const current = plan.currentVersion;
            const upcoming = plan.upcomingVersion;
            const enabledFeaturesCount = current
              ? Object.values(current.features || {}).filter(Boolean).length
              : 0;

            return (
              <div
                key={plan.plan_id}
                className={`rounded-2xl border bg-white p-5 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4 flex flex-col justify-between transition-all hover:shadow-md ${
                  plan.status === 'published'
                    ? 'border-emerald-200/80 ring-1 ring-emerald-500/10'
                    : plan.status === 'archived'
                    ? 'border-slate-200/60 bg-slate-50/40 opacity-75'
                    : 'border-slate-200/90'
                }`}
              >
                {/* Card Top */}
                <div className="space-y-3">
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <h3 className="text-base font-bold text-slate-900">{plan.name}</h3>
                      <p className="text-[11px] text-slate-400 font-mono mt-0.5">{plan.plan_id}</p>
                    </div>

                    {plan.status === 'published' ? (
                      <Badge className="border-emerald-200 bg-emerald-50 text-emerald-700 text-[11px]" variant="outline">
                        Published
                      </Badge>
                    ) : plan.status === 'draft' ? (
                      <Badge className="border-amber-200 bg-amber-50 text-amber-700 text-[11px]" variant="outline">
                        Unpublished
                      </Badge>
                    ) : (
                      <Badge className="border-slate-200 bg-slate-100 text-slate-600 text-[11px]" variant="outline">
                        Archived
                      </Badge>
                    )}
                  </div>

                  <p className="text-xs text-slate-500 line-clamp-2 min-h-8">
                    {plan.description || 'No public description provided.'}
                  </p>

                  {/* Financial & Staff Details */}
                  <div className="pt-3 border-t border-slate-100 flex items-baseline justify-between">
                    <div>
                      <div className="text-2xl font-extrabold text-slate-900 tracking-tight">
                        {current ? formatPkrMinor(current.price_minor) : '—'}
                        <span className="text-xs font-normal text-slate-500 ml-1">/ mo</span>
                      </div>
                      <div className="flex items-center gap-1.5 text-[11px] text-slate-500 mt-0.5">
                        <Users className="w-3.5 h-3.5 text-slate-400" />
                        <span>Up to {current ? current.staff_limit : '—'} staff members</span>
                      </div>
                    </div>

                    <div className="text-right">
                      <span className="text-xs font-bold text-purple-700 bg-purple-50 px-2 py-0.5 rounded-lg border border-purple-100">
                        {current ? `v${current.version}` : 'No active version'}
                      </span>
                    </div>
                  </div>

                  {/* Feature Count */}
                  <div className="flex items-center justify-between text-xs pt-2 border-t border-slate-100 text-slate-600">
                    <span className="flex items-center gap-1.5 text-slate-500">
                      <Sparkles className="w-3.5 h-3.5 text-slate-400" />
                      Included Features
                    </span>
                    <span className="font-semibold text-slate-800">
                      {enabledFeaturesCount} of {KNOWN_FEATURES.length}
                    </span>
                  </div>
                  <p className="text-xs text-slate-600">{current ? `Effective ${new Date(current.effective_from || '').toLocaleDateString()}` : 'No current effective version'} · {current?.currency ?? 'PKR'} / month</p>
                  <p className="text-xs font-medium text-slate-700">{plan.allVersions.find((version) => version.subscriber_count !== undefined)?.subscriber_count ?? 0} current subscribers</p>

                  {/* Scheduled Future Version Badge */}
                  {upcoming && (
                    <div className="p-2 rounded-xl bg-amber-50/80 border border-amber-200/80 text-[11px] text-amber-800 flex items-center justify-between">
                      <div className="flex items-center gap-1.5 font-medium">
                        <Clock className="w-3.5 h-3.5 text-amber-600 shrink-0" />
                        <span>v{upcoming.version} scheduled</span>
                      </div>
                      <span className="text-[10px] text-amber-600">
                        {upcoming.effective_from ? new Date(upcoming.effective_from).toLocaleDateString() : ''}
                      </span>
                    </div>
                  )}
                </div>

                {/* Card Action */}
                <div className="pt-3 border-t border-slate-100 flex items-center justify-between">
                  <span className="text-[10px] text-slate-400 font-medium">
                    {plan.allVersions.length} version{plan.allVersions.length === 1 ? '' : 's'} recorded
                  </span>
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => handleManagePlan(plan.plan_id)}
                    className="text-xs h-8 border-slate-200 text-slate-700 hover:bg-slate-50 font-medium"
                  >
                    Manage Plan
                  </Button>
                </div>
              </div>
            );
          })}
        </div>
      )}

      {/* Surface Preservation Notice: Historical versions are immutable (Read-only); Disabled actions safeguard financial ledger */}
      <div className="p-4 rounded-2xl bg-slate-50 border border-slate-200 text-xs text-slate-500 flex items-center justify-between">
        <p>
          Historical versions are immutable (<strong className="font-semibold text-slate-700">Read-only</strong>).
          Direct mutation is <strong className="font-semibold text-slate-700">Disabled</strong> to preserve subscriber continuity.
        </p>
        <span className="text-[11px] text-slate-400">OrderPilot Dual Billing Engine</span>
      </div>

      {/* Create Plan Drawer */}
      <CreatePlanSheet open={createSheetOpen} onOpenChange={setCreateSheetOpen} />

      {/* Plan Management Drawer */}
      <PlanManagementSheet
        planId={selectedPlanId}
        open={manageSheetOpen}
        onOpenChange={setManageSheetOpen}
      />
      </>}
    </div>
  );
}
