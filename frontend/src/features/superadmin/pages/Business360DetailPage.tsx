import { useState, useEffect } from 'react';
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
} from 'lucide-react';
import { BusinessDetailHeader } from '../components/BusinessDetailHeader';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { FeatureAccessRow } from '../components/FeatureAccessRow';
import { SuspendBusinessModal } from '../modals/SuspendBusinessModal';
import { ChangePlanModal } from '../modals/ChangePlanModal';
import { UserDetailModal } from '../modals/UserDetailModal';
import { WhatsAppErrorDetailsModal } from '../modals/WhatsAppErrorDetailsModal';
import {
  MOCK_BUSINESSES,
  MOCK_USERS,
  MOCK_WHATSAPP_CONNECTIONS,
  MOCK_AI_USAGES,
  MOCK_ACTIVITY_LOGS,
  MOCK_OPERATIONS_BY_BUSINESS,
  MOCK_PLAN_FEATURES,
  Business,
  User,
  WhatsAppErrorItem,
  FeatureOverrideItem,
  BusinessType,
} from '../mock/mockAdminData';
import { useSuperAdminBusinessDetail, useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

export function Business360DetailPage() {
  const { businessId } = useParams();
  const [searchParams, setSearchParams] = useSearchParams();
  const navigate = useNavigate();

  // Selected tab (default 'overview')
  const initialTab = searchParams.get('tab') || 'overview';
  const [activeTab, setActiveTab] = useState(initialTab);

  // Real API Queries & Mutations
  const { data: apiDetail } = useSuperAdminBusinessDetail(businessId);
  const { toggleStatus, toggleAi, impersonate } = useSuperAdminMutations();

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

  // Find target business
  const fallbackBusinessData = MOCK_BUSINESSES.find((b) => b.id === businessId) || MOCK_BUSINESSES[0];
  const [business, setBusiness] = useState<Business>(fallbackBusinessData);

  // Sync API detail to business state
  useEffect(() => {
    if (apiDetail) {
      setBusiness({
        id: apiDetail.id,
        name: apiDetail.name,
        type: (apiDetail.type || 'restaurant') as BusinessType,
        ownerName: apiDetail.ownerName || 'N/A',
        email: apiDetail.email || 'N/A',
        phone: apiDetail.phone || 'N/A',
        status: apiDetail.status || 'active',
        plan: apiDetail.plan || 'Pro',
        whatsappStatus: apiDetail.whatsappStatus || 'connected',
        whatsappNumber: apiDetail.whatsappNumber || apiDetail.phone || 'N/A',
        aiEnabled: Boolean(apiDetail.aiEnabled),
        onboardingStatus: 'complete',
        joinedAt: apiDetail.joinedAt ? new Date(apiDetail.joinedAt).toLocaleDateString() : 'Recent',
        lastActiveAt: 'Active now',
        address: apiDetail.address || 'Pakistan',
        timezone: apiDetail.timezone || 'Asia/Karachi',
        currency: apiDetail.currency || 'PKR',
        metrics: apiDetail.metrics || fallbackBusinessData.metrics,
        operationalConfig: apiDetail.operationalConfig || fallbackBusinessData.operationalConfig,
      });

      if (apiDetail.users && apiDetail.users.length > 0) {
        setUsersList(apiDetail.users.map((u: any) => ({
          id: u.id,
          businessId: apiDetail.id,
          name: u.name,
          email: u.email,
          phone: apiDetail.phone || 'N/A',
          role: u.role || 'Owner',
          status: 'active',
          joinedAt: u.joinedAt ? new Date(u.joinedAt).toLocaleDateString() : 'Recent',
          lastActiveAt: 'Active now',
        })));
      }
    }
  }, [apiDetail]);

  // Local state for interactive updates
  const [usersList, setUsersList] = useState<User[]>(
    MOCK_USERS.filter((u) => u.businessId === business.id || u.role === 'Owner')
  );

  const whatsappConn =
    MOCK_WHATSAPP_CONNECTIONS.find((w) => w.businessId === business.id) ||
    MOCK_WHATSAPP_CONNECTIONS[0];

  const aiUsage =
    MOCK_AI_USAGES.find((a) => a.businessId === business.id) ||
    MOCK_AI_USAGES[0];

  const operationsList = MOCK_OPERATIONS_BY_BUSINESS[business.id] || MOCK_OPERATIONS_BY_BUSINESS['biz-101'];

  // Feature Access Overrides local state
  const [featureAccessState, setFeatureAccessState] = useState<FeatureOverrideItem[]>(
    MOCK_PLAN_FEATURES.map((pf) => {
      const planVal = business.plan === 'Starter' ? pf.starter : business.plan === 'Pro' ? pf.pro : pf.business;
      const planBool = typeof planVal === 'string' ? planVal !== 'Not Included' && planVal !== 'false' : Boolean(planVal);
      return {
        featureKey: pf.featureKey,
        featureName: pf.featureName,
        planAccess: planBool,
        adminOverride: pf.featureKey === 'voice_ordering' && business.id === 'biz-105',
        finalAccess: planBool || (pf.featureKey === 'voice_ordering' && business.id === 'biz-105'),
        overrideReason: pf.featureKey === 'voice_ordering' && business.id === 'biz-105' ? 'Trial access for client' : '',
      };
    })
  );

  // Modals state
  const [isSuspendModalOpen, setIsSuspendModalOpen] = useState(false);
  const [isPlanModalOpen, setIsPlanModalOpen] = useState(false);
  const [selectedUserDetail, setSelectedUserDetail] = useState<User | null>(null);
  const [selectedWaError, setSelectedWaError] = useState<WhatsAppErrorItem | null>(null);
  const [typeConfirmChange, setTypeConfirmChange] = useState<BusinessType | null>(null);

  // Tab definitions
  const tabs = [
    { key: 'overview', label: 'Overview', icon: Building2 },
    { key: 'activity', label: 'Activity', icon: Activity },
    { key: 'users', label: 'Users', icon: Users },
    { key: 'features', label: 'Feature Access', icon: Sliders },
    { key: 'whatsapp', label: 'WhatsApp', icon: MessageSquare },
    { key: 'ai_knowledge', label: 'AI & Knowledge', icon: Cpu },
    { key: 'subscription', label: 'Subscription', icon: CreditCard },
    { key: 'settings', label: 'Settings', icon: Settings },
  ];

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
              <span className="text-lg font-bold text-brand-navy">Rs. {m.avgOrderValue || 650}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Customers</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount}</span>
            </div>
          </div>
        );

      case 'salon':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Bookings</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Completed</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Upcoming</span>
              <span className="text-lg font-bold text-amber-800">{m.upcomingAppointments || 18}</span>
            </div>
            <div className="bg-rose-50 p-3 rounded-xl border border-rose-200">
              <span className="text-[11px] font-semibold text-rose-700 uppercase block">Cancelled</span>
              <span className="text-lg font-bold text-rose-800">{m.cancelledTransactions}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Services Booked</span>
              <span className="text-lg font-bold text-brand-navy">{m.servicesBooked || 420}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Customers</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount}</span>
            </div>
          </div>
        );

      case 'clinic':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Appointments</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Completed</span>
              <span className="text-lg font-bold text-emerald-800">{m.completedTransactions}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Upcoming</span>
              <span className="text-lg font-bold text-amber-800">{m.upcomingAppointments || 24}</span>
            </div>
            <div className="bg-rose-50 p-3 rounded-xl border border-rose-200">
              <span className="text-[11px] font-semibold text-rose-700 uppercase block">Cancelled</span>
              <span className="text-lg font-bold text-rose-800">{m.cancelledTransactions}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Patients</span>
              <span className="text-lg font-bold text-brand-navy">{m.patientsCount || m.customersCount}</span>
            </div>
          </div>
        );

      case 'ecommerce':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Orders</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Pending</span>
              <span className="text-lg font-bold text-amber-800">{m.pendingTransactions}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Delivered</span>
              <span className="text-lg font-bold text-emerald-800">{m.deliveredOrders || 750}</span>
            </div>
            <div className="bg-rose-50 p-3 rounded-xl border border-rose-200">
              <span className="text-[11px] font-semibold text-rose-700 uppercase block">Cancelled</span>
              <span className="text-lg font-bold text-rose-800">{m.cancelledTransactions}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Revenue</span>
              <span className="text-lg font-bold text-brand-navy">Rs. {m.revenue.toLocaleString()}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Customers</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount}</span>
            </div>
          </div>
        );

      case 'agency':
        return (
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Total Inquiries</span>
              <span className="text-lg font-bold text-brand-navy">{m.totalTransactions}</span>
            </div>
            <div className="bg-amber-50 p-3 rounded-xl border border-amber-200">
              <span className="text-[11px] font-semibold text-amber-700 uppercase block">Open Leads</span>
              <span className="text-lg font-bold text-amber-800">{m.openLeads || 20}</span>
            </div>
            <div className="bg-emerald-50 p-3 rounded-xl border border-emerald-200">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase block">Closed Deals</span>
              <span className="text-lg font-bold text-emerald-800">{m.closedLeads || 40}</span>
            </div>
            <div className="bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60">
              <span className="text-[11px] font-semibold text-brand-muted uppercase block">Clients</span>
              <span className="text-lg font-bold text-brand-navy">{m.customersCount}</span>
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
        onChangePlanClick={() => setIsPlanModalOpen(true)}
      />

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
                {operationsList.slice(0, 5).map((op) => (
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
                ))}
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

          <div className="space-y-3">
            {MOCK_ACTIVITY_LOGS.map((act) => (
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
                    featureName={fa.featureName}
                    planAccess={fa.planAccess}
                    adminOverride={fa.adminOverride}
                    finalAccess={fa.finalAccess}
                    overrideReason={fa.overrideReason}
                    onToggleOverride={(enabled) => {
                      setFeatureAccessState((prev) =>
                        prev.map((item) =>
                          item.featureKey === fa.featureKey
                            ? { ...item, adminOverride: enabled, finalAccess: item.planAccess || enabled }
                            : item
                        )
                      );
                    }}
                    onReasonChange={(reason) => {
                      setFeatureAccessState((prev) =>
                        prev.map((item) =>
                          item.featureKey === fa.featureKey ? { ...item, overrideReason: reason } : item
                        )
                      );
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
                  onClick={() => alert('Reconnect triggered for ' + whatsappConn.number)}
                  className="px-3 py-1.5 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl border border-brand-border"
                >
                  Reconnect
                </button>
                <button
                  onClick={() => alert('Disconnection payload emitted')}
                  className="px-3 py-1.5 text-xs font-semibold text-rose-600 bg-rose-50 hover:bg-rose-100 rounded-xl border border-rose-200"
                >
                  Disconnect
                </button>
                <button
                  onClick={() => alert('Fresh QR generated')}
                  className="px-3 py-1.5 text-xs font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-xs"
                >
                  Generate New QR
                </button>
              </div>
            </div>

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
                {whatsappConn.recentErrors.map((err) => (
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
          {/* AI Status & Controls */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
            <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
              <div>
                <h2 className="text-base font-bold text-brand-navy">AI Engine Status</h2>
                <p className="text-xs text-brand-muted">Model: {aiUsage.model}</p>
              </div>
              <button
                onClick={() =>
                  setBusiness((prev) => ({ ...prev, aiEnabled: !prev.aiEnabled }))
                }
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
                <span className="text-lg font-bold text-brand-navy">{aiUsage.avgResponseTimeMs} ms</span>
              </div>
              <div className="bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
                <span className="text-brand-muted block">Tokens Consumed</span>
                <span className="text-lg font-bold text-brand-navy">{aiUsage.tokensUsed.toLocaleString()}</span>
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
                  {aiUsage.toolBreakdown.map((t) => (
                    <tr key={t.toolName}>
                      <td className="py-2.5 px-3 font-semibold text-brand-navy">{t.toolName}</td>
                      <td className="py-2.5 px-3 text-right font-bold text-brand-primary">{t.callsCount.toLocaleString()}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>

          {/* Knowledge Base Sources */}
          <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-3">
            <div className="flex items-center justify-between border-b border-brand-border/60 pb-2.5">
              <h2 className="text-base font-bold text-brand-navy">Indexed Knowledge Sources</h2>
              <span className="text-xs text-brand-muted">{aiUsage.knowledgeSources.length} Sources</span>
            </div>
            <div className="space-y-2">
              {aiUsage.knowledgeSources.map((ks) => (
                <div
                  key={ks.id}
                  className="p-3 rounded-xl bg-brand-bg/50 border border-brand-border/60 flex items-center justify-between text-xs"
                >
                  <div className="flex items-center gap-2.5">
                    <BookOpen className="w-4 h-4 text-brand-primary" />
                    <div>
                      <div className="font-bold text-brand-navy">{ks.name}</div>
                      <span className="text-[11px] text-brand-muted">{ks.type} &bull; {ks.itemCount} items</span>
                    </div>
                  </div>
                  <div className="flex items-center gap-2">
                    <StatusBadge status={ks.status} />
                    <button
                      onClick={() => alert(`Re-indexing ${ks.name}`)}
                      className="px-2.5 py-1 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-lg border border-brand-border shadow-xs"
                    >
                      Re-index
                    </button>
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>
      )}

      {/* TAB 7: SUBSCRIPTION */}
      {activeTab === 'subscription' && (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-5">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-brand-navy">Subscription & Billing</h2>
              <p className="text-xs text-brand-muted">Active billing plan details</p>
            </div>
            <div className="flex items-center gap-2">
              <button
                onClick={() => setIsPlanModalOpen(true)}
                className="px-3.5 py-2 text-xs font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-xs"
              >
                Change Plan
              </button>
              <button
                onClick={() => alert('Subscription extended by 30 days')}
                className="px-3.5 py-2 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl border border-brand-border shadow-xs"
              >
                Extend Subscription
              </button>
            </div>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 text-xs">
            <div className="bg-brand-bg/60 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted block font-medium">Plan</span>
              <span className="text-base font-bold text-purple-700 mt-1 block">{business.plan} Plan</span>
            </div>
            <div className="bg-brand-bg/60 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted block font-medium">Monthly Price</span>
              <span className="text-base font-bold text-brand-navy mt-1 block">
                {business.plan === 'Starter' ? 'Rs. 3,000' : business.plan === 'Pro' ? 'Rs. 7,500' : 'Rs. 18,000'} / mo
              </span>
            </div>
            <div className="bg-brand-bg/60 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted block font-medium">Next Billing Date</span>
              <span className="text-base font-bold text-brand-navy mt-1 block">Oct 14, 2026</span>
            </div>
            <div className="bg-brand-bg/60 p-4 rounded-xl border border-brand-border/60">
              <span className="text-brand-muted block font-medium">Payment Status</span>
              <StatusBadge status="paid" className="mt-1" />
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
                  value={business.name}
                  onChange={(e) => setBusiness({ ...business, name: e.target.value })}
                  className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block font-semibold text-brand-navy mb-1">Business Type</label>
                <select
                  value={business.type}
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
                  value={business.ownerName}
                  onChange={(e) => setBusiness({ ...business, ownerName: e.target.value })}
                  className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block font-semibold text-brand-navy mb-1">Email</label>
                <input
                  type="email"
                  value={business.email}
                  onChange={(e) => setBusiness({ ...business, email: e.target.value })}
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
        onConfirm={(id, newStatus) => setBusiness((prev) => ({ ...prev, status: newStatus }))}
      />

      <ChangePlanModal
        business={business}
        isOpen={isPlanModalOpen}
        onClose={() => setIsPlanModalOpen(false)}
        onConfirm={(id, newPlan) => setBusiness((prev) => ({ ...prev, plan: newPlan }))}
      />

      <UserDetailModal
        user={selectedUserDetail}
        isOpen={!!selectedUserDetail}
        onClose={() => setSelectedUserDetail(null)}
      />

      <WhatsAppErrorDetailsModal
        error={selectedWaError}
        isOpen={!!selectedWaError}
        onClose={() => setSelectedWaError(null)}
      />
    </div>
  );
}
