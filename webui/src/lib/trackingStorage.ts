/**
 * Order tracking credentials, kept so a customer can reopen the status page
 * after closing the tab. Only the tracking token is stored (never name, phone
 * or address), and entries expire after 7 days.
 */
export const TRACKING_TTL_MS = 7 * 24 * 60 * 60 * 1000

const trackingKey = (orderId: string) => `orderpilot:tracking:${orderId}`
const lastOrderKey = (slug: string) => `orderpilot:last-order:${slug}`

function safeLocal(): Storage | null {
  try {
    return window.localStorage
  } catch {
    return null
  }
}

function safeSession(): Storage | null {
  try {
    return window.sessionStorage
  } catch {
    return null
  }
}

export function saveOrderTracking(slug: string, orderId: string, token: string, now = Date.now()) {
  const local = safeLocal()
  if (local) {
    try {
      local.setItem(trackingKey(orderId), JSON.stringify({ token, savedAt: now }))
      if (slug) local.setItem(lastOrderKey(slug), orderId)
      return
    } catch {
      // storage full or blocked: fall back to the old per-tab behaviour below
    }
  }
  try {
    safeSession()?.setItem(trackingKey(orderId), token)
  } catch {
    // nothing else we can do
  }
}

/** Returns the stored tracking token, or "" if missing or older than 7 days. */
export function readOrderTrackingToken(orderId: string, now = Date.now()): string {
  if (!orderId) return ""
  const local = safeLocal()
  try {
    const raw = local?.getItem(trackingKey(orderId))
    if (raw) {
      const parsed = JSON.parse(raw) as { token?: unknown; savedAt?: unknown }
      if (
        typeof parsed.token === "string" &&
        typeof parsed.savedAt === "number" &&
        now - parsed.savedAt <= TRACKING_TTL_MS
      ) {
        return parsed.token
      }
      local?.removeItem(trackingKey(orderId))
    }
  } catch {
    try {
      local?.removeItem(trackingKey(orderId))
    } catch {
      // ignore
    }
  }
  // Entries written before this change live in sessionStorage as a bare token.
  try {
    return safeSession()?.getItem(trackingKey(orderId)) || ""
  } catch {
    return ""
  }
}

/** Order id of this restaurant's most recent order, if its tracking entry is still valid. */
export function getLastTrackedOrderId(slug: string, now = Date.now()): string {
  if (!slug) return ""
  try {
    const orderId = safeLocal()?.getItem(lastOrderKey(slug)) || ""
    if (!orderId) return ""
    if (readOrderTrackingToken(orderId, now)) return orderId
    safeLocal()?.removeItem(lastOrderKey(slug))
  } catch {
    // ignore
  }
  return ""
}
