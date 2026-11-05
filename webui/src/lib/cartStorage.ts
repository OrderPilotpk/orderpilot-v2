import type { CustomerCartItem } from "@/features/storefront/customer-menu-page"
import type { StorefrontCatalog } from "@/lib/api"

/** A saved cart is thrown away after 12 hours. */
export const CART_TTL_MS = 12 * 60 * 60 * 1000

type StoredCart = { savedAt: number; items: CustomerCartItem[] }

/** Extra fields the app puts on cart lines (see App.tsx). */
type CartLine = CustomerCartItem & {
  isDeal?: boolean
  dealId?: string
  addOnIds?: string[]
  variantId?: string
}

export const cartStorageKey = (slug: string, table: string | null | undefined) =>
  `orderpilot:cart:v1:${slug}:${table || "web"}`

function storage(): Storage | null {
  try {
    return window.localStorage
  } catch {
    return null
  }
}

/** Saves the cart lines only. Never pass or store name, phone or address. */
export function saveCart(slug: string, table: string | null | undefined, items: CustomerCartItem[], now = Date.now()) {
  try {
    const value: StoredCart = { savedAt: now, items }
    storage()?.setItem(cartStorageKey(slug, table), JSON.stringify(value))
  } catch {
    // private mode or storage full: the cart simply stays in memory
  }
}

export function clearCart(slug: string, table: string | null | undefined) {
  try {
    storage()?.removeItem(cartStorageKey(slug, table))
  } catch {
    // ignore
  }
}

/** Returns the saved cart lines, or [] if missing, corrupt or older than 12 hours. */
export function loadCart(slug: string, table: string | null | undefined, now = Date.now()): CustomerCartItem[] {
  const key = cartStorageKey(slug, table)
  try {
    const raw = storage()?.getItem(key)
    if (!raw) return []
    const parsed = JSON.parse(raw) as Partial<StoredCart>
    if (
      typeof parsed.savedAt !== "number" ||
      !Array.isArray(parsed.items) ||
      now - parsed.savedAt > CART_TTL_MS
    ) {
      storage()?.removeItem(key)
      return []
    }
    return parsed.items.filter(
      (item): item is CustomerCartItem =>
        Boolean(item) &&
        typeof item.id === "string" &&
        typeof item.productId === "string" &&
        typeof item.price === "number" &&
        typeof item.quantity === "number" &&
        item.quantity >= 1,
    )
  } catch {
    clearCart(slug, table)
    return []
  }
}

/**
 * Checks restored lines against the fresh catalog: lines whose product/deal (or
 * chosen size/extra) no longer exists are dropped, and the others are re-priced
 * from the catalog. `changed` is true if anything was dropped or a price moved,
 * so the caller can ask the customer to review the cart instead of silently
 * charging a different price.
 */
export function reconcileCartWithCatalog(
  items: CustomerCartItem[],
  catalog: Pick<StorefrontCatalog, "products" | "deals">,
): { items: CustomerCartItem[]; changed: boolean } {
  let changed = false
  const next: CustomerCartItem[] = []

  for (const item of items as CartLine[]) {
    if (item.isDeal || item.dealId) {
      const deal = catalog.deals.find((candidate) => candidate.id === (item.dealId || item.productId))
      if (!deal || deal.price === undefined) {
        changed = true
        continue
      }
      if (deal.price !== item.price) changed = true
      next.push({ ...item, price: deal.price })
      continue
    }

    const product = catalog.products.find((candidate) => candidate.id === item.productId)
    if (!product) {
      changed = true
      continue
    }

    let unit = product.price
    if (item.variantId) {
      const variant = product.variants?.find((candidate) => candidate.id === item.variantId)
      if (!variant) {
        changed = true
        continue
      }
      unit = variant.price
    }

    let addOnTotal = 0
    let addOnMissing = false
    for (const addOnId of item.addOnIds ?? []) {
      const addOn = product.addOns?.find((candidate) => candidate.id === addOnId)
      if (!addOn) {
        addOnMissing = true
        break
      }
      addOnTotal += addOn.price
    }
    if (addOnMissing) {
      changed = true
      continue
    }

    const price = unit + addOnTotal
    if (price !== item.price) changed = true
    next.push({ ...item, price })
  }

  return { items: next, changed }
}
