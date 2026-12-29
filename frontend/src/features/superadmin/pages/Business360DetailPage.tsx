import { useState, useEffect, useMemo } from 'react';
import { useParams, useSearchParams, useNavigate } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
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
import { AgentBotCard, type AgentBotInfo } from '../components/AgentBotCard';
import { PlanReasonDialog } from '../finance/plans/PlanReasonDialog';
import { OVERRIDE_REASON_MAX, OVERRIDE_REASON_MIN, overrideErrorInfo } from '../overrideReason';
import type { PlanErrorInfo } from '../finance/plans/planLogic';
import { SuspendBusinessModal } from '../modals/SuspendBusinessModal';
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
import { BusinessSubscriptionCard } from '../finance/subscriptions/BusinessSubscriptionCard';
import { BillingModePanel } from '../finance/transitions/BillingModePanel';
import { restaurantProfilePath } from '../finance/financeRoutes';
import { ApproveBusinessDialog, useMonthlyOnboardingEnabled } from '../onboarding/ApproveBusinessDialog';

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

/** A date from the server, shown as a local date; a value that is not a date is shown as sent, never as "Invalid Date". */
function shownDate(value?: string | null): string {
  if (!value) return '—';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? String(value) : d.toLocaleDateString();
}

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
  const apiDetail = rawApiDetail as Business360Detail | undefined;

  const [pendingOverride, setPendingOverride] = useState<{ featureKey: string; featureName: string; override: boolean } | null>(null);
  const [overrideError, setOverrideError] = useState<PlanErrorInfo | null>(null);
  const [overrideSaving, setOverrideSaving] = useState(false);
  const monthlyOnboardingOn = useMonthlyOnboardingEnabled();
  const [approveDialogOpen, setApproveDialogOpen] = useState(false);
  const [approveError, setApproveError] = useState<string | null>(null);

  const {
    toggleStatus,
    approveBusiness,
    isApprovingBusiness,
    sendPasswordReset,
    toggleAi,
    isTogglingAi,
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
  const [selectedUserDetail, setSelectedUserDetail] = useState<Business360User | null>(null);
  const [selectedWaError, setSelectedWaError] = useState<WhatsAppErrorItem | null>(null);
  const [deleteModalTarget, setDeleteModalTarget] = useState<'archive' | 'purge' | null>(null);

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
      joinedAt: shownDate(apiDetail.joinedAt),
      lastActiveAt: shownDate(apiDetail.lastActiveAt),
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

  const handleDeleteConfirm = async (id: string, reason?: string, totpCode?: string) => {
    if (!deleteModalTarget) return;
    try {
      if (deleteModalTarget === 'purge') {
        await purgeBusiness({ id, reason: reason ?? '', totpCode });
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
    { key: 'ai_knowledge' as const, label: 'AI and knowledge', icon: Cpu },
    { key: 'plan_access' as const, label: 'Plan and access', icon: Sliders },
    { key: 'activity' as const, label: 'Activity', icon: Activity },
    { key: 'settings' as const, label: 'Settings', icon: Settings },
  ];

  if (isLoading) {
    return (
      <div className="min-h-[450px] bg-paper rounded-2xl border border-line/80 p-12 flex flex-col items-center justify-center text-center space-y-4">
        <RefreshCw className="w-8 h-8 text-accent animate-spin" />
        <div>
          <h3 className="text-base font-bold text-ink">Loading Store Profile</h3>
          <p className="text-xs text-ink-muted mt-1">Retrieving verified business metrics and configurations...</p>
        </div>
      </div>
    );
  }

  if (isError || !business) {
    return (
      <div className="min-h-[400px] bg-paper rounded-2xl border border-line/80 p-12 flex flex-col items-center justify-center text-center space-y-4">
        <AlertCircle className="w-10 h-10 text-danger" />
        <div>
          <h3 className="text-base font-bold text-ink">Business Not Found</h3>
          <p className="text-xs text-ink-muted mt-1">The business ID "{businessId}" could not be found or loaded.</p>
        </div>
        <button
          onClick={() => navigate('/admin/businesses')}
          className="px-4 py-2 text-xs font-semibold text-white bg-accent rounded-lg hover:bg-accent/90"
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
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Total Orders</span>
              <span className="text-lg font-bold text-ink">{m.totalTransactions ?? 0}</span>
            </div>
            <div className="bg-accent-soft p-3 rounded-xl border border-accent/30">
              <span className="text-xs font-semibold text-accent-strong block">Completed Orders</span>
              <span className="text-lg font-bold text-accent-strong">{m.completedTransactions ?? 0}</span>
            </div>
            <div className="bg-warning-soft p-3 rounded-xl border border-warning/30">
              <span className="text-xs font-semibold text-warning block">Pending Orders</span>
              <span className="text-lg font-bold text-warning">{m.pendingTransactions ?? 0}</span>
            </div>
            <div className="bg-danger-soft p-3 rounded-xl border border-danger/30">
              <span className="text-xs font-semibold text-danger block">Cancelled Orders</span>
              <span className="text-lg font-bold text-danger">{m.cancelledTransactions ?? 0}</span>
            </div>
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Total Revenue</span>
              <span className="text-lg font-bold text-ink">Rs. {m.revenue.toLocaleString()}</span>
            </div>
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Avg Order Value</span>
              <span className="text-lg font-bold text-ink">Rs. {(m.avgOrderValue ?? 0).toLocaleString()}</span>
            </div>
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Customers</span>
              <span className="text-lg font-bold text-ink">{m.customersCount ?? 0}</span>
            </div>
          </div>
        );

      case 'salon':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Total Bookings</span>
              <span className="text-lg font-bold text-ink">{m.totalTransactions ?? 0}</span>
            </div>
            <div className="bg-accent-soft p-3 rounded-xl border border-accent/30">
              <span className="text-xs font-semibold text-accent-strong block">Completed</span>
              <span className="text-lg font-bold text-accent-strong">{m.completedTransactions ?? 0}</span>
            </div>
            <div className="bg-warning-soft p-3 rounded-xl border border-warning/30">
              <span className="text-xs font-semibold text-warning block">Upcoming</span>
              <span className="text-lg font-bold text-warning">{m.pendingTransactions ?? 0}</span>
            </div>
            <div className="bg-danger-soft p-3 rounded-xl border border-danger/30">
              <span className="text-xs font-semibold text-danger block">Cancelled</span>
              <span className="text-lg font-bold text-danger">{m.cancelledTransactions ?? 0}</span>
            </div>
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Customers</span>
              <span className="text-lg font-bold text-ink">{m.customersCount ?? 0}</span>
            </div>
          </div>
        );

      case 'clinic':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Total Appointments</span>
              <span className="text-lg font-bold text-ink">{m.totalTransactions ?? 0}</span>
            </div>
            <div className="bg-accent-soft p-3 rounded-xl border border-accent/30">
              <span className="text-xs font-semibold text-accent-strong block">Completed</span>
              <span className="text-lg font-bold text-accent-strong">{m.completedTransactions ?? 0}</span>
            </div>
            <div className="bg-warning-soft p-3 rounded-xl border border-warning/30">
              <span className="text-xs font-semibold text-warning block">Upcoming</span>
              <span className="text-lg font-bold text-warning">{m.pendingTransactions ?? 0}</span>
            </div>
            <div className="bg-danger-soft p-3 rounded-xl border border-danger/30">
              <span className="text-xs font-semibold text-danger block">Cancelled</span>
              <span className="text-lg font-bold text-danger">{m.cancelledTransactions ?? 0}</span>
            </div>
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Patients</span>
              <span className="text-lg font-bold text-ink">{m.customersCount ?? 0}</span>
            </div>
          </div>
        );

      default:
        return (
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Total Transactions</span>
              <span className="text-lg font-bold text-ink">{m.totalTransactions ?? 0}</span>
            </div>
            <div className="bg-accent-soft p-3 rounded-xl border border-accent/30">
              <span className="text-xs font-semibold text-accent-strong block">Completed</span>
              <span className="text-lg font-bold text-accent-strong">{m.completedTransactions ?? 0}</span>
            </div>
            <div className="bg-warning-soft p-3 rounded-xl border border-warning/30">
              <span className="text-xs font-semibold text-warning block">Pending</span>
              <span className="text-lg font-bold text-warning">{m.pendingTransactions ?? 0}</span>
            </div>
            <div className="bg-counter/60 p-3 rounded-xl border border-line/60">
              <span className="text-xs font-semibold text-ink-muted block">Customers</span>
              <span className="text-lg font-bold text-ink">{m.customersCount}</span>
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
        onApproveClick={async () => {
          if (business?.id && monthlyOnboardingOn) {
            setApproveError(null);
            setApproveDialogOpen(true);
            return;
          }
          if (business?.id) {
            try {
              await approveBusiness({ id: business.id });
              alert(`Business '${business.name}' approved! Free trial activated.`);
            } catch (err: any) {
              alert(err?.message || 'Failed to approve business');
            }
          }
        }}
        onArchiveClick={() => setDeleteModalTarget('archive')}
        onPurgeClick={() => setDeleteModalTarget('purge')}
      />

      <ApproveBusinessDialog
        business={approveDialogOpen && business?.id ? { id: business.id, name: business.name } : null}
        pending={isApprovingBusiness}
        error={approveError}
        onCancel={() => { setApproveDialogOpen(false); setApproveError(null); }}
        onConfirm={async (input) => {
          if (!business?.id) return;
          try {
            await approveBusiness({ id: business.id, plan_id: 'business', ...input });
            setApproveDialogOpen(false);
            setApproveError(null);
          } catch (err: any) {
            setApproveError(err?.message || 'The business could not be approved.');
          }
        }}
      />

      {/* Trial Expired Warning Banner */}
      {apiDetail?.is_trial_expired && apiDetail?.is_active && (
        <div role="status" className="bg-danger-soft border border-danger/30 rounded-xl p-4 flex items-start gap-3 text-ink">
          <AlertCircle className="w-5 h-5 text-danger shrink-0 mt-0.5" aria-hidden="true" />
          <div className="space-y-0.5">
            <h2 className="text-sm font-semibold text-danger">Trial expired</h2>
            <p className="text-sm text-ink">
              This business's trial ended on{' '}
              <span className="font-semibold">
                {apiDetail.trial_ends_at ? new Date(apiDetail.trial_ends_at).toLocaleDateString() : 'the configured trial period'}
              </span>
              . Workspace login is currently blocked.
            </p>
          </div>
        </div>
      )}

      {/* One level of sections. Each is addressable with ?tab= so other screens can link straight to it. */}
      <nav aria-label="Business sections" className="-mx-1 flex items-end gap-1 overflow-x-auto border-b border-line px-1">
        {tabs.map((tab) => {
          const isActive = activeTab === tab.key;
          return (
            <button
              key={tab.key}
              type="button"
              aria-current={isActive ? 'page' : undefined}
              onClick={() => handleTabChange(tab.key)}
              className={`min-h-11 whitespace-nowrap border-b-2 px-3 text-sm font-medium transition-colors ${
                isActive ? 'border-accent text-ink' : 'border-transparent text-ink-muted hover:text-ink'
              }`}
            >
              {tab.label}
            </button>
          );
        })}
      </nav>

      {/* TAB 1: OVERVIEW */}
      {activeTab === 'overview' && (
        <div className="space-y-6">
          {/* A. Operational Status Strip */}
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div className="bg-paper p-4 rounded-xl border border-line/80">
              <span className="text-xs font-semibold text-ink-muted block">Business Status</span>
              <div className="mt-1">
                <StatusBadge status={business.status} />
              </div>
            </div>

            <div className="bg-paper p-4 rounded-xl border border-line/80">
              <span className="text-xs font-semibold text-ink-muted block">WhatsApp Transport</span>
              <div className="mt-1 flex items-center gap-2">
                <StatusBadge status={whatsappConn.status} />
                <span className="text-xs font-medium text-ink truncate">
                  {whatsappConn.connectionMethod || 'Not configured'}
                </span>
              </div>
            </div>

            <div className="bg-paper p-4 rounded-xl border border-line/80">
              <span className="text-xs font-semibold text-ink-muted block">AI Engine</span>
              <div className="mt-1 flex items-center gap-2">
                <span
                  className={`inline-flex px-2 py-0.5 rounded text-xs font-semibold border ${
                    business.aiEnabled
                      ? 'bg-accent-soft text-accent-strong border-accent/30'
                      : 'bg-counter text-ink-muted border-line'
                  }`}
                >
                  {business.aiEnabled ? 'Enabled' : 'Disabled'}
                </span>
                <span className="text-xs text-ink-muted truncate">{aiUsage.model}</span>
              </div>
            </div>

            <div className="bg-paper p-4 rounded-xl border border-line/80">
              <span className="text-xs font-semibold text-ink-muted block">Plan & Entitlement</span>
              <span className="text-sm font-bold text-ink mt-1 block truncate">
                {activeSub?.plan_name || 'No active plan'}
              </span>
            </div>
          </div>

          {/* B. Dynamic Business Performance */}
          <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-3">
            <div className="flex items-center justify-between border-b border-line/60 pb-2.5">
              <h2 className="text-sm font-bold text-ink">
                Operational Performance &bull; {business.type.charAt(0).toUpperCase() + business.type.slice(1)}
              </h2>
              <span className="text-xs text-ink-muted">Vertical specific metrics</span>
            </div>
            {renderVerticalPerformanceMetrics()}
          </div>

          {/* C. OrderPilot Commercial Billing Summary (Isolated) */}
          <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-3">
            <div className="flex items-center justify-between border-b border-line/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-ink">OrderPilot Billing Summary</h2>
                <p className="text-xs text-ink-muted">Fees accrued on orders and weekly bills still owed. An accrued fee is not necessarily unpaid.</p>
              </div>
              <a
                href={restaurantProfilePath(business.id)}
                onClick={(e) => {
                  e.preventDefault();
                  navigate(restaurantProfilePath(business.id));
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-accent bg-accent-soft/60 hover:bg-accent-soft rounded-xl border border-accent/20 transition-colors"
              >
                <span>Open in Finance</span>
                <ExternalLink className="w-3.5 h-3.5" />
              </a>
            </div>

            {isCommercialLoading ? (
              <div className="p-6 flex items-center justify-center gap-2 text-xs text-ink-muted">
                <Loader2 className="w-4 h-4 animate-spin text-accent" />
                <span>Loading commercial billing summary...</span>
              </div>
            ) : isCommercialError ? (
              <div className="p-4 rounded-xl bg-counter border border-line text-xs text-ink-muted flex items-center justify-between">
                <span>Commercial billing summary is currently unavailable for this business.</span>
                <a
                  href={restaurantProfilePath(business.id)}
                  onClick={(e) => {
                    e.preventDefault();
                    navigate(restaurantProfilePath(business.id));
                  }}
                  className="ml-2 inline-flex min-h-11 shrink-0 items-center font-semibold text-accent hover:underline sm:min-h-0"
                >
                  Open in Finance &rarr;
                </a>
              </div>
            ) : (
              <div className="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
                <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                  <span className="text-ink-muted block font-medium">Billing Status</span>
                  <span className="font-bold text-ink mt-1 block">
                    {commercialData?.billing_status || '—'}
                  </span>
                </div>

                <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                  <span className="text-ink-muted block font-medium">Current Fee Rate</span>
                  <span className="font-bold text-ink mt-1 block">
                    {commercialData?.overview?.current_fee_rate?.configured
                      ? commercialData.overview.current_fee_rate.percent ??
                        `${(commercialData.overview.current_fee_rate.basis_points ?? 0) / 100}%`
                      : 'Not configured'}
                  </span>
                </div>

                <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                  <span className="text-ink-muted block font-medium">Fees This Week</span>
                  <span className="font-bold text-ink mt-1 block">
                    {commercialData?.overview?.current_week?.estimated_fee?.formatted ??
                      (commercialData?.overview?.current_week?.estimated_fee?.minor !== undefined
                        ? `Rs. ${(commercialData.overview.current_week.estimated_fee.minor / 100).toFixed(2)}`
                        : '—')}
                  </span>
                  <span className="mt-1 block text-xs text-ink-muted" data-testid="b360-fees-hint">Accrued on completed orders, not necessarily unpaid</span>
                </div>

                <div className="bg-warning-soft p-3 rounded-xl border border-warning/30">
                  <span className="text-warning block font-medium">Amount Due</span>
                  <span className="font-bold text-warning mt-1 block">
                    {commercialData?.overview?.receivables?.amount_due?.formatted ??
                      (commercialData?.overview?.receivables?.amount_due?.minor !== undefined
                        ? `Rs. ${(commercialData.overview.receivables.amount_due.minor / 100).toFixed(2)}`
                        : '—')}
                  </span>
                  <span className="mt-1 block text-xs text-warning" data-testid="b360-due-hint">Unpaid finalized weekly bills only</span>
                </div>

                <div className="bg-danger-soft p-3 rounded-xl border border-danger/30">
                  <span className="text-danger block font-medium">Overdue</span>
                  <span className="font-bold text-danger mt-1 block">
                    {commercialData?.overview?.receivables?.overdue?.formatted ??
                      (commercialData?.overview?.receivables?.overdue?.minor !== undefined
                        ? `Rs. ${(commercialData.overview.receivables.overdue.minor / 100).toFixed(2)}`
                        : '—')}
                  </span>
                  <span className="mt-1 block text-xs text-danger">Weekly bills past their due date</span>
                </div>
              </div>
            )}
            {!isCommercialLoading && !isCommercialError && (
              <p className="text-xs text-ink-muted" data-testid="b360-billing-note">
                Weekly bills due stay here even after a restaurant moves to prepaid billing. Prepaid fees are collected from the wallet
                as orders complete; wallet top-ups are the restaurant&apos;s own funds, not fees. See Finance → Restaurant Billing → Wallet
                for wallet commissions collected and the balance.
              </p>
            )}
          </div>

          {/* D. Recent Operations & Summaries */}
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div className="lg:col-span-2 bg-paper rounded-2xl border border-line/80 p-5 space-y-4">
              <div className="flex items-center justify-between border-b border-line/60 pb-3">
                <h2 className="text-base font-bold text-ink">Recent Operations</h2>
                <button
                  onClick={() => handleTabChange('activity')}
                  className="text-xs font-semibold text-accent hover:underline"
                >
                  View All
                </button>
              </div>

              <div className="space-y-2.5">
                {operationsList.length === 0 ? (
                  <div className="p-8 rounded-xl bg-counter border border-dashed border-line text-center space-y-1">
                    <p className="text-xs font-semibold text-ink-muted">No Operations Recorded Yet</p>
                    <p className="text-xs text-ink-subtle">
                      Live orders and transactions for this business will appear here.
                    </p>
                  </div>
                ) : (
                  operationsList.slice(0, 5).map((op: any) => (
                    <div
                      key={op.id}
                      className="p-3 rounded-xl bg-counter/50 border border-line/60 flex items-center justify-between text-xs"
                    >
                      <div>
                        <div className="flex items-center gap-2">
                          <span className="font-mono font-bold text-accent">{op.code}</span>
                          <span className="font-semibold text-ink">{op.title}</span>
                        </div>
                        <span className="text-ink-muted text-xs">
                          Customer: {op.customerName} {op.details && `(${op.details})`}
                        </span>
                      </div>
                      <div className="text-right">
                        <div className="font-bold text-ink">Rs. {op.amount.toLocaleString()}</div>
                        <span className="text-xs text-ink-muted">{op.timestamp}</span>
                      </div>
                    </div>
                  ))
                )}
              </div>
            </div>

            <div className="space-y-4">
              {/* WhatsApp Summary */}
              <div className="bg-paper rounded-2xl border border-line/80 p-4 space-y-3 text-xs">
                <div className="flex items-center justify-between border-b border-line/60 pb-2">
                  <span className="font-bold text-ink flex items-center gap-1.5">
                    <MessageSquare className="w-4 h-4 text-accent-strong" /> WhatsApp State
                  </span>
                  <StatusBadge status={whatsappConn.status} />
                </div>
                <div className="space-y-1.5 text-ink">
                  <div className="flex justify-between">
                    <span className="text-ink-muted">Number:</span>
                    <span className="font-mono font-semibold">
                      {whatsappConn.number || 'Not configured'}
                    </span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-ink-muted">Method:</span>
                    <span className="font-semibold">
                      {whatsappConn.connectionMethod || 'Not configured'}
                    </span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-ink-muted">Last Incoming:</span>
                    <span className="font-semibold">{whatsappConn.lastIncomingAt || 'Never'}</span>
                  </div>
                  <div className="flex justify-between pt-1 border-t border-line/40">
                    <span className="text-ink-muted">AI Handled:</span>
                    <span className="font-bold text-accent-strong">{whatsappConn.aiRepliesCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-ink-muted">Human Handled:</span>
                    <span className="font-bold text-ink">{whatsappConn.humanRepliesCount}</span>
                  </div>
                </div>
              </div>

              {/* AI Summary */}
              <div className="bg-paper rounded-2xl border border-line/80 p-4 space-y-3 text-xs">
                <div className="flex items-center justify-between border-b border-line/60 pb-2">
                  <span className="font-bold text-ink flex items-center gap-1.5">
                    <Cpu className="w-4 h-4 text-ink" /> AI Bot State
                  </span>
                  <span className="px-2 py-0.5 rounded bg-counter text-ink text-xs font-bold">
                    {aiUsage.model}
                  </span>
                </div>
                <div className="space-y-1.5 text-ink">
                  <div className="flex justify-between">
                    <span className="text-ink-muted">Conversations:</span>
                    <span className="font-bold">{aiUsage.conversationsCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-ink-muted">AI Responses:</span>
                    <span className="font-bold">{aiUsage.messagesCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-ink-muted">Failed Responses:</span>
                    <span className="font-bold text-danger">{aiUsage.failedCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-ink-muted">Human Takeovers:</span>
                    <span className="font-bold text-warning">{aiUsage.humanTakeoversCount}</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* TAB 2: USERS */}
      {activeTab === 'users' && (
        <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-4">
          <div className="flex items-center justify-between border-b border-line/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-ink">Business Users & Membership</h2>
              <p className="text-xs text-ink-muted">Authorized staff members and access roles for {business.name}</p>
            </div>
          </div>

          {usersList.length === 0 ? (
            <p className="text-xs text-ink-muted py-6 text-center">
              No users or staff members assigned to this store yet.
            </p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead>
                  <tr className="border-b border-line text-xs font-bold text-ink-muted">
                    <th className="py-2.5 px-3">User</th>
                    <th className="py-2.5 px-3">Phone</th>
                    <th className="py-2.5 px-3">Role</th>
                    <th className="py-2.5 px-3">Status</th>
                    <th className="py-2.5 px-3">Last Login</th>
                    <th className="py-2.5 px-3 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-line/50">
                  {usersList.map((u) => (
                    <tr key={u.id} className="hover:bg-counter/60 transition-colors">
                      <td className="py-3 px-3">
                        <div className="flex items-center gap-2.5">
                          <div className="w-7 h-7 rounded-full bg-accent flex items-center justify-center font-bold text-white text-xs">
                            {u.name.charAt(0)}
                          </div>
                          <div>
                            <div className="font-semibold text-ink">{u.name}</div>
                            <div className="text-xs text-ink-muted">{u.email}</div>
                          </div>
                        </div>
                      </td>
                      <td className="py-3 px-3 font-mono text-ink">
                        {u.phone || '—'}
                      </td>
                      <td className="py-3 px-3">
                        {u.role === 'Owner' || u.role === 'owner' ? (
                          <span className="font-bold px-2 py-0.5 rounded bg-warning-soft text-warning border border-warning/30">
                            Owner
                          </span>
                        ) : (
                          <span className="font-medium text-ink capitalize">{u.role}</span>
                        )}
                      </td>
                      <td className="py-3 px-3">
                        <StatusBadge status={u.status} />
                      </td>
                      <td className="py-3 px-3 text-ink-muted">
                        {u.lastLoginAt ? new Date(u.lastLoginAt).toLocaleString() : 'Not available'}
                      </td>
                      <td className="py-3 px-3 text-right">
                        <button
                          onClick={() => setSelectedUserDetail(u)}
                          className="px-2.5 py-1 text-xs font-semibold text-ink bg-paper hover:bg-counter rounded-lg border border-line"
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
          <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-4">
            <div className="flex items-center justify-between border-b border-line/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-ink">WhatsApp Gateway Connection</h2>
                <p className="text-xs text-ink-muted">Live socket transport & session state</p>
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
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-ink bg-paper hover:bg-counter rounded-lg border border-line disabled:opacity-50 transition-colors"
                >
                  {isReconnectingWhatsApp ? (
                    <Loader2 className="w-3.5 h-3.5 animate-spin text-accent" />
                  ) : (
                    <RefreshCw className="w-3.5 h-3.5 text-ink-muted" />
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
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-danger bg-danger-soft hover:bg-danger-soft rounded-lg border border-danger/30 disabled:opacity-50 transition-colors"
                >
                  {isDisconnectingWhatsApp ? (
                    <Loader2 className="w-3.5 h-3.5 animate-spin text-danger" />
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
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-white bg-accent hover:bg-accent rounded-xl disabled:opacity-50 transition-colors"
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
              <div className="p-3 rounded-xl bg-accent-soft border border-accent/30 text-accent-strong text-xs flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <CheckCircle2 className="w-4 h-4 text-accent-strong shrink-0" />
                  <span>{waActionSuccess}</span>
                </div>
                <button onClick={() => setWaActionSuccess(null)} className="text-accent-strong hover:text-accent-strong font-bold ml-2">✕</button>
              </div>
            )}

            {waActionError && (
              <div className="p-3 rounded-xl bg-danger-soft border border-danger/30 text-danger text-xs flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <AlertCircle className="w-4 h-4 text-danger shrink-0" />
                  <span>{waActionError}</span>
                </div>
                <button onClick={() => setWaActionError(null)} className="text-danger hover:text-danger font-bold ml-2">✕</button>
              </div>
            )}

            {/* Live QR Display when available */}
            {(qrModalCode || (whatsappConn.status === 'qr_ready' && (whatsappConn.qr_code || whatsappConn.qrCode))) && (
              <div className="p-5 rounded-2xl bg-counter border border-line flex flex-col items-center justify-center text-center space-y-3">
                <div className="flex items-center gap-2 text-ink font-bold text-sm">
                  <QrCode className="w-4 h-4 text-ink" />
                  <span>Scan QR Code to Link WhatsApp</span>
                </div>
                <p className="text-xs text-ink-muted max-w-sm">
                  Open WhatsApp on your mobile device &gt; Linked Devices &gt; Link a Device, and scan this QR code.
                </p>
                <div className="bg-paper p-3 rounded-2xl border border-line">
                  <img
                    src={qrModalCode || whatsappConn.qr_code || whatsappConn.qrCode || ''}
                    alt="WhatsApp QR Code"
                    className="w-52 h-52 object-contain"
                  />
                </div>
                <span className="text-xs text-ink-subtle">Connection state updates automatically once scanned.</span>
              </div>
            )}

            <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 text-xs">
              <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                <span className="text-ink-muted block font-medium">Status</span>
                <StatusBadge status={whatsappConn.status} className="mt-1" />
              </div>
              <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                <span className="text-ink-muted block font-medium">Connected Phone Number</span>
                <span className="font-mono font-bold text-ink text-sm mt-1 block">
                  {whatsappConn.number || 'Not configured'}
                </span>
              </div>
              <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                <span className="text-ink-muted block font-medium">Connection Method</span>
                <span className="font-semibold text-ink mt-1 block">
                  {whatsappConn.connectionMethod || 'Not configured'}
                </span>
              </div>
              <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                <span className="text-ink-muted block font-medium">Connected Since</span>
                <span className="font-semibold text-ink mt-1 block">
                  {whatsappConn.connectedSince ? new Date(whatsappConn.connectedSince).toLocaleDateString() : '—'}
                </span>
              </div>
            </div>
          </div>

          {/* Diagnostic Problems */}
          <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-4">
            <h2 className="text-base font-bold text-ink">Recent Diagnostic Problems</h2>
            {(whatsappConn.recentErrors || []).length === 0 ? (
              <p className="text-xs text-ink-muted py-4 text-center">No active WhatsApp errors reported.</p>
            ) : (
              <div className="space-y-2.5">
                {(whatsappConn.recentErrors || []).map((err: any) => (
                  <div
                    key={err.id}
                    className="p-3.5 rounded-xl bg-danger-soft/70 border border-danger/30 flex items-center justify-between text-xs"
                  >
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="font-mono font-bold text-danger">{err.type || 'ERROR'}</span>
                        <span className="text-xs text-ink-muted">{err.timestamp || '—'}</span>
                      </div>
                      <p className="font-semibold text-ink mt-1">{err.message}</p>
                    </div>
                    <button
                      onClick={() => setSelectedWaError(err as WhatsAppErrorItem)}
                      className="px-3 py-1.5 text-xs font-semibold text-danger bg-paper hover:bg-danger-soft rounded-lg border border-danger/30"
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
          <div className="flex w-fit max-w-full items-center gap-1 overflow-x-auto rounded-xl border border-line bg-paper p-1">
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
                    ? 'bg-accent text-white'
                    : 'text-ink-muted hover:bg-counter hover:text-ink'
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
              <div className="rounded-2xl border border-line/80 bg-paper p-5">
                <div className="flex items-center justify-between border-b border-line/60 pb-3">
                  <div>
                    <h2 className="text-base font-bold text-ink">Knowledge Sources</h2>
                    <p className="text-xs text-ink-muted">Sources, generation state, active chunks, and indexing status.</p>
                  </div>
                  <span className="text-xs text-ink-muted">{aiUsage.knowledgeSources.length} sources</span>
                </div>
                <div className="mt-4 space-y-2">
                  {aiUsage.knowledgeSources.length === 0 ? (
                    <p className="text-sm text-ink-muted">No knowledge sources configured.</p>
                  ) : (
                    aiUsage.knowledgeSources.map((source: any) => (
                      <div
                        key={source.id}
                        className="flex items-center justify-between rounded-xl border border-line/60 bg-counter/40 p-3 text-xs"
                      >
                        <div className="flex items-center gap-2.5">
                          <BookOpen className="h-4 w-4 text-accent" />
                          <div>
                            <div className="font-bold text-ink">{source.name}</div>
                            <div className="text-xs text-ink-muted">
                              {source.type} &bull; {source.itemCount} active chunks
                              {source.generationId ? ` &bull; gen ${String(source.generationId).slice(0, 8)}` : ''}
                            </div>
                          </div>
                        </div>
                        <div className="flex items-center gap-2">
                          <StatusBadge status={source.status} />
                          {source.lastError && (
                            <span className="max-w-xs truncate text-danger" title={source.lastError}>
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
              <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-4">
                <div className="flex items-center justify-between border-b border-line/60 pb-3">
                  <div>
                    <h2 className="text-base font-bold text-ink">AI Engine Status</h2>
                    <p className="text-xs text-ink-muted">Model: {aiUsage.model}</p>
                  </div>
                  <button
                    type="button"
                    onClick={() => { toggleAi(business.id).catch(() => { /* the hook shows the error */ }); }}
                    disabled={isTogglingAi}
                    aria-busy={isTogglingAi || undefined}
                    className={`px-4 py-2 text-xs font-semibold rounded-lg text-white disabled:opacity-60 ${
                      business.aiEnabled ? 'bg-danger hover:bg-danger' : 'bg-accent hover:bg-accent-strong'
                    }`}
                  >
                    {business.aiEnabled ? 'Disable AI Bot' : 'Enable AI Bot'}
                  </button>
                </div>

                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                  <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                    <span className="text-ink-muted block">Total AI Messages</span>
                    <span className="text-lg font-bold text-ink">{aiUsage.messagesCount}</span>
                  </div>
                  <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                    <span className="text-ink-muted block">Avg Response Time</span>
                    <span className="text-lg font-bold text-ink">
                      {aiUsage.avgResponseTimeMs == null ? 'Not available' : `${aiUsage.avgResponseTimeMs} ms`}
                    </span>
                  </div>
                  <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                    <span className="text-ink-muted block">Tokens Consumed</span>
                    <span className="text-lg font-bold text-ink">
                      {aiUsage.tokensUsed == null ? 'Not available' : aiUsage.tokensUsed.toLocaleString()}
                    </span>
                  </div>
                  <div className="bg-counter/50 p-3 rounded-xl border border-line/60">
                    <span className="text-ink-muted block">Human Takeovers</span>
                    <span className="text-lg font-bold text-warning">{aiUsage.humanTakeoversCount}</span>
                  </div>
                </div>
              </div>

              {/* AI Tools Usage Table */}
              <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-3">
                <h2 className="text-base font-bold text-ink">AI Tools Execution Calls</h2>
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-xs">
                    <thead>
                      <tr className="border-b border-line font-bold text-ink-muted">
                        <th className="py-2.5 px-3">Tool Name</th>
                        <th className="py-2.5 px-3 text-right">Execution Calls</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-line/50">
                      {aiUsage.toolBreakdown.map((t: any) => (
                        <tr key={t.toolName}>
                          <td className="py-2.5 px-3 font-semibold text-ink">{t.toolName}</td>
                          <td className="py-2.5 px-3 text-right font-bold text-accent">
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
          <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-4">
            <div className="flex items-center justify-between border-b border-line/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-ink">Subscription & Plan Entitlement</h2>
                <p className="text-xs text-ink-muted">Active tier parameters and core feature access</p>
              </div>
              {apiDetail?.plan_access?.requested_plan && (
                <span className="inline-flex items-center gap-1 px-3 py-1 rounded-xl text-xs font-semibold bg-warning-soft text-warning border border-warning/30">
                  <span>Pending Requested Plan:</span>
                  <strong>{apiDetail.plan_access.requested_plan}</strong>
                </span>
              )}
            </div>

            <div className="grid grid-cols-2 sm:grid-cols-5 gap-4 text-xs">
              <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
                <span className="text-ink-muted font-medium block">Current Plan</span>
                <span className="text-lg font-bold text-ink mt-1 block">
                  {activeSub?.plan_name || 'No active plan'}
                </span>
              </div>

              <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
                <span className="text-ink-muted font-medium block">Access Status</span>
                <span className="text-lg font-bold text-ink mt-1 block capitalize">
                  {activeSub?.status || '—'}
                </span>
              </div>

              <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
                <span className="text-ink-muted font-medium block">Billing Cycle</span>
                <span className="text-lg font-bold text-ink mt-1 block capitalize">
                  {activeSub?.billing_cycle || '—'}
                </span>
              </div>

              <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
                <span className="text-ink-muted font-medium block">Subscription Amount</span>
                <span className="text-lg font-bold text-ink mt-1 block">
                  {activeSub?.amount !== undefined
                    ? activeSub.amount === 0
                      ? 'Free (Rs. 0)'
                      : `${activeSub.currency || 'PKR'} ${Number(activeSub.amount).toLocaleString()}`
                    : '—'}
                </span>
              </div>

              <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
                <span className="text-ink-muted font-medium block">Trial / Period Ends</span>
                <span className="text-lg font-bold text-accent-strong mt-1 block">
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

          {business?.id && <BillingModePanel businessId={business.id} />}

          {/* Monthly restaurants only (the card asks the controls API and renders nothing for PAYG and legacy restaurants). */}
          {apiDetail && business?.id && (
            <BusinessSubscriptionCard businessId={business.id} subscription={apiDetail.plan_access?.monthly_subscription ?? null} />
          )}

          {/* Which WhatsApp assistant answers this restaurant (the 'ai_kernel' switch) */}
          {apiDetail?.agent_bot && business?.id && (
            <AgentBotCard
              info={apiDetail.agent_bot as AgentBotInfo}
              onChange={async (override) => {
                await updateFeatureOverride({
                  id: business.id,
                  featureKey: 'ai_kernel',
                  adminOverride: override,
                  reason: 'Assistant version chosen by the SuperAdmin',
                });
              }}
            />
          )}

          {/* Feature Access & Overrides */}
          <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-4">
            <div className="flex items-center justify-between border-b border-line/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-ink">Feature Access & Overrides</h2>
                <p className="text-xs text-ink-muted">
                  Effective Access = plan entitlement after explicit SuperAdmin override.
                </p>
              </div>
            </div>

            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead>
                  <tr className="border-b border-line text-xs font-bold text-ink-muted">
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
                        if (!business?.id) return;
                        if (override === null) {
                          // Clearing an override needs no reason.
                          await updateFeatureOverride({ id: business.id, featureKey: fa.featureKey, adminOverride: null });
                          return;
                        }
                        // Setting one does: ask for it first.
                        setOverrideError(null);
                        setPendingOverride({ featureKey: fa.featureKey, featureName: fa.featureName, override });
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
          <PlanReasonDialog
            open={!!pendingOverride}
            testId="override-reason-dialog"
            title={`${pendingOverride?.override ? 'Force ON' : 'Force OFF'}: ${pendingOverride?.featureName ?? ''}`}
            description="This overrides the restaurant's plan for this feature. The reason is recorded in the audit trail."
            confirmLabel="Save override"
            minLength={OVERRIDE_REASON_MIN}
            maxLength={OVERRIDE_REASON_MAX}
            pending={overrideSaving}
            error={overrideError}
            onCancel={() => { setPendingOverride(null); setOverrideError(null); }}
            onConfirm={async (reason) => {
              if (!pendingOverride || !business?.id) return;
              setOverrideSaving(true);
              setOverrideError(null);
              try {
                await updateFeatureOverride({ id: business.id, featureKey: pendingOverride.featureKey, adminOverride: pendingOverride.override, reason });
                setPendingOverride(null);
              } catch (e) {
                setOverrideError(overrideErrorInfo(e));
              } finally {
                setOverrideSaving(false);
              }
            }}
          />
        </div>
      )}

      {/* TAB 6: ACTIVITY */}
      {activeTab === 'activity' && (
        <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-4">
          <div className="flex items-center justify-between border-b border-line/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-ink">Recent Business Activity</h2>
              <p className="text-xs text-ink-muted">Recent operational activity and event log for {business.name}</p>
            </div>
          </div>

          {activityLogsList.length === 0 ? (
            <p className="text-xs text-ink-muted py-6 text-center">
              No recent activity recorded for this business yet.
            </p>
          ) : (
            <div className="space-y-3">
              {activityLogsList.map((act: any) => (
                <div
                  key={act.id}
                  className="p-3.5 rounded-xl bg-counter/50 border border-line/60 flex items-start gap-3 text-xs"
                >
                  <div className="w-8 h-8 rounded-full bg-line text-ink flex items-center justify-center font-bold shrink-0 mt-0.5">
                    <Clock className="w-4 h-4" />
                  </div>
                  <div className="flex-1 min-w-0">
                    <div className="flex items-center justify-between">
                      <span className="font-bold text-ink">
                        {act.actorName} ({act.actorRole})
                      </span>
                      <span className="text-xs text-ink-muted font-mono">{act.timestamp}</span>
                    </div>
                    <p className="font-semibold text-accent mt-0.5">{act.action}</p>
                    <p className="text-ink-muted mt-1 leading-relaxed">{act.details}</p>
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {/* TAB 7: SETTINGS — READ ONLY FACTUAL CONFIGURATION */}
      {activeTab === 'settings' && (
        <div className="bg-paper rounded-2xl border border-line/80 p-5 space-y-6">
          <div className="border-b border-line/60 pb-3">
            <h2 className="text-base font-bold text-ink">Business Configuration</h2>
            <p className="text-xs text-ink-muted">Authoritative profile details and system parameters (read-only)</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-4 text-xs">
            <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
              <span className="text-ink-muted font-medium block">Business Name</span>
              <span className="font-bold text-ink text-sm mt-1 block">{business.name}</span>
            </div>

            <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
              <span className="text-ink-muted font-medium block">Business Type</span>
              <span className="font-bold text-ink text-sm mt-1 block capitalize">{business.type}</span>
            </div>

            <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
              <span className="text-ink-muted font-medium block">Registered Phone</span>
              <span className="font-mono font-bold text-ink text-sm mt-1 block">{business.phone}</span>
            </div>

            <div className="bg-counter/50 p-4 rounded-xl border border-line/60 sm:col-span-2">
              <span className="text-ink-muted font-medium block">Physical Address</span>
              <span className="font-medium text-ink mt-1 block">{business.address}</span>
            </div>

            <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
              <span className="text-ink-muted font-medium block">Timezone</span>
              <span className="font-medium text-ink mt-1 block">{business.timezone}</span>
            </div>

            <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
              <span className="text-ink-muted font-medium block">Operational Currency</span>
              <span className="font-bold text-ink mt-1 block">{business.currency}</span>
            </div>

            <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
              <span className="text-ink-muted font-medium block">Business ID</span>
              <span className="font-mono font-semibold text-ink mt-1 block">{business.id}</span>
            </div>

            <div className="bg-counter/50 p-4 rounded-xl border border-line/60">
              <span className="text-ink-muted font-medium block">Registered Date</span>
              <span className="font-medium text-ink mt-1 block">{business.joinedAt}</span>
            </div>
          </div>
        </div>
      )}

      {/* Modals */}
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
