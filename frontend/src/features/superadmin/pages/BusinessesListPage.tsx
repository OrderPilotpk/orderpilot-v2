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
import { SuspendBusinessModal } from '../modals/SuspendBusinessModal';
import { ChangePlanModal } from '../modals/ChangePlanModal';
import { ResetWhatsAppModal } from '../modals/ResetWhatsAppModal';
import { DeleteBusinessModal } from '../modals/DeleteBusinessModal';
import { ConfirmModal } from '../../../components/ui/confirm-modal';
import { ApproveBusinessDialog, useMonthlyOnboardingEnabled } from '../onboarding/ApproveBusinessDialog';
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
    isApprovingBusiness,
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
  const [rejectTarget, setRejectTarget] = useState<{ id: string; name: string } | null>(null);
  // Monthly onboarding control on: approving asks for the commercial model and plan first (the dialog). Off: the approval is exactly as before.
  const monthlyOnboardingOn = useMonthlyOnboardingEnabled();
  const [approveTarget, setApproveTarget] = useState<{ id: string; name: string } | null>(null);
  const [approveError, setApproveError] = useState<string | null>(null);

  // Modal States
  const [isAddModalOpen, setIsAddModalOpen] = useState(false);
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

  const isFiltered = searchQuery !== '' || selectedType !== 'all' || selectedStatus !== 'all';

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

  const handleApproveBusiness = async (id: string, planId: string = 'business') => {
    try {
      await approveBusiness({ id, plan_id: planId });
      setActiveMenuId(null);
    } catch (e) {
      // The server explains a refused approval (already approved, pricing not set up, …); show it, as Business 360 does.
      console.error('Failed to approve business registration', e);
      window.alert(e instanceof Error && e.message ? e.message : 'The business could not be approved.');
    }
  };

  const handleRejectBusiness = async (id: string) => {
    try {
      await rejectBusiness(id);
      setActiveMenuId(null);
    } catch (e) {
      console.error('Failed to reject business registration', e);
      window.alert(e instanceof Error && e.message ? e.message : 'The registration could not be rejected.');
    }
  };

  const handleArchiveConfirm = async (businessId: string, reason?: string, totpCode?: string) => {
    if (!deleteModalTarget) return;
    try {
      if (deleteModalTarget.mode === 'purge') {
        await purgeBusiness({ id: businessId, reason: reason ?? '', totpCode });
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

  const typeLabel: Record<string, string> = { restaurant: 'Restaurant', salon: 'Salon', clinic: 'Clinic', ecommerce: 'Ecommerce', agency: 'Agency', other: 'Other' };
  const statusLabel: Record<string, string> = {
    pending: 'Waiting for approval', active: 'Active', trial: 'In trial', suspended: 'Suspended', expired: 'Trial expired', archived: 'Archived',
  };
  const activeSummary = [
    selectedType !== 'all' ? typeLabel[selectedType] : null,
    selectedStatus !== 'all' ? statusLabel[selectedStatus] ?? selectedStatus : null,
    searchQuery ? `"${searchQuery}"` : null,
  ].filter(Boolean).join(' · ');

  const tableColumns = [
    { key: 'business', label: 'Business' },
    { key: 'type', label: 'Type' },
    { key: 'owner', label: 'Owner' },
    { key: 'plan', label: 'Plan' },
    { key: 'whatsapp', label: 'WhatsApp' },
    { key: 'ai', label: 'AI assistant' },
    { key: 'status', label: 'Status' },
    { key: 'last_activity', label: 'Last active' },
    { key: 'actions', label: 'Actions', align: 'right' as const },
  ];

  const selectClass =
    'min-h-11 rounded-lg border border-line-strong bg-paper px-3 text-base text-ink focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30 sm:min-h-10 sm:text-sm';
  const menuItem = 'flex min-h-11 w-full items-center gap-2.5 rounded-lg px-3 text-left text-sm text-ink hover:bg-counter sm:min-h-10';
  const menuDanger = 'flex min-h-11 w-full items-center gap-2.5 rounded-lg px-3 text-left text-sm text-danger hover:bg-danger-soft sm:min-h-10';

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Businesses"
        subtitle="Every business on OrderPilot. Open one to see everything about it."
        primaryAction={
          <button
            type="button"
            onClick={() => setIsAddModalOpen(true)}
            className="inline-flex min-h-11 items-center gap-2 rounded-lg bg-accent px-4 text-sm font-semibold text-accent-on hover:bg-accent-strong sm:min-h-10"
          >
            <Plus className="h-4 w-4" aria-hidden="true" />
            Add business
          </button>
        }
      />

      {/* Only the filters the server applies: business type and status. */}
      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={handleSearchChange}
        searchPlaceholder="Search businesses, owners, email or phone…"
        isFiltered={isFiltered}
        activeSummary={activeSummary}
        onClearFilters={handleClearFilters}
        filters={
          <>
            <label className="flex flex-col gap-1 text-sm font-medium text-ink">
              Type
              <select value={selectedType} onChange={(e) => handleTypeChange(e.target.value as BusinessType | 'all')} className={selectClass}>
                <option value="all">All types</option>
                <option value="restaurant">Restaurant</option>
                <option value="salon">Salon</option>
                <option value="clinic">Clinic</option>
                <option value="ecommerce">Ecommerce</option>
                <option value="agency">Agency</option>
                <option value="other">Other</option>
              </select>
            </label>
            <label className="flex flex-col gap-1 text-sm font-medium text-ink">
              Status
              <select value={selectedStatus} onChange={(e) => handleStatusFilterChange(e.target.value)} className={selectClass}>
                <option value="all">All statuses</option>
                <option value="pending">Waiting for approval</option>
                <option value="active">Active</option>
                <option value="trial">In trial</option>
                <option value="suspended">Suspended</option>
                <option value="expired">Trial expired</option>
                <option value="archived">Archived</option>
              </select>
            </label>
          </>
        }
      />

      <AdminDataTable
        columns={tableColumns}
        isEmpty={!isApiLoading && displayBusinesses.length === 0}
        emptyMessage={isFiltered ? 'No business matches these filters.' : 'No business has signed up yet.'}
        totalItems={totalItemsCount}
        currentPage={currentPage}
        totalPages={totalPages}
        onPageChange={setCurrentPage}
      >
        {displayBusinesses.map((b) => (
          <tr key={b.id} className="hover:bg-counter">
            <td className="px-4 py-3">
              <button
                type="button"
                onClick={() => navigate(`/admin/businesses/${b.id}`)}
                className="text-left font-semibold text-ink hover:text-accent hover:underline"
              >
                {b.name}
              </button>
              <span className="block text-xs text-ink-muted">{b.slug}</span>
            </td>
            <td className="px-4 py-3"><BusinessTypeBadge type={b.type} /></td>
            <td className="px-4 py-3">
              <span className="block">{b.ownerName}</span>
              <span className="block text-xs text-ink-muted">{b.email}</span>
            </td>
            <td className="px-4 py-3">{b.plan}</td>
            <td className="px-4 py-3"><StatusBadge status={b.whatsappStatus} /></td>
            <td className="px-4 py-3">
              <button
                type="button"
                onClick={() => handleToggleAi(b.id)}
                aria-pressed={b.aiEnabled}
                aria-label={`AI assistant for ${b.name}: ${b.aiEnabled ? 'on, turn off' : 'off, turn on'}`}
                className={`inline-flex min-h-11 items-center rounded-lg border px-3 text-sm font-medium sm:min-h-8 ${
                  b.aiEnabled ? 'border-success/30 bg-success-soft text-success' : 'border-line bg-counter text-ink-muted'
                }`}
              >
                {b.aiEnabled ? 'On' : 'Off'}
              </button>
            </td>
            <td className="px-4 py-3">
              <span className="inline-flex flex-col items-end gap-0.5 md:items-start">
                <StatusBadge status={b.status} />
                {b.trialEndsAt && (b.status === 'trial_expired' || b.status === 'trial_active') && (
                  <span className="text-xs text-ink-muted">
                    {b.status === 'trial_expired' ? 'Ended ' : 'Ends '}
                    {new Date(b.trialEndsAt).toLocaleDateString()}
                  </span>
                )}
              </span>
            </td>
            <td className="px-4 py-3 text-ink-muted">{b.lastActiveAt}</td>
            <td className="relative px-4 py-3 text-right">
              <button
                type="button"
                onClick={() => setActiveMenuId(activeMenuId === b.id ? null : b.id)}
                aria-haspopup="menu"
                aria-expanded={activeMenuId === b.id}
                aria-label={`Actions for ${b.name}`}
                className="inline-flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-counter hover:text-ink sm:h-9 sm:w-9"
              >
                <MoreVertical className="h-4 w-4" />
              </button>

              {activeMenuId === b.id && (
                <>
                  <div className="fixed inset-0 z-10" onClick={() => setActiveMenuId(null)} aria-hidden="true" />
                  <div role="menu" className="absolute right-4 top-12 z-20 w-64 space-y-1 rounded-xl border border-line bg-paper p-1.5 text-left shadow-raised">
                    {b.approvalStatus === 'archived' ? (
                      <>
                        <button type="button" role="menuitem" onClick={() => handleRestoreBusiness(b.id)} className={menuItem}>
                          <RotateCcw className="h-4 w-4 text-ink-subtle" aria-hidden="true" />
                          Restore business
                        </button>
                        <div className="my-1 h-px bg-line" />
                        <button
                          type="button"
                          role="menuitem"
                          onClick={() => {
                            setActiveMenuId(null);
                            setDeleteModalTarget({ business: { id: b.id, name: b.name }, mode: 'purge' });
                          }}
                          className={menuDanger}
                        >
                          <Trash2 className="h-4 w-4" aria-hidden="true" />
                          Delete permanently…
                        </button>
                      </>
                    ) : (
                      <>
                        {b.approvalStatus === 'pending' && (
                          <>
                            <button type="button" role="menuitem" onClick={() => (monthlyOnboardingOn ? (setActiveMenuId(null), setApproveError(null), setApproveTarget({ id: b.id, name: b.name })) : handleApproveBusiness(b.id, b.requestedPlan || 'business'))} className={menuItem}>
                              <Check className="h-4 w-4 text-success" aria-hidden="true" />
                              Approve with a free trial
                            </button>
                            <button
                              type="button"
                              role="menuitem"
                              onClick={() => {
                                setActiveMenuId(null);
                                setRejectTarget({ id: b.id, name: b.name });
                              }}
                              className={menuItem}
                            >
                              <X className="h-4 w-4 text-ink-subtle" aria-hidden="true" />
                              Reject sign-up…
                            </button>
                            <div className="my-1 h-px bg-line" />
                          </>
                        )}

                        <button
                          type="button"
                          role="menuitem"
                          onClick={() => {
                            setActiveMenuId(null);
                            navigate(`/admin/businesses/${b.id}`);
                          }}
                          className={menuItem}
                        >
                          <Eye className="h-4 w-4 text-ink-subtle" aria-hidden="true" />
                          Open Business 360
                        </button>
                        <button
                          type="button"
                          role="menuitem"
                          onClick={() => {
                            setActiveMenuId(null);
                            navigate(`/admin/businesses/${b.id}?tab=features`);
                          }}
                          className={menuItem}
                        >
                          <Sliders className="h-4 w-4 text-ink-subtle" aria-hidden="true" />
                          Feature access
                        </button>
                        <button
                          type="button"
                          role="menuitem"
                          onClick={() => {
                            setActiveMenuId(null);
                            setResetWaModalTarget(b);
                          }}
                          className={menuItem}
                        >
                          <RefreshCw className="h-4 w-4 text-ink-subtle" aria-hidden="true" />
                          Reset WhatsApp connection…
                        </button>
                        <button type="button" role="menuitem" disabled className={`${menuItem} cursor-not-allowed text-ink-subtle hover:bg-transparent`}>
                          <CreditCard className="h-4 w-4" aria-hidden="true" />
                          Change plan (not available)
                        </button>

                        <div className="my-1 h-px bg-line" />
                        <p className="px-3 pt-1 text-xs font-medium text-ink-muted">Careful</p>
                        <button
                          type="button"
                          role="menuitem"
                          onClick={() => {
                            setActiveMenuId(null);
                            setSuspendModalTarget(b);
                          }}
                          className={b.isActive ? menuDanger : menuItem}
                        >
                          <ShieldAlert className="h-4 w-4" aria-hidden="true" />
                          {b.isActive ? 'Suspend business…' : 'Activate business…'}
                        </button>
                        <button
                          type="button"
                          role="menuitem"
                          onClick={() => {
                            setActiveMenuId(null);
                            setDeleteModalTarget({ business: { id: b.id, name: b.name }, mode: 'archive' });
                          }}
                          className={menuDanger}
                        >
                          <Archive className="h-4 w-4" aria-hidden="true" />
                          Archive…
                        </button>
                        <button
                          type="button"
                          role="menuitem"
                          onClick={() => {
                            setActiveMenuId(null);
                            setDeleteModalTarget({ business: { id: b.id, name: b.name }, mode: 'purge' });
                          }}
                          className={menuDanger}
                        >
                          <Trash2 className="h-4 w-4" aria-hidden="true" />
                          Delete permanently…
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

      <ApproveBusinessDialog
        business={approveTarget}
        pending={isApprovingBusiness}
        error={approveError}
        onCancel={() => { setApproveTarget(null); setApproveError(null); }}
        onConfirm={async (input) => {
          if (!approveTarget) return;
          try {
            await approveBusiness({ id: approveTarget.id, plan_id: 'business', ...input });
            setApproveTarget(null);
            setApproveError(null);
          } catch (e) {
            setApproveError(e instanceof Error && e.message ? e.message : 'The business could not be approved.');
          }
        }}
      />

      {/* Rejecting a sign-up asks first. */}
      <ConfirmModal
        isOpen={!!rejectTarget}
        onClose={() => setRejectTarget(null)}
        onConfirm={async () => {
          if (!rejectTarget) return;
          const id = rejectTarget.id;
          setRejectTarget(null);
          await handleRejectBusiness(id);
        }}
        title="Reject this sign-up?"
        description={rejectTarget ? `${rejectTarget.name} will not be able to use OrderPilot.` : ''}
        confirmText="Reject sign-up"
        variant="danger"
      />

      {/* Add Business Modal */}
      <AddBusinessModal
        isOpen={isAddModalOpen}
        onClose={() => setIsAddModalOpen(false)}
        onAdd={handleAddBusiness}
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

