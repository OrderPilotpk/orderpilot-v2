/** One delivery area the restaurant serves, with its fee (set in the dashboard under Settings, Delivery zones). */
export type StorefrontDeliveryZone = { name: string; fee: number; minOrder?: number | null }

export type StorefrontPaymentMethod = {
  code: string
  name: string
  details?: string
  account_title?: string
  account_number?: string
  bank_name?: string
  iban?: string
  requires_receipt?: boolean
}

/** Where to send an online payment, as the order status gives it (null once verified, and for cash). */
export type PaymentInstructions = {
  methodName: string
  accountTitle?: string | null
  accountNumber?: string | null
  bankName?: string | null
  iban?: string | null
  instructions?: string | null
}

export type StorefrontCatalog = {
  /** The restaurant's look (accent, heading and body font, corners). Optional and validated field by field in lib/theme.ts. */
  theme?: unknown
  /** Slider banner addresses the owner chose (or the restaurant's old cover); empty means the storefront's default picture. */
  banners?: string[]
  /** The announcement bar text; null or absent means no bar. */
  announcement?: { text: string } | null
  restaurant: {
    id: string
    name: string
    slug: string
    phone: string
    currency: string
    currencyLabel: string
    address: string
    rating?: number | null
    isOpen: boolean
    imageUrl?: string | null
    heroImageUrl?: string | null
    deliveryFee: number
    minOrder: number
    tableOrderingEnabled: boolean
    /** Phase 7: which public channels take new orders right now (server decision; missing = open, the server enforces). */
    onlineOrdering?: { tableQr?: boolean; web?: boolean; pausedMessage?: string | null }
    deliveryEnabled?: boolean
    takeawayEnabled?: boolean
    /** The areas the restaurant delivers to, with fees. Empty or missing: the customer just types an address. */
    deliveryZones?: StorefrontDeliveryZone[]
    /** Only what the web menu may offer right now; the owner can switch the online methods off, then only `cod` remains. */
    paymentMethods?: StorefrontPaymentMethod[]
    webOnlinePayments?: boolean
    paymentInstructions?: string | null
    bankDetails: {
      bankName: string
      accountTitle: string
      accountNumber: string
      iban: string
    } | null
  }
  categories: Array<{
    id: string
    name: string
    itemCount: number
  }>
  products: Array<{
    id: string
    categoryId: string
    name: string
    description: string
    price: number
    imageUrl?: string | null
    badge?: string | null
    variations?: string[] | null
    variants?: Array<{ id: string; name: string; price: number }>
    addOns?: Array<{ id: string; name: string; price: number }>
  }>
  deals: Array<{
    id: string
    title: string
    description: string
    price?: number
    originalPrice?: number
    badge?: string
    imageUrl?: string | null
    products?: Array<{
      id: string
      name: string
      quantity?: number
    }>
  }>
}

export type PlaceOrderPayload = {
  table_number?: string
  table_token?: string
  fulfillment_type?: "delivery" | "pickup"
  items: Array<{
    menu_item_id?: string | null
    menu_deal_id?: string | null
    quantity: number
    expected_unit_price?: number
    variant_id?: string | null
    add_on_ids?: string[]
    special_instructions?: string | null
  }>
  customer_name?: string
  customer_phone?: string
  delivery_address?: string
  area?: string
  notes?: string
  payment_method?: string
  idempotency_key?: string
}

export type PlaceOrderResponse = {
  id: string
  orderNumber: string
  status: string
  fulfillmentType?: string
  paymentStatus?: string
  tableNumber: string
  trackingToken?: string
  items: Array<{
    name: string
    quantity: number
    unitPrice: number
    lineTotal: number
    variant?: string | null
    addOns: Array<{ id: string; name: string; price: number }>
    specialInstructions?: string | null
  }>
  subtotal: number
  deliveryFee?: number
  discount?: number
  deliveryAddress?: string | null
  area?: string | null
  total: number
  paymentMethod?: string
  placedAt: string
  createdAt: string
  tableSession?: { id: string; tableNumber: string; status: string; token: string }
}

export type TableSessionHubItem = { name: string; quantity: number; variant?: string | null; addOns: Array<{ name: string | null }>; specialInstructions?: string | null }
export type TableSessionHubOrder = { id: string; orderNumber: string; status: string; paymentStatus: string; paymentMethod: string; placedAt?: string | null; total: number; items: TableSessionHubItem[]; cancellationReason?: string | null }
export type TableSessionServiceRequest = { id: string; type: "call_waiter" | "request_bill"; status: "requested" | "acknowledged" | "resolved"; reason?: string | null; requestedAt?: string | null; acknowledgedAt?: string | null; resolvedAt?: string | null }
export type TableOrderRequest = { id:string; orderId:string; type:"change_order"|"cancel_order"; status:"requested"|"acknowledged"|"rejected"|"resolved"; reasonCode?:string|null; customerNote?:string|null; rejectionReason?:string|null; resolutionNote?:string|null; requestedAt?:string|null; acknowledgedAt?:string|null; rejectedAt?:string|null; resolvedAt?:string|null; createdAt?:string|null }
export type TableSessionHubResponse = { session: { id: string; tableNumber: string; status: string; openedAt?: string | null; lastActivityAt?: string | null }; orders: TableSessionHubOrder[]; bill?: { tableTotal: number; amountPaid: number; amountDue: number }; requests?: TableSessionServiceRequest[]; orderRequests?: TableOrderRequest[] }
export type TableSessionResolveResponse = { state: "available" | "active_authorized" | "active_requires_recovery"; tableNumber?: string; session?: { id: string; tableNumber: string; status: string; lastActivityAt: string } }

export type OrderStatusResponse = PlaceOrderResponse & {
  /** Why the restaurant could not accept a cancelled order (customer-safe preset only; null otherwise). */
  cancellationReason?: string | null
  paymentRejectionReason?: string | null
  paymentInstructions?: PaymentInstructions | null
}

export type TableQrValidationResponse = {
  valid: true
  table: string
}

export class StorefrontApiError extends Error {
  readonly status?: number
  readonly code?: string
  /** Extra facts the server sent with the error (for TRIAL_EXPIRED: the restaurant name and OrderPilot's contact). */
  readonly details?: Record<string, unknown>

  constructor(message: string, status?: number, code?: string, details?: Record<string, unknown>) {
    super(message)
    this.status = status
    this.code = code
    this.details = details
    this.name = "StorefrontApiError"
  }
}

/** What the customer sees when the server says "too many requests" (HTTP 429), instead of the server's raw "Too Many Attempts.". */
export const TOO_MANY_TRIES_MESSAGE = "Too many tries in a row. Please wait a minute and try again."
export const TOO_MANY_RECEIPTS_MESSAGE = "Too many tries in a row. Please wait a minute and send the screenshot again."

function errorDetails(json: unknown): Record<string, unknown> | undefined {
  const details = (json as { error?: { details?: unknown } } | null)?.error?.details
  return details && typeof details === "object" && !Array.isArray(details) ? (details as Record<string, unknown>) : undefined
}

const API_BASE = import.meta.env.VITE_API_URL || "http://127.0.0.1:8000/api/v1/storefront"

function storefrontHeaders(extra: Record<string, string> = {}): Record<string, string> {
  const hostname = typeof window !== "undefined" ? window.location.hostname : ""
  return {
    ...(hostname ? { "X-Storefront-Host": hostname } : {}),
    ...extra,
  }
}

export async function resolveStorefrontHost(): Promise<string> {
  const res = await fetch(`${API_BASE}/resolve`, { headers: storefrontHeaders() })
  const json = await res.json().catch(() => ({}))
  if (!res.ok || !json.data?.slug) {
    throw new StorefrontApiError("Restaurant not found or inactive", res.status || 404)
  }
  return String(json.data.slug)
}

export async function fetchStorefrontMenu(slug: string): Promise<StorefrontCatalog> {
  let res: Response
  try {
    res = await fetch(`${API_BASE}/${encodeURIComponent(slug)}/menu`, { headers: storefrontHeaders() })
  } catch {
    throw new StorefrontApiError("Storefront service is temporarily unavailable.")
  }
  if (!res.ok) {
    const json = await res.json().catch(() => ({}))
    throw new StorefrontApiError(
      json?.error?.message || `Failed to load store catalog (${res.status})`,
      res.status,
      json?.error?.code,
      errorDetails(json),
    )
  }
  const json = await res.json()
  return json.data
}

export async function validateTableQr(
  slug: string,
  table: string,
  tableToken: string,
): Promise<TableQrValidationResponse> {
  const params = new URLSearchParams({ table, table_token: tableToken })
  const res = await fetch(`${API_BASE}/${encodeURIComponent(slug)}/table/validate?${params.toString()}`, {
    headers: storefrontHeaders(),
  })
  const json = await res.json().catch(() => ({}))

  if (!res.ok) {
    // The API sends { error: { code, message } }; keep the code so the page can say why.
    throw new StorefrontApiError(
      json.error?.message || json.message || "This table QR is no longer active.",
      res.status,
      json.error?.code,
      errorDetails(json),
    )
  }

  return json.data
}

export async function placeStorefrontOrder(
  slug: string,
  payload: PlaceOrderPayload,
  tableSessionToken?: string,
): Promise<PlaceOrderResponse> {
  const res = await fetch(`${API_BASE}/${encodeURIComponent(slug)}/orders`, {
    method: "POST",
    headers: storefrontHeaders({ "Content-Type": "application/json", ...(tableSessionToken ? { "X-Table-Session-Token": tableSessionToken } : {}) }),
    body: JSON.stringify(payload),
  })

  const json = await res.json()

  if (!res.ok) {
    throw new StorefrontApiError(
      res.status === 429 ? TOO_MANY_TRIES_MESSAGE : json.error?.message || json.message || `Order failed (${res.status})`,
      res.status,
      json.error?.code || json.code,
      errorDetails(json),
    )
  }

  return json.data
}

export async function placeWebStorefrontOrder(slug: string, payload: PlaceOrderPayload): Promise<PlaceOrderResponse> {
  const res = await fetch(`${API_BASE}/${encodeURIComponent(slug)}/web-orders`, {
    method: "POST", headers: storefrontHeaders({ "Content-Type": "application/json" }), body: JSON.stringify(payload),
  })
  const json = await res.json().catch(() => ({}))
  if (!res.ok) throw new StorefrontApiError(res.status === 429 ? TOO_MANY_TRIES_MESSAGE : json.error?.message || json.message || `Order failed (${res.status})`, res.status, json.error?.code || json.code, errorDetails(json))
  return json.data
}

export async function fetchStorefrontDeliveryQuote(slug: string, deliveryAddress: string, area?: string) {
  const res = await fetch(`${API_BASE}/${encodeURIComponent(slug)}/delivery-quote`, { method: "POST", headers: storefrontHeaders({ "Content-Type": "application/json" }), body: JSON.stringify({ delivery_address: deliveryAddress, area }) })
  const json = await res.json().catch(() => ({}))
  if (!res.ok) throw new StorefrontApiError(json.error?.message || "Delivery is unavailable for this address.", res.status, json.error?.code, errorDetails(json))
  return json.data as { deliverable: boolean; fee: number; area?: string | null; minimumOrder?: number | null }
}

export async function resolveTableSession(slug: string, table: string, tableToken: string, sessionToken?: string): Promise<TableSessionResolveResponse> {
  const res = await fetch(`${API_BASE}/${encodeURIComponent(slug)}/table/session/resolve`, { method: "POST", headers: storefrontHeaders({ "Content-Type": "application/json", ...(sessionToken ? { "X-Table-Session-Token": sessionToken } : {}) }), body: JSON.stringify({ table_number: table, table_token: tableToken }) })
  const json = await res.json().catch(() => ({}))
  if (!res.ok) throw new StorefrontApiError(json.error?.message || "Unable to resolve table visit.", res.status, json.error?.code, errorDetails(json))
  return json.data
}

export async function fetchTableSessionHub(slug: string, table: string, sessionToken: string): Promise<TableSessionHubResponse> {
  const res = await fetch(`${API_BASE}/${encodeURIComponent(slug)}/table/session?table_number=${encodeURIComponent(table)}`, { headers: storefrontHeaders({ "X-Table-Session-Token": sessionToken }) })
  const json = await res.json().catch(() => ({}))
  if (!res.ok) throw new StorefrontApiError(json.error?.message || "This table visit is no longer active.", res.status, json.error?.code, errorDetails(json))
  return json.data
}

export async function createTableServiceRequest(slug: string, table: string, type: TableSessionServiceRequest["type"], sessionToken: string, reason?: string): Promise<TableSessionServiceRequest> {
  const res = await fetch(`${API_BASE}/${encodeURIComponent(slug)}/table/session/requests`, { method: "POST", headers: storefrontHeaders({ "Content-Type": "application/json", "X-Table-Session-Token": sessionToken }), body: JSON.stringify({ table_number: table, type, ...(reason ? { reason } : {}) }) })
  const json = await res.json().catch(() => ({}))
  if (!res.ok) throw new StorefrontApiError(json.error?.message || "Unable to notify restaurant staff.", res.status, json.error?.code)
  return json.data
}
export async function createTableOrderRequest(slug:string, table:string, orderId:string, type:TableOrderRequest["type"], token:string, fields:{customer_note?:string;reason_code?:string}={}):Promise<TableOrderRequest>{const res=await fetch(`${API_BASE}/${encodeURIComponent(slug)}/table/session/order-requests`,{method:"POST",headers:storefrontHeaders({"Content-Type":"application/json","X-Table-Session-Token":token}),body:JSON.stringify({table_number:table,order_id:orderId,type,...fields})});const json=await res.json().catch(()=>({}));if(!res.ok)throw new StorefrontApiError(json.error?.message||"Unable to send request.",res.status,json.error?.code);return json.data}

export async function fetchOrderStatus(orderId: string, trackingToken?: string): Promise<OrderStatusResponse> {
  const headers: Record<string, string> = {}
  if (trackingToken) {
    headers["X-Order-Tracking-Token"] = trackingToken
  }
  const url = `${API_BASE}/orders/${orderId}/status`
  const res = await fetch(url, { headers: storefrontHeaders(headers) })

  if (!res.ok) {
    throw new StorefrontApiError(
      res.status === 404 ? "Order not found or tracking link is invalid." : `Failed to fetch order status (${res.status})`,
      res.status,
    )
  }

  const json = await res.json()
  return json.data
}

/** Sends the customer's payment screenshot. Uses the order's tracking token, like the status call. */
export async function uploadPaymentReceipt(orderId: string, trackingToken: string, file: File): Promise<{ paymentStatus: string }> {
  const body = new FormData()
  body.append("receipt", file)
  let res: Response
  try {
    res = await fetch(`${API_BASE}/orders/${encodeURIComponent(orderId)}/payment-receipt`, {
      method: "POST",
      headers: storefrontHeaders({ "X-Order-Tracking-Token": trackingToken }),
      body,
    })
  } catch {
    throw new StorefrontApiError("We could not send your screenshot. Check your connection and try again.")
  }
  const json = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new StorefrontApiError(
      res.status === 429 ? TOO_MANY_RECEIPTS_MESSAGE : json.error?.message || json.message || (res.status === 404 ? "We could not find this order. Open the tracking link again." : `Upload failed (${res.status})`),
      res.status,
      json.error?.code || json.code,
      errorDetails(json),
    )
  }
  return json.data
}
