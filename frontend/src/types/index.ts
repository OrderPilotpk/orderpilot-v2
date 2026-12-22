export type BusinessVertical = 
  | 'restaurant'
  | 'salon'
  | 'ecommerce'
  | 'clinic'
  | 'agency'
  | 'other';

export interface User {
  id: string;
  name: string;
  email: string;
  phone?: string | null;
  role: 'owner' | 'manager' | 'operator';
  avatarUrl?: string;
  is_superadmin?: boolean;
  two_factor_setup_required?: boolean;
}

export interface DeliveryZone {
  id: string;
  name: string;
  keywords: string[];
  fee: number;
  min_order: number | null;
}

export interface JazzCashSettings {
  enabled: boolean;
  account_title?: string | null;
  account_number?: string | null;
}

export interface EasyPaisaSettings {
  enabled: boolean;
  account_title?: string | null;
  account_number?: string | null;
}

export interface BankTransferSettings {
  enabled: boolean;
  bank_name?: string | null;
  account_title?: string | null;
  account_number?: string | null;
  iban?: string | null;
}

export interface PaymentSettings {
  cod_enabled: boolean;
  jazzcash: JazzCashSettings;
  easypaisa: EasyPaisaSettings;
  bank_transfer: BankTransferSettings;
  instructions?: string | null;
  default_payment_method?: 'cod' | 'jazzcash' | 'easypaisa' | 'bank_transfer' | null;
  /** Offer JazzCash / EasyPaisa / bank transfer on the web menu. Absent means true. */
  web_online_payments_enabled?: boolean;
}

export interface BusinessHour {
  day_of_week: number;
  open_time: string;
  close_time: string;
  is_closed: boolean;
}

export interface Workspace {
  id: string;
  name: string;
  slug: string;
  vertical: BusinessVertical;
  city: string;
  area: string;
  address: string;
  phone: string;
  whatsappPhone: string;
  whatsappConnected: boolean;
  currency: string;
  timezone: string;
  logoUrl?: string | null;
  prepTimeMinutes?: number;
  deliveryEnabled?: boolean;
  takeawayEnabled?: boolean;
  dineInEnabled?: boolean;
  deliveryFee?: number | null;
  minOrder?: number | null;
  email?: string | null;
  description?: string | null;
  openingTime?: string | null;
  closingTime?: string | null;
  /** HH:MM, the format an <input type="time"> needs. */
  openingTime24h?: string | null;
  closingTime24h?: string | null;
  hours?: BusinessHour[];
  /** True until the owner saves opening hours themselves: the account started with the default week. */
  hoursAreDefault?: boolean;
  paymentMethods?: string[];
  paymentSettings?: PaymentSettings;
  aiInstructions?: string;
  deliveryZones?: DeliveryZone[];
  aiReplyStyle?: 'professional' | 'friendly' | 'casual' | 'enthusiastic' | null;
  aiResponseLength?: 'short' | 'balanced' | null;
  aiLanguages?: { english: boolean; urdu: boolean; romanUrdu: boolean; sindhi?: boolean } | null;
  aiActive?: boolean;
  plan?: string | null;
  aiRequestedActive?: boolean;
  aiEntitled?: boolean;
  aiEffectiveEnabled?: boolean;
  aiDisabledReason?: string | null;
  allowHumanTakeover?: boolean | null;
  fallbackMessage?: string;
  /** When on, the bot answers only while the business is open; otherwise it sends the fallback message. */
  aiOnlyDuringOpenHours?: boolean;
  /** Reply sent when a customer sends a voice note (the bot cannot listen to them yet). Empty = built-in text. */
  voiceNoteMessage?: string | null;
  features?: Record<string, boolean>;
  /** Phase 6: the canonical entitlement of each feature, exactly as Laravel enforces it (display only). */
  entitlements?: Record<string, FeatureEntitlement>;
  /** Phase 6: 'payg' (prepaid) or 'legacy_weekly'. */
  billingModel?: 'payg' | 'legacy_weekly' | 'monthly_subscription' | null;
  /** Phase 7/8: the commercial access dimension (healthy / grace / paused) as Laravel enforces it; display only. Null when not reported. */
  commercialAccess?: WorkspaceCommercialAccess | null;
}

/** Phase 7 `commercial_access` of /workspace (owner view: no amounts). `enforced` false = nothing is restricted. */
export interface WorkspaceCommercialAccess {
  state: string;
  reason_code: string;
  enforced: boolean;
  grace_started_at: string | null;
  grace_ends_at: string | null;
  public_ordering: { table_qr?: boolean; web?: boolean };
}

/** contract §2: one feature's entitlement state for the open restaurant. */
export type EntitlementState = 'core' | 'trial' | 'paid_addon' | 'not_purchased' | 'administratively_denied' | 'unavailable';

export interface FeatureEntitlement {
  feature: string;
  state: EntitlementState;
  allowed: boolean;
  source: string;
  reason_code: string | null;
  addon_sku: string | null;
  ends_at: string | null;
}

export interface DeliveryQuoteResponse {
  status: 'configured' | 'free' | 'zone_match' | 'no_zone_match' | 'not_configured';
  fee: number | null;
  min_order: number | null;
  matched_zone_id: string | null;
  matched_zone_name: string | null;
}

export type OrderStatus = 'new' | 'pending' | 'confirmed' | 'preparing' | 'ready' | 'completed' | 'cancelled';

export interface OrderItemModifier {
  name: string;
  price: number;
}

export interface OrderItem {
  id: string;
  menuItemId: string;
  name: string;
  price: number;
  quantity: number;
  variant?: string;
  addOns?: OrderItemModifier[];
  dealComponents?: Array<{ item_name?: string; quantity: number; variant_name?: string | null }>;
  specialInstructions?: string;
}

export type PaymentStatus = 
  | 'pending' 
  | 'awaiting_receipt' 
  | 'verification_pending' 
  | 'paid' 
  | 'rejected' 
  | 'refunded'
  | 'failed';

export interface Order {
  id: string;
  orderNumber: string;
  customerId: string;
  customerName: string;
  customerPhone: string;
  deliveryAddress: string;
  area: string;
  idempotencyKey?: string;
  status: OrderStatus;
  items: OrderItem[];
  subtotal: number;
  deliveryFee: number;
  discount: number;
  total: number;
  paymentMethod: 'cod' | 'bank_transfer' | 'jazzcash' | 'easypaisa' | string;
  paymentStatus: PaymentStatus;
  /** Whether a payment receipt is on file. The internal storage path is never sent; the file is fetched through the authenticated receipt URL. */
  hasPaymentReceipt?: boolean;
  paymentReceiptKind?: 'pdf' | 'image' | null;
  paymentReference?: string | null;
  paymentVerifiedAt?: string | null;
  paymentVerifiedBy?: string | null;
  paymentRejectedAt?: string | null;
  paymentRejectionReason?: string | null;
  createdAt: string;
  updatedAt: string;
  notes?: string;
  source: 'whatsapp' | 'manual' | 'qr_menu' | 'web';
  tableNumber?: string | null;
  fulfillmentType?: 'delivery' | 'pickup' | 'dine_in';
  cancelledAt?: string | null;
  cancelledBy?: string | null;
  cancellationReason?: string | null;
  conversationId?: string | null;
  hasConversation?: boolean;
  statusEvents?: Array<{
    id: string;
    fromStatus?: string | null;
    toStatus: string;
    action: string;
    actorId?: string | null;
    actorType?: string | null;
    reason?: string | null;
    metadata?: Record<string, unknown> | null;
    createdAt?: string;
  }>;
}

export interface AddOnVariation {
  id: string;
  name: string;
  price: number;
}

export interface MenuItemAddOn {
  id: string;
  name: string;
  price: number;
  variations?: AddOnVariation[];
  addon_item_id?: string;
  is_available?: boolean;
}

export interface MenuItemAIDetails {
  aliases: string[];
  ingredients: string[];
  spiceLevel?: string | null;
  dietaryType?: string | null;
  servingSize?: string | null;
  prepTimeMinutes?: number | null;
  variants: { id?: string; name: string; price: number; price_override?: number }[];
  addOns: MenuItemAddOn[];
}

export interface MenuItem {
  id: string;
  name: string;
  categoryId: string;
  categoryName: string;
  price: number;
  description: string;
  imageUrl?: string | null;
  isAvailable: boolean;
  is_addon?: boolean;
  created_at?: string;
  updated_at?: string;
  aiDetails?: MenuItemAIDetails;
  addOns?: MenuItemAddOn[];
  add_ons?: MenuItemAddOn[];
  aliases?: string[];
  ingredients?: string[];
  spice_level?: string | null;
  dietary_type?: string | null;
  serving_size?: string | null;
  prep_time_minutes?: number | null;
}

export interface MenuCategory {
  id: string;
  name: string;
  description?: string;
  itemCount: number;
  sortOrder: number;
}

export interface MenuFlyer {
  id: string;
  businessId: string;
  originalName: string;
  filePath: string;
  fileUrl: string;
  fileSize: number;
  mimeType: string;
  extension: string;
  status: 'ready' | 'processing' | 'failed';
  createdAt: string;
}

export interface CustomerRecentOrder {
  id: string;
  orderNumber: string;
  status: string;
  total: number;
  placedAt?: string;
  items: Array<{
    id: string;
    name: string;
    quantity: number;
    lineTotal: number;
  }>;
}

export type CustomerSegment = 'vip' | 'regular' | 'new' | 'at_risk' | 'enquired' | 'added';

export interface Customer {
  id: string;
  name: string;
  phone?: string | null;
  email?: string | null;
  area?: string | null;
  address?: string | null;
  delivery_area?: string | null;
  delivery_address?: string | null;
  totalOrders: number;
  totalSpent: number;
  lastOrderDate: string;
  isVip: boolean;
  segment?: CustomerSegment;
  notes?: string | null;
  tags: string[];
  hasConversation?: boolean;
  conversationId?: string | null;
  recentOrders?: CustomerRecentOrder[];
}

export type MessageStatus = 'received' | 'queued' | 'sent' | 'delivered' | 'read' | 'failed';

export interface ChatMessage {
  id: string;
  conversationId: string;
  sender: 'customer' | 'ai' | 'operator' | 'system';
  senderName?: string;
  content: string;
  timestamp: string;
  createdAt?: string;
  status: MessageStatus;
  isSystemAlert?: boolean;
  isSystemEvent?: boolean;
  messageType?: string;
  mediaUrl?: string | null;
  fileName?: string | null;
  replyTo?: {
    id: string;
    senderName?: string;
    content: string;
  };
}

export type ConversationHandlingMode = 'ai' | 'ai_paused' | 'human';

export type ConversationFilter = 'all' | 'unread' | 'pinned' | 'archived' | 'blocked';

export interface ActiveOrderItem {
  id: string;
  name: string;
  quantity: number;
  unitPrice: number;
  variantName?: string | null;
  addOns?: Array<{ name: string; price?: number }>;
  lineTotal: number;
  specialInstructions?: string | null;
}

export interface ActiveOrderReceipt {
  id: string;
  orderNumber: string;
  status: string;
  fulfillmentType: string;
  deliveryAddress?: string | null;
  area?: string | null;
  subtotal: number;
  deliveryFee: number;
  discount: number;
  total: number;
  paymentMethod: string;
  paymentStatus: string;
  placedAt: string;
  items: ActiveOrderItem[];
  activeOrdersCount: number;
}

export interface ActiveOrderResponse {
  has_active_order: boolean;
  order: ActiveOrderReceipt | null;
}

export interface PresenceInfo {
  presence: 'available' | 'unavailable' | 'composing' | 'recording' | 'unsupported';
  last_known_presence?: string | null;
  last_seen_at?: string | null;
  is_online?: boolean | null;
  source: 'baileys' | 'meta' | 'unknown';
}

export interface ProfilePictureInfo {
  profile_picture_url?: string | null;
  source: 'baileys' | 'meta' | 'none';
}

export interface Conversation {
  id: string;
  customerId?: string | null;
  customerName: string;
  customerPhone?: string | null;
  area?: string | null;
  unreadCount: number;
  unread_count?: number;
  lastMessage: string;
  lastMessageTime: string;
  lastMessageAt?: string;
  handlingMode?: ConversationHandlingMode;
  isAiHandled: boolean;
  isAiPaused?: boolean;
  isTakeoverActive: boolean;
  aiStatus?: 'normal' | 'needs_attention';
  tags: string[];
  recentOrderNumber?: string;
  messages: ChatMessage[];
  isTest?: boolean;
  isPinned?: boolean;
  is_pinned?: boolean;
  pinnedAt?: string | null;
  pinned_at?: string | null;
  isArchived?: boolean;
  is_archived?: boolean;
  archivedAt?: string | null;
  archived_at?: string | null;
  isBlocked?: boolean;
  is_blocked?: boolean;
  blockedAt?: string | null;
  blocked_at?: string | null;
  blockedBy?: string | null;
  blocked_by?: string | null;
  isManuallyUnread?: boolean;
  is_manually_unread?: boolean;
  manuallyUnreadAt?: string | null;
  manually_unread_at?: string | null;
  clearedAt?: string | null;
  cleared_at?: string | null;
}

export interface BroadcastCampaign {
  id: string;
  name: string;
  messageText: string;
  targetAudience: 'all' | 'active_30d' | 'inactive_60d' | 'vip';
  recipientCount: number;
  sentAt: string;
  status: 'completed' | 'scheduled' | 'draft';
  deliveredCount: number;
  readCount: number;
  deliveryRate: number;
}

export interface FAQItem {
  id: string;
  category: string;
  question: string;
  answer: string;
  isActive: boolean;
  aiUsageCount: number;
}

export interface KnowledgeSourceItem {
  id: string;
  name: string;
  title?: string;
  type: 'website' | 'manual' | 'unsupported';
  status?: 'pending' | 'processing' | 'completed' | 'failed' | 'ready';
  url?: string | null;
  serving_status?: 'ready' | 'unavailable';
  indexing_status?: 'idle' | 'pending' | 'processing' | 'failed';
  active_chunk_count?: number;
  compatible_searchable_chunk_count?: number;
  last_successful_index_at?: string | null;
  last_attempt_at?: string | null;
  last_error?: string | null;
  created_at?: string;
  updated_at?: string;
}

export interface BusinessSettings {
  businessName: string;
  phone: string;
  whatsappPhone: string;
  whatsappConnected: boolean;
  email: string;
  address: string;
  area: string;
  city: string;
  description?: string;
  openingTime: string;
  closingTime: string;
  deliveryFee: number;
  minOrderAmount: number;
  aiReplyStyle: 'professional' | 'friendly' | 'casual' | 'enthusiastic';
  aiResponseLength: 'short' | 'balanced';
  aiLanguages: { english: boolean; urdu: boolean; romanUrdu: boolean; sindhi: boolean };
  aiActive: boolean;
  fallbackMessage: string;
}

export interface MenuDealItem {
  id?: string;
  menu_item_id: string;
  name?: string;
  quantity: number;
  price?: number;
  special_instructions?: string;
}

export interface MenuDeal {
  id: string;
  business_id?: string;
  group_name: string;
  name: string;
  description?: string;
  price: number;
  original_price?: number;
  savings?: number;
  is_available: boolean;
  /** Picture the owner uploaded (shown on the web menu), or null/absent when there is none. */
  image_url?: string | null;
  ai_aliases?: string[];
  items_count?: number;
  items: MenuDealItem[];
  created_at?: string;
}

// ==========================================
// SALON / BARBER VERTICAL TYPES
// ==========================================

export type SalonBookingStatus = 'confirmed' | 'pending' | 'in_progress' | 'completed' | 'cancelled';

export interface SalonStaff {
  id: string;
  name: string;
  role: string;
  phone: string;
  rating: number;
  isAvailable: boolean;
}

export interface SalonService {
  id: string;
  name: string;
  category: string;
  price: number;
  durationMinutes: number;
  description: string;
  isActive: boolean;
  staffIds: string[];
}

export interface SalonBooking {
  id: string;
  bookingNumber: string;
  customerId: string;
  customerName: string;
  customerPhone: string;
  area: string;
  serviceId: string;
  serviceName: string;
  staffId: string;
  staffName: string;
  date: string;
  time: string;
  durationMinutes: number;
  price: number;
  status: SalonBookingStatus;
  notes?: string;
  source: 'whatsapp' | 'manual';
}

// ==========================================
// ECOMMERCE VERTICAL TYPES
// ==========================================

export type EcommerceOrderStatus = 
  | 'new' 
  | 'confirmed' 
  | 'processing' 
  | 'shipped' 
  | 'delivered' 
  | 'cancelled';

export type EcommercePaymentStatus = PaymentStatus;

export type PaymentMethod = 'cod' | 'bank_transfer' | 'card' | 'jazzcash' | 'easypaisa';

export type FulfillmentType = 'delivery' | 'digital';

export interface ProductVariant {
  id: string;
  name: string; // e.g., "Size", "Color"
  value: string; // e.g., "M", "L", "Black", "Navy"
  priceAdjustment?: number; // e.g., +200 or 0
  sku?: string;
  isAvailable?: boolean;
}

export interface ProductAIDetails {
  aliases?: string[];
  material?: string;
  sizes?: string[];
  colors?: string[];
  keyFacts?: string[];
  faqNotes?: string;
}

export interface Product {
  id: string;
  name: string;
  description: string;
  category: string;
  price: number;
  compareAtPrice?: number;
  sku?: string;
  stock?: number;
  imageUrl?: string;
  isActive: boolean;
  variants?: ProductVariant[];
  aiDetails?: ProductAIDetails;
  createdAt?: string;
  updatedAt?: string;
}

export interface EcommerceOrderItem {
  id: string;
  productId: string;
  name: string;
  price: number;
  quantity: number;
  variant?: string; // e.g., "Size: L, Color: Black"
  sku?: string;
  imageUrl?: string;
}

export interface EcommerceOrder {
  id: string;
  orderNumber: string; // e.g., "#ORD-EC-1042"
  customerId: string;
  customerName: string;
  customerPhone: string;
  customerEmail?: string;
  deliveryAddress: string;
  area: string;
  city: string;
  status: EcommerceOrderStatus;
  paymentStatus: PaymentStatus;
  paymentMethod: PaymentMethod;
  fulfillmentType: FulfillmentType;
  items: EcommerceOrderItem[];
  subtotal: number;
  deliveryFee: number;
  discount: number;
  total: number;
  notes?: string;
  trackingNumber?: string;
  createdAt: string;
  updatedAt: string;
  source: 'whatsapp' | 'web' | 'manual';
}

// ==========================================
// CLINIC VERTICAL TYPES
// ==========================================

export type ClinicAppointmentStatus =
  | 'pending'
  | 'confirmed'
  | 'checked_in'
  | 'completed'
  | 'cancelled';

export interface ClinicStaff {
  id: string;
  name: string;
  role: string; // e.g., "Lead Dental Surgeon", "Consultant Orthodontist"
  phone: string;
  rating?: number;
  isAvailable: boolean;
}

export interface ClinicService {
  id: string;
  name: string;
  category: string;
  price: number;
  durationMinutes: number;
  description: string;
  isActive: boolean;
  staffIds: string[];
}

export interface ClinicAppointment {
  id: string;
  appointmentNumber: string; // e.g. "APT-301"
  customerId: string;
  customerName: string;
  customerPhone: string;
  area: string;
  serviceId: string;
  serviceName: string;
  staffId: string;
  staffName: string;
  date: string; // YYYY-MM-DD
  time: string; // e.g. "04:30 PM"
  durationMinutes: number;
  price: number;
  status: ClinicAppointmentStatus;
  notes?: string;
  source: 'whatsapp' | 'manual';
}

// ----------------------------------------------------
// Shared Inquiries & Service Domain Types (Agency & Other)
// ----------------------------------------------------
export type InquiryStatus =
  | 'new'
  | 'contacted'
  | 'qualified'
  | 'closed'
  | 'lost';

export interface InquiryServiceRef {
  id: string;
  name: string;
}

export interface Inquiry {
  id: string;
  inquiryNumber: string; // e.g. "INQ-201" or "INQ-OT-1"
  customerId: string;
  customerName: string;
  customerPhone: string;
  customerEmail?: string;
  serviceId: string;
  serviceName: string;
  messageSummary: string; // Customer requirement summary
  source: 'whatsapp' | 'manual';
  status: InquiryStatus;
  lastContactDate: string; // e.g. "12 min ago" or "2026-03-08"
  createdAt: string;
  notes?: string;
}

export interface AgencyService {
  id: string;
  name: string;
  description: string;
  startingPrice: number;
  turnaroundTime?: string; // e.g. "2-3 weeks"
  faqNotes?: string;
  isActive: boolean;
}

// Backward-compatibility aliases for shared inquiry domain
export type AgencyInquiryStatus = InquiryStatus;
export type AgencyInquiry = Inquiry;


/**
 * Read-only access status the backend reports per restaurant in /auth/me. It never contains amounts or payment details.
 * Always read it through the business it belongs to; never assume a funded or weekly state when it is missing.
 */
export interface AccessStatus {
  billing_mode: 'prepaid' | 'weekly' | 'monthly';
  trial_state: 'none' | 'active' | 'expired';
  wallet_state: 'not_applicable' | 'sufficient' | 'insufficient';
  new_ai_orders_permitted: boolean;
  paid_features_restricted: boolean;
  reason_code: string;
}
