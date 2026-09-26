export type StorefrontCatalog = {
  restaurant: {
    id: string
    name: string
    slug: string
    phone: string
    currency: string
    currencyLabel: string
    address: string
    rating: number
    isOpen: boolean
    imageUrl: string
    heroImageUrl: string
    deliveryFee: number
    minOrder: number
    tableOrderingEnabled: boolean
    paymentMethods?: Array<{
      code: string
      name: string
      details?: string
      requires_receipt?: boolean
    }>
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
    imageUrl: string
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
    imageUrl: string
    products?: Array<{
      id: string
      name: string
      quantity?: number
    }>
  }>
}

export type PlaceOrderPayload = {
  table_number: string
  token: string
  items: Array<{
    menu_item_id?: string | null
    menu_deal_id?: string | null
    quantity: number
    variant_id?: string | null
    add_on_ids?: string[]
    special_instructions?: string | null
  }>
  customer_name?: string
  customer_phone?: string
  notes?: string
  payment_method?: string
  idempotency_key?: string
}

export type PlaceOrderResponse = {
  id: string
  orderNumber: string
  status: string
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
  total: number
  paymentMethod: string
  placedAt: string
  createdAt: string
}

export type OrderStatusResponse = PlaceOrderResponse

const API_BASE = import.meta.env.VITE_API_URL || "http://127.0.0.1:8000/api/v1/storefront"

export async function fetchStorefrontMenu(slug: string): Promise<StorefrontCatalog> {
  const res = await fetch(`${API_BASE}/${slug}/menu`)
  if (!res.ok) {
    throw new Error(`Failed to load store catalog (${res.status})`)
  }
  const json = await res.json()
  return json.data
}

export async function placeStorefrontOrder(
  slug: string,
  payload: PlaceOrderPayload,
): Promise<PlaceOrderResponse> {
  const res = await fetch(`${API_BASE}/${slug}/orders`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(payload),
  })

  const json = await res.json()

  if (!res.ok) {
    throw new Error(json.message || `Order failed (${res.status})`)
  }

  return json.data
}

export async function fetchOrderStatus(orderId: string, trackingToken?: string): Promise<OrderStatusResponse> {
  const headers: Record<string, string> = {}
  if (trackingToken) {
    headers["X-Order-Tracking-Token"] = trackingToken
  }
  const url = `${API_BASE}/orders/${orderId}/status${trackingToken ? `?token=${encodeURIComponent(trackingToken)}` : ""}`
  const res = await fetch(url, { headers })

  if (!res.ok) {
    throw new Error(`Failed to fetch order status (${res.status})`)
  }

  const json = await res.json()
  return json.data
}
