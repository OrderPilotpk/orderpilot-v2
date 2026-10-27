import { useState, useMemo, useEffect } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
  Building2,
  Plus,
  MoreVertical,
  Eye,
  ShieldAlert,
  CreditCard,
  Sliders,
  RefreshCw,
  Building,
  Check,
  X,
  Clock,
  Trash2,
  Archive,
  RotateCcw,
} from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { AddBusinessModal } from '../modals/AddBusinessModal';
import { ApproveBusinessModal } from '../modals/ApproveBusinessModal';
import { SuspendBusinessModal } from '../modals/SuspendBusinessModal';
import { ChangePlanModal } from '../modals/ChangePlanModal';
import { ResetWhatsAppModal } from '../modals/ResetWhatsAppModal';
import { DeleteBusinessModal } from '../modals/DeleteBusinessModal';
import {
  Business,
  BusinessType,
  BusinessStatus,
  PlanType,
  WhatsAppStatus,
} from '../mock/mockAdminData';
import { useSuperAdminBusinesses, useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

export function computeBusinessDisplayStatus(item: {
  is_active?: boolean;
  approval_status?: string;
  is_trial_expired?: boolean;
  is_trial_active?: boolean;
  trial_ends_at?: string | null;
  deleted_at?: string | null;
}): string {
  // Precedence:
  // 1. Archived
  if (item.deleted_at || item.approval_status === 'archived') {
    return 'archived';
  }
  // 2. Pending Approval
  if (item.approval_status === 'pending') {
    return 'pending';
  }
  // 3. Rejected
  if (item.approval_status === 'rejected') {
    return 'rejected';
  }
  // 4. Suspended (operationally suspended business must NOT display as trial_expired)
  if (item.is_active === false) {
    return 'suspended';
  }
  // 5. Trial Expired
  if (item.is_trial_expired) {
    return 'trial_expired';
  }
  // 6. Trial Active (authoritative backend indicator)
  if (item.is_trial_active) {
    return 'trial_active';
  }
  // 7. Active
  return 'active';
}

export function BusinessesListPage() {
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();

  const normalizeStatus = (param: string | null): string => {
    if (!param) return 'all';
    if (param === 'trial_expired') return 'expired';
    if (param === 'trial_active') return 'trial';
    return param;
  };

  const initialStatus = normalizeStatus(searchParams.get('status'));

  // Search & Filter State
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedType, setSelectedType] = useState<BusinessType | 'all'>('all');
  const [selectedStatus, setSelectedStatus] = useState<string>(initialStatus);
  const [selectedPlan, setSelectedPlan] = useState<PlanType | 'all'>('all');
  const [selectedWhatsapp, setSelectedWhatsapp] = useState<WhatsAppStatus | 'all'>('all');
  const [selectedAi, setSelectedAi] = useState<'all' | 'enabled' | 'disabled'>('all');
  const [selectedOnboarding, setSelectedOnboarding] = useState<'all' | 'complete' | 'incomplete'>('all');
  const [currentPage, setCurrentPage] = useState(1);

  // Sync state when URL status changes (e.g. back/forward or external deep link)
  useEffect(() => {
    const currentUrlStatus = normalizeStatus(searchParams.get('status'));
    if (currentUrlStatus !== selectedStatus) {
      setSelectedStatus(currentUrlStatus);
      setCurrentPage(1);
    }
  }, [searchParams]);

  // Real API Queries & Mutations
  const { data: apiResponse, isLoading: isApiLoading } = useSuperAdminBusinesses({
    search: searchQuery || undefined,
    vertical: selectedType !== 'all' ? selectedType : undefined,
    status: selectedStatus !== 'all' ? selectedStatus : undefined,
    page: currentPage,
  });

  const {
    toggleStatus,
    toggleAi,
    approveBusiness,
    rejectBusiness,
    createBusiness,
    archiveBusiness,
    restoreBusiness,
    purgeBusiness,
    isArchivingBusiness,
    isPurgingBusiness,
  } = useSuperAdminMutations();

  // Active Action Menu Dropdown State
  const [activeMenuId, setActiveMenuId] = useState<string | null>(null);

  // Modal States
  const [isAddModalOpen, setIsAddModalOpen] = useState(false);
  const [approvalModalTarget, setApprovalModalTarget] = useState<{
    id: string;
    name: string;
    planId: string;
    requestedBillingModel?: 'pay_per_order' | 'monthly_subscription';
    requestedPlanName?: string | null;
    requestedPlanVersion?: number | null;
    requestedPlanPriceMinor?: number | null;
    requestedPlanCurrency?: string | null;
    requestedPlanVersionId?: string | null;
    isRequestedVersionEligible?: boolean | null;
  } | null>(null);
  const [suspendModalTarget, setSuspendModalTarget] = useState<Business | null>(null);
  const [planModalTarget, setPlanModalTarget] = useState<Business | null>(null);
  const [resetWaModalTarget, setResetWaModalTarget] = useState<Business | null>(null);
  const [deleteModalTarget, setDeleteModalTarget] = useState<{ business: { id: string; name: string }; mode: 'archive' | 'purge' } | null>(null);

  // Derived Display List (Live API Data mapped to UI)
  const displayBusinesses = useMemo<any[]>(() => {
    if (apiResponse?.data) {
      return apiResponse.data.map((item: any) => ({
        id: item.id,
        name: item.name,
        slug: item.slug || item.id,
        type: (item.type || 'restaurant') as BusinessType,
        ownerName: item.owner?.name || 'N/A',
        email: item.owner?.email || 'N/A',
        phone: item.phone || item.whatsapp?.phone || 'N/A',
        whatsappNumber: item.whatsapp?.phone || item.phone || 'N/A',
        plan: (item.subscription?.plan?.name || item.plan || 'Business Plan') as PlanType,
        status: computeBusinessDisplayStatus(item),
        isActive: Boolean(item.is_active),
        isTrialExpired: Boolean(item.is_trial_expired),
        isTrialActive: Boolean(item.is_trial_active),
        trialEndsAt: item.trial_ends_at || null,
        approvalStatus: item.approval_status || 'approved',
        requestedPlan: item.requested_plan || 'trial',
        requestedBillingModel: item.requested_billing_model,
        requestedPlanVersionId: item.requested_plan_version_id,
        requestedPlanName: item.requested_plan_name,
        requestedPlanVersion: item.requested_plan_version,
        requestedPlanPriceMinor: item.requested_plan_price_minor,
        requestedPlanCurrency: item.requested_plan_currency,
        isRequestedVersionEligible: item.is_requested_version_eligible,
        whatsappStatus: (item.whatsapp?.status || 'disconnected') as WhatsAppStatus,
        aiEnabled: Boolean(item.ai_enabled),
        onboardingStatus: (item.onboarding_status || 'pending') as any,
        joinedAt: item.created_at ? new Date(item.created_at).toLocaleDateString() : 'N/A',
        lastActiveAt: item.last_active_at ? new Date(item.last_active_at).toLocaleDateString() : 'N/A',
        address: item.address || 'N/A',
        timezone: item.timezone || 'UTC',
        currency: item.currency || 'PKR',
        metrics: {
          customersCount: item.stats?.customers_count || 0,
          newCustomersCount: item.stats?.new_customers_count || 0,
          returningCustomersCount: item.stats?.returning_customers_count || 0,
          revenue: item.stats?.revenue || 0,
          totalTransactions: item.stats?.orders_count || 0,
          completedTransactions: item.stats?.completed_orders_count || item.stats?.orders_count || 0,
          pendingTransactions: item.stats?.pending_orders_count || 0,
          cancelledTransactions: item.stats?.cancelled_orders_count || 0,
        },
        operationalConfig: {
          orderingEnabled: Boolean(item.ordering_enabled),
          deliveryEnabled: Boolean(item.delivery_enabled),
          pickupEnabled: Boolean(item.pickup_enabled),
        },
      }));
    }
    return [];
  }, [apiResponse]);

  const isFiltered =
    searchQuery !== '' ||
    selectedType !== 'all' ||
    selectedStatus !== 'all' ||
    selectedPlan !== 'all' ||
    selectedWhatsapp !== 'all' ||
    selectedAi !== 'all' ||
    selectedOnboarding !== 'all';

  const handleStatusFilterChange = (newStatus: string) => {
    setSelectedStatus(newStatus);
    setCurrentPage(1);
    const newParams = new URLSearchParams(searchParams);
    if (newStatus && newStatus !== 'all') {
      newParams.set('status', newStatus);
    } else {
      newParams.delete('status');
    }
    setSearchParams(newParams);
  };

  const handleTypeChange = (type: BusinessType | 'all') => {
    setSelectedType(type);
    setCurrentPage(1);
  };

  const handleSearchChange = (query: string) => {
    setSearchQuery(query);
    setCurrentPage(1);
  };

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedType('all');
    setSelectedStatus('all');
    setSelectedPlan('all');
    setSelectedWhatsapp('all');
    setSelectedAi('all');
    setSelectedOnboarding('all');
    setCurrentPage(1);
    const newParams = new URLSearchParams(searchParams);
    newParams.delete('status');
    setSearchParams(newParams);
  };

  const totalPages = apiResponse?.meta?.last_page ?? Math.ceil(displayBusinesses.length / 10) ?? 1;
  const totalItemsCount = apiResponse?.meta?.total ?? displayBusinesses.length;

  // Handlers
  const handleAddBusiness = async (payload: any) => {
    try {
      await createBusiness(payload);
      setIsAddModalOpen(false);
    } catch (e) {
      console.error('Failed to create business store', e);
    }
  };

  const handleApproveBusiness = async (
    payload: 'pay_per_order' | { billing_model: 'monthly_subscription'; plan_version_id?: string } | any
  ) => {
    if (!approvalModalTarget) return;

    try {
      const isMonthly = typeof payload === 'object' && payload?.billing_model === 'monthly_subscription';
      if (isMonthly) {
        await approveBusiness({
          id: approvalModalTarget.id,
          billing_model: 'monthly_subscription',
          plan_version_id: payload.plan_version_id || approvalModalTarget.requestedPlanVersionId || undefined,
        });
      } else {
        await approveBusiness({
          id: approvalModalTarget.id,
          plan_id: approvalModalTarget.planId,
          trial_days: 3,
          billing_model: 'pay_per_order',
        });
      }
      setActiveMenuId(null);
      setApprovalModalTarget(null);
    } catch (e) {
      console.error('Failed to approve business registration', e);
    }
  };

  const handleRejectBusiness = async (id: string) => {
    try {
      await rejectBusiness(id);
      setActiveMenuId(null);
    } catch (e) {
      console.error('Failed to reject business registration', e);
    }
  };

  const handleArchiveConfirm = async (businessId: string) => {
    if (!deleteModalTarget) return;
    try {
      if (deleteModalTarget.mode === 'purge') {
        await purgeBusiness(businessId);
      } else {
        await archiveBusiness(businessId);
      }
      setDeleteModalTarget(null);
    } catch (e) {
      console.error('Failed to process business deletion action', e);
    }
  };

  const handleRestoreBusiness = async (businessId: string) => {
    try {
      await restoreBusiness(businessId);
      setActiveMenuId(null);
    } catch (e) {
      console.error('Failed to restore business', e);
    }
  };

  const handleStatusChange = async (targetBusinessId: string, _newStatus: 'active' | 'suspended', reason?: string, notes?: string) => {
    try {
      await toggleStatus({ id: targetBusinessId, reason, notes });
    } catch (e) {
      console.error('Failed to toggle business status', e);
    }
  };

  const handleToggleAi = async (targetBusinessId: string) => {
    try {
      await toggleAi(targetBusinessId);
    } catch (e) {
      console.error('Failed to toggle AI status', e);
    }
  };

  const handlePlanChange = (_businessId: string, _newPlan: PlanType) => {
    // Updated via backend API
  };

  const handleResetWhatsApp = (_businessId: string) => {
    // Updated via gateway session reset
  };

  const tableColumns = [
    { key: 'business', label: 'Business' },
    { key: 'type', label: 'Type' },
    { key: 'owner', label: 'Owner' },
    { key: 'plan', label: 'Plan' },
    { key: 'whatsapp', label: 'WhatsApp' },
    { key: 'ai', label: 'AI Bot' },
    { key: 'last_activity', label: 'Last Activity' },
    { key: 'status', label: 'Status' },
    { key: 'joined', label: 'Joined' },
    { key: 'actions', label: 'Actions', align: 'right' as const },
  ];

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <AdminHeader
        title="Businesses"
        subtitle="Manage all businesses using OrderPilot."
        primaryAction={
          <button
            onClick={() => setIsAddModalOpen(true)}
            className="inline-flex items-center gap-2 px-4 py-2 text-xs font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-xs transition-all"
          >
            <Plus className="w-4 h-4" />
            Add Business
          </button>
        }
      />

      {/* Search & Multi-Filter Bar */}
      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={handleSearchChange}
        searchPlaceholder="Search by business, owner, email, phone, ID, or WhatsApp number..."
        isFiltered={isFiltered}
        onClearFilters={handleClearFilters}
        filters={
          <>
            {/* Business Type */}
            <select
              value={selectedType}
              onChange={(e) => handleTypeChange(e.target.value as BusinessType | 'all')}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary font-medium text-brand-navy capitalize"
            >
              <option value="all">Type: All</option>
              <option value="restaurant">Restaurant</option>
              <option value="salon">Salon</option>
              <option value="clinic">Clinic</option>
              <option value="ecommerce">Ecommerce</option>
              <option value="agency">Agency</option>
              <option value="other">Other</option>
            </select>

            {/* Status */}
            <select
              value={selectedStatus}
              onChange={(e) => handleStatusFilterChange(e.target.value)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary font-medium text-brand-navy capitalize"
            >
              <option value="all">Status: All</option>
              <option value="pending">Pending Approvals</option>
              <option value="active">Active</option>
              <option value="trial">Trial</option>
              <option value="suspended">Suspended</option>
              <option value="expired">Expired</option>
              <option value="archived">Archived / Soft-Deleted</option>
            </select>

            {/* Plan */}
            <select
              value={selectedPlan}
              onChange={(e) => setSelectedPlan(e.target.value as PlanType | 'all')}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary font-medium text-brand-navy"
            >
              <option value="all">Plan: All</option>
              <option value="Starter">Starter</option>
              <option value="Pro">Pro</option>
              <option value="Business">Business</option>
            </select>

            {/* WhatsApp */}
            <select
              value={selectedWhatsapp}
              onChange={(e) => setSelectedWhatsapp(e.target.value as WhatsAppStatus | 'all')}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary font-medium text-brand-navy capitalize"
            >
              <option value="all">WhatsApp: All</option>
              <option value="connected">Connected</option>
              <option value="disconnected">Disconnected</option>
              <option value="setup_pending">Setup Pending</option>
            </select>

            {/* AI */}
            <select
              value={selectedAi}
              onChange={(e) => setSelectedAi(e.target.value as any)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary font-medium text-brand-navy"
            >
              <option value="all">AI: All</option>
              <option value="enabled">Enabled</option>
              <option value="disabled">Disabled</option>
            </select>

            {/* Onboarding */}
            <select
              value={selectedOnboarding}
              onChange={(e) => setSelectedOnboarding(e.target.value as any)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary font-medium text-brand-navy"
            >
              <option value="all">Onboarding: All</option>
              <option value="complete">Complete</option>
              <option value="incomplete">Incomplete</option>
            </select>
          </>
        }
      />

      {/* Business Table */}
      <AdminDataTable
        columns={tableColumns}
        isEmpty={displayBusinesses.length === 0}
        totalItems={totalItemsCount}
        currentPage={currentPage}
        totalPages={totalPages}
        onPageChange={setCurrentPage}
      >
        {displayBusinesses.map((b) => (
          <tr key={b.id} className="hover:bg-brand-bg/50 transition-colors">
            {/* Business Cell */}
            <td className="px-4 py-3 font-semibold text-brand-navy">
              <div className="flex items-center gap-3">
                <div className="w-8 h-8 rounded-lg bg-brand-primary-light text-brand-primary-hover font-bold flex items-center justify-center text-xs shrink-0 border border-brand-primary/20">
                  <Building className="w-4 h-4" />
                </div>
                <div>
                  <div
                    onClick={() => navigate(`/admin/businesses/${b.id}`)}
                    className="hover:text-brand-primary hover:underline cursor-pointer font-bold"
                  >
                    {b.name}
                  </div>
                  <span className="text-[10px] font-mono text-brand-muted block font-normal">{b.id}</span>
                </div>
              </div>
            </td>

            {/* Type */}
            <td className="px-4 py-3">
              <BusinessTypeBadge type={b.type} />
            </td>

            {/* Owner */}
            <td className="px-4 py-3 font-medium text-brand-slate">
              <div>
                <div>{b.ownerName}</div>
                <div className="text-[11px] text-brand-muted font-normal">{b.email}</div>
              </div>
            </td>

            {/* Plan */}
            <td className="px-4 py-3 font-bold text-purple-700">{b.plan}</td>

            {/* WhatsApp */}
            <td className="px-4 py-3">
              <StatusBadge status={b.whatsappStatus} />
            </td>

            {/* AI Bot Toggle Badge */}
            <td className="px-4 py-3">
              <button
                onClick={() => handleToggleAi(b.id)}
                title="Click to toggle AI bot status"
                className={`inline-flex px-2 py-0.5 rounded text-[11px] font-semibold border transition-all cursor-pointer hover:opacity-80 ${
                  b.aiEnabled
                    ? 'bg-brand-primary-light text-brand-primary-hover border-brand-primary/30'
                    : 'bg-slate-100 text-slate-500 border-slate-200'
                }`}
              >
                {b.aiEnabled ? 'Enabled' : 'Disabled'}
              </button>
            </td>

            {/* Last Activity */}
            <td className="px-4 py-3 text-brand-muted">{b.lastActiveAt}</td>

            {/* Status */}
            <td className="px-4 py-3">
              <div className="flex flex-col gap-0.5 items-start">
                <StatusBadge status={b.status} />
                {b.trialEndsAt && (b.status === 'trial_expired' || b.status === 'trial_active') && (
                  <span className="text-[10px] text-brand-muted font-medium">
                    {b.status === 'trial_expired' ? 'Ended ' : 'Ends '}
                    {new Date(b.trialEndsAt).toLocaleDateString()}
                  </span>
                )}
              </div>
            </td>

            {/* Joined */}
            <td className="px-4 py-3 text-brand-muted">{b.joinedAt}</td>

            {/* Actions 3-dot Dropdown */}
            <td className="px-4 py-3 text-right relative">
              <button
                onClick={() => setActiveMenuId(activeMenuId === b.id ? null : b.id)}
                className="p-1.5 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg transition-colors"
              >
                <MoreVertical className="w-4 h-4" />
              </button>

              {activeMenuId === b.id && (
                <>
                  <div className="fixed inset-0 z-10" onClick={() => setActiveMenuId(null)} />
                  <div className="absolute right-4 top-10 z-20 bg-white border border-brand-border rounded-xl shadow-lg p-1.5 w-56 text-left space-y-1 animate-in fade-in duration-100">
                    {b.approvalStatus === 'archived' ? (
                      <>
                        <button
                          onClick={() => handleRestoreBusiness(b.id)}
                          className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-bold text-emerald-700 hover:bg-emerald-50 rounded-lg"
                        >
                          <RotateCcw className="w-3.5 h-3.5 text-emerald-600" />
                          Restore Business (1-Click)
                        </button>
                        <button
                          onClick={() => {
                            setActiveMenuId(null);
                            setDeleteModalTarget({ business: { id: b.id, name: b.name }, mode: 'purge' });
                          }}
                          className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-50 rounded-lg"
                        >
                          <Trash2 className="w-3.5 h-3.5 text-rose-600" />
                          Purge Permanently
                        </button>
                      </>
                    ) : (
                      <>
                        {b.approvalStatus === 'pending' ? (
                          <>
                            <button
                              onClick={() => {
                                setActiveMenuId(null);
                                setApprovalModalTarget({
                                  id: b.id,
                                  name: b.name,
                                  planId: b.requestedPlan || 'business',
                                  requestedBillingModel: b.requestedBillingModel,
                                  requestedPlanName: b.requestedPlanName,
                                  requestedPlanVersion: b.requestedPlanVersion,
                                  requestedPlanPriceMinor: b.requestedPlanPriceMinor,
                                  requestedPlanCurrency: b.requestedPlanCurrency,
                                  requestedPlanVersionId: b.requestedPlanVersionId,
                                  isRequestedVersionEligible: b.isRequestedVersionEligible,
                                });
                              }}
                              className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-bold text-emerald-700 hover:bg-emerald-50 rounded-lg"
                            >
                              <Check className="w-3.5 h-3.5 text-emerald-600" />
                              {b.requestedBillingModel === 'monthly_subscription'
                                ? 'Approve (14-Day Trial)'
                                : 'Approve (3-Day Trial)'}
                            </button>
                            <button
                              onClick={() => handleRejectBusiness(b.id)}
                              className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-rose-600 hover:bg-rose-50 rounded-lg"
                            >
                              <X className="w-3.5 h-3.5 text-rose-600" />
                              Reject Request
                            </button>
                            <div className="h-px bg-brand-border my-1" />
                          </>
                        ) : null}

                        <button
                          onClick={() => {
                            setActiveMenuId(null);
                            navigate(`/admin/businesses/${b.id}`);
                          }}
                          className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-brand-navy hover:bg-brand-bg rounded-lg"
                        >
                          <Eye className="w-3.5 h-3.5 text-brand-primary" />
                          View Business 360
                        </button>

                        <button
                          onClick={() => {
                            setActiveMenuId(null);
                            setSuspendModalTarget(b);
                          }}
                          className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-brand-navy hover:bg-brand-bg rounded-lg"
                        >
                          <ShieldAlert className="w-3.5 h-3.5 text-rose-600" />
                          {b.isActive ? 'Suspend Business' : 'Activate Business'}
                        </button>

                        <button type="button" disabled className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-slate-400 rounded-lg cursor-not-allowed">
                          <CreditCard className="w-3.5 h-3.5 text-slate-400" />
                          Change Plan (Disabled)
                        </button>

                        <button
                          onClick={() => {
                            setActiveMenuId(null);
                            navigate(`/admin/businesses/${b.id}?tab=features`);
                          }}
                          className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-brand-navy hover:bg-brand-bg rounded-lg"
                        >
                          <Sliders className="w-3.5 h-3.5 text-amber-600" />
                          Feature Access Matrix
                        </button>

                        <button
                          onClick={() => {
                            setActiveMenuId(null);
                            setResetWaModalTarget(b);
                          }}
                          className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-brand-navy hover:bg-brand-bg rounded-lg"
                        >
                          <RefreshCw className="w-3.5 h-3.5 text-blue-600" />
                          Reset WhatsApp Connection
                        </button>

                        <div className="h-px bg-brand-border my-1" />

                        <button
                          onClick={() => {
                            setActiveMenuId(null);
                            setDeleteModalTarget({ business: { id: b.id, name: b.name }, mode: 'archive' });
                          }}
                          className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-amber-700 hover:bg-amber-50 rounded-lg"
                        >
                          <Archive className="w-3.5 h-3.5 text-amber-600" />
                          Archive Entry
                        </button>

                        <button
                          onClick={() => {
                            setActiveMenuId(null);
                            setDeleteModalTarget({ business: { id: b.id, name: b.name }, mode: 'purge' });
                          }}
                          className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50 rounded-lg"
                        >
                          <Trash2 className="w-3.5 h-3.5 text-rose-600" />
                          Delete Permanently
                        </button>
                      </>
                    )}
                  </div>
                </>
              )}
            </td>
          </tr>
        ))}
      </AdminDataTable>

      {/* Add Business Modal */}
      <AddBusinessModal
        isOpen={isAddModalOpen}
        onClose={() => setIsAddModalOpen(false)}
        onAdd={handleAddBusiness}
      />

      <ApproveBusinessModal
        isOpen={!!approvalModalTarget}
        businessName={approvalModalTarget?.name || ''}
        requestedBillingModel={approvalModalTarget?.requestedBillingModel}
        requestedPlanName={approvalModalTarget?.requestedPlanName}
        requestedPlanVersion={approvalModalTarget?.requestedPlanVersion}
        requestedPlanPriceMinor={approvalModalTarget?.requestedPlanPriceMinor}
        requestedPlanCurrency={approvalModalTarget?.requestedPlanCurrency}
        requestedPlanVersionId={approvalModalTarget?.requestedPlanVersionId}
        isRequestedVersionEligible={approvalModalTarget?.isRequestedVersionEligible}
        onClose={() => setApprovalModalTarget(null)}
        onApprove={handleApproveBusiness}
      />

      {/* Suspend Confirmation Modal */}
      <SuspendBusinessModal
        business={suspendModalTarget}
        isOpen={!!suspendModalTarget}
        onClose={() => setSuspendModalTarget(null)}
        onConfirm={handleStatusChange}
      />

      {/* Change Plan Modal */}
      <ChangePlanModal
        business={planModalTarget}
        isOpen={!!planModalTarget}
        onClose={() => setPlanModalTarget(null)}
        onConfirm={handlePlanChange}
      />

      {/* Reset WhatsApp Modal */}
      <ResetWhatsAppModal
        business={resetWaModalTarget}
        isOpen={!!resetWaModalTarget}
        onClose={() => setResetWaModalTarget(null)}
        onConfirm={handleResetWhatsApp}
      />

      {/* Delete / Archive Confirmation Modal */}
      <DeleteBusinessModal
        business={deleteModalTarget?.business || null}
        mode={deleteModalTarget?.mode || 'archive'}
        isOpen={!!deleteModalTarget}
        onClose={() => setDeleteModalTarget(null)}
        onConfirm={handleArchiveConfirm}
        isLoading={isArchivingBusiness || isPurgingBusiness}
      />
    </div>
  );
}

