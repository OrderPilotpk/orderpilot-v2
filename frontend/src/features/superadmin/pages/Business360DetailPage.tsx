import { useState, useEffect, useMemo } from 'react';
import { useParams, useSearchParams, useNavigate } from 'react-router-dom';
import {
  Building2,
  Activity,
  Users,
  Sliders,
  MessageSquare,
  Cpu,
  CreditCard,
  Settings,
  Receipt,
  UserCheck,
  Bot,
  AlertCircle,
  RefreshCw,
  Plus,
  CheckCircle2,
  XCircle,
  Clock,
  Sparkles,
  Search,
  BookOpen,
  Loader2,
  QrCode,
} from 'lucide-react';
import { BusinessDetailHeader } from '../components/BusinessDetailHeader';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { FeatureAccessRow } from '../components/FeatureAccessRow';
import { SuspendBusinessModal } from '../modals/SuspendBusinessModal';
import { UserDetailModal } from '../modals/UserDetailModal';
import { WhatsAppErrorDetailsModal } from '../modals/WhatsAppErrorDetailsModal';
import { DeleteBusinessModal } from '../modals/DeleteBusinessModal';
import {
  Business,
  User,
  WhatsAppErrorItem,
  FeatureOverrideItem,
  BusinessType,
} from '../mock/mockAdminData';
import { useSuperAdminBusinessDetail, useSuperAdminMutations } from '../../../hooks/useSuperAdmin';
import { BusinessUsageApiPanel } from '../ai/business/BusinessUsageApiPanel';
import { BusinessCommercialBillingPanel } from '../components/BusinessCommercialBillingPanel';

export function Business360DetailPage() {
  const { businessId } = useParams();
  const [searchParams, setSearchParams] = useSearchParams();
  const navigate = useNavigate();

  // Selected tab (default 'overview')
  const initialTab = searchParams.get('tab') || 'overview';
  const [activeTab, setActiveTab] = useState(initialTab);
  const [aiSubTab, setAiSubTab] = useState<'overview' | 'knowledge' | 'configuration'>(() => {
    const requested = searchParams.get('ai');
    return requested === 'knowledge' || requested === 'configuration' ? requested : 'overview';
  });

  // Real API Queries & Mutations
  const { data: apiDetail, isLoading, isError } = useSuperAdminBusinessDetail(businessId);
  const {
    toggleStatus,
    approveBusiness,
    sendPasswordReset,
    toggleAi,
    impersonate,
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

  // WhatsApp Action Feedback & QR State
  const [qrModalCode, setQrModalCode] = useState<string | null>(null);
  const [waActionSuccess, setWaActionSuccess] = useState<string | null>(null);
  const [waActionError, setWaActionError] = useState<string | null>(null);

  // Sync tab with URL
  useEffect(() => {
    const tabFromUrl = searchParams.get('tab');
    if (tabFromUrl && tabFromUrl !== activeTab) {
      setActiveTab(tabFromUrl);
    }
  }, [searchParams]);

  const handleTabChange = (tabKey: string) => {
    setActiveTab(tabKey);
    setSearchParams({ tab: tabKey });
  };

  // Derive target business directly from real API response
  const business: Business | null = useMemo(() => {
    if (!apiDetail) return null;
    return {
      id: apiDetail.id,
      name: apiDetail.name,
      type: (apiDetail.type || 'restaurant') as BusinessType,
      ownerName: apiDetail.ownerName || 'N/A',
      email: apiDetail.email || 'N/A',
      phone: apiDetail.phone || 'N/A',
      status: (apiDetail.status || 'active') as any,
      isActive: Boolean(apiDetail.is_active),
      plan: (apiDetail.plan || 'Unassigned') as any,
      whatsappStatus: (apiDetail.whatsappStatus || 'disconnected') as any,
      whatsappNumber: apiDetail.whatsappNumber || apiDetail.phone || 'N/A',
      aiEnabled: Boolean(apiDetail.aiEnabled),
      onboardingStatus: apiDetail.onboardingStatus || 'pending',
      joinedAt: apiDetail.joinedAt ? new Date(apiDetail.joinedAt).toLocaleDateString() : 'N/A',
      lastActiveAt: apiDetail.lastActiveAt ? new Date(apiDetail.lastActiveAt).toLocaleDateString() : 'N/A',
      address: apiDetail.address || 'N/A',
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
      operationalConfig: apiDetail.operationalConfig || {
        orderingEnabled: true,
        deliveryEnabled: true,
        pickupEnabled: true,
      },
    } as unknown as Business;
  }, [apiDetail]);

  // Derived state directly from real API detail
  const usersList: User[] = useMemo(() => {
    if (apiDetail?.users && Array.isArray(apiDetail.users)) {
      return apiDetail.users.map((u: any) => ({
        id: u.id,
        businessId: apiDetail.id,
        name: u.name,
        email: u.email,
        phone: u.phone || apiDetail.phone || 'N/A',
        role: u.role || 'Owner',
        status: u.status || 'active',
        joinedAt: u.joinedAt || 'Not available',
        lastActiveAt: u.lastLoginAt || 'Not available',
        lastLoginAt: u.lastLoginAt || 'Not available',
        activityCount: u.activityCount ?? 0,
      }));
    }
    return [];
  }, [apiDetail]);

  const whatsappConn = useMemo(() => {
    if (apiDetail?.whatsapp) {
      const isConnected = apiDetail.whatsapp.status === 'connected';
      return {
        id: apiDetail.whatsapp.id || 'conn-1',
        businessId: apiDetail.id,
        businessName: apiDetail.name,
        number: isConnected ? (apiDetail.whatsapp.number || apiDetail.phone || 'Linked') : 'Not Connected',
        status: (apiDetail.whatsapp.status || 'disconnected') as any,
        connectionMethod: apiDetail.whatsapp.connectionMethod || 'Baileys Multi-Device',
        connectedSince: isConnected ? (apiDetail.whatsapp.connectedSince || 'N/A') : 'N/A',
        lastSyncAt: apiDetail.whatsapp.lastIncomingAt || 'Never',
        lastIncomingAt: apiDetail.whatsapp.lastIncomingAt || 'Never',
        lastOutgoingAt: 'Never',
        incomingCount: apiDetail.whatsapp.incomingCount || 0,
        outgoingCount: apiDetail.whatsapp.outgoingCount || 0,
        aiRepliesCount: apiDetail.whatsapp.aiRepliesCount || 0,
        humanRepliesCount: apiDetail.whatsapp.humanRepliesCount || 0,
        qrCode: apiDetail.whatsapp.qr_code || null,
        failedCount: 0,
        recentErrors: apiDetail.whatsapp.recentErrors || [],
      };
    }
    return {
      id: 'conn-none',
      businessId: business?.id || '',
      businessName: business?.name || '',
      number: 'Not Connected',
      status: 'disconnected' as const,
      connectionMethod: 'Baileys Multi-Device',
      connectedSince: 'N/A',
      lastSyncAt: 'Never',
      lastIncomingAt: 'Never',
      lastOutgoingAt: 'Never',
      incomingCount: 0,
      outgoingCount: 0,
      aiRepliesCount: 0,
      humanRepliesCount: 0,
      failedCount: 0,
      recentErrors: [],
    };
  }, [apiDetail, business]);

  const aiUsage = useMemo(() => {
    if (apiDetail?.ai) {
      return {
        id: 'ai-' + apiDetail.id,
        businessId: apiDetail.id,
        businessName: apiDetail.name,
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
        lastUsedAt: apiDetail.ai.lastUsedAt || 'Never',
      };
    }
    return {
      id: 'ai-none',
      businessId: business?.id || '',
      businessName: business?.name || '',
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
      lastUsedAt: 'Never',
    };
  }, [apiDetail, business]);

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

  // Feature Access Overrides computed from real API data
  const featureAccessState: FeatureOverrideItem[] = useMemo(() => {
    if (apiDetail?.feature_access && Array.isArray(apiDetail.feature_access)) {
      return apiDetail.feature_access.map((fa: any) => ({
        featureKey: fa.featureKey,
        featureName: fa.featureName,
        description: fa.description || '',
        planAccess: Boolean(fa.planAccess),
        adminOverride: fa.adminOverride !== null && fa.adminOverride !== undefined ? Boolean(fa.adminOverride) : null,
        finalAccess: Boolean(fa.finalAccess),
        overrideReason: fa.overrideReason || '',
      }));
    }
    return [
      { featureKey: 'baileys_gateway', featureName: 'Baileys Web Gateway (QR Scan)', description: 'Direct QR scan pairing via Baileys socket for personal or business numbers without Meta Developer setup.', planAccess: true, adminOverride: null, finalAccess: true, overrideReason: '' },
      { featureKey: 'meta_cloud_api', featureName: 'WhatsApp Cloud API (Meta Coexistence)', description: 'Official Meta Cloud API integration allowing phone WhatsApp coexistence and verified WABA templates.', planAccess: true, adminOverride: null, finalAccess: true, overrideReason: '' },
      { featureKey: 'ai_bot', featureName: 'AI Customer Service Bot', description: 'Autonomous Gemini AI assistant handling customer conversations, inquiries, and FAQs on WhatsApp.', planAccess: true, adminOverride: null, finalAccess: true, overrideReason: '' },
      { featureKey: 'catalog_sync', featureName: 'Product & Catalog Sync', description: 'Exposes live menu items, categories, variants, and pricing to AI search and customer browsing in chat.', planAccess: true, adminOverride: null, finalAccess: true, overrideReason: '' },
      { featureKey: 'order_placement', featureName: 'Automated Order Placement', description: 'Allows AI and table-ordering to create, calculate totals, and record live orders into the kitchen dashboard.', planAccess: true, adminOverride: null, finalAccess: true, overrideReason: '' },
      { featureKey: 'voice_ordering', featureName: 'Voice Order Processing', description: 'Speech-to-text multimodal AI transcription for Urdu/English customer voice notes sent in WhatsApp.', planAccess: false, adminOverride: null, finalAccess: false, overrideReason: '' },
      { featureKey: 'analytics', featureName: 'Advanced Business Analytics', description: 'In-depth reporting on revenue, order conversion rates, peak rush hours, and customer trends.', planAccess: true, adminOverride: null, finalAccess: true, overrideReason: '' },
      { featureKey: 'broadcast', featureName: 'WhatsApp Broadcast Campaigns', description: 'Bulk promotional messaging and deals distribution to opted-in customer contact lists.', planAccess: false, adminOverride: null, finalAccess: false, overrideReason: '' },
    ];
  }, [apiDetail]);

  // Modals state
  const [isSuspendModalOpen, setIsSuspendModalOpen] = useState(false);
  const [selectedUserDetail, setSelectedUserDetail] = useState<User | null>(null);
  const [selectedWaError, setSelectedWaError] = useState<WhatsAppErrorItem | null>(null);
  const [typeConfirmChange, setTypeConfirmChange] = useState<BusinessType | null>(null);
  const [deleteModalTarget, setDeleteModalTarget] = useState<'archive' | 'purge' | null>(null);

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

  // Tab definitions
  const tabs = [
    { key: 'overview', label: 'Overview', icon: Building2 },
    { key: 'activity', label: 'Activity', icon: Activity },
    { key: 'users', label: 'Users', icon: Users },
    { key: 'features', label: 'Feature Access', icon: Sliders },
    { key: 'whatsapp', label: 'WhatsApp', icon: MessageSquare },
    { key: 'ai_knowledge', label: 'AI & Knowledge', icon: Cpu },
    { key: 'commercial_billing', label: 'Commercial Billing', icon: Receipt },
    { key: 'subscription', label: 'Subscription', icon: CreditCard },
    { key: 'settings', label: 'Settings', icon: Settings },
  ];

  if (isLoading) {
    return (
      <div className="min-h-[450px] bg-white rounded-2xl border border-brand-border/80 p-12 flex flex-col items-center justify-center text-center space-y-4">
        <RefreshCw className="w-8 h-8 text-brand-primary animate-spin" />
        <div>
          <h3 className="text-base font-bold text-brand-navy">Loading Store Profile</h3>
          <p className="text-xs text-brand-muted mt-1">Retrieving real-time metrics and settings...</p>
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

  // Helper for Vertical-specific Performance Metrics Rendering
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
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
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
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Services Booked</span>
              <span className="text-lg font-bold text-brand-navy">{m.completedTransactions ?? 0}</span>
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

      case 'ecommerce':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Orders</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions ?? 0}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Pending</span>
              <span className="text-lg font-bold text-amber-800">{m.pendingTransactions ?? 0}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Delivered</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions ?? 0}</span>
            </div>
            <div className="bg-rose-50 p-3 rounded-xl border border-rose-200">
              <span className="text-[11px] font-semibold text-rose-700 uppercase block">Cancelled</span>
              <span className="text-lg font-bold text-rose-800">{m.cancelledTransactions ?? 0}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Revenue</span>
              <span className="text-lg font-bold text-brand-navy">Rs. {(m.revenue ?? 0).toLocaleString()}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Customers</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount ?? 0}</span>
            </div>
          </div>
        );

      case 'agency':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Inquiries</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions ?? 0}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Open Leads</span>
              <span className="text-lg font-bold text-amber-800">{m.pendingTransactions ?? 0}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Closed Deals</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions ?? 0}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Clients</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount ?? 0}</span>
            </div>
          </div>
        );

      default:
        return (
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Requests</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Open</span>
              <span className="text-lg font-bold text-amber-800">{m.pendingTransactions}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Completed</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Customers</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount}</span>
            </div>
          </div>
        );
    }
  };

  return (
    <div className="space-y-6">
      {/* 360 Header Banner */}
      <BusinessDetailHeader
        business={business}
        onSuspendClick={() => setIsSuspendModalOpen(true)}
        onApproveClick={async () => {
          if (business?.id) {
            try {
              await approveBusiness({ id: business.id, trial_days: 3 });
              alert(`Business '${business.name}' approved! 3-day free trial activated.`);
            } catch (err: any) {
              alert(err?.message || 'Failed to approve business');
            }
          }
        }}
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
                {apiDetail.trial_ends_at ? new Date(apiDetail.trial_ends_at).toLocaleDateString() : 'recently'}
              </span>
              . Workspace login is currently blocked.
            </p>
          </div>
        </div>
      )}

      {/* Navigation Tabs Bar */}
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
          {/* Business Health Row */}
          <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Business Status</span>
              <div className="mt-1">
                <StatusBadge status={business.status} />
              </div>
            </div>

            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Current Plan</span>
              <span className="text-sm font-bold text-purple-700 mt-1 block">{business.plan} Plan</span>
            </div>

            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">WhatsApp</span>
              <div className="mt-1">
                <StatusBadge status={business.whatsappStatus} />
              </div>
            </div>

            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">AI Engine</span>
              <span
                className={`inline-flex px-2 py-0.5 rounded text-xs font-semibold mt-1 border ${
                  business.aiEnabled
                    ? 'bg-brand-primary-light text-brand-primary-hover border-brand-primary/30'
                    : 'bg-slate-100 text-slate-500 border-slate-200'
                }`}
              >
                {business.aiEnabled ? 'Enabled' : 'Disabled'}
              </span>
            </div>

            <div className="bg-white p-4 rounded-xl border border-brand-border/80 shadow-xs">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Last Activity</span>
              <span className="text-sm font-bold text-brand-navy mt-1 block">{business.lastActiveAt}</span>
            </div>
          </div>

          {/* Dynamic Business Performance */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-3">
            <div className="flex items-center justify-between border-b border-brand-border/60 pb-2.5">
              <h2 className="text-sm font-bold text-brand-navy uppercase tracking-wider">
                Dynamic Performance &bull; {business.type.toUpperCase()}
              </h2>
              <span className="text-xs text-brand-muted">Vertical specific key metrics</span>
            </div>
            {renderVerticalPerformanceMetrics()}
          </div>

          {/* Grid: Recent Operations & Summaries */}
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
            {/* Recent Operations */}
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
                    <p className="text-[11px] text-slate-400">Live orders and customer transactions for this business will appear here.</p>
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

            {/* Summaries Sidebar Column */}
            <div className="space-y-4">
              {/* WhatsApp Summary */}
              <div className="bg-white rounded-2xl border border-brand-border/80 p-4 shadow-xs space-y-3 text-xs">
                <div className="flex items-center justify-between border-b border-brand-border/60 pb-2">
                  <span className="font-bold text-brand-navy flex items-center gap-1.5">
                    <MessageSquare className="w-4 h-4 text-emerald-600" /> WhatsApp Summary
                  </span>
                  <StatusBadge status={whatsappConn.status} />
                </div>
                <div className="space-y-1.5 text-brand-slate">
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Number:</span>
                    <span className="font-mono font-semibold">{whatsappConn.number}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Last Message:</span>
                    <span className="font-semibold">{whatsappConn.lastIncomingAt}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Messages This Month:</span>
                    <span className="font-bold">{whatsappConn.incomingCount + whatsappConn.outgoingCount}</span>
                  </div>
                  <div className="flex justify-between pt-1 border-t border-brand-border/40">
                    <span className="text-brand-muted">AI Handled:</span>
                    <span className="font-bold text-emerald-600">{whatsappConn.aiRepliesCount}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-brand-muted">Human Staff Handled:</span>
                    <span className="font-bold text-blue-600">{whatsappConn.humanRepliesCount}</span>
                  </div>
                </div>
              </div>

              {/* AI Summary */}
              <div className="bg-white rounded-2xl border border-brand-border/80 p-4 shadow-xs space-y-3 text-xs">
                <div className="flex items-center justify-between border-b border-brand-border/60 pb-2">
                  <span className="font-bold text-brand-navy flex items-center gap-1.5">
                    <Cpu className="w-4 h-4 text-purple-600" /> AI Bot Summary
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
                    <span className="text-brand-muted">Failed AI Responses:</span>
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

      {/* TAB 2: ACTIVITY */}
      {activeTab === 'activity' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Business Activity Audit Trail</h2>
            <span className="text-xs text-brand-muted">Filtered logs for {business.name}</span>
          </div>

          {activityLogsList.length === 0 ? (
            <p className="text-xs text-brand-muted py-6 text-center">No recent activity logs recorded for this business yet.</p>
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

      {/* TAB 3: USERS */}
      {activeTab === 'users' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-brand-navy">Business Users & Staff</h2>
              <p className="text-xs text-brand-muted">Staff members assigned to {business.name}</p>
            </div>
          </div>

          {usersList.length === 0 ? (
            <p className="text-xs text-brand-muted py-6 text-center">No users or staff members assigned to this store yet.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead>
                  <tr className="border-b border-brand-border text-[11px] font-bold uppercase text-brand-muted">
                    <th className="py-2.5 px-3">User</th>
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
                    <td className="py-3 px-3">
                      {u.role === 'Owner' ? (
                        <span className="font-bold px-2 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-200">
                          Owner
                        </span>
                      ) : (
                        <span className="font-medium text-brand-slate">{u.role}</span>
                      )}
                    </td>
                    <td className="py-3 px-3">
                      <StatusBadge status={u.status} />
                    </td>
                    <td className="py-3 px-3 text-brand-muted">{u.lastLoginAt}</td>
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

      {/* TAB 4: FEATURE ACCESS MATRIX */}
      {activeTab === 'features' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-brand-navy">Feature Access & Admin Overrides</h2>
              <p className="text-xs text-brand-muted">
                Formula: Plan Access + Admin Override = Final Access
              </p>
            </div>
          </div>

          <div className="overflow-x-auto">
            <table className="w-full text-left text-xs">
              <thead>
                <tr className="border-b border-brand-border text-[11px] font-bold uppercase text-brand-muted">
                  <th className="py-3 px-4">Feature</th>
                  <th className="py-3 px-4">Plan Access ({business.plan})</th>
                  <th className="py-3 px-4">Admin Override</th>
                  <th className="py-3 px-4">Final Access</th>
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
                          reason: reason,
                        });
                      }
                    }}
                  />
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* TAB 5: WHATSAPP */}
      {activeTab === 'whatsapp' && (
        <div className="space-y-6">
          {/* Connection Details Board */}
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
            {(qrModalCode || (whatsappConn.status === 'qr_ready' && whatsappConn.qrCode)) && (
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
                    src={qrModalCode || whatsappConn.qrCode}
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
                <span className="font-mono font-bold text-brand-navy text-sm mt-1 block">{whatsappConn.number}</span>
              </div>
              <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted block font-medium">Connection Method</span>
                <span className="font-semibold text-brand-navy mt-1 block">{whatsappConn.connectionMethod}</span>
              </div>
              <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted block font-medium">Connected Since</span>
                <span className="font-semibold text-brand-navy mt-1 block">{whatsappConn.connectedSince}</span>
              </div>
            </div>
          </div>

          {/* WhatsApp Errors List */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
            <h2 className="text-base font-bold text-brand-navy">Recent Diagnostic Problems</h2>
            {whatsappConn.recentErrors.length === 0 ? (
              <p className="text-xs text-brand-muted py-4 text-center">No active WhatsApp errors reported.</p>
            ) : (
              <div className="space-y-2.5">
                {whatsappConn.recentErrors.map((err: WhatsAppErrorItem) => (
                  <div
                    key={err.id}
                    className="p-3.5 rounded-xl bg-rose-50/70 border border-rose-200 flex items-center justify-between text-xs"
                  >
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="font-mono font-bold uppercase text-rose-700">{err.type}</span>
                        <span className="text-[10px] text-brand-muted">{err.timestamp}</span>
                      </div>
                      <p className="font-semibold text-brand-navy mt-1">{err.message}</p>
                    </div>
                    <button
                      onClick={() => setSelectedWaError(err)}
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

      {/* TAB 6: AI & KNOWLEDGE */}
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
                onClick={() => setAiSubTab(key)}
                className={`whitespace-nowrap rounded-lg px-3 py-2 text-xs font-semibold transition-colors ${aiSubTab === key ? 'bg-brand-primary text-white' : 'text-brand-muted hover:bg-brand-bg hover:text-brand-navy'}`}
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
                <div className="flex items-center justify-between border-b border-brand-border/60 pb-3"><div><h2 className="text-base font-bold text-brand-navy">Knowledge Sources</h2><p className="text-xs text-brand-muted">Sources, generation state, active chunks, and indexing failures.</p></div><span className="text-xs text-brand-muted">{aiUsage.knowledgeSources.length} sources</span></div>
                <div className="mt-4 space-y-2">
                  {aiUsage.knowledgeSources.length === 0 ? <p className="text-sm text-brand-muted">No knowledge sources configured.</p> : aiUsage.knowledgeSources.map((source: any) => <div key={source.id} className="flex items-center justify-between rounded-xl border border-brand-border/60 bg-brand-bg/40 p-3 text-xs"><div className="flex items-center gap-2.5"><BookOpen className="h-4 w-4 text-brand-primary" /><div><div className="font-bold text-brand-navy">{source.name}</div><div className="text-[11px] text-brand-muted">{source.type} · {source.itemCount} active chunks{source.generationId ? ` · generation ${String(source.generationId).slice(0, 8)}` : ''}</div></div></div><div className="flex items-center gap-2"><StatusBadge status={source.status} />{source.lastError && <span className="max-w-xs truncate text-rose-600" title={source.lastError}>{source.lastError}</span>}</div></div>)}
                </div>
              </div>
            </div>
          ) : (
          <div className="space-y-6">
          {/* AI Status & Controls */}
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
                <span className="text-lg font-bold text-brand-navy">{aiUsage.avgResponseTimeMs == null ? 'Not available' : `${aiUsage.avgResponseTimeMs} ms`}</span>
              </div>
              <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted block">Tokens Consumed</span>
                <span className="text-lg font-bold text-brand-navy">{aiUsage.tokensUsed == null ? 'Not available' : aiUsage.tokensUsed.toLocaleString()}</span>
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
                      <td className="py-2.5 px-3 text-right font-bold text-brand-primary">{t.callsCount.toLocaleString()}</td>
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

      {/* TAB 7: SUBSCRIPTION */}
      {activeTab === 'commercial_billing' && <BusinessCommercialBillingPanel businessId={business.id} />}

      {/* TAB 8: SUBSCRIPTION */}
      {activeTab === 'subscription' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-brand-navy">Current Subscription Plan</h2>
              <p className="text-xs text-brand-muted">Active tier & billing management</p>
            </div>
            <span className="inline-flex items-center rounded-xl border border-slate-200 bg-slate-50 px-4 py-2 text-xs font-semibold text-slate-500">
              Plan controls disabled
            </span>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs">
            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Current Tier</span>
              <span className="text-lg font-bold text-purple-700 mt-1 block">
                {apiDetail?.subscription?.plan || (business.plan.includes('Trial') || business.plan.includes('Plan') ? business.plan : `${business.plan} Plan`)}
              </span>
            </div>
            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Billing Cost</span>
              <span className="text-lg font-bold text-brand-navy mt-1 block">
                {apiDetail?.subscription?.amount !== undefined 
                  ? (apiDetail.subscription.amount === 0 ? 'Free (Rs. 0)' : `Rs. ${Number(apiDetail.subscription.amount).toLocaleString()} / mo`)
                  : 'Rs. 0'}
              </span>
            </div>
            <div className="bg-brand-bg/50 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted font-medium block">Trial / Renewal Status</span>
              <span className="text-lg font-bold text-emerald-700 mt-1 block">
                {apiDetail?.subscription?.renews_at || 'N/A'}
              </span>
            </div>
          </div>
        </div>
      )}

      {/* TAB 8: SETTINGS */}
      {activeTab === 'settings' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-6">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Business Settings & Configuration</h2>
            <p className="text-xs text-brand-muted">Basic operational details</p>
          </div>

          <form onSubmit={(e) => { e.preventDefault(); alert('Business settings updated'); }} className="space-y-4 max-w-2xl text-xs">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label className="block font-semibold text-brand-navy mb-1">Business Name</label>
                <input
                  type="text"
                  defaultValue={business.name}
                  className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block font-semibold text-brand-navy mb-1">Business Type</label>
                <select
                  defaultValue={business.type}
                  onChange={(e) => setTypeConfirmChange(e.target.value as BusinessType)}
                  className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs capitalize"
                >
                  <option value="restaurant">Restaurant</option>
                  <option value="salon">Salon</option>
                  <option value="clinic">Clinic</option>
                  <option value="ecommerce">Ecommerce</option>
                  <option value="agency">Agency</option>
                  <option value="other">Other</option>
                </select>
              </div>

              <div>
                <label className="block font-semibold text-brand-navy mb-1">Owner Name</label>
                <input
                  type="text"
                  defaultValue={business.ownerName}
                  className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block font-semibold text-brand-navy mb-1">Email</label>
                <input
                  type="email"
                  defaultValue={business.email}
                  className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
                />
              </div>
            </div>

            <button
              type="submit"
              className="px-4 py-2 font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-xs"
            >
              Save Settings
            </button>
          </form>
        </div>
      )}

      {/* Modals */}
      <SuspendBusinessModal
        business={business}
        isOpen={isSuspendModalOpen}
        onClose={() => setIsSuspendModalOpen(false)}
        onConfirm={async (id, _status, reason, notes) => {
          await toggleStatus({ id, reason, notes });
          setIsSuspendModalOpen(false);
        }}
      />

      <UserDetailModal
        user={selectedUserDetail}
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
        business={business}
        mode={deleteModalTarget || 'archive'}
        isOpen={!!deleteModalTarget}
        onClose={() => setDeleteModalTarget(null)}
        onConfirm={handleDeleteConfirm}
        isLoading={isArchivingBusiness || isPurgingBusiness}
      />
    </div>
  );
}
