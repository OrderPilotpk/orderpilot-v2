export type BusinessType = 'restaurant' | 'salon' | 'clinic' | 'ecommerce' | 'agency' | 'other';
export type BusinessStatus = 'active' | 'trial' | 'suspended' | 'expired' | 'pending' | 'rejected';
export type PlanType = 'Starter' | 'Pro' | 'Business';
export type WhatsAppStatus = 'connected' | 'disconnected' | 'setup_pending';
export type OnboardingStatus = 'complete' | 'incomplete';
export type UserRole = 'Owner' | 'Manager' | 'Staff' | 'Super Admin';
export type UserStatus = 'active' | 'disabled';
export type TicketPriority = 'low' | 'medium' | 'high' | 'urgent';
export type TicketStatus = 'open' | 'in_progress' | 'resolved';
export type TicketCategory = 'whatsapp' | 'ai' | 'billing' | 'account' | 'technical' | 'other';

export interface BusinessMetrics {
  // Common
  customersCount: number;
  newCustomersCount: number;
  returningCustomersCount: number;
  revenue: number;
  totalTransactions: number;
  completedTransactions: number;
  pendingTransactions: number;
  cancelledTransactions: number;
  
  // Vertical Specific Extras
  avgOrderValue?: number; // Restaurant / Ecommerce
  servicesBooked?: number; // Salon
  upcomingAppointments?: number; // Clinic / Salon
  patientsCount?: number; // Clinic
  openLeads?: number; // Agency
  closedLeads?: number; // Agency
  deliveredOrders?: number; // Ecommerce
}

export interface Business {
  id: string;
  name: string;
  type: BusinessType;
  ownerName: string;
  email: string;
  phone: string;
  status: BusinessStatus;
  isActive?: boolean;
  plan: PlanType;
  whatsappStatus: WhatsAppStatus;
  whatsappNumber: string;
  aiEnabled: boolean;
  onboardingStatus: OnboardingStatus;
  joinedAt: string;
  lastActiveAt: string;
  address: string;
  timezone: string;
  currency: string;
  suspensionReason?: string;
  metrics: BusinessMetrics;
  operationalConfig: {
    orderingEnabled?: boolean;
    deliveryEnabled?: boolean;
    pickupEnabled?: boolean;
    bookingsEnabled?: boolean;
    appointmentsEnabled?: boolean;
    inquiriesEnabled?: boolean;
  };
}

export interface User {
  id: string;
  name: string;
  email: string;
  phone: string;
  role: UserRole;
  businessId?: string;
  businessName?: string;
  status: UserStatus;
  lastLoginAt: string;
  joinedAt: string;
  activityCount: number;
}

export interface PlanFeature {
  featureKey: string;
  featureName: string;
  starter: string | boolean;
  pro: string | boolean;
  business: string | boolean;
}

export interface Plan {
  id: string;
  name: PlanType;
  priceMonthly: number;
  currency: string;
  billingCycle: string;
  activeBusinesses: number;
  maxStaffUsers: number;
  description: string;
}

export interface Subscription {
  id: string;
  businessId: string;
  businessName: string;
  businessType: BusinessType;
  plan: PlanType;
  amount: number;
  currency: string;
  billingCycle: string;
  status: 'active' | 'trial' | 'expired' | 'cancelled';
  startedAt: string;
  nextBillingAt: string;
  paymentStatus: 'paid' | 'pending' | 'overdue';
}

export interface WhatsAppErrorItem {
  id: string;
  timestamp: string;
  type: 'session_disconnected' | 'failed_message' | 'media_download_failed' | 'invalid_recipient';
  message: string;
  details: string;
}

export interface WhatsAppConnection {
  id: string;
  businessId: string;
  businessName: string;
  businessType: BusinessType;
  number: string;
  status: WhatsAppStatus;
  connectionMethod: 'Meta Embedded Signup' | 'QR Code';
  connectedSince: string;
  lastSyncAt: string;
  lastIncomingAt: string;
  lastOutgoingAt: string;
  incomingCount: number;
  outgoingCount: number;
  aiRepliesCount: number;
  humanRepliesCount: number;
  failedCount: number;
  recentErrors: WhatsAppErrorItem[];
}

export interface AiToolUsage {
  toolName: string;
  callsCount: number;
}

export interface AiErrorItem {
  id: string;
  timestamp: string;
  category: 'tool_failure' | 'model_timeout' | 'knowledge_search_failed' | 'invalid_response';
  description: string;
}

export interface KnowledgeItem {
  id: string;
  name: string;
  type: 'FAQ' | 'Manual Source' | 'Website Source' | 'Menu / Catalog';
  status: 'indexed' | 'processing' | 'failed';
  updatedAt: string;
  itemCount: number;
}

export interface AiUsage {
  id: string;
  businessId: string;
  businessName: string;
  businessType: BusinessType;
  aiEnabled: boolean;
  model: string;
  conversationsCount: number;
  messagesCount: number;
  failedCount: number;
  toolCallsCount: number;
  avgResponseTimeMs: number | null;
  lastUsedAt: string;
  humanTakeoversCount: number;
  tokensUsed: number | null;
  toolBreakdown: AiToolUsage[];
  recentErrors: AiErrorItem[];
  knowledgeSources: KnowledgeItem[];
}

export interface FeatureOverrideItem {
  featureKey: string;
  featureName: string;
  description?: string;
  planAccess: boolean;
  adminOverride: boolean | null;
  finalAccess: boolean;
  overrideReason?: string;
}

export interface SupportTicketMessage {
  id: string;
  senderName: string;
  senderRole: 'User' | 'Super Admin';
  message: string;
  timestamp: string;
}

export interface SupportTicket {
  id: string;
  ticketNumber: string;
  subject: string;
  businessId: string;
  businessName: string;
  userName: string;
  userEmail: string;
  category: TicketCategory;
  priority: TicketPriority;
  status: TicketStatus;
  createdAt: string;
  updatedAt: string;
  messages: SupportTicketMessage[];
}

export interface ActivityLog {
  id: string;
  timestamp: string;
  actorName: string;
  actorRole: string;
  action: string;
  businessId?: string;
  businessName?: string;
  actionType: 'business' | 'user' | 'whatsapp' | 'ai' | 'subscription' | 'system';
  details: string;
}

export interface PlatformSettings {
  general: {
    platformName: string;
    supportEmail: string;
    defaultCurrency: string;
    timezone: string;
  };
  signup: {
    allowNewRegistrations: boolean;
    defaultTrialDays: number;
    defaultPlan: PlanType;
  };
  businessTypes: Record<BusinessType, boolean>;
  ai: {
    aiPlatformEnabled: boolean;
    defaultModel: string;
    aiFailureFallback: string;
  };
  whatsapp: {
    gatewayUrl: string;
    gatewayHealth: 'healthy' | 'degraded' | 'offline';
    environment: 'production' | 'staging' | 'development';
    secretKey: string;
  };
  notifications: {
    newBusinessSignup: boolean;
    subscriptionExpired: boolean;
    whatsappDisconnected: boolean;
    criticalAiError: boolean;
    supportTicket: boolean;
  };
}

export interface OperationRecord {
  id: string;
  code: string;
  title: string;
  customerName: string;
  amount: number;
  status: string;
  timestamp: string;
  details?: string;
}

// Initial Mock Data
export const MOCK_BUSINESSES: Business[] = [
  {
    id: 'biz-101',
    name: 'The Grand Biryani',
    type: 'restaurant',
    ownerName: 'Ali Khan',
    email: 'ali@grandbiryani.pk',
    phone: '+92 300 1234567',
    status: 'active',
    plan: 'Pro',
    whatsappStatus: 'connected',
    whatsappNumber: '+92 300 1234567',
    aiEnabled: true,
    onboardingStatus: 'complete',
    joinedAt: '2026-01-15',
    lastActiveAt: '2 min ago',
    address: 'MM Alam Road, Gulberg III, Lahore',
    timezone: 'Asia/Karachi',
    currency: 'PKR',
    metrics: {
      customersCount: 1420,
      newCustomersCount: 180,
      returningCustomersCount: 1240,
      revenue: 845000,
      totalTransactions: 1250,
      completedTransactions: 1180,
      pendingTransactions: 42,
      cancelledTransactions: 28,
      avgOrderValue: 676,
    },
    operationalConfig: {
      orderingEnabled: true,
      deliveryEnabled: true,
      pickupEnabled: true,
    },
  },
  {
    id: 'biz-102',
    name: 'Glow & Go Salon',
    type: 'salon',
    ownerName: 'Sara Ahmed',
    email: 'sara@glowandgo.pk',
    phone: '+92 321 9876543',
    status: 'active',
    plan: 'Starter',
    whatsappStatus: 'connected',
    whatsappNumber: '+92 321 9876543',
    aiEnabled: true,
    onboardingStatus: 'complete',
    joinedAt: '2026-02-01',
    lastActiveAt: '15 min ago',
    address: 'DHA Phase 5, Karachi',
    timezone: 'Asia/Karachi',
    currency: 'PKR',
    metrics: {
      customersCount: 680,
      newCustomersCount: 95,
      returningCustomersCount: 585,
      revenue: 420000,
      totalTransactions: 310,
      completedTransactions: 285,
      pendingTransactions: 15,
      cancelledTransactions: 10,
      servicesBooked: 420,
      upcomingAppointments: 18,
    },
    operationalConfig: {
      bookingsEnabled: true,
    },
  },
  {
    id: 'biz-103',
    name: 'Smile Care Clinic',
    type: 'clinic',
    ownerName: 'Dr. Bilal Raza',
    email: 'dr.bilal@smilecare.pk',
    phone: '+92 333 4567890',
    status: 'active',
    plan: 'Pro',
    whatsappStatus: 'connected',
    whatsappNumber: '+92 333 4567890',
    aiEnabled: true,
    onboardingStatus: 'complete',
    joinedAt: '2026-02-10',
    lastActiveAt: '1 hour ago',
    address: 'F-7 Markaz, Islamabad',
    timezone: 'Asia/Karachi',
    currency: 'PKR',
    metrics: {
      customersCount: 540,
      newCustomersCount: 60,
      returningCustomersCount: 480,
      patientsCount: 540,
      revenue: 690000,
      totalTransactions: 230,
      completedTransactions: 210,
      pendingTransactions: 12,
      cancelledTransactions: 8,
      upcomingAppointments: 24,
    },
    operationalConfig: {
      appointmentsEnabled: true,
    },
  },
  {
    id: 'biz-104',
    name: 'TechStore PK',
    type: 'ecommerce',
    ownerName: 'Hamza Malik',
    email: 'hamza@techstore.pk',
    phone: '+92 312 3456789',
    status: 'active',
    plan: 'Pro',
    whatsappStatus: 'disconnected',
    whatsappNumber: '+92 312 3456789',
    aiEnabled: true,
    onboardingStatus: 'complete',
    joinedAt: '2026-03-05',
    lastActiveAt: '3 hours ago',
    address: 'Hafeez Center, Gulberg, Lahore',
    timezone: 'Asia/Karachi',
    currency: 'PKR',
    metrics: {
      customersCount: 2890,
      newCustomersCount: 450,
      returningCustomersCount: 2440,
      revenue: 1950000,
      totalTransactions: 840,
      completedTransactions: 780,
      pendingTransactions: 35,
      cancelledTransactions: 25,
      avgOrderValue: 2320,
      deliveredOrders: 750,
    },
    operationalConfig: {
      orderingEnabled: true,
      deliveryEnabled: true,
    },
  },
  {
    id: 'biz-105',
    name: 'Creative Studio',
    type: 'agency',
    ownerName: 'Umar Farooq',
    email: 'umar@creativestudio.pk',
    phone: '+92 301 7654321',
    status: 'trial',
    plan: 'Starter',
    whatsappStatus: 'setup_pending',
    whatsappNumber: '+92 301 7654321',
    aiEnabled: false,
    onboardingStatus: 'incomplete',
    joinedAt: '2026-03-12',
    lastActiveAt: '1 day ago',
    address: 'Bahria Town Phase 4, Rawalpindi',
    timezone: 'Asia/Karachi',
    currency: 'PKR',
    metrics: {
      customersCount: 45,
      newCustomersCount: 12,
      returningCustomersCount: 33,
      revenue: 350000,
      totalTransactions: 65,
      completedTransactions: 40,
      pendingTransactions: 20,
      cancelledTransactions: 5,
      openLeads: 20,
      closedLeads: 40,
    },
    operationalConfig: {
      inquiriesEnabled: true,
    },
  },
  {
    id: 'biz-106',
    name: 'Urban Fitness Gym',
    type: 'other',
    ownerName: 'Zubair Shah',
    email: 'zubair@urbanfitness.pk',
    phone: '+92 345 1122334',
    status: 'suspended',
    plan: 'Starter',
    whatsappStatus: 'disconnected',
    whatsappNumber: '+92 345 1122334',
    aiEnabled: false,
    onboardingStatus: 'complete',
    joinedAt: '2025-11-20',
    lastActiveAt: '12 days ago',
    address: 'Johar Town, Lahore',
    timezone: 'Asia/Karachi',
    currency: 'PKR',
    suspensionReason: 'Payment Issue',
    metrics: {
      customersCount: 310,
      newCustomersCount: 15,
      returningCustomersCount: 295,
      revenue: 180000,
      totalTransactions: 95,
      completedTransactions: 80,
      pendingTransactions: 5,
      cancelledTransactions: 10,
    },
    operationalConfig: {},
  },
  {
    id: 'biz-107',
    name: 'Spice Garden Restaurant',
    type: 'restaurant',
    ownerName: 'Tariq Mehmood',
    email: 'tariq@spicegarden.pk',
    phone: '+92 322 8899000',
    status: 'active',
    plan: 'Business',
    whatsappStatus: 'connected',
    whatsappNumber: '+92 322 8899000',
    aiEnabled: true,
    onboardingStatus: 'complete',
    joinedAt: '2025-10-10',
    lastActiveAt: '5 min ago',
    address: 'Super Market F-6, Islamabad',
    timezone: 'Asia/Karachi',
    currency: 'PKR',
    metrics: {
      customersCount: 3200,
      newCustomersCount: 410,
      returningCustomersCount: 2790,
      revenue: 2450000,
      totalTransactions: 3100,
      completedTransactions: 2980,
      pendingTransactions: 80,
      cancelledTransactions: 40,
      avgOrderValue: 790,
    },
    operationalConfig: {
      orderingEnabled: true,
      deliveryEnabled: true,
      pickupEnabled: true,
    },
  },
  {
    id: 'biz-108',
    name: 'Skin & Glow Clinic',
    type: 'clinic',
    ownerName: 'Dr. Ayesha Noor',
    email: 'ayesha@skinglow.pk',
    phone: '+92 334 7766554',
    status: 'expired',
    plan: 'Starter',
    whatsappStatus: 'disconnected',
    whatsappNumber: '+92 334 7766554',
    aiEnabled: true,
    onboardingStatus: 'complete',
    joinedAt: '2025-08-14',
    lastActiveAt: '3 days ago',
    address: 'PECHS Block 6, Karachi',
    timezone: 'Asia/Karachi',
    currency: 'PKR',
    suspensionReason: 'Plan Expired',
    metrics: {
      customersCount: 410,
      newCustomersCount: 30,
      returningCustomersCount: 380,
      patientsCount: 410,
      revenue: 510000,
      totalTransactions: 160,
      completedTransactions: 145,
      pendingTransactions: 5,
      cancelledTransactions: 10,
      upcomingAppointments: 0,
    },
    operationalConfig: {
      appointmentsEnabled: true,
    },
  },
];

export const MOCK_USERS: User[] = [
  {
    id: 'user-001',
    name: 'Ali Khan',
    email: 'ali@grandbiryani.pk',
    phone: '+92 300 1234567',
    role: 'Owner',
    businessId: 'biz-101',
    businessName: 'The Grand Biryani',
    status: 'active',
    lastLoginAt: '5 min ago',
    joinedAt: '2026-01-15',
    activityCount: 342,
  },
  {
    id: 'user-002',
    name: 'Ahmed Hassan',
    email: 'ahmed@grandbiryani.pk',
    phone: '+92 300 9988776',
    role: 'Manager',
    businessId: 'biz-101',
    businessName: 'The Grand Biryani',
    status: 'active',
    lastLoginAt: '2 hours ago',
    joinedAt: '2026-01-20',
    activityCount: 128,
  },
  {
    id: 'user-003',
    name: 'Sara Ahmed',
    email: 'sara@glowandgo.pk',
    phone: '+92 321 9876543',
    role: 'Owner',
    businessId: 'biz-102',
    businessName: 'Glow & Go Salon',
    status: 'active',
    lastLoginAt: '25 min ago',
    joinedAt: '2026-02-01',
    activityCount: 215,
  },
  {
    id: 'user-004',
    name: 'Dr. Bilal Raza',
    email: 'dr.bilal@smilecare.pk',
    phone: '+92 333 4567890',
    role: 'Owner',
    businessId: 'biz-103',
    businessName: 'Smile Care Clinic',
    status: 'active',
    lastLoginAt: '1 hour ago',
    joinedAt: '2026-02-10',
    activityCount: 190,
  },
  {
    id: 'user-005',
    name: 'Hamza Malik',
    email: 'hamza@techstore.pk',
    phone: '+92 312 3456789',
    role: 'Owner',
    businessId: 'biz-104',
    businessName: 'TechStore PK',
    status: 'active',
    lastLoginAt: '3 hours ago',
    joinedAt: '2026-03-05',
    activityCount: 450,
  },
  {
    id: 'user-006',
    name: 'Umar Farooq',
    email: 'umar@creativestudio.pk',
    phone: '+92 301 7654321',
    role: 'Owner',
    businessId: 'biz-105',
    businessName: 'Creative Studio',
    status: 'active',
    lastLoginAt: '1 day ago',
    joinedAt: '2026-03-12',
    activityCount: 45,
  },
  {
    id: 'user-007',
    name: 'Super Admin',
    email: 'admin@orderpilot.pk',
    phone: '+92 300 0000000',
    role: 'Super Admin',
    status: 'active',
    lastLoginAt: 'Just now',
    joinedAt: '2025-01-01',
    activityCount: 1250,
  },
];

export const MOCK_PLANS: Plan[] = [
  {
    id: 'plan-starter',
    name: 'Starter',
    priceMonthly: 3000,
    currency: 'PKR',
    billingCycle: 'Monthly',
    activeBusinesses: 34,
    maxStaffUsers: 2,
    description: 'Essential AI chatbot and WhatsApp ordering for growing businesses.',
  },
  {
    id: 'plan-pro',
    name: 'Pro',
    priceMonthly: 7500,
    currency: 'PKR',
    billingCycle: 'Monthly',
    activeBusinesses: 78,
    maxStaffUsers: 10,
    description: 'Advanced AI features, multi-staff access, and custom knowledge base.',
  },
  {
    id: 'plan-business',
    name: 'Business',
    priceMonthly: 18000,
    currency: 'PKR',
    billingCycle: 'Monthly',
    activeBusinesses: 15,
    maxStaffUsers: 25,
    description: 'Enterprise grade limits, voice ordering, dedicated gateway, and priority support.',
  },
];

export const MOCK_PLAN_FEATURES: PlanFeature[] = [
  { featureKey: 'whatsapp_ai', featureName: 'WhatsApp AI Chatbot', starter: true, pro: true, business: true },
  { featureKey: 'knowledge_base', featureName: 'Knowledge Base & Smart Search', starter: 'Limited (1 doc)', pro: true, business: true },
  { featureKey: 'ai_ordering', featureName: 'AI Automated Ordering', starter: true, pro: true, business: true },
  { featureKey: 'voice_ordering', featureName: 'Voice Order Processing', starter: false, pro: false, business: true },
  { featureKey: 'analytics', featureName: 'Advanced Analytics', starter: 'Basic', pro: 'Advanced', business: 'Custom Reports' },
  { featureKey: 'deals', featureName: 'Deals & Coupons Engine', starter: false, pro: true, business: true },
  { featureKey: 'add_ons', featureName: 'Item Add-ons & Modifiers', starter: true, pro: true, business: true },
  { featureKey: 'variants', featureName: 'Product Variants', starter: true, pro: true, business: true },
  { featureKey: 'broadcast', featureName: 'WhatsApp Broadcasts', starter: '100 msg/mo', pro: '2,000 msg/mo', business: 'Unlimited' },
  { featureKey: 'multiple_users', featureName: 'Multi-Staff Users', starter: '2 Users', pro: '10 Users', business: '25 Users' },
];

export const MOCK_SUBSCRIPTIONS: Subscription[] = [
  {
    id: 'sub-101',
    businessId: 'biz-101',
    businessName: 'The Grand Biryani',
    businessType: 'restaurant',
    plan: 'Pro',
    amount: 7500,
    currency: 'PKR',
    billingCycle: 'Monthly',
    status: 'active',
    startedAt: '2026-01-15',
    nextBillingAt: '2026-10-15',
    paymentStatus: 'paid',
  },
  {
    id: 'sub-102',
    businessId: 'biz-102',
    businessName: 'Glow & Go Salon',
    businessType: 'salon',
    plan: 'Starter',
    amount: 3000,
    currency: 'PKR',
    billingCycle: 'Monthly',
    status: 'active',
    startedAt: '2026-02-01',
    nextBillingAt: '2026-10-01',
    paymentStatus: 'paid',
  },
  {
    id: 'sub-103',
    businessId: 'biz-103',
    businessName: 'Smile Care Clinic',
    businessType: 'clinic',
    plan: 'Pro',
    amount: 7500,
    currency: 'PKR',
    billingCycle: 'Monthly',
    status: 'active',
    startedAt: '2026-02-10',
    nextBillingAt: '2026-10-10',
    paymentStatus: 'paid',
  },
  {
    id: 'sub-104',
    businessId: 'biz-104',
    businessName: 'TechStore PK',
    businessType: 'ecommerce',
    plan: 'Pro',
    amount: 7500,
    currency: 'PKR',
    billingCycle: 'Monthly',
    status: 'active',
    startedAt: '2026-03-05',
    nextBillingAt: '2026-10-05',
    paymentStatus: 'paid',
  },
  {
    id: 'sub-105',
    businessId: 'biz-105',
    businessName: 'Creative Studio',
    businessType: 'agency',
    plan: 'Starter',
    amount: 3000,
    currency: 'PKR',
    billingCycle: 'Monthly',
    status: 'trial',
    startedAt: '2026-03-12',
    nextBillingAt: '2026-09-26',
    paymentStatus: 'pending',
  },
  {
    id: 'sub-106',
    businessId: 'biz-106',
    businessName: 'Urban Fitness Gym',
    businessType: 'other',
    plan: 'Starter',
    amount: 3000,
    currency: 'PKR',
    billingCycle: 'Monthly',
    status: 'expired',
    startedAt: '2025-11-20',
    nextBillingAt: '2026-09-01',
    paymentStatus: 'overdue',
  },
  {
    id: 'sub-107',
    businessId: 'biz-107',
    businessName: 'Spice Garden Restaurant',
    businessType: 'restaurant',
    plan: 'Business',
    amount: 18000,
    currency: 'PKR',
    billingCycle: 'Monthly',
    status: 'active',
    startedAt: '2025-10-10',
    nextBillingAt: '2026-10-10',
    paymentStatus: 'paid',
  },
];

export const MOCK_WHATSAPP_CONNECTIONS: WhatsAppConnection[] = [
  {
    id: 'wa-101',
    businessId: 'biz-101',
    businessName: 'The Grand Biryani',
    businessType: 'restaurant',
    number: '+92 300 1234567',
    status: 'connected',
    connectionMethod: 'Meta Embedded Signup',
    connectedSince: '2026-01-16',
    lastSyncAt: 'Just now',
    lastIncomingAt: '4 min ago',
    lastOutgoingAt: '3 min ago',
    incomingCount: 4822,
    outgoingCount: 4820,
    aiRepliesCount: 4201,
    humanRepliesCount: 619,
    failedCount: 2,
    recentErrors: [
      {
        id: 'err-w-1',
        timestamp: '2026-09-14 18:22:10',
        type: 'failed_message',
        message: 'Recipient number format invalid',
        details: 'Phone number format +9230000 lacked international country code standard verification.',
      },
    ],
  },
  {
    id: 'wa-102',
    businessId: 'biz-102',
    businessName: 'Glow & Go Salon',
    businessType: 'salon',
    number: '+92 321 9876543',
    status: 'connected',
    connectionMethod: 'QR Code',
    connectedSince: '2026-02-02',
    lastSyncAt: '1 min ago',
    lastIncomingAt: '12 min ago',
    lastOutgoingAt: '10 min ago',
    incomingCount: 1940,
    outgoingCount: 1935,
    aiRepliesCount: 1680,
    humanRepliesCount: 255,
    failedCount: 0,
    recentErrors: [],
  },
  {
    id: 'wa-103',
    businessId: 'biz-103',
    businessName: 'Smile Care Clinic',
    businessType: 'clinic',
    number: '+92 333 4567890',
    status: 'connected',
    connectionMethod: 'Meta Embedded Signup',
    connectedSince: '2026-02-11',
    lastSyncAt: '5 min ago',
    lastIncomingAt: '45 min ago',
    lastOutgoingAt: '44 min ago',
    incomingCount: 1250,
    outgoingCount: 1248,
    aiRepliesCount: 1100,
    humanRepliesCount: 148,
    failedCount: 1,
    recentErrors: [
      {
        id: 'err-w-2',
        timestamp: '2026-09-15 09:12:00',
        type: 'session_disconnected',
        message: 'WhatsApp Web socket temporarily closed by Meta gateway',
        details: 'Baileys WebSocket keepalive ping timeout after 30s network jitter.',
      },
    ],
  },
  {
    id: 'wa-104',
    businessId: 'biz-104',
    businessName: 'TechStore PK',
    businessType: 'ecommerce',
    number: '+92 312 3456789',
    status: 'disconnected',
    connectionMethod: 'QR Code',
    connectedSince: '2026-03-06',
    lastSyncAt: '3 hours ago',
    lastIncomingAt: '3 hours ago',
    lastOutgoingAt: '3 hours ago',
    incomingCount: 5600,
    outgoingCount: 5580,
    aiRepliesCount: 4900,
    humanRepliesCount: 680,
    failedCount: 12,
    recentErrors: [
      {
        id: 'err-w-3',
        timestamp: '2026-09-15 15:10:00',
        type: 'session_disconnected',
        message: 'Device unlinked from phone',
        details: 'User explicitly logged out WhatsApp Web session from phone handset settings.',
      },
    ],
  },
  {
    id: 'wa-105',
    businessId: 'biz-105',
    businessName: 'Creative Studio',
    businessType: 'agency',
    number: '+92 301 7654321',
    status: 'setup_pending',
    connectionMethod: 'QR Code',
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
  },
];

export const MOCK_AI_USAGES: AiUsage[] = [
  {
    id: 'ai-101',
    businessId: 'biz-101',
    businessName: 'The Grand Biryani',
    businessType: 'restaurant',
    aiEnabled: true,
    model: 'Gemini 3.6 Flash',
    conversationsCount: 4201,
    messagesCount: 14820,
    failedCount: 3,
    toolCallsCount: 2266,
    avgResponseTimeMs: 420,
    lastUsedAt: '3 min ago',
    humanTakeoversCount: 42,
    tokensUsed: 1450000,
    toolBreakdown: [
      { toolName: 'Search Menu', callsCount: 1282 },
      { toolName: 'Add to Cart', callsCount: 620 },
      { toolName: 'Create Order', callsCount: 201 },
      { toolName: 'Search Knowledge', callsCount: 163 },
    ],
    recentErrors: [
      {
        id: 'err-ai-1',
        timestamp: '2026-09-15 14:10:05',
        category: 'tool_failure',
        description: 'Search Menu returned empty list for item query "Special Fish Biryani".',
      },
    ],
    knowledgeSources: [
      { id: 'k-1', name: 'Restaurant Menu 2026', type: 'Menu / Catalog', status: 'indexed', updatedAt: '2026-09-10', itemCount: 48 },
      { id: 'k-2', name: 'Delivery Policy & Hours', type: 'FAQ', status: 'indexed', updatedAt: '2026-09-01', itemCount: 12 },
      { id: 'k-3', name: 'Catering & Event Services', type: 'Manual Source', status: 'indexed', updatedAt: '2026-08-15', itemCount: 5 },
    ],
  },
  {
    id: 'ai-102',
    businessId: 'biz-102',
    businessName: 'Glow & Go Salon',
    businessType: 'salon',
    aiEnabled: true,
    model: 'Gemini 3.6 Flash',
    conversationsCount: 1680,
    messagesCount: 5200,
    failedCount: 1,
    toolCallsCount: 890,
    avgResponseTimeMs: 380,
    lastUsedAt: '12 min ago',
    humanTakeoversCount: 14,
    tokensUsed: 520000,
    toolBreakdown: [
      { toolName: 'Check Service Availability', callsCount: 450 },
      { toolName: 'Book Appointment', callsCount: 280 },
      { toolName: 'Search Knowledge', callsCount: 160 },
    ],
    recentErrors: [],
    knowledgeSources: [
      { id: 'k-4', name: 'Salon Services Rate List', type: 'Menu / Catalog', status: 'indexed', updatedAt: '2026-09-05', itemCount: 32 },
      { id: 'k-5', name: 'Bridal Package Info', type: 'Manual Source', status: 'indexed', updatedAt: '2026-08-20', itemCount: 4 },
    ],
  },
  {
    id: 'ai-103',
    businessId: 'biz-103',
    businessName: 'Smile Care Clinic',
    businessType: 'clinic',
    aiEnabled: true,
    model: 'Gemini 3.6 Flash',
    conversationsCount: 1100,
    messagesCount: 3900,
    failedCount: 0,
    toolCallsCount: 640,
    avgResponseTimeMs: 410,
    lastUsedAt: '45 min ago',
    humanTakeoversCount: 8,
    tokensUsed: 410000,
    toolBreakdown: [
      { toolName: 'Doctor Timings Lookup', callsCount: 380 },
      { toolName: 'Schedule Consultation', callsCount: 190 },
      { toolName: 'Search Knowledge', callsCount: 70 },
    ],
    recentErrors: [],
    knowledgeSources: [
      { id: 'k-6', name: 'Doctor Profiles & Fees', type: 'Manual Source', status: 'indexed', updatedAt: '2026-09-01', itemCount: 8 },
      { id: 'k-7', name: 'Clinic FAQs & Location', type: 'FAQ', status: 'indexed', updatedAt: '2026-08-10', itemCount: 15 },
    ],
  },
  {
    id: 'ai-104',
    businessId: 'biz-104',
    businessName: 'TechStore PK',
    businessType: 'ecommerce',
    aiEnabled: true,
    model: 'Gemini 3.6 Flash',
    conversationsCount: 4900,
    messagesCount: 18200,
    failedCount: 8,
    toolCallsCount: 3100,
    avgResponseTimeMs: 510,
    lastUsedAt: '3 hours ago',
    humanTakeoversCount: 85,
    tokensUsed: 1980000,
    toolBreakdown: [
      { toolName: 'Product Search', callsCount: 1850 },
      { toolName: 'Check Stock', callsCount: 820 },
      { toolName: 'Track Order', callsCount: 430 },
    ],
    recentErrors: [
      {
        id: 'err-ai-2',
        timestamp: '2026-09-15 12:40:12',
        category: 'model_timeout',
        description: 'Gemini API call timed out after 10000ms latency spike.',
      },
    ],
    knowledgeSources: [
      { id: 'k-8', name: 'Electronics Product Catalog', type: 'Menu / Catalog', status: 'indexed', updatedAt: '2026-09-12', itemCount: 240 },
      { id: 'k-9', name: 'Warranty & Return Policy', type: 'Manual Source', status: 'indexed', updatedAt: '2026-08-25', itemCount: 6 },
    ],
  },
];

export const MOCK_SUPPORT_TICKETS: SupportTicket[] = [
  {
    id: 't-101',
    ticketNumber: 'TICK-8041',
    subject: 'WhatsApp connection drops every few hours',
    businessId: 'biz-104',
    businessName: 'TechStore PK',
    userName: 'Hamza Malik',
    userEmail: 'hamza@techstore.pk',
    category: 'whatsapp',
    priority: 'high',
    status: 'in_progress',
    createdAt: '2026-09-15 10:30:00',
    updatedAt: '2026-09-15 11:15:00',
    messages: [
      {
        id: 'msg-1',
        senderName: 'Hamza Malik',
        senderRole: 'User',
        message: 'Hi team, our WhatsApp QR code connection keeps logging out every 2-3 hours. Can you assist?',
        timestamp: '2026-09-15 10:30:00',
      },
      {
        id: 'msg-2',
        senderName: 'Super Admin',
        senderRole: 'Super Admin',
        message: 'Hello Hamza, we are inspecting your Baileys gateway socket logs. Please try connecting via Meta Embedded Signup for permanent stability.',
        timestamp: '2026-09-15 11:15:00',
      },
    ],
  },
  {
    id: 't-102',
    ticketNumber: 'TICK-8042',
    subject: 'Need help adding multi-staff permissions',
    businessId: 'biz-102',
    businessName: 'Glow & Go Salon',
    userName: 'Sara Ahmed',
    userEmail: 'sara@glowandgo.pk',
    category: 'account',
    priority: 'medium',
    status: 'open',
    createdAt: '2026-09-15 14:00:00',
    updatedAt: '2026-09-15 14:00:00',
    messages: [
      {
        id: 'msg-3',
        senderName: 'Sara Ahmed',
        senderRole: 'User',
        message: 'We added two new hair stylists to staff, how do we assign them booking-only access?',
        timestamp: '2026-09-15 14:00:00',
      },
    ],
  },
  {
    id: 't-103',
    ticketNumber: 'TICK-8039',
    subject: 'Request upgrade to Pro plan invoice receipt',
    businessId: 'biz-101',
    businessName: 'The Grand Biryani',
    userName: 'Ali Khan',
    userEmail: 'ali@grandbiryani.pk',
    category: 'billing',
    priority: 'low',
    status: 'resolved',
    createdAt: '2026-09-14 09:15:00',
    updatedAt: '2026-09-14 10:00:00',
    messages: [
      {
        id: 'msg-4',
        senderName: 'Ali Khan',
        senderRole: 'User',
        message: 'Please send the official GST tax invoice for our September Pro subscription.',
        timestamp: '2026-09-14 09:15:00',
      },
      {
        id: 'msg-5',
        senderName: 'Super Admin',
        senderRole: 'Super Admin',
        message: 'Receipt sent to ali@grandbiryani.pk. Thank you!',
        timestamp: '2026-09-14 10:00:00',
      },
    ],
  },
];

export const MOCK_ACTIVITY_LOGS: ActivityLog[] = [
  {
    id: 'act-1',
    timestamp: '2026-09-15 17:45:10',
    actorName: 'Super Admin',
    actorRole: 'Super Admin',
    action: 'Changed Plan',
    businessId: 'biz-101',
    businessName: 'The Grand Biryani',
    actionType: 'subscription',
    details: 'Upgraded subscription from Starter to Pro plan.',
  },
  {
    id: 'act-2',
    timestamp: '2026-09-15 16:30:00',
    actorName: 'Super Admin',
    actorRole: 'Super Admin',
    action: 'Feature Override Enabled',
    businessId: 'biz-105',
    businessName: 'Creative Studio',
    actionType: 'business',
    details: 'Enabled Voice Ordering feature override for trial period.',
  },
  {
    id: 'act-3',
    timestamp: '2026-09-15 15:10:00',
    actorName: 'Hamza Malik',
    actorRole: 'Owner',
    action: 'WhatsApp Disconnected',
    businessId: 'biz-104',
    businessName: 'TechStore PK',
    actionType: 'whatsapp',
    details: 'Session unlinked from owner phone handset.',
  },
  {
    id: 'act-4',
    timestamp: '2026-09-15 14:15:22',
    actorName: 'Ali Khan',
    actorRole: 'Owner',
    action: 'Menu Updated',
    businessId: 'biz-101',
    businessName: 'The Grand Biryani',
    actionType: 'business',
    details: 'Updated price for Mutton Biryani (Single) to PKR 750.',
  },
  {
    id: 'act-5',
    timestamp: '2026-09-15 11:00:00',
    actorName: 'Super Admin',
    actorRole: 'Super Admin',
    action: 'Suspended Business',
    businessId: 'biz-106',
    businessName: 'Urban Fitness Gym',
    actionType: 'business',
    details: 'Suspended business due to overdue subscription payment.',
  },
  {
    id: 'act-6',
    timestamp: '2026-09-15 09:20:15',
    actorName: 'System Bot',
    actorRole: 'System',
    action: 'New Business Signup',
    businessId: 'biz-105',
    businessName: 'Creative Studio',
    actionType: 'user',
    details: 'Registered new agency business account under 14-day trial.',
  },
];

export const DEFAULT_PLATFORM_SETTINGS: PlatformSettings = {
  general: {
    platformName: 'OrderPilot v2 Platform',
    supportEmail: 'support@orderpilot.pk',
    defaultCurrency: 'PKR',
    timezone: 'Asia/Karachi',
  },
  signup: {
    allowNewRegistrations: true,
    defaultTrialDays: 14,
    defaultPlan: 'Starter',
  },
  businessTypes: {
    restaurant: true,
    salon: true,
    clinic: true,
    ecommerce: true,
    agency: true,
    other: true,
  },
  ai: {
    aiPlatformEnabled: true,
    defaultModel: 'Gemini 3.6 Flash',
    aiFailureFallback: 'Forward to Human Takeover Queue',
  },
  whatsapp: {
    gatewayUrl: 'wss://gateway.orderpilot.pk/ws',
    gatewayHealth: 'healthy',
    environment: 'production',
    secretKey: 'op_sec_9837498274892374982374',
  },
  notifications: {
    newBusinessSignup: true,
    subscriptionExpired: true,
    whatsappDisconnected: true,
    criticalAiError: true,
    supportTicket: true,
  },
};

export const MOCK_OPERATIONS_BY_BUSINESS: Record<string, OperationRecord[]> = {
  'biz-101': [
    { id: 'op-1', code: 'ORD-1021', title: '2x Chicken Biryani + 2x Cold Drinks', customerName: 'Usman Ghani', amount: 1850, status: 'Completed', timestamp: 'Sep 15, 08:30 PM', details: 'Dine-in Table 4' },
    { id: 'op-2', code: 'ORD-1022', title: '1x Special Mutton Biryani', customerName: 'Zainab Bibi', amount: 850, status: 'Completed', timestamp: 'Sep 15, 08:42 PM', details: 'Takeaway' },
    { id: 'op-3', code: 'ORD-1023', title: '4x Beef Biryani + Raita + Salad', customerName: 'Kamran Akmal', amount: 3200, status: 'Pending', timestamp: 'Sep 15, 09:05 PM', details: 'Home Delivery' },
    { id: 'op-4', code: 'ORD-1024', title: '1x Chicken Palao', customerName: 'Faisal Mehmood', amount: 650, status: 'Cancelled', timestamp: 'Sep 15, 09:12 PM', details: 'Customer cancelled' },
  ],
  'biz-102': [
    { id: 'op-5', code: 'BOOK-801', title: 'Haircut & Styling + Beard Trim', customerName: 'Sara Khan', amount: 3500, status: 'Confirmed', timestamp: 'Sep 15, 05:00 PM', details: 'Stylist: Aisha' },
    { id: 'op-6', code: 'BOOK-802', title: 'Hydra Facial & Manicure', customerName: 'Nida Yasir', amount: 8000, status: 'Completed', timestamp: 'Sep 15, 06:30 PM', details: 'Stylist: Maria' },
    { id: 'op-7', code: 'BOOK-803', title: 'Hair Coloring Treatment', customerName: 'Amna Ilyas', amount: 12000, status: 'Upcoming', timestamp: 'Sep 16, 11:00 AM', details: 'Stylist: Master Sana' },
  ],
  'biz-103': [
    { id: 'op-8', code: 'APT-501', title: 'General Dental Checkup & Scaling', customerName: 'Tariq Aziz', amount: 4000, status: 'Completed', timestamp: 'Sep 15, 04:15 PM', details: 'Dr. Bilal Raza' },
    { id: 'op-9', code: 'APT-502', title: 'Teeth Whitening Session', customerName: 'Mehwish Hayat', amount: 15000, status: 'Confirmed', timestamp: 'Sep 16, 03:00 PM', details: 'Dr. Bilal Raza' },
  ],
  'biz-104': [
    { id: 'op-10', code: 'ORD-9041', title: 'Wireless Gaming Headset Pro', customerName: 'Asad Shah', amount: 14500, status: 'Delivered', timestamp: 'Sep 15, 02:10 PM', details: 'TCS Tracking #98231' },
    { id: 'op-11', code: 'ORD-9042', title: 'Mechanical Keyboard RGB Red Switch', customerName: 'Bilal Ahmed', amount: 8900, status: 'Pending', timestamp: 'Sep 15, 07:40 PM', details: 'COD Processing' },
  ],
  'biz-105': [
    { id: 'op-12', code: 'INQ-301', title: 'Social Media Management & Branding Inquiry', customerName: 'Omer Malik', amount: 120000, status: 'Open Lead', timestamp: 'Sep 15, 03:30 PM', details: 'Budget: 150k PKR' },
    { id: 'op-13', code: 'INQ-302', title: 'E-commerce Website Development', customerName: 'Kashif Mehmood', amount: 250000, status: 'Closed Lead', timestamp: 'Sep 14, 06:15 PM', details: 'Advance Received' },
  ],
  'biz-106': [
    { id: 'op-14', code: 'REQ-101', title: 'Annual Gold Membership Renewal', customerName: 'Imran Khan', amount: 45000, status: 'Completed', timestamp: 'Sep 10, 11:00 AM', details: 'Card payment' },
  ],
};
