export type CheckoutAttemptSnapshot = {
  tableNumber: string
  tableToken: string
  customerName: string
  customerPhone: string
  paymentMethod: string
  fulfillmentType?: "delivery" | "pickup" | "dine_in"
  deliveryAddress?: string
  /** Optional note for the whole order; editing it starts a new attempt. */
  notes?: string
  items: unknown[]
}

export type CheckoutAttemptState = {
  fingerprint: string | null
  idempotencyKey: string | null
}

/**
 * Identity is part of the order payload, so editing it starts a new logical
 * attempt. Transient errors and React re-renders keep the same fingerprint and
 * therefore keep the same idempotency key.
 */
export function checkoutAttemptFingerprint(snapshot: CheckoutAttemptSnapshot): string {
  return JSON.stringify(snapshot)
}

export function ensureCheckoutAttemptKey(
  state: CheckoutAttemptState,
  snapshot: CheckoutAttemptSnapshot,
): CheckoutAttemptState {
  const fingerprint = checkoutAttemptFingerprint(snapshot)

  if (state.idempotencyKey && state.fingerprint === fingerprint) {
    return state
  }

  return {
    fingerprint,
    idempotencyKey: crypto.randomUUID(),
  }
}
