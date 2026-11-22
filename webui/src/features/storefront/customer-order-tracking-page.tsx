import { ArrowLeftIcon, CheckIcon, LoaderCircleIcon, PhoneIcon } from "lucide-react"

import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { buttonClasses } from "@/components/ui/button-classes"
import { cn } from "@/lib/utils"

type OrderTrackingStatus =
  | "pending_confirmation"
  | "confirmed"
  | "preparing"
  | "ready"
  | "completed"
  | "cancelled"
  | "unknown"

type TrackingMobileTab = "menu" | "deals" | "cart"

type OrderTrackingStep = {
  id: OrderTrackingStatus
  label: string
  description?: string
  timestamp?: string
}

type TrackedOrderItem = {
  id: string
  name: string
  quantity: number
  unitPrice: number
}

type CustomerOrderTrackingPageProps = {
  orderId?: string
  status?: OrderTrackingStatus
  isDineIn?: boolean
  fulfillmentMode?: "delivery" | "pickup" | "dine_in"
  tableNumber?: string | null
  paymentStatus?: string | null
  paymentMethod?: string | null
  successTitle?: string
  successMessage?: string
  estimatedArrival?: string
  riderEtaLabel?: string
  riderEtaValue?: string
  mapImageUrl?: string
  deliveryAddress?: string
  trackingSteps?: OrderTrackingStep[]
  items?: TrackedOrderItem[]
  deliveryFee?: number
  discountAmount?: number
  totalAmount?: number
  tax?: number
  currencyLabel?: string
  /** The restaurant, shown on the slip, and its phone number for the Call button. */
  restaurantName?: string
  restaurantPhone?: string
  isOpeningWhatsApp?: boolean
  activeMobileTab?: TrackingMobileTab
  onWhatsAppConfirmation?: () => void
  onMobileTabChange?: (tab: TrackingMobileTab) => void
  className?: string
}

const DEFAULT_TRACKING_STEPS: OrderTrackingStep[] = [
  { id: "pending_confirmation", label: "Pending Confirmation", description: "Order received by restaurant" },
  { id: "confirmed", label: "Confirmed", description: "Restaurant confirmed your order" },
  { id: "preparing", label: "Preparing", description: "Kitchen is crafting your order" },
  { id: "ready", label: "Ready", description: "Order is ready and being served" },
  { id: "completed", label: "Completed", description: "Order completed successfully" },
]

const DINE_IN_TRACKING_STEPS: OrderTrackingStep[] = [
  { id: "pending_confirmation", label: "Order Received", description: "Order received by restaurant" },
  { id: "confirmed", label: "Confirmed", description: "Restaurant accepted your order." },
  { id: "preparing", label: "Preparing", description: "Kitchen is preparing your food." },
  { id: "ready", label: "Ready", description: "Your order is ready to be served." },
  { id: "completed", label: "Completed", description: "Order completed." },
]

const STATUS_ORDER: OrderTrackingStatus[] = ["pending_confirmation", "confirmed", "preparing", "ready", "completed"]

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

/** The one thing the customer wants to know: what is happening to my order right now, and what do I do next. */
function nextStepLine(status: OrderTrackingStatus, mode: "delivery" | "pickup" | "dine_in" | undefined): string | null {
  switch (status) {
    case "pending_confirmation":
      return "We have sent your order to the restaurant. You will see it confirmed here."
    case "confirmed":
      return "The restaurant has accepted your order and will start on it soon."
    case "preparing":
      return "Your order is being prepared."
    case "ready":
      return mode === "pickup" ? "Your order is ready. Collect it at the counter." : "Your order is ready and on its way to you."
    case "completed":
      return "Your order is complete. Enjoy your meal."
    case "cancelled":
      return "This order was cancelled. Call the restaurant if you have any questions."
    default:
      return null
  }
}

export function CustomerOrderTrackingPage({
  orderId = "",
  status = "pending_confirmation",
  isDineIn = false,
  fulfillmentMode,
  tableNumber,
  paymentStatus,
  paymentMethod,
  successTitle = "Order Received",
  successMessage = "Your order is being processed.",
  riderEtaLabel = "",
  riderEtaValue = "",
  mapImageUrl,
  deliveryAddress = "",
  trackingSteps = DEFAULT_TRACKING_STEPS,
  items = [],
  deliveryFee = 0,
  discountAmount = 0,
  totalAmount,
  tax = 0,
  currencyLabel = "Rs.",
  restaurantName,
  restaurantPhone,
  isOpeningWhatsApp = false,
  onWhatsAppConfirmation,
  onMobileTabChange,
  className,
}: CustomerOrderTrackingPageProps) {
  const isCancelled = status === "cancelled"
  const isUnknown = status === "unknown"
  const baseSteps = isDineIn
    ? status === "pending_confirmation"
      ? DINE_IN_TRACKING_STEPS
      : DINE_IN_TRACKING_STEPS.filter((s) => s.id !== "pending_confirmation")
    : trackingSteps
  const visibleTrackingSteps = isCancelled
    ? [{ id: "cancelled" as const, label: "Order Cancelled", description: "This order will not be prepared" }]
    : isUnknown
      ? [{ id: "unknown" as const, label: "Order Status Unavailable", description: "Please contact the restaurant" }]
      : baseSteps
  const currentStatusIndex = STATUS_ORDER.indexOf(status)
  const dineInTitle = isCancelled
    ? "Order Cancelled"
    : status === "completed"
      ? "Order Completed"
      : status === "ready"
        ? "Order Ready"
        : status === "preparing"
          ? "Preparing Food"
          : status === "confirmed"
            ? "Order Confirmed"
            : "Order Received"

  const dineInMessage = isCancelled
    ? "This order was cancelled by the restaurant."
    : status === "completed"
      ? "Order completed."
      : status === "ready"
        ? "Your order is ready to be served."
        : status === "preparing"
          ? "Kitchen is preparing your food."
          : status === "confirmed"
            ? "Restaurant accepted your order."
            : "Your order has been sent to the restaurant."

  const displayTitle = isDineIn
    ? dineInTitle
    : isCancelled
      ? "Order Cancelled"
      : status === "completed"
        ? "Order Completed"
        : status === "preparing"
          ? "Preparing Your Order"
          : status === "ready"
            ? "Order Ready"
            : successTitle

  const displayMessage = isDineIn
    ? dineInMessage
    : isCancelled
      ? "This order was cancelled by the restaurant."
      : status === "completed"
        ? "This order has been completed."
        : successMessage
  const nextStep = isDineIn ? null : nextStepLine(status, fulfillmentMode)
  const subtotal = items.reduce((total, item) => total + item.unitPrice * item.quantity, 0)
  const appliedDiscount = Math.min(Math.max(discountAmount, 0), subtotal)
  const total = Math.max(subtotal - appliedDiscount + deliveryFee + tax, 0)
  const phone = restaurantPhone?.trim()
  const rule = "border-b border-dashed border-line-strong"

  return (
    <div className={cn("min-h-svh bg-counter pb-8 text-ink", className)}>
      <main className="mx-auto w-full max-w-3xl px-4 py-5 lg:py-8">
        {onMobileTabChange ? (
          <Button className="-ml-4 mb-2" onClick={() => onMobileTabChange("menu")} type="button" variant="link">
            <ArrowLeftIcon aria-hidden="true" className="size-4" />
            Back to menu
          </Button>
        ) : null}

        <header className="mb-5">
          {restaurantName ? <p className="text-sm font-semibold text-ink-muted">{restaurantName}</p> : null}
          <h1 className={cn("text-2xl font-bold tracking-tight", isCancelled ? "text-danger" : "text-ink")}>{displayTitle}</h1>
          {isDineIn ? (
            <p className="mt-1">
              <Badge tone="accent">Table {tableNumber || ""}</Badge>
            </p>
          ) : null}
          <p className="mt-1 text-base text-ink-muted">{displayMessage}</p>
          {nextStep ? (
            <p className={cn("mt-3 rounded-control border px-4 py-3 text-lg font-semibold", isCancelled ? "border-danger/30 bg-danger-soft text-danger" : "border-accent/30 bg-accent-soft text-ink")} data-testid="next-step" role="status">
              {nextStep}
            </p>
          ) : null}
        </header>

        <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
          <section aria-label={isDineIn ? "Live Order Status" : "Order Tracking"} className="rounded-surface border border-line bg-paper p-4 sm:p-5">
            <h2 className="text-lg font-semibold">{isDineIn ? "Live Order Status" : "Order Tracking"}</h2>
            <p className="mb-4 mt-0.5 text-sm text-ink-muted">
              {isDineIn
                ? status === "ready"
                  ? "Ready to be served at your table"
                  : status === "preparing"
                    ? "Food is being prepared in the kitchen"
                    : status === "confirmed"
                      ? "Restaurant accepted your order"
                      : status === "completed"
                        ? "Order completed"
                        : "Order received by restaurant"
                : "Order status updates from the restaurant"}
            </p>

            <ol aria-label="Order status">
              {visibleTrackingSteps.map((step, index) => {
                const canonicalIndex = STATUS_ORDER.indexOf(step.id)
                const isCompleted = !isCancelled && canonicalIndex < currentStatusIndex
                const isCurrent = canonicalIndex === currentStatusIndex
                const isReached = isCancelled || (!isUnknown && canonicalIndex <= currentStatusIndex)
                const isLast = index === visibleTrackingSteps.length - 1

                return (
                  <li className="flex gap-3" key={step.id}>
                    <div className="flex flex-col items-center">
                      <span
                        aria-current={isCurrent ? "step" : undefined}
                        className={cn(
                          "flex size-7 shrink-0 items-center justify-center rounded-full border-2 text-sm font-bold",
                          isCancelled
                            ? "border-danger bg-danger text-white"
                            : isReached
                              ? "border-accent bg-accent text-on-accent"
                              : "border-line-strong bg-paper text-ink-subtle",
                          isCurrent && !isCancelled && "ring-4 ring-accent/20",
                        )}
                      >
                        {isCompleted ? <CheckIcon aria-hidden="true" className="size-4" strokeWidth={3} /> : <span aria-hidden="true">{isCancelled ? "×" : index + 1}</span>}
                      </span>
                      {!isLast ? <span aria-hidden="true" className={cn("my-1 min-h-6 w-0.5 flex-1", canonicalIndex < currentStatusIndex ? "bg-accent" : "bg-line")} /> : null}
                    </div>

                    <div className={cn("min-w-0 pt-0.5", !isLast && "pb-3")}>
                      <h3 className={cn("text-base", isReached ? "font-semibold text-ink" : "font-medium text-ink-muted")}>
                        {step.label}
                        {isCurrent && !isCancelled ? <span className="sr-only"> (current status)</span> : null}
                      </h3>
                      {step.timestamp || step.description ? (
                        <p className={cn("text-sm", isReached ? "text-ink-muted" : "text-ink-subtle")}>{step.timestamp ?? step.description}</p>
                      ) : null}
                    </div>
                  </li>
                )
              })}
            </ol>

            {!isDineIn && onWhatsAppConfirmation ? (
              <div className="mt-4 border-t border-line pt-4">
                <Button className="w-full" disabled={isOpeningWhatsApp} onClick={onWhatsAppConfirmation} type="button" variant="secondary">
                  {isOpeningWhatsApp ? <LoaderCircleIcon aria-hidden="true" className="size-5 animate-spin" /> : null}
                  {isOpeningWhatsApp ? "Opening WhatsApp..." : "WhatsApp Confirmation"}
                </Button>
              </div>
            ) : null}
          </section>

          <div className="flex flex-col gap-6">
            {!isDineIn && mapImageUrl ? (
              <section className="relative h-56 overflow-hidden rounded-surface border border-line bg-paper">
                <img alt="Delivery route map" className="size-full object-cover" src={mapImageUrl} />
                {riderEtaLabel || riderEtaValue ? (
                  <div className="absolute inset-x-3 bottom-3 rounded-control border border-line bg-paper p-3">
                    <p className="text-sm text-ink-muted">{riderEtaLabel}</p>
                    <p className="truncate text-base font-semibold text-ink">{riderEtaValue}</p>
                  </div>
                ) : null}
              </section>
            ) : null}

            {/* The order, as a slip: ruled rows, one total. Used only here. */}
            <section aria-label="Order Summary" className="rounded-surface border border-line-strong bg-paper">
              <div className={cn("flex items-baseline justify-between gap-3 px-4 py-3", rule)}>
                <h2 className="text-lg font-semibold">Order Summary</h2>
                {orderId ? <span className="text-base font-bold tabular-nums">{orderId}</span> : null}
              </div>
              <ul className="px-4">
                {items.map((item) => (
                  <li className={cn("flex items-start justify-between gap-4 py-2.5 text-base", rule)} key={item.id}>
                    <span className="min-w-0 text-ink">
                      <span className="tabular-nums">{item.quantity}</span>
                      <span aria-hidden="true">x </span>
                      <span>{item.name}</span>
                    </span>
                    <span className="shrink-0 font-semibold tabular-nums">{formatMoney(item.unitPrice * item.quantity, currencyLabel)}</span>
                  </li>
                ))}
              </ul>

              <dl className="space-y-2 px-4 py-3 text-base">
                <div className="flex justify-between gap-4">
                  <dt className="text-ink-muted">Subtotal</dt>
                  <dd className="tabular-nums">{formatMoney(subtotal, currencyLabel)}</dd>
                </div>
                {appliedDiscount > 0 ? (
                  <div className="flex justify-between gap-4 text-success">
                    <dt>Discount</dt>
                    <dd className="tabular-nums">- {formatMoney(appliedDiscount, currencyLabel)}</dd>
                  </div>
                ) : null}
                {isDineIn ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Dine-In</dt>
                    <dd className="font-medium text-success">Included</dd>
                  </div>
                ) : fulfillmentMode === "pickup" ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Pickup</dt>
                    <dd className="font-medium text-success">Included</dd>
                  </div>
                ) : (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Delivery Fee</dt>
                    <dd className="tabular-nums">{formatMoney(deliveryFee, currencyLabel)}</dd>
                  </div>
                )}
                {tax > 0 ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Tax</dt>
                    <dd className="tabular-nums">{formatMoney(tax, currencyLabel)}</dd>
                  </div>
                ) : null}
                <div className="flex items-baseline justify-between gap-4 border-t-2 border-ink pt-3 text-xl font-bold">
                  <dt>Total</dt>
                  <dd className="tabular-nums">{formatMoney(totalAmount ?? (isDineIn ? subtotal - appliedDiscount + tax : total), currencyLabel)}</dd>
                </div>
                {isDineIn ? (
                  <>
                    <div className="flex justify-between gap-4 border-t border-dashed border-line-strong pt-3 text-sm">
                      <dt className="text-ink-muted">Payment</dt>
                      <dd className="font-semibold">{paymentMethod === "bank_transfer" ? "Bank Transfer" : "Pay at Table"}</dd>
                    </div>
                    <div className="flex items-center justify-between gap-4 text-sm">
                      <dt className="text-ink-muted">Payment Status</dt>
                      <dd>
                        <Badge tone={paymentStatus === "paid" ? "success" : "warning"}>{paymentStatus === "paid" ? "Paid" : "Pending"}</Badge>
                      </dd>
                    </div>
                  </>
                ) : null}
              </dl>
            </section>

            {isDineIn ? (
              <section className="rounded-surface border border-line bg-paper p-4">
                <h2 className="text-base font-semibold">Dine-In • Table {tableNumber || ""}</h2>
                <p className="mt-0.5 text-sm text-ink-muted">Food will be served directly to your table. Pay at your table or counter.</p>
              </section>
            ) : deliveryAddress ? (
              <section className="rounded-surface border border-line bg-paper p-4">
                <h2 className="text-base font-semibold">Delivery Address</h2>
                <p className="mt-0.5 text-base text-ink-muted">{deliveryAddress}</p>
              </section>
            ) : null}

            {phone ? (
              <a className={buttonClasses("secondary", "default", "w-full")} href={`tel:${phone.replace(/[^\d+]/g, "")}`}>
                <PhoneIcon aria-hidden="true" className="size-4" />
                Call {restaurantName || "the restaurant"}
              </a>
            ) : null}
          </div>
        </div>
      </main>
    </div>
  )
}

export type {
  CustomerOrderTrackingPageProps,
  OrderTrackingStatus,
  OrderTrackingStep,
  TrackedOrderItem,
  TrackingMobileTab,
}
