import { useState, useEffect, useMemo } from 'react';
import { useParams, useSearchParams, useNavigate } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
  Building2,
  Activity,
  Users,
  Sliders,
  MessageSquare,
  Cpu,
  Settings,
  AlertCircle,
  RefreshCw,
  Clock,
  BookOpen,
  Loader2,
  QrCode,
  CheckCircle2,
  ExternalLink,
} from 'lucide-react';
import { BusinessDetailHeader } from '../components/BusinessDetailHeader';
import { StatusBadge } from '../components/StatusBadge';
import { FeatureAccessRow } from '../components/FeatureAccessRow';
import { SuspendBusinessModal } from '../modals/SuspendBusinessModal';
import { ApproveBusinessModal } from '../modals/ApproveBusinessModal';
import { UserDetailModal } from '../modals/UserDetailModal';
import { WhatsAppErrorDetailsModal } from '../modals/WhatsAppErrorDetailsModal';
import { DeleteBusinessModal } from '../modals/DeleteBusinessModal';
import {
  Business360Detail,
  Business360User,
  Business360FeatureAccess,
  Business360WhatsApp,
  Business360AiSummary,
} from '../../../types/business360';
import { WhatsAppErrorItem, BusinessType } from '../mock/mockAdminData';
import { useSuperAdminBusinessDetail, useSuperAdminMutations } from '../../../hooks/useSuperAdmin';
import { BusinessUsageApiPanel } from '../ai/business/BusinessUsageApiPanel';
import { commercialBillingAdminApi } from '../api/commercialBillingAdminApi';
import { subscriptionBillingAdminApi } from '../api/subscriptionBillingAdminApi';
import { TrialExtensionDialog } from '../components/TrialExtensionDialog';
import { PlanChangeDialog } from '../components/PlanChangeDialog';
import { BillingModelSwitchDialog } from '../components/BillingModelSwitchDialog';

const CANONICAL_TABS = [
  'overview',
  'users',
  'whatsapp',
  'ai_knowledge',
  'plan_access',
  'activity',
  'settings',
] as const;

type CanonicalTab = (typeof CANONICAL_TABS)[number];

export function Business360DetailPage() {
  const { businessId } = useParams();
  const [searchParams, setSearchParams] = useSearchParams();
  const navigate = useNavigate();

  // Normalize initial tab
  const getNormalizedTab = (rawTab: string | null): CanonicalTab => {
    if (!rawTab) return 'overview';
    if (rawTab === 'commercial_billing') return 'overview';
    if (rawTab === 'features' || rawTab === 'subscription') return 'plan_access';
    if (CANONICAL_TABS.includes(rawTab as CanonicalTab)) return rawTab as CanonicalTab;
    return 'overview';
  };

  const [activeTab, setActiveTab] = useState<CanonicalTab>(() =>
    getNormalizedTab(searchParams.get('tab'))
  );

  const [aiSubTab, setAiSubTab] = useState<'overview' | 'knowledge' | 'configuration'>(() => {
    const requested = searchParams.get('ai');
    return requested === 'knowledge' || requested === 'configuration' ? requested : 'overview';
  });

  // URL normalization effect
  useEffect(() => {
    const rawTab = searchParams.get('tab');
    if (!rawTab) return;

    if (rawTab === 'commercial_billing') {
      const next = new URLSearchParams(searchParams);
      next.set('tab', 'overview');
      setSearchParams(next, { replace: true });
      setActiveTab('overview');
      return;
    }

    if (rawTab === 'features' || rawTab === 'subscription') {
      const next = new URLSearchParams(searchParams);
      next.set('tab', 'plan_access');
      setSearchParams(next, { replace: true });
      setActiveTab('plan_access');
      return;
    }

    if (!CANONICAL_TABS.includes(rawTab as CanonicalTab)) {
      const next = new URLSearchParams(searchParams);
      next.set('tab', 'overview');
      setSearchParams(next, { replace: true });
      setActiveTab('overview');
      return;
    }

    if (rawTab !== activeTab) {
      setActiveTab(rawTab as CanonicalTab);
    }
  }, [searchParams, activeTab, setSearchParams]);

  // Sync AI subtab param if tab is ai_knowledge
  useEffect(() => {
    const aiParam = searchParams.get('ai');
    if (aiParam === 'knowledge' || aiParam === 'configuration' || aiParam === 'overview') {
      if (aiParam !== aiSubTab) {
        setAiSubTab(aiParam);
      }
    }
  }, [searchParams, aiSubTab]);

  const handleTabChange = (tabKey: CanonicalTab) => {
    setActiveTab(tabKey);
    const next = new URLSearchParams(searchParams);
    next.set('tab', tabKey);
    setSearchParams(next);
  };

  const handleAiSubTabChange = (subKey: 'overview' | 'knowledge' | 'configuration') => {
    setAiSubTab(subKey);
    const next = new URLSearchParams(searchParams);
    next.set('ai', subKey);
    setSearchParams(next);
  };

  // SuperAdmin Data Queries & Mutations
  const { data: rawApiDetail, isLoading, isError } = useSuperAdminBusinessDetail(businessId);
  const queryClient = useQueryClient();
  const apiDetail = rawApiDetail as Business360Detail | undefined;

  const {
    toggleStatus,
    approveBusiness,
    sendPasswordReset,
    toggleAi,
    updateFeatureOverride,
    disconnectWhatsApp,
    isDisconnectingWhatsApp,
    reconnectWhatsApp,
    isReconnectingWhatsApp,
    generateQrWhatsApp,
    isGeneratingQrWhatsApp,
    archiveBusiness,
    purgeBusiness,
    isArchivingBusiness,
    isPurgingBusiness,
  } = useSuperAdminMutations();

  // Commercial billing summary query (isolated failure)
  const {
    data: commercialData,
    isLoading: isCommercialLoading,
    isError: isCommercialError,
  } = useQuery({
    queryKey: ['business-commercial-summary', businessId],
    queryFn: () => commercialBillingAdminApi.business(businessId!),
    enabled: !!businessId,
    retry: false,
  });

  // WhatsApp Action Feedback & QR State
  const [qrModalCode, setQrModalCode] = useState<string | null>(null);
  const [waActionSuccess, setWaActionSuccess] = useState<string | null>(null);
  const [waActionError, setWaActionError] = useState<string | null>(null);

  // Modals state
  const [isSuspendModalOpen, setIsSuspendModalOpen] = useState(false);
  const [isApprovalModalOpen, setIsApprovalModalOpen] = useState(false);
  const [selectedUserDetail, setSelectedUserDetail] = useState<Business360User | null>(null);
  const [selectedWaError, setSelectedWaError] = useState<WhatsAppErrorItem | null>(null);
  const [deleteModalTarget, setDeleteModalTarget] = useState<'archive' | 'purge' | null>(null);
  const [isTrialExtensionOpen, setIsTrialExtensionOpen] = useState(false);
  const [isPlanChangeOpen, setIsPlanChangeOpen] = useState(false);
  const [isModelSwitchOpen, setIsModelSwitchOpen] = useState(false);

  const { data: subscriptionBusiness } = useQuery({
    queryKey: ['superadmin-subscription-business', businessId],
    queryFn: () => subscriptionBillingAdminApi.business(businessId!),
    enabled: Boolean(businessId) && activeTab === 'plan_access',
    retry: false,
  });

  // Derived truthful business object
  const business = useMemo(() => {
    if (!apiDetail) return null;
    const planName =
      apiDetail.plan_access?.active_subscription?.plan_name ||
      apiDetail.plan ||
      'No active plan';

    return {
      id: apiDetail.id,
      name: apiDetail.name,
      type: apiDetail.type || 'restaurant',
      ownerName: apiDetail.ownerName || '—',
      email: apiDetail.email || '—',
      phone: apiDetail.phone || '—',
      status: apiDetail.status || 'active',
      isActive: Boolean(apiDetail.is_active),
      plan: planName,
      whatsappStatus: apiDetail.whatsappStatus || 'disconnected',
      whatsappNumber: apiDetail.whatsappNumber || null,
      aiEnabled: Boolean(apiDetail.aiEnabled),
      onboardingStatus: apiDetail.onboardingStatus || 'pending',
      joinedAt: apiDetail.joinedAt ? new Date(apiDetail.joinedAt).toLocaleDateString() : '—',
      lastActiveAt: apiDetail.lastActiveAt ? new Date(apiDetail.lastActiveAt).toLocaleDateString() : '—',
      address: apiDetail.address || '—',
      timezone: apiDetail.timezone || 'UTC',
      currency: apiDetail.currency || 'PKR',
      metrics: apiDetail.metrics || {
        customersCount: 0,
        newCustomersCount: 0,
        returningCustomersCount: 0,
        revenue: 0,
        totalTransactions: 0,
        completedTransactions: 0,
        pendingTransactions: 0,
        cancelledTransactions: 0,
      },
    };
  }, [apiDetail]);

  // Truthful users list
  const usersList: Business360User[] = useMemo(() => {
    if (apiDetail?.users && Array.isArray(apiDetail.users)) {
      return apiDetail.users.map((u: any) => ({
        id: String(u.id),
        name: u.name || 'Unnamed User',
        email: u.email || '—',
        phone: u.phone || null,
        role: u.role || 'Member',
        status: u.status || 'active',
        joinedAt: u.joinedAt || '—',
        lastActiveAt: u.lastLoginAt || 'Not available',
        lastLoginAt: u.lastLoginAt ?? null,
        activityCount: u.activityCount ?? 0,
      }));
    }
    return [];
  }, [apiDetail]);

  // Truthful WhatsApp connection state
  const whatsappConn: Business360WhatsApp = useMemo(() => {
    if (apiDetail?.whatsapp) {
      const isConnected = apiDetail.whatsapp.status === 'connected';
      return {
        id: apiDetail.whatsapp.id || 'conn-1',
        number: isConnected ? apiDetail.whatsapp.number || null : null,
        status: (apiDetail.whatsapp.status || 'disconnected') as any,
        connectionMethod: apiDetail.whatsapp.connectionMethod ?? null,
        connectedSince: isConnected ? apiDetail.whatsapp.connectedSince || null : null,
        lastIncomingAt: apiDetail.whatsapp.lastIncomingAt || null,
        incomingCount: apiDetail.whatsapp.incomingCount || 0,
        outgoingCount: apiDetail.whatsapp.outgoingCount || 0,
        aiRepliesCount: apiDetail.whatsapp.aiRepliesCount || 0,
        humanRepliesCount: apiDetail.whatsapp.humanRepliesCount || 0,
        qrCode: apiDetail.whatsapp.qr_code || null,
        recentErrors: apiDetail.whatsapp.recentErrors || [],
      };
    }
    return {
      id: 'conn-none',
      number: null,
      status: 'disconnected',
      connectionMethod: null,
      connectedSince: null,
      lastIncomingAt: null,
      incomingCount: 0,
      outgoingCount: 0,
      aiRepliesCount: 0,
      humanRepliesCount: 0,
      qrCode: null,
      recentErrors: [],
    };
  }, [apiDetail]);

  // Truthful AI usage
  const aiUsage: Business360AiSummary = useMemo(() => {
    if (apiDetail?.ai) {
      return {
        model: apiDetail.ai.model || 'Not configured',
        conversationsCount: apiDetail.ai.conversationsCount || 0,
        messagesCount: apiDetail.ai.messagesCount || 0,
        toolCallsCount: apiDetail.ai.toolCallsCount || 0,
        failedCount: apiDetail.ai.failedCount || 0,
        humanTakeoversCount: apiDetail.ai.humanTakeoversCount || 0,
        avgResponseTimeMs: apiDetail.ai.avgResponseTimeMs ?? null,
        tokensUsed: apiDetail.ai.tokensUsed ?? null,
        toolBreakdown: apiDetail.ai.toolBreakdown || [],
        knowledgeSources: apiDetail.ai.knowledgeSources || [],
        lastUsedAt: apiDetail.ai.lastUsedAt || null,
      };
    }
    return {
      model: 'Not configured',
      conversationsCount: 0,
      messagesCount: 0,
      toolCallsCount: 0,
      failedCount: 0,
      humanTakeoversCount: 0,
      avgResponseTimeMs: null,
      tokensUsed: null,
      toolBreakdown: [],
      knowledgeSources: [],
      lastUsedAt: null,
    };
  }, [apiDetail]);

  // Truthful feature access derived strictly from actual plan and overrides
  const featureAccessState: Business360FeatureAccess[] = useMemo(() => {
    if (apiDetail?.feature_access && Array.isArray(apiDetail.feature_access)) {
      return apiDetail.feature_access.map((fa: any) => ({
        featureKey: fa.featureKey,
        featureName: fa.featureName,
        description: fa.description || '',
        planAccess: fa.planAccess !== undefined ? fa.planAccess : null,
        adminOverride: fa.adminOverride !== undefined ? fa.adminOverride : null,
        finalAccess: Boolean(fa.finalAccess),
        overrideReason: fa.overrideReason || '',
      }));
    }
    return [];
  }, [apiDetail]);

  const activityLogsList = useMemo(() => {
    if (apiDetail?.activity_logs && Array.isArray(apiDetail.activity_logs)) {
      return apiDetail.activity_logs;
    }
    return [];
  }, [apiDetail]);

  const operationsList = useMemo(() => {
    if (apiDetail?.recent_operations && Array.isArray(apiDetail.recent_operations)) {
      return apiDetail.recent_operations;
    }
    return [];
  }, [apiDetail]);

  const handleDeleteConfirm = async (id: string) => {
    if (!deleteModalTarget) return;
    try {
      if (deleteModalTarget === 'purge') {
        await purgeBusiness(id);
      } else {
        await archiveBusiness(id);
      }
      setDeleteModalTarget(null);
      navigate('/admin/businesses');
    } catch (e) {
      console.error('Failed to process store deletion action', e);
    }
  };

  // Seven canonical tabs definition
  const tabs = [
    { key: 'overview' as const, label: 'Overview', icon: Building2 },
    { key: 'users' as const, label: 'Users', icon: Users },
    { key: 'whatsapp' as const, label: 'WhatsApp', icon: MessageSquare },
    { key: 'ai_knowledge' as const, label: 'AI & Knowledge', icon: Cpu },
    { key: 'plan_access' as const, label: 'Plan & Access', icon: Sliders },
    { key: 'activity' as const, label: 'Activity', icon: Activity },
    { key: 'settings' as const, label: 'Settings', icon: Settings },
  ];

  if (isLoading) {
    return (
      <div className="min-h-[450px] bg-white rounded-2xl border border-brand-border/80 p-12 flex flex-col items-center justify-center text-center space-y-4">
        <RefreshCw className="w-8 h-8 text-brand-primary animate-spin" />
        <div>
          <h3 className="text-base font-bold text-brand-navy">Loading Store Profile</h3>
          <p className="text-xs text-brand-muted mt-1">Retrieving verified business metrics and configurations...</p>
        </div>
      </div>
    );
  }

  if (isError || !business) {
    return (
      <div className="min-h-[400px] bg-white rounded-2xl border border-brand-border/80 p-12 flex flex-col items-center justify-center text-center space-y-4">
        <AlertCircle className="w-10 h-10 text-rose-500" />
        <div>
          <h3 className="text-base font-bold text-brand-navy">Business Not Found</h3>
          <p className="text-xs text-brand-muted mt-1">The business ID "{businessId}" could not be found or loaded.</p>
        </div>
        <button
          onClick={() => navigate('/admin/businesses')}
          className="px-4 py-2 text-xs font-semibold text-white bg-brand-primary rounded-xl shadow-xs hover:bg-brand-primary/90"
        >
          Return to Businesses List
        </button>
      </div>
    );
  }

  // Render vertical-specific performance metrics from factual data only
  const renderVerticalPerformanceMetrics = () => {
    const m = business.metrics;
    switch (business.type) {
      case 'restaurant':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Orders</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Completed Orders</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Pending Orders</span>
              <span className="text-lg font-bold text-amber-800">{m.pendingTransactions}</span>
            </div>
            <div className="bg-rose-50 p-3 rounded-xl border border-rose-200">
              <span className="text-[11px] font-semibold text-rose-700 uppercase block">Cancelled Orders</span>
              <span className="text-lg font-bold text-rose-800">{m.cancelledTransactions}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Revenue</span>
              <span className="text-lg font-bold text-brand-navy">Rs. {m.revenue.toLocaleString()}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Avg Order Value</span>
              <span className="text-lg font-bold text-brand-navy">Rs. {(m.avgOrderValue ?? 0).toLocaleString()}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Customers</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount ?? 0}</span>
            </div>
          </div>
        );

      case 'salon':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Bookings</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions ?? 0}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Completed</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions ?? 0}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Upcoming</span>
              <span className="text-lg font-bold text-amber-800">{m.pendingTransactions ?? 0}</span>
            </div>
            <div className="bg-rose-50 p-3 rounded-xl border border-rose-200">
              <span className="text-[11px] font-semibold text-rose-700 uppercase block">Cancelled</span>
              <span className="text-lg font-bold text-rose-800">{m.cancelledTransactions ?? 0}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Customers</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount ?? 0}</span>
            </div>
          </div>
        );

      case 'clinic':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Appointments</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions ?? 0}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Completed</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions ?? 0}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Upcoming</span>
              <span className="text-lg font-bold text-amber-800">{m.pendingTransactions ?? 0}</span>
            </div>
            <div className="bg-rose-50 p-3 rounded-xl border border-rose-200">
              <span className="text-[11px] font-semibold text-rose-700 uppercase block">Cancelled</span>
              <span className="text-lg font-bold text-rose-800">{m.cancelledTransactions ?? 0}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Patients</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount ?? 0}</span>
            </div>
          </div>
        );

      default:
        return (
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Transactions</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Completed</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Pending</span>
              <span className="text-lg font-bold text-amber-800">{m.pendingTransactions}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Customers</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount}</span>
            </div>
          </div>
        );
    }
  };

  const activeSub = apiDetail?.plan_access?.active_subscription;

  return (
    <div className="space-y-6">
      {/* 360 Header Banner */}
      <BusinessDetailHeader
        business={business}
        onSuspendClick={() => setIsSuspendModalOpen(true)}
        onApproveClick={() => setIsApprovalModalOpen(true)}
        onArchiveClick={() => setDeleteModalTarget('archive')}
        onPurgeClick={() => setDeleteModalTarget('purge')}
      />

      {/* Trial Expired Warning Banner */}
      {apiDetail?.is_trial_expired && apiDetail?.is_active && (
        <div className="bg-rose-50 border border-rose-200 rounded-xl p-4 flex items-start gap-3 text-rose-900 shadow-xs">
          <AlertCircle className="w-5 h-5 text-rose-600 shrink-0 mt-0.5" />
          <div className="space-y-0.5">
            <h4 className="text-xs font-bold text-rose-800 uppercase tracking-wider">Trial Expired</h4>
            <p className="text-xs text-rose-700">
              This business's trial ended on{' '}
              <span className="font-semibold">
                {apiDetail.trial_ends_at ? new Date(apiDetail.trial_ends_at).toLocaleDateString() : 'the configured trial period'}
              </span>
              . Workspace login is currently blocked.
            </p>
          </div>
        </div>
      )}

      {/* Navigation Tabs Bar — 7 Canonical Tabs */}
      <div className="flex items-center gap-1 overflow-x-auto border-b border-brand-border/80 pb-px">
        {tabs.map((tab) => {
          const Icon = tab.icon;
          const isActive = activeTab === tab.key;
          return (
            <button
              key={tab.key}
              onClick={() => handleTabChange(tab.key)}
              className={`flex items-center gap-2 px-4 py-2.5 rounded-t-xl text-xs font-semibold whitespace-nowrap transition-all border-b-2 ${
                isActive
                  ? 'bg-white text-brand-primary border-brand-primary shadow-xs'
                  : 'text-brand-muted hover:text-brand-navy border-transparent hover:bg-white/60'
              }`}
            >
              <Icon className="w-4 h-4" />
              {tab.label}
            </button>
          );
        })}
      </div>

      {/* TAB 1: OVERVIEW */}
      {activeTab === 'overview' && (
        <div className="space-y-6">
          {/* A. Operational Status Strip */}
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Business Status</span>
              <div className="mt-1">
                <StatusBadge status={business.status} />
              </div>
            </div>

            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">WhatsApp Transport</span>
              <div className="mt-1 flex items-center gap-2">
                <StatusBadge status={whatsappConn.status} />
                <span className="text-xs font-medium text-brand-slate truncate">
                  {whatsappConn.connectionMethod || 'Not configured'}
                </span>
              </div>
            </div>

            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">AI Engine</span>
              <div className="mt-1 flex items-center gap-2">
                <span
                  className={`inline-flex px-2 py-0.5 rounded text-xs font-semibold border ${
                    business.aiEnabled
                      ? 'bg-brand-primary-light text-brand-primary-hover border-brand-primary/30'
                      : 'bg-slate-100 text-slate-500 border-slate-200'
                  }`}
                >
                  {business.aiEnabled ? 'Enabled' : 'Disabled'}
                </span>
                <span className="text-[11px] text-brand-muted truncate">{aiUsage.model}</span>
              </div>
            </div>

            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Plan & Entitlement</span>
              <span className="text-sm font-bold text-purple-700 mt-1 block truncate">
                {activeSub?.plan_name || 'No active plan'}
              </span>
            </div>
          </div>

          {/* B. Dynamic Business Performance */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-3">
            <div className="flex items-center justify-between border-b border-brand-border/60 pb-2.5">
              <h2 className="text-sm font-bold text-brand-navy uppercase tracking-wider">
                Operational Performance &bull; {business.type.toUpperCase()}
              </h2>
              <span className="text-xs text-brand-muted">Vertical specific metrics</span>
            </div>
            {renderVerticalPerformanceMetrics()}
          </div>

          {/* C. OrderPilot Commercial Billing Summary (Isolated) */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-3">
            <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-brand-navy">OrderPilot Billing Summary</h2>
                <p className="text-xs text-brand-muted">Commercial fee accruals & receivables overview</p>
              </div>
              <a
                href={`/admin/finance?section=restaurants&business_id=${business.id}&detail_tab=overview`}
                onClick={(e) => {
                  e.preventDefault();
                  navigate(
                    `/admin/finance?section=restaurants&business_id=${business.id}&detail_tab=overview`
                  );
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-primary bg-brand-primary-light/60 hover:bg-brand-primary-light rounded-xl border border-brand-primary/20 transition-colors"
              >
                <span>Open in Finance</span>
                <ExternalLink className="w-3.5 h-3.5" />
              </a>
            </div>

            {isCommercialLoading ? (
              <div className="p-6 flex items-center justify-center gap-2 text-xs text-brand-muted">
                <Loader2 className="w-4 h-4 animate-spin text-brand-primary" />
                <span>Loading commercial billing summary...</span>
              </div>
            ) : isCommercialError ? (
              <div className="p-4 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-500 flex items-center justify-between">
                <span>Commercial billing summary is currently unavailable for this business.</span>
                <a
                  href={`/admin/finance?section=restaurants&business_id=${business.id}&detail_tab=overview`}
                  onClick={(e) => {
                    e.preventDefault();
                    navigate(
                      `/admin/finance?section=restaurants&business_id=${business.id}&detail_tab=overview`
                    );
                  }}
                  className="text-brand-primary font-semibold hover:underline shrink-0 ml-2"
                >
                  Open in Finance &rarr;
                </a>
              </div>
            ) : (
              <div className="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
                <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                  <span className="text-brand-muted block font-medium">Billing Status</span>
                  <span className="font-bold text-brand-navy mt-1 block uppercase">
                    {commercialData?.billing_status || '—'}
                  </span>
                </div>

                <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                  <span className="text-brand-muted block font-medium">Current Fee Rate</span>
                  <span className="font-bold text-brand-navy mt-1 block">
                    {commercialData?.overview?.current_fee_rate?.configured
                      ? commercialData.overview.current_fee_rate.percent ??
                        `${(commercialData.overview.current_fee_rate.basis_points ?? 0) / 100}%`
                      : 'Not configured'}
                  </span>
                </div>

                <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                  <span className="text-brand-muted block font-medium">Fees This Week</span>
                  <span className="font-bold text-brand-navy mt-1 block">
                    {commercialData?.overview?.current_week?.estimated_fee?.formatted ??
                      (commercialData?.overview?.current_week?.estimated_fee?.minor !== undefined
                        ? `Rs. ${(commercialData.overview.current_week.estimated_fee.minor / 100).toFixed(2)}`
                        : '—')}
                  </span>
                </div>

                <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
                  <span className="text-amber-800 block font-medium">Amount Due</span>
                  <span className="font-bold text-amber-900 mt-1 block">
                    {commercialData?.overview?.receivables?.amount_due?.formatted ??
                      (commercialData?.overview?.receivables?.amount_due?.minor !== undefined
                        ? `Rs. ${(commercialData.overview.receivables.amount_due.minor / 100).toFixed(2)}`
                        : '—')}
                  </span>
                </div>

                <div className="bg-rose-50 p-3 rounded-xl border border-rose-200">
                  <span className="text-rose-800 block font-medium">Overdue</span>
                  <span className="font-bold text-rose-900 mt-1 block">
                    {commercialData?.overview?.receivables?.overdue?.formatted ??
                      (commercialData?.overview?.receivables?.overdue?.minor !== undefined
                        ? `Rs. ${(commercialData.overview.receivables.overdue.minor / 100).toFixed(2)}`
                        : '—')}
                  </span>
                </div>
              </div>
            )}
          </div>

          {/* D. Recent Operations & Summaries */}
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div className="lg:col-span-2 bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
              <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
                <h2 className="text-base font-bold text-brand-navy">Recent Operations</h2>
                <button
                  onClick={() => handleTabChange('activity')}
                  className="text-xs font-semibold text-brand-primary hover:underline"
                >
                  View All
                </button>
              </div>

              <div className="space-y-2.5">
                {operationsList.length === 0 ? (
                  <div className="p-8 rounded-xl bg-slate-50/60 border border-dashed border-slate-200 text-center space-y-1">
                    <p className="text-xs font-semibold text-slate-600">No Operations Recorded Yet</p>
                    <p className="text-[11px] text-slate-400">
                      Live orders and transactions for this business will appear here.
                    </p>
                  </div>
                ) : (
                  operationsList.slice(0, 5).map((op: any) => (
                    <div
                      key={op.id}
                      className="p-3 rounded-xl bg-brand-bg/50 border border-brand-border/60 flex items-center justify-between text-xs"
                    >
                      <div>
                        <div className="flex items-center gap-2">
                          <span className="font-mono font-bold text-brand-primary">{op.code}</span>
                          <span className="font-semibold text-brand-navy">{op.title}</span>
                        </div>
                        <span className="text-brand-muted text-[11px]">
                          Customer: {op.customerName} {op.details && `(${op.details})`}
                        </span>
                      </div>
                      <div className="text-right">
                        <div className="font-bold text-brand-navy">Rs. {op.amount.toLocaleString()}</div>
                        <span className="text-[10px] text-brand-muted">{op.timestamp}</span>
                      </div>
                    </div>
                  ))
                )}
              </div>
            </div>

            <div className="space-y-4">
              {/* WhatsApp Summary */}
              <div className="bg-white rounded-2xl border border-brand-border/80 p-4 shadow-xs space-y-3 text-xs">
                <div className="flex items-center justify-between border-b border-brand-border/60 pb-2">
                  <span className="font-bold text-brand-navy flex items-center gap-1.5">
                    <MessageSquare className="w-4 h-4 text-emerald-600" /> WhatsApp State
                  </span>
                  <StatusBadge status={whatsappConn.status} />
                </div>
                <div className="space-y-1.5 text-brand-slate">
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Number:</span>
                    <span className="font-mono font-semibold">
                      {whatsappConn.number || 'Not configured'}
                    </span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Method:</span>
                    <span className="font-semibold">
                      {whatsappConn.connectionMethod || 'Not configured'}
                    </span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Last Incoming:</span>
                    <span className="font-semibold">{whatsappConn.lastIncomingAt || 'Never'}</span>
                  </div>
                  <div className="flex justify-between pt-1 border-t border-brand-border/40">
                    <span className="text-brand-muted">AI Handled:</span>
                    <span className="font-bold text-emerald-600">{whatsappConn.aiRepliesCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Human Handled:</span>
                    <span className="font-bold text-blue-600">{whatsappConn.humanRepliesCount}</span>
                  </div>
                </div>
              </div>

              {/* AI Summary */}
              <div className="bg-white rounded-2xl border border-brand-border/80 p-4 shadow-xs space-y-3 text-xs">
                <div className="flex items-center justify-between border-b border-brand-border/60 pb-2">
                  <span className="font-bold text-brand-navy flex items-center gap-1.5">
                    <Cpu className="w-4 h-4 text-purple-600" /> AI Bot State
                  </span>
                  <span className="px-2 py-0.5 rounded bg-purple-100 text-purple-700 text-[10px] font-bold">
                    {aiUsage.model}
                  </span>
                </div>
                <div className="space-y-1.5 text-brand-slate">
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Conversations:</span>
                    <span className="font-bold">{aiUsage.conversationsCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">AI Responses:</span>
                    <span className="font-bold">{aiUsage.messagesCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Failed Responses:</span>
                    <span className="font-bold text-rose-600">{aiUsage.failedCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Human Takeovers:</span>
                    <span className="font-bold text-amber-600">{aiUsage.humanTakeoversCount}</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* TAB 2: USERS */}
      {activeTab === 'users' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-brand-navy">Business Users & Membership</h2>
              <p className="text-xs text-brand-muted">Authorized staff members and access roles for {business.name}</p>
            </div>
          </div>

          {usersList.length === 0 ? (
            <p className="text-xs text-brand-muted py-6 text-center">
              No users or staff members assigned to this store yet.
            </p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead>
                  <tr className="border-b border-brand-border text-[11px] font-bold uppercase text-brand-muted">
                    <th className="py-2.5 px-3">User</th>
                    <th className="py-2.5 px-3">Phone</th>
                    <th className="py-2.5 px-3">Role</th>
                    <th className="py-2.5 px-3">Status</th>
                    <th className="py-2.5 px-3">Last Login</th>
                    <th className="py-2.5 px-3 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-brand-border/50">
                  {usersList.map((u) => (
                    <tr key={u.id} className="hover:bg-brand-bg/60 transition-colors">
                      <td className="py-3 px-3">
                        <div className="flex items-center gap-2.5">
                          <div className="w-7 h-7 rounded-full bg-purple-600 flex items-center justify-center font-bold text-white text-xs">
                            {u.name.charAt(0)}
                          </div>
                          <div>
                            <div className="font-semibold text-brand-navy">{u.name}</div>
                            <div className="text-[11px] text-brand-muted">{u.email}</div>
                          </div>
                        </div>
                      </td>
                      <td className="py-3 px-3 font-mono text-brand-slate">
                        {u.phone || '—'}
                      </td>
                      <td className="py-3 px-3">
                        {u.role === 'Owner' || u.role === 'owner' ? (
                          <span className="font-bold px-2 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-200">
                            Owner
                          </span>
                        ) : (
                          <span className="font-medium text-brand-slate capitalize">{u.role}</span>
                        )}
                      </td>
                      <td className="py-3 px-3">
                        <StatusBadge status={u.status} />
                      </td>
                      <td className="py-3 px-3 text-brand-muted">
                        {u.lastLoginAt ? new Date(u.lastLoginAt).toLocaleString() : 'Not available'}
                      </td>
                      <td className="py-3 px-3 text-right">
                        <button
                          onClick={() => setSelectedUserDetail(u)}
                          className="px-2.5 py-1 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-lg border border-brand-border shadow-xs"
                        >
                          View User
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {/* TAB 3: WHATSAPP */}
      {activeTab === 'whatsapp' && (
        <div className="space-y-6">
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
            <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-brand-navy">WhatsApp Gateway Connection</h2>
                <p className="text-xs text-brand-muted">Live socket transport & session state</p>
              </div>
              <div className="flex items-center gap-2">
                <button
                  onClick={async () => {
                    if (!business) return;
                    setWaActionError(null);
                    setWaActionSuccess(null);
                    try {
                      await reconnectWhatsApp(business.id);
                      setWaActionSuccess('WhatsApp reconnection initiated for ' + business.name);
                    } catch (err: any) {
                      setWaActionError(err?.message || 'Failed to reconnect WhatsApp');
                    }
                  }}
                  disabled={isReconnectingWhatsApp}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl border border-brand-border disabled:opacity-50 transition-colors"
                >
                  {isReconnectingWhatsApp ? (
                    <Loader2 className="w-3.5 h-3.5 animate-spin text-brand-primary" />
                  ) : (
                    <RefreshCw className="w-3.5 h-3.5 text-brand-muted" />
                  )}
                  Reconnect
                </button>
                <button
                  onClick={async () => {
                    if (!business) return;
                    setWaActionError(null);
                    setWaActionSuccess(null);
                    try {
                      await disconnectWhatsApp(business.id);
                      setWaActionSuccess('WhatsApp session disconnected successfully.');
                      setQrModalCode(null);
                    } catch (err: any) {
                      setWaActionError(err?.message || 'Failed to disconnect WhatsApp');
                    }
                  }}
                  disabled={isDisconnectingWhatsApp}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-rose-600 bg-rose-50 hover:bg-rose-100 rounded-xl border border-rose-200 disabled:opacity-50 transition-colors"
                >
                  {isDisconnectingWhatsApp ? (
                    <Loader2 className="w-3.5 h-3.5 animate-spin text-rose-600" />
                  ) : null}
                  Disconnect
                </button>
                <button
                  onClick={async () => {
                    if (!business) return;
                    setWaActionError(null);
                    setWaActionSuccess(null);
                    try {
                      const res = await generateQrWhatsApp(business.id);
                      setWaActionSuccess('Fresh QR code generated. Scan with WhatsApp on mobile device.');
                      if (res?.qr_code) {
                        setQrModalCode(res.qr_code);
                      }
                    } catch (err: any) {
                      setWaActionError(err?.message || 'Failed to generate QR code');
                    }
                  }}
                  disabled={isGeneratingQrWhatsApp}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-xs disabled:opacity-50 transition-colors"
                >
                  {isGeneratingQrWhatsApp ? (
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                  ) : (
                    <QrCode className="w-3.5 h-3.5" />
                  )}
                  Generate New QR
                </button>
              </div>
            </div>

            {waActionSuccess && (
              <div className="p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
                  <span>{waActionSuccess}</span>
                </div>
                <button onClick={() => setWaActionSuccess(null)} className="text-emerald-700 hover:text-emerald-900 font-bold ml-2">✕</button>
              </div>
            )}

            {waActionError && (
              <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <AlertCircle className="w-4 h-4 text-rose-600 shrink-0" />
                  <span>{waActionError}</span>
                </div>
                <button onClick={() => setWaActionError(null)} className="text-rose-700 hover:text-rose-900 font-bold ml-2">✕</button>
              </div>
            )}

            {/* Live QR Display when available */}
            {(qrModalCode || (whatsappConn.status === 'qr_ready' && (whatsappConn.qr_code || whatsappConn.qrCode))) && (
              <div className="p-5 rounded-2xl bg-blue-50/60 border border-blue-200 flex flex-col items-center justify-center text-center space-y-3">
                <div className="flex items-center gap-2 text-slate-900 font-bold text-sm">
                  <QrCode className="w-4 h-4 text-blue-600" />
                  <span>Scan QR Code to Link WhatsApp</span>
                </div>
                <p className="text-xs text-slate-500 max-w-sm">
                  Open WhatsApp on your mobile device &gt; Linked Devices &gt; Link a Device, and scan this QR code.
                </p>
                <div className="bg-white p-3 rounded-2xl border border-blue-200 shadow-sm">
                  <img
                    src={qrModalCode || whatsappConn.qr_code || whatsappConn.qrCode || ''}
                    alt="WhatsApp QR Code"
                    className="w-52 h-52 object-contain"
                  />
                </div>
                <span className="text-[11px] text-slate-400">Connection state updates automatically once scanned.</span>
              </div>
            )}

            <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 text-xs">
              <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted block font-medium">Status</span>
                <StatusBadge status={whatsappConn.status} className="mt-1" />
              </div>
              <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted block font-medium">Connected Phone Number</span>
                <span className="font-mono font-bold text-brand-navy text-sm mt-1 block">
                  {whatsappConn.number || 'Not configured'}
                </span>
              </div>
              <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted block font-medium">Connection Method</span>
                <span className="font-semibold text-brand-navy mt-1 block">
                  {whatsappConn.connectionMethod || 'Not configured'}
                </span>
              </div>
              <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted block font-medium">Connected Since</span>
                <span className="font-semibold text-brand-navy mt-1 block">
                  {whatsappConn.connectedSince ? new Date(whatsappConn.connectedSince).toLocaleDateString() : '—'}
                </span>
              </div>
            </div>
          </div>

          {/* Diagnostic Problems */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
            <h2 className="text-base font-bold text-brand-navy">Recent Diagnostic Problems</h2>
            {(whatsappConn.recentErrors || []).length === 0 ? (
              <p className="text-xs text-brand-muted py-4 text-center">No active WhatsApp errors reported.</p>
            ) : (
              <div className="space-y-2.5">
                {(whatsappConn.recentErrors || []).map((err: any) => (
                  <div
                    key={err.id}
                    className="p-3.5 rounded-xl bg-rose-50/70 border border-rose-200 flex items-center justify-between text-xs"
                  >
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="font-mono font-bold uppercase text-rose-700">{err.type || 'ERROR'}</span>
                        <span className="text-[10px] text-brand-muted">{err.timestamp || '—'}</span>
                      </div>
                      <p className="font-semibold text-brand-navy mt-1">{err.message}</p>
                    </div>
                    <button
                      onClick={() => setSelectedWaError(err as WhatsAppErrorItem)}
                      className="px-3 py-1.5 text-xs font-semibold text-rose-700 bg-white hover:bg-rose-100 rounded-lg border border-rose-300 shadow-xs"
                    >
                      View Details
                    </button>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
      )}

      {/* TAB 4: AI & KNOWLEDGE */}
      {activeTab === 'ai_knowledge' && (
        <div className="space-y-6">
          <div className="flex w-fit max-w-full items-center gap-1 overflow-x-auto rounded-xl border border-brand-border bg-white p-1 shadow-xs">
            {([
              ['overview', 'AI Overview'],
              ['knowledge', 'Knowledge'],
              ['configuration', 'AI Configuration'],
            ] as const).map(([key, label]) => (
              <button
                key={key}
                type="button"
                onClick={() => handleAiSubTabChange(key)}
                className={`whitespace-nowrap rounded-lg px-3 py-2 text-xs font-semibold transition-colors ${
                  aiSubTab === key
                    ? 'bg-brand-primary text-white'
                    : 'text-brand-muted hover:bg-brand-bg hover:text-brand-navy'
                }`}
              >
                {label}
              </button>
            ))}
          </div>

          {aiSubTab === 'configuration' ? (
            <BusinessUsageApiPanel businessId={business.id} businessName={business.name} />
          ) : aiSubTab === 'knowledge' ? (
            <div className="space-y-6">
              <div className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs">
                <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
                  <div>
                    <h2 className="text-base font-bold text-brand-navy">Knowledge Sources</h2>
                    <p className="text-xs text-brand-muted">Sources, generation state, active chunks, and indexing status.</p>
                  </div>
                  <span className="text-xs text-brand-muted">{aiUsage.knowledgeSources.length} sources</span>
                </div>
                <div className="mt-4 space-y-2">
                  {aiUsage.knowledgeSources.length === 0 ? (
                    <p className="text-sm text-brand-muted">No knowledge sources configured.</p>
                  ) : (
                    aiUsage.knowledgeSources.map((source: any) => (
                      <div
                        key={source.id}
                        className="flex items-center justify-between rounded-xl border border-brand-border/60 bg-brand-bg/40 p-3 text-xs"
                      >
                        <div className="flex items-center gap-2.5">
                          <BookOpen className="h-4 w-4 text-brand-primary" />
                          <div>
                            <div className="font-bold text-brand-navy">{source.name}</div>
                            <div className="text-[11px] text-brand-muted">
                              {source.type} &bull; {source.itemCount} active chunks
                              {source.generationId ? ` &bull; gen ${String(source.generationId).slice(0, 8)}` : ''}
                            </div>
                          </div>
                        </div>
                        <div className="flex items-center gap-2">
                          <StatusBadge status={source.status} />
                          {source.lastError && (
                            <span className="max-w-xs truncate text-rose-600" title={source.lastError}>
                              {source.lastError}
                            </span>
                          )}
                        </div>
                      </div>
                    ))
                  )}
                </div>
              </div>
            </div>
          ) : (
            <div className="space-y-6">
              <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
                <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
                  <div>
                    <h2 className="text-base font-bold text-brand-navy">AI Engine Status</h2>
                    <p className="text-xs text-brand-muted">Model: {aiUsage.model}</p>
                  </div>
                  <button
                    onClick={() => toggleAi(business.id)}
                    className={`px-4 py-2 text-xs font-semibold rounded-xl text-white shadow-xs ${
                      business.aiEnabled ? 'bg-rose-600 hover:bg-rose-700' : 'bg-emerald-600 hover:bg-emerald-700'
                    }`}
                  >
                    {business.aiEnabled ? 'Disable AI Bot' : 'Enable AI Bot'}
                  </button>
                </div>

                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                  <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                    <span className="text-brand-muted block">Total AI Messages</span>
                    <span className="text-lg font-bold text-brand-navy">{aiUsage.messagesCount}</span>
                  </div>
                  <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                    <span className="text-brand-muted block">Avg Response Time</span>
                    <span className="text-lg font-bold text-brand-navy">
                      {aiUsage.avgResponseTimeMs == null ? 'Not available' : `${aiUsage.avgResponseTimeMs} ms`}
                    </span>
                  </div>
                  <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                    <span className="text-brand-muted block">Tokens Consumed</span>
                    <span className="text-lg font-bold text-brand-navy">
                      {aiUsage.tokensUsed == null ? 'Not available' : aiUsage.tokensUsed.toLocaleString()}
                    </span>
                  </div>
                  <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                    <span className="text-brand-muted block">Human Takeovers</span>
                    <span className="text-lg font-bold text-amber-600">{aiUsage.humanTakeoversCount}</span>
                  </div>
                </div>
              </div>

              {/* AI Tools Usage Table */}
              <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-3">
                <h2 className="text-base font-bold text-brand-navy">AI Tools Execution Calls</h2>
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-xs">
                    <thead>
                      <tr className="border-b border-brand-border uppercase font-bold text-brand-muted">
                        <th className="py-2.5 px-3">Tool Name</th>
                        <th className="py-2.5 px-3 text-right">Execution Calls</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-brand-border/50">
                      {aiUsage.toolBreakdown.map((t: any) => (
                        <tr key={t.toolName}>
                          <td className="py-2.5 px-3 font-semibold text-brand-navy">{t.toolName}</td>
                          <td className="py-2.5 px-3 text-right font-bold text-brand-primary">
                            {t.callsCount.toLocaleString()}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}
        </div>
      )}

      {/* TAB 5: PLAN & ACCESS */}
      {activeTab === 'plan_access' && (
        <div className="space-y-6">
          {/* Top Subscription Summary */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
            <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-brand-navy">Subscription & Plan Entitlement</h2>
                <p className="text-xs text-brand-muted">Active tier parameters and core feature access</p>
                <p className="text-xs font-semibold text-brand-primary">Billing model: {subscriptionBusiness?.billing_model === 'pay_per_order' ? 'Pay Per Order' : subscriptionBusiness?.billing_model === 'monthly_subscription' ? 'Monthly Subscription' : 'Unclassified'}</p>
              </div>
              {(apiDetail?.approval_status === 'pending' || !activeSub) && apiDetail?.plan_access?.requested_plan && (
                <span className="inline-flex items-center gap-1 px-3 py-1 rounded-xl text-xs font-semibold bg-amber-50 text-amber-800 border border-amber-200">
                  <span>Pending Requested Plan:</span>
                  <strong>{apiDetail.plan_access.requested_plan}</strong>
                </span>
              )}
              {subscriptionBusiness?.billing_model === 'monthly_subscription' && subscriptionBusiness.subscription?.status === 'trialing' && (
                <button type="button" onClick={() => setIsTrialExtensionOpen(true)} className="rounded-lg bg-brand-primary px-3 py-2 text-xs font-semibold text-white hover:bg-brand-primary-hover">
                  Extend Trial
                </button>
              )}
              {subscriptionBusiness?.billing_model === 'monthly_subscription' && (
                <button type="button" onClick={() => setIsPlanChangeOpen(true)} className="rounded-lg border border-brand-primary px-3 py-2 text-xs font-semibold text-brand-primary">Change Plan</button>
              )}
              {(subscriptionBusiness?.billing_model === 'monthly_subscription' || subscriptionBusiness?.billing_model === 'pay_per_order') && (
                <button type="button" onClick={() => setIsModelSwitchOpen(true)} className="rounded-lg border border-brand-primary px-3 py-2 text-xs font-semibold text-brand-primary">Switch Billing Model</button>
              )}
            </div>

            <div className="grid grid-cols-2 sm:grid-cols-5 gap-4 text-xs">
              <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted font-medium block">Current Plan</span>
                <span className="text-lg font-bold text-purple-700 mt-1 block">
                  {activeSub?.plan_name || 'No active plan'}
                </span>
              </div>

              <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted font-medium block">Access Status</span>
                <span className="text-lg font-bold text-brand-navy mt-1 block capitalize">
                  {activeSub?.status || '—'}
                </span>
              </div>

              <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted font-medium block">Billing Cycle</span>
                <span className="text-lg font-bold text-brand-navy mt-1 block capitalize">
                  {activeSub?.billing_cycle || '—'}
                </span>
              </div>

              <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted font-medium block">Subscription Amount</span>
                <span className="text-lg font-bold text-brand-navy mt-1 block">
                  {activeSub?.amount !== undefined
                    ? activeSub.amount === 0
                      ? 'Free (Rs. 0)'
                      : `${activeSub.currency || 'PKR'} ${Number(activeSub.amount).toLocaleString()}`
                    : '—'}
                </span>
              </div>

              <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted font-medium block">Trial / Period Ends</span>
                <span className="text-lg font-bold text-emerald-700 mt-1 block">
                  {activeSub?.trial_ends_at
                    ? new Date(activeSub.trial_ends_at).toLocaleDateString()
                    : apiDetail?.plan_access?.business_trial_ends_at
                    ? new Date(apiDetail.plan_access.business_trial_ends_at).toLocaleDateString()
                    : activeSub?.current_period_ends_at
                    ? new Date(activeSub.current_period_ends_at).toLocaleDateString()
                    : '—'}
                </span>
              </div>
            </div>
          </div>

          {/* Feature Access & Overrides */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
            <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-brand-navy">Feature Access & Overrides</h2>
                <p className="text-xs text-brand-muted">
                  Effective Access = plan entitlement after explicit SuperAdmin override.
                </p>
              </div>
            </div>

            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead>
                  <tr className="border-b border-brand-border text-[11px] font-bold uppercase text-brand-muted">
                    <th className="py-3 px-4">Feature</th>
                    <th className="py-3 px-4">Plan Access ({activeSub?.plan_name || 'No active plan'})</th>
                    <th className="py-3 px-4">Admin Override</th>
                    <th className="py-3 px-4">Effective Access</th>
                    <th className="py-3 px-4">Override Reason</th>
                  </tr>
                </thead>
                <tbody>
                  {featureAccessState.map((fa) => (
                    <FeatureAccessRow
                      key={fa.featureKey}
                      featureKey={fa.featureKey}
                      featureName={fa.featureName}
                      description={fa.description}
                      planAccess={fa.planAccess}
                      adminOverride={fa.adminOverride}
                      finalAccess={fa.finalAccess}
                      overrideReason={fa.overrideReason}
                      onToggleOverride={async (override) => {
                        if (business?.id) {
                          await updateFeatureOverride({
                            id: business.id,
                            featureKey: fa.featureKey,
                            adminOverride: override,
                            reason: fa.overrideReason,
                          });
                        }
                      }}
                      onReasonChange={async (reason) => {
                        if (business?.id) {
                          await updateFeatureOverride({
                            id: business.id,
                            featureKey: fa.featureKey,
                            adminOverride: fa.adminOverride,
                            reason,
                          });
                        }
                      }}
                    />
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      )}

      {/* TAB 6: ACTIVITY */}
      {activeTab === 'activity' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-brand-navy">Recent Business Activity</h2>
              <p className="text-xs text-brand-muted">Recent operational activity and event log for {business.name}</p>
            </div>
          </div>

          {activityLogsList.length === 0 ? (
            <p className="text-xs text-brand-muted py-6 text-center">
              No recent activity recorded for this business yet.
            </p>
          ) : (
            <div className="space-y-3">
              {activityLogsList.map((act: any) => (
                <div
                  key={act.id}
                  className="p-3.5 rounded-xl bg-brand-bg/50 border border-brand-border/60 flex items-start gap-3 text-xs"
                >
                  <div className="w-8 h-8 rounded-full bg-slate-200 text-slate-700 flex items-center justify-center font-bold shrink-0 mt-0.5">
                    <Clock className="w-4 h-4" />
                  </div>
                  <div className="flex-1 min-w-0">
                    <div className="flex items-center justify-between">
                      <span className="font-bold text-brand-navy">
                        {act.actorName} ({act.actorRole})
                      </span>
                      <span className="text-[10px] text-brand-muted font-mono">{act.timestamp}</span>
                    </div>
                    <p className="font-semibold text-brand-primary mt-0.5">{act.action}</p>
                    <p className="text-brand-muted mt-1 leading-relaxed">{act.details}</p>
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {/* TAB 7: SETTINGS — READ ONLY FACTUAL CONFIGURATION */}
      {activeTab === 'settings' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-6">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Business Configuration</h2>
            <p className="text-xs text-brand-muted">Authoritative profile details and system parameters (read-only)</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-4 text-xs">
            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Business Name</span>
              <span className="font-bold text-brand-navy text-sm mt-1 block">{business.name}</span>
            </div>

            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Business Type</span>
              <span className="font-bold text-brand-navy text-sm mt-1 block capitalize">{business.type}</span>
            </div>

            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Registered Phone</span>
              <span className="font-mono font-bold text-brand-navy text-sm mt-1 block">{business.phone}</span>
            </div>

            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60 sm:col-span-2">
              <span className="text-brand-muted font-medium block">Physical Address</span>
              <span className="font-medium text-brand-navy mt-1 block">{business.address}</span>
            </div>

            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Timezone</span>
              <span className="font-medium text-brand-navy mt-1 block">{business.timezone}</span>
            </div>

            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Operational Currency</span>
              <span className="font-bold text-brand-navy mt-1 block">{business.currency}</span>
            </div>

            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Business ID</span>
              <span className="font-mono font-semibold text-brand-navy mt-1 block">{business.id}</span>
            </div>

            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Registered Date</span>
              <span className="font-medium text-brand-navy mt-1 block">{business.joinedAt}</span>
            </div>
          </div>
        </div>
      )}

      {/* Modals */}
      {isTrialExtensionOpen && business && (
        <TrialExtensionDialog
          businessId={business.id}
          businessName={business.name}
          onClose={() => setIsTrialExtensionOpen(false)}
          onComplete={async () => {
            await Promise.all([
              queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', business.id] }),
              queryClient.invalidateQueries({ queryKey: ['superadmin-subscription-business', business.id] }),
              queryClient.invalidateQueries({ queryKey: ['admin-subscription-overview'] }),
              queryClient.invalidateQueries({ queryKey: ['admin-subscription-businesses'] }),
              queryClient.invalidateQueries({ queryKey: ['admin-subscription-business', business.id] }),
              queryClient.invalidateQueries({ queryKey: ['admin-subscription-invoices', business.id] }),
            ]);
          }}
        />
      )}
      {isPlanChangeOpen && business && <PlanChangeDialog businessId={business.id} businessName={business.name} onClose={() => setIsPlanChangeOpen(false)} onComplete={async () => {
        await Promise.all([
          queryClient.invalidateQueries({ queryKey: ['superadmin-subscription-business', business.id] }),
          queryClient.invalidateQueries({ queryKey: ['admin-subscription-overview'] }),
          queryClient.invalidateQueries({ queryKey: ['admin-subscription-business', business.id] }),
          queryClient.invalidateQueries({ queryKey: ['admin-subscription-invoices', business.id] }),
        ]);
      }} />}
      {isModelSwitchOpen && business && (subscriptionBusiness?.billing_model === 'monthly_subscription' || subscriptionBusiness?.billing_model === 'pay_per_order') && <BillingModelSwitchDialog
        businessId={business.id} businessName={business.name} currentModel={subscriptionBusiness.billing_model}
        onClose={() => setIsModelSwitchOpen(false)} onComplete={async () => {
          await Promise.all([
            queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', business.id] }),
            queryClient.invalidateQueries({ queryKey: ['superadmin-subscription-business', business.id] }),
            queryClient.invalidateQueries({ queryKey: ['business-commercial-summary', business.id] }),
            queryClient.invalidateQueries({ queryKey: ['admin-subscription-overview'] }),
            queryClient.invalidateQueries({ queryKey: ['admin-subscription-business', business.id] }),
          ]);
        }} />}
      <ApproveBusinessModal
        isOpen={isApprovalModalOpen}
        businessName={business.name}
        requestedBillingModel={apiDetail?.requested_billing_model}
        requestedPlanName={apiDetail?.requested_plan_name}
        requestedPlanVersion={apiDetail?.requested_plan_version}
        requestedPlanPriceMinor={apiDetail?.requested_plan_price_minor}
        requestedPlanCurrency={apiDetail?.requested_plan_currency}
        requestedPlanVersionId={apiDetail?.requested_plan_version_id}
        isRequestedVersionEligible={apiDetail?.is_requested_version_eligible}
        onClose={() => setIsApprovalModalOpen(false)}
        onApprove={async (payload) => {
          if (!business?.id) return;
          try {
            const isMonthly = typeof payload === 'object' && payload?.billing_model === 'monthly_subscription';
            if (isMonthly) {
              await approveBusiness({
                id: business.id,
                billing_model: 'monthly_subscription',
                plan_version_id: payload.plan_version_id || apiDetail?.requested_plan_version_id || undefined,
              });
              setIsApprovalModalOpen(false);
            } else {
              await approveBusiness({
                id: business.id,
                trial_days: 3,
                billing_model: 'pay_per_order',
              });
              setIsApprovalModalOpen(false);
            }
          } catch (err: any) {
            alert(err?.message || 'Failed to approve business');
          }
        }}
      />

      <SuspendBusinessModal
        business={business as any}
        isOpen={isSuspendModalOpen}
        onClose={() => setIsSuspendModalOpen(false)}
        onConfirm={async (id, _status, reason, notes) => {
          await toggleStatus({ id, reason, notes });
          setIsSuspendModalOpen(false);
        }}
      />

      <UserDetailModal
        user={selectedUserDetail as any}
        isOpen={!!selectedUserDetail}
        onClose={() => setSelectedUserDetail(null)}
        onSendReset={async (email) => {
          try {
            await sendPasswordReset(email);
            alert(`Password reset instructions sent successfully to ${email}`);
          } catch (err: any) {
            alert(err?.message || `Failed to send password reset to ${email}`);
          }
        }}
      />

      <WhatsAppErrorDetailsModal
        error={selectedWaError}
        isOpen={!!selectedWaError}
        onClose={() => setSelectedWaError(null)}
      />

      <DeleteBusinessModal
        business={business as any}
        mode={deleteModalTarget || 'archive'}
        isOpen={!!deleteModalTarget}
        onClose={() => setDeleteModalTarget(null)}
        onConfirm={handleDeleteConfirm}
        isLoading={isArchivingBusiness || isPurgingBusiness}
      />
    </div>
  );
}
