/**
 * What the order tracking page says, by order type. The same status means different things to the customer: "ready" is
 * something to collect at the counter for pickup, something on its way for delivery and something coming to the table for
 * dine-in. Plain sentence-case English, written from the customer's side.
 */
export type TrackingMode = "delivery" | "pickup" | "dine_in" | undefined | null
export type StepStatus = "pending_confirmation" | "confirmed" | "preparing" | "ready" | "completed"

export interface TrackingStepCopy {
  id: StepStatus
  label: string
  description: string
  timestamp?: string
}

const kind = (mode: TrackingMode): "delivery" | "pickup" | "dine_in" => (mode === "pickup" ? "pickup" : mode === "dine_in" ? "dine_in" : "delivery")

/** The five steps an order passes through, worded for this kind of order. */
export function trackingStepsFor(mode: TrackingMode): TrackingStepCopy[] {
  const type = kind(mode)

  return [
    { id: "pending_confirmation", label: "Order received", description: "The restaurant has your order" },
    { id: "confirmed", label: "Confirmed", description: "The restaurant accepted your order" },
    { id: "preparing", label: "Being prepared", description: "The kitchen is making your food" },
    type === "pickup"
      ? { id: "ready", label: "Ready to collect", description: "Your order is waiting at the counter" }
      : type === "dine_in"
        ? { id: "ready", label: "Ready to serve", description: "Your order is ready to be served." }
        : { id: "ready", label: "Ready for delivery", description: "Your order is packed and will be on its way soon" },
    type === "pickup"
      ? { id: "completed", label: "Collected", description: "You have collected your order" }
      : type === "dine_in"
        ? { id: "completed", label: "Served", description: "Your order has been served" }
        : { id: "completed", label: "Delivered", description: "Your order has arrived" },
  ]
}

/** The big heading at the top of the page. `fallback` is the title the app gave for an order that has just been placed. */
export function trackingHeading(status: string, mode: TrackingMode, fallback: string): string {
  const type = kind(mode)

  switch (status) {
    case "cancelled":
      return "Order cancelled"
    case "preparing":
      return type === "dine_in" ? "Preparing your food" : "Preparing your order"
    case "ready":
      return type === "pickup" ? "Ready to collect" : type === "dine_in" ? "Your order is ready" : "Ready for delivery"
    case "completed":
      return type === "pickup" ? "Order collected" : type === "dine_in" ? "Order served" : "Order delivered"
    default:
      return fallback
  }
}

/** The line under the heading when the status is final or the order is cancelled. Otherwise the app's own message is used. */
export function trackingMessage(status: string, mode: TrackingMode, fallback: string): string {
  const type = kind(mode)

  if (status === "cancelled") return "This order was cancelled by the restaurant."
  if (status === "completed") return type === "pickup" ? "You have collected this order." : type === "dine_in" ? "This order has been served." : "This order has been delivered."

  return fallback
}

/**
 * A web order paid online is not "received" by the restaurant in the usual sense until the payment is checked. While the payment is
 * waiting, being checked or rejected, the heading and the line under it say that, instead of "Order Received ... placed successfully".
 * Returns null when the normal wording applies (any other payment state, or an order the kitchen has already started on).
 */
export function paymentWaitCopy(status: string, paymentStatus: string | null | undefined): { title: string; message: string } | null {
  if (status !== "pending_confirmation") return null
  switch (paymentStatus) {
    case "awaiting_receipt":
      return { title: "Waiting for your payment", message: "Pay and send us the screenshot below so your order can be confirmed." }
    case "verification_pending":
      return { title: "We are checking your payment", message: "We have your screenshot. The restaurant starts your order as soon as the payment is confirmed." }
    case "rejected":
      return { title: "Payment needs to be sent again", message: "The restaurant could not confirm your payment. Please send a new screenshot." }
    default:
      return null
  }
}

/** The one thing the customer wants to know: what is happening to my order right now, and what do I do next. */
export function nextStepLine(status: string, mode: TrackingMode): string | null {
  const type = kind(mode)

  switch (status) {
    case "pending_confirmation":
      return "We have sent your order to the restaurant. You will see it confirmed here."
    case "confirmed":
      return "The restaurant has accepted your order and will start on it soon."
    case "preparing":
      return "Your order is being prepared."
    case "ready":
      return type === "pickup"
        ? "Your order is ready. Collect it at the counter."
        : type === "dine_in"
          ? "Your order is ready and is coming to your table."
          : "Your order is ready and will be on its way to you soon."
    case "completed":
      return type === "pickup"
        ? "You have collected your order. Enjoy your meal."
        : type === "dine_in"
          ? "Your order has been served. Enjoy your meal."
          : "Your order has been delivered. Enjoy your meal."
    case "cancelled":
      // The heading and the line above already say it was cancelled, so this line only says what to do.
      return "Please call the restaurant if you have any questions."
    default:
      return null
  }
}

/**
 * The four steps of the short progress shown on each order of a table visit. The kitchen steps (accepted and being prepared)
 * share one step here so the strip stays readable on a phone.
 */
export const TABLE_PROGRESS_STEPS: { id: "pending_confirmation" | "preparing" | "ready" | "completed"; label: string }[] = [
  { id: "pending_confirmation", label: "Received" },
  { id: "preparing", label: "In the kitchen" },
  { id: "ready", label: "Ready to serve" },
  { id: "completed", label: "Served" },
]

/** How many of the four steps are reached for a normalized status (see `normalizeTrackingStatus`). Cancelled and unknown are 0. */
export function tableProgressReached(status: string): number {
  switch (status) {
    case "pending_confirmation":
      return 1
    case "confirmed":
    case "preparing":
      return 2
    case "ready":
      return 3
    case "completed":
      return 4
    default:
      return 0
  }
}

/** The line a guest sees under a cancelled (rejected) order: the restaurant's reason when it gave a customer-safe one. */
export function cancellationReasonLine(reason: string | null | undefined): string {
  const text = reason?.trim()
  return text ? `Reason: ${text}` : "The restaurant could not accept this order."
}
