/**
 * Phase 8: the storefront's view of the restaurant's online ordering, exactly as the server reported it in the menu
 * (`restaurant.onlineOrdering`, Phase 7). The server still decides every order: a stale menu only means the order is refused
 * with ONLINE_ORDERING_PAUSED and the menu is re-read. When the field is missing (older backend, or the policy is off) ordering
 * is treated as open — the server enforces anyway, so the page never invents a pause and never grants an order.
 * The text shown is the server's customer-safe message: never anything about the restaurant's wallet or billing.
 */
export type OnlineOrdering = { tableQr?: boolean; web?: boolean; pausedMessage?: string | null }

export const ONLINE_ORDERING_PAUSED_FALLBACK =
  "This restaurant is not taking online orders right now. Please contact the restaurant directly."

/** The message to show when new orders of this visitor's channel (dine-in table QR, or web delivery/pickup) are paused, else null. */
export function onlineOrderingPausedMessage(
  onlineOrdering: OnlineOrdering | null | undefined,
  isDineIn: boolean,
): string | null {
  if (!onlineOrdering || typeof onlineOrdering !== "object") return null
  const open = isDineIn ? onlineOrdering.tableQr : onlineOrdering.web
  if (open !== false) return null
  const message = typeof onlineOrdering.pausedMessage === "string" ? onlineOrdering.pausedMessage.trim() : ""
  return message !== "" ? message : ONLINE_ORDERING_PAUSED_FALLBACK
}
