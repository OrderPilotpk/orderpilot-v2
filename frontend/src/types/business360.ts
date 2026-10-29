export interface Business360User {
  id: string;
  businessId?: string;
  name: string;
  email: string;
  phone: string | null;
  role: string;
  status: 'active' | 'disabled';
  joinedAt: string | null;
  lastLoginAt: string | null;
}

export interface Business360WhatsApp {
  id?: string | null;
  status: string;
  number: string | null;
  connectionMethod: string | null;
  connectedSince: string | null;
  qr_code?: string | null;
  qrCode?: string | null;
  lastIncomingAt: string | null;
  incomingCount: number;
  outgoingCount: number;
  aiRepliesCount: number;
  humanRepliesCount: number;
  recentErrors?: Array<{
    id: string;
    type?: string;
    message: string;
    timestamp?: string;
    details?: string;
  }>;
}

export interface Business360AiSummary {
  enabled?: boolean;
  model: string | null;
  conversationsCount: number;
  messagesCount: number;
  toolCallsCount: number;
  failedCount: number;
  humanTakeoversCount: number;
  avgResponseTimeMs: number | null;
  tokensUsed: number | null;
  lastUsedAt: string | null;
  toolBreakdown: Array<{ toolName: string; callsCount: number }>;
  knowledgeSources: Array<{
    id: string;
    name: string;
    type: string;
    itemCount: number;
    status: string;
    generationId?: string | null;
    lastIndexedAt?: string | null;
    lastError?: string | null;
  }>;
}

export interface Business360ActiveSubscription {
  id: string;
  plan_id: string;
  plan_name: string;
  plan_version?: number;
  plan_version_id?: string;
  status: string;
  billing_cycle: string | null;
  amount: number;
  currency: string;
  starts_at: string | null;
  trial_ends_at: string | null;
  current_period_ends_at: string | null;
}

export interface Business360PlanAccess {
  active_subscription: Business360ActiveSubscription | null;
  requested_plan: string | null;
  business_trial_ends_at: string | null;
  trial_expired: boolean;
  requested_billing_model?: 'pay_per_order' | 'monthly_subscription';
  requested_plan_version_id?: string | null;
  requested_plan_name?: string | null;
  requested_plan_price_minor?: number | null;
  requested_plan_currency?: string | null;
  requested_plan_version?: number | null;
  is_requested_version_eligible?: boolean | null;
}

export interface Business360FeatureAccess {
  featureKey: string;
  featureName: string;
  description: string;
  planAccess: boolean | null;
  adminOverride: boolean | null;
  finalAccess: boolean;
  configuredEntitlement?: boolean | null;
  runtimeAccess?: { state: 'allowed' | 'blocked' | 'configuration_only' | 'not_available'; allowed: boolean | null; reason_code: string | null; reason_codes?: string[]; gate: string };
  overrideReason?: string;
}

export interface Business360Metrics {
  customersCount: number;
  newCustomersCount: number | null;
  returningCustomersCount: number | null;
  revenue: number;
  totalTransactions: number;
  completedTransactions: number;
  pendingTransactions: number;
  cancelledTransactions: number;
  avgOrderValue: number;
}

export interface Business360ActivityLog {
  id: string;
  actorName: string;
  actorRole: string;
  action: string;
  details: string;
  timestamp: string;
  created_at?: string;
}

export interface Business360RecentOperation {
  id: string;
  code: string;
  title: string;
  customerName: string;
  amount: number;
  status: string;
  type: string;
  timestamp: string;
  details: string;
}

export interface Business360Detail {
  id: string;
  name: string;
  slug: string;
  type: string;
  ownerName: string;
  email: string;
  phone: string | null;
  status: 'active' | 'suspended' | 'pending' | 'rejected' | 'trial_active' | 'trial_expired';
  is_active?: boolean;
  is_trial_active?: boolean;
  approval_status?: string;
  requested_plan?: string | null;
  trial_ends_at?: string | null;
  is_trial_expired?: boolean;
  plan?: string | null;
  requested_billing_model?: 'pay_per_order' | 'monthly_subscription';
  requested_plan_version_id?: string | null;
  requested_plan_name?: string | null;
  requested_plan_price_minor?: number | null;
  requested_plan_currency?: string | null;
  requested_plan_version?: number | null;
  is_requested_version_eligible?: boolean | null;
  requested_plan_details?: any;
  whatsappStatus: string;
  whatsappNumber: string | null;
  aiEnabled: boolean;
  onboardingStatus?: string;
  joinedAt: string | null;
  lastActiveAt?: string | null;
  address?: string | null;
  timezone: string;
  currency: string;
  users: Business360User[];
  whatsapp: Business360WhatsApp;
  ai: Business360AiSummary;
  plan_access: Business360PlanAccess;
  feature_access: Business360FeatureAccess[];
  metrics: Business360Metrics;
  activity_logs: Business360ActivityLog[];
  recent_operations: Business360RecentOperation[];
}
