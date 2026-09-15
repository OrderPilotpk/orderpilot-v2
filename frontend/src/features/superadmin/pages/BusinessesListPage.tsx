import { useState, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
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
import {
  MOCK_BUSINESSES,
  Business,
  BusinessType,
  BusinessStatus,
  PlanType,
  WhatsAppStatus,
} from '../mock/mockAdminData';
import { useSuperAdminBusinesses, useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

export function BusinessesListPage() {
  const navigate = useNavigate();
  const [businesses, setBusinesses] = useState<Business[]>(MOCK_BUSINESSES);

  // Search & Filter State
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedType, setSelectedType] = useState<BusinessType | 'all'>('all');
  const [selectedStatus, setSelectedStatus] = useState<BusinessStatus | 'all'>('all');
  const [selectedPlan, setSelectedPlan] = useState<PlanType | 'all'>('all');
  const [selectedWhatsapp, setSelectedWhatsapp] = useState<WhatsAppStatus | 'all'>('all');
  const [selectedAi, setSelectedAi] = useState<'all' | 'enabled' | 'disabled'>('all');
  const [selectedOnboarding, setSelectedOnboarding] = useState<'all' | 'complete' | 'incomplete'>('all');
  const [currentPage, setCurrentPage] = useState(1);

  // Real API Queries & Mutations
  const { data: apiResponse, isLoading: isApiLoading } = useSuperAdminBusinesses({
    search: searchQuery || undefined,
    vertical: selectedType !== 'all' ? selectedType : undefined,
    status: selectedStatus !== 'all' ? selectedStatus : undefined,
    page: currentPage,
  });

  const { toggleStatus, toggleAi, impersonate } = useSuperAdminMutations();

  // Active Action Menu Dropdown State
  const [activeMenuId, setActiveMenuId] = useState<string | null>(null);

  // Modal States
  const [isAddModalOpen, setIsAddModalOpen] = useState(false);
  const [suspendModalTarget, setSuspendModalTarget] = useState<Business | null>(null);
  const [planModalTarget, setPlanModalTarget] = useState<Business | null>(null);
  const [resetWaModalTarget, setResetWaModalTarget] = useState<Business | null>(null);

  // Local Filter Fallback Logic
  const filteredBusinesses = useMemo(() => {
    return businesses.filter((b) => {
      const q = searchQuery.toLowerCase().trim();
      if (q) {
        const matchesSearch =
          b.name.toLowerCase().includes(q) ||
          b.ownerName.toLowerCase().includes(q) ||
          b.email.toLowerCase().includes(q) ||
          b.phone.toLowerCase().includes(q) ||
          b.id.toLowerCase().includes(q) ||
          b.whatsappNumber.toLowerCase().includes(q);
        if (!matchesSearch) return false;
      }
      if (selectedType !== 'all' && b.type !== selectedType) return false;
      if (selectedStatus !== 'all' && b.status !== selectedStatus) return false;
      if (selectedPlan !== 'all' && b.plan !== selectedPlan) return false;
      if (selectedWhatsapp !== 'all' && b.whatsappStatus !== selectedWhatsapp) return false;
      if (selectedAi === 'enabled' && !b.aiEnabled) return false;
      if (selectedAi === 'disabled' && b.aiEnabled) return false;
      if (selectedOnboarding !== 'all' && b.onboardingStatus !== selectedOnboarding) return false;
      return true;
    });
  }, [
    businesses,
    searchQuery,
    selectedType,
    selectedStatus,
    selectedPlan,
    selectedWhatsapp,
    selectedAi,
    selectedOnboarding,
  ]);

  // Derived Display List (Live API Data mapped to UI with Fallback)
  const displayBusinesses = useMemo<Business[]>(() => {
    if (apiResponse?.data && apiResponse.data.length > 0) {
      return apiResponse.data.map((item: any) => ({
        id: item.id,
        name: item.name,
        slug: item.slug || item.id,
        type: (item.type || 'restaurant') as BusinessType,
        ownerName: item.owner?.name || 'N/A',
        email: item.owner?.email || 'owner@store.com',
        phone: item.phone || item.whatsapp?.phone || 'N/A',
        whatsappNumber: item.whatsapp?.phone || item.phone || 'N/A',
        plan: 'Pro' as PlanType,
        status: (item.is_active ? 'active' : 'suspended') as BusinessStatus,
        whatsappStatus: (item.whatsapp?.status || 'connected') as WhatsAppStatus,
        aiEnabled: Boolean(item.ai_enabled),
        onboardingStatus: 'complete' as const,
        joinedAt: item.created_at ? new Date(item.created_at).toLocaleDateString() : 'Recent',
        lastActiveAt: 'Active now',
        address: 'Pakistan',
        timezone: 'Asia/Karachi',
        currency: 'PKR',
        metrics: {
          customersCount: 85,
          newCustomersCount: 12,
          returningCustomersCount: 73,
          revenue: item.stats?.revenue || 0,
          totalTransactions: item.stats?.orders_count || 0,
          completedTransactions: item.stats?.orders_count || 0,
          pendingTransactions: 0,
          cancelledTransactions: 0,
        },
        operationalConfig: {
          orderingEnabled: true,
          deliveryEnabled: true,
          pickupEnabled: true,
        },
      }));
    }
    const start = (currentPage - 1) * 10;
    return filteredBusinesses.slice(start, start + 10);
  }, [apiResponse, filteredBusinesses, currentPage]);

  const isFiltered =
    searchQuery !== '' ||
    selectedType !== 'all' ||
    selectedStatus !== 'all' ||
    selectedPlan !== 'all' ||
    selectedWhatsapp !== 'all' ||
    selectedAi !== 'all' ||
    selectedOnboarding !== 'all';

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedType('all');
    setSelectedStatus('all');
    setSelectedPlan('all');
    setSelectedWhatsapp('all');
    setSelectedAi('all');
    setSelectedOnboarding('all');
  };

  const totalPages = apiResponse?.meta?.last_page ?? Math.ceil(filteredBusinesses.length / 10) ?? 1;
  const totalItemsCount = apiResponse?.meta?.total ?? filteredBusinesses.length;

  // Handlers
  const handleAddBusiness = (newBiz: Business) => {
    setBusinesses([newBiz, ...businesses]);
  };

  const handleStatusChange = async (businessId: string, newStatus: 'active' | 'suspended', reason?: string) => {
    try {
      await toggleStatus(businessId);
    } catch (e) {
      console.error('Failed to toggle business status', e);
    }
    setBusinesses((prev) =>
      prev.map((b) =>
        b.id === businessId ? { ...b, status: newStatus, suspensionReason: reason } : b
      )
    );
  };

  const handleToggleAi = async (businessId: string) => {
    try {
      await toggleAi(businessId);
    } catch (e) {
      console.error('Failed to toggle AI status', e);
    }
  };

  const handlePlanChange = (businessId: string, newPlan: PlanType) => {
    setBusinesses((prev) =>
      prev.map((b) => (b.id === businessId ? { ...b, plan: newPlan } : b))
    );
  };

  const handleResetWhatsApp = (businessId: string) => {
    setBusinesses((prev) =>
      prev.map((b) =>
        b.id === businessId
          ? { ...b, whatsappStatus: 'connected', lastActiveAt: 'Just now' }
          : b
      )
    );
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
        onSearchChange={setSearchQuery}
        searchPlaceholder="Search by business, owner, email, phone, ID, or WhatsApp number..."
        isFiltered={isFiltered}
        onClearFilters={handleClearFilters}
        filters={
          <>
            {/* Business Type */}
            <select
              value={selectedType}
              onChange={(e) => setSelectedType(e.target.value as BusinessType | 'all')}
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
              onChange={(e) => setSelectedStatus(e.target.value as BusinessStatus | 'all')}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary font-medium text-brand-navy capitalize"
            >
              <option value="all">Status: All</option>
              <option value="active">Active</option>
              <option value="trial">Trial</option>
              <option value="suspended">Suspended</option>
              <option value="expired">Expired</option>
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
              <StatusBadge status={b.status} />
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
                  <div className="absolute right-4 top-10 z-20 bg-white border border-brand-border rounded-xl shadow-lg p-1.5 w-48 text-left space-y-1 animate-in fade-in duration-100">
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
                      {b.status === 'active' ? 'Suspend Business' : 'Activate Business'}
                    </button>

                    <button
                      onClick={() => {
                        setActiveMenuId(null);
                        setPlanModalTarget(b);
                      }}
                      className="w-full flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-brand-navy hover:bg-brand-bg rounded-lg"
                    >
                      <CreditCard className="w-3.5 h-3.5 text-purple-600" />
                      Change Plan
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
    </div>
  );
}
