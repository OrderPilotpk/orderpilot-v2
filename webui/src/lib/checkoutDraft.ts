/**
 * What a web customer has typed on the checkout page, kept on this device per restaurant so a refresh does not lose it: the
 * Delivery / Pick-up choice, name, phone and the order note. Never payment details, and never anything from a table (dine-in)
 * visit: the callers do not use this for dine-in. A draft is thrown away after 12 hours.
 */
export const CHECKOUT_DRAFT_TTL_MS = 12 * 60 * 60 * 1000

export type CheckoutDraft = {
  mode?: "delivery" | "pickup"
  fullName?: string
  phone?: string
  note?: string
}

const LIMITS = { fullName: 180, phone: 32, note: 500 } as const

export const checkoutDraftKey = (slug: string) => `op:checkout:${slug}`

function storage(): Storage | null {
  try {
    return window.localStorage
  } catch {
    return null
  }
}

/** The saved draft, or null when there is none, it is too old or it is not the shape we wrote. Nothing stored is trusted. */
export function loadCheckoutDraft(slug: string, now = Date.now()): CheckoutDraft | null {
  if (!slug) return null
  const key = checkoutDraftKey(slug)
  try {
    const raw = storage()?.getItem(key)
    if (!raw) return null
    const parsed = JSON.parse(raw) as unknown
    if (!parsed || typeof parsed !== "object") throw new Error("bad shape")
    const value = parsed as Record<string, unknown>
    if (typeof value.savedAt !== "number" || now - value.savedAt > CHECKOUT_DRAFT_TTL_MS || value.savedAt > now + 60_000) {
      storage()?.removeItem(key)
      return null
    }
    const draft: CheckoutDraft = {}
    if (value.mode === "delivery" || value.mode === "pickup") draft.mode = value.mode
    for (const field of ["fullName", "phone", "note"] as const) {
      const text = value[field]
      if (typeof text === "string" && text !== "") draft[field] = text.slice(0, LIMITS[field])
    }
    return Object.keys(draft).length ? draft : null
  } catch {
    try {
      storage()?.removeItem(key)
    } catch {
      // ignore
    }
    return null
  }
}

/** Merges the given fields into the saved draft. A field set to "" is removed; an empty draft removes the entry. */
export function saveCheckoutDraft(slug: string, patch: CheckoutDraft, now = Date.now()): void {
  if (!slug) return
  try {
    const next: CheckoutDraft = { ...(loadCheckoutDraft(slug, now) ?? {}), ...patch }
    for (const field of ["fullName", "phone", "note"] as const) {
      if (!next[field]) delete next[field]
    }
    const key = checkoutDraftKey(slug)
    if (Object.keys(next).length === 0) storage()?.removeItem(key)
    else storage()?.setItem(key, JSON.stringify({ ...next, savedAt: now }))
  } catch {
    // private mode or storage full: the draft simply is not kept
  }
}

export function clearCheckoutDraft(slug: string): void {
  if (!slug) return
  try {
    storage()?.removeItem(checkoutDraftKey(slug))
  } catch {
    // ignore
  }
}
