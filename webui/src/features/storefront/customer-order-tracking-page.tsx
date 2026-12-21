import { useEffect, useState, type ReactNode } from "react"
import {
  ArrowLeftIcon,
  CheckCircle2Icon,
  CircleAlertIcon,
  CheckIcon,
  CopyIcon,
  LoaderCircleIcon,
  MessageCircleIcon,
  PhoneIcon,
  ReceiptTextIcon,
  ShoppingBagIcon,
  StoreIcon,
  TruckIcon,
  UserIcon,
  UtensilsIcon,
  WalletIcon,
  type LucideIcon,
} from "lucide-react"

import type { PaymentInstructions } from "@/lib/api"
import { isOnlineMethod, methodPaymentLine } from "@/lib/paymentMethods"
import { cn } from "@/lib/utils"
import { PaymentAccountDetails } from "./payment-account-details"
import { PaymentReceiptUpload } from "./payment-receipt-upload"
import { cancellationReasonLine, nextStepLine, paymentWaitCopy, trackingHeading, trackingMessage, trackingStepsFor } from "./trackingCopy"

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
  /** Why the restaurant could not accept a cancelled order (null when it gave no customer-safe reason). */
  cancellationReason?: string | null
  /** Online payments: why the restaurant could not confirm it, and where to send the money (null once verified). */
  paymentRejectionReason?: string | null
  paymentInstructions?: PaymentInstructions | null
  /** Sends the payment screenshot; it rejects with a plain message when the server refuses it. */
  onUploadReceipt?: (file: File) => Promise<void>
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
  /** Optional extras: each row or button appears only when its value is given. */
  restaurantWhatsapp?: string
  placedAt?: string
  customerName?: string
  customerPhone?: string
  isOpeningWhatsApp?: boolean
  activeMobileTab?: TrackingMobileTab
  onWhatsAppConfirmation?: () => void
  onMobileTabChange?: (tab: TrackingMobileTab) => void
  className?: string
}

const STATUS_ORDER: OrderTrackingStatus[] = ["pending_confirmation", "confirmed", "preparing", "ready", "completed"]

const card = "rounded-surface border border-line bg-paper p-5 sm:p-6"
const cardTitle = "text-xl font-bold tracking-tight"
const pill =
  "inline-flex min-h-11 select-none items-center justify-center gap-2 rounded-full px-5 text-sm font-semibold transition-colors disabled:pointer-events-none disabled:opacity-50"
const pillDark = `${pill} bg-ink text-paper hover:opacity-90`
const pillLight = `${pill} border border-line-strong bg-paper text-ink hover:bg-counter`

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

function formatPlacedAt(value?: string) {
  if (!value) return ""
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return ""
  return date.toLocaleString("en-PK", { day: "numeric", month: "short", year: "numeric", hour: "numeric", minute: "2-digit" })
}

function DetailRow({ icon: Icon, children }: { icon: LucideIcon; children: ReactNode }) {
  return (
    <li className="flex items-start gap-3.5">
      <span aria-hidden="true" className="mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-full bg-counter text-ink-muted">
        <Icon className="size-[1.125rem]" />
      </span>
      <div className="min-w-0 flex-1 self-center">{children}</div>
    </li>
  )
}

function CopyReferenceButton({ value }: { value: string }) {
  const [copied, setCopied] = useState(false)

  useEffect(() => {
    if (!copied) return
    const timer = window.setTimeout(() => setCopied(false), 2000)
    return () => window.clearTimeout(timer)
  }, [copied])

  function copy() {
    const clipboard = typeof navigator !== "undefined" ? navigator.clipboard : undefined
    if (!clipboard) return
    clipboard.writeText(value).then(() => setCopied(true), () => undefined)
  }

  return (
    <button aria-label={copied ? "Order reference copied" : "Copy order reference"} className={cn(pillLight, "shrink-0")} onClick={copy} type="button">
      {copied ? <CheckIcon aria-hidden="true" className="size-4" /> : <CopyIcon aria-hidden="true" className="size-4" />}
      <span aria-hidden="true">{copied ? "Copied" : "Copy"}</span>
    </button>
  )
}

function paymentLabel(method: string | null | undefined, isDineIn: boolean, mode: string | undefined) {
  return methodPaymentLine(isDineIn ? "cod" : method, isDineIn ? "dine_in" : (mode as "delivery" | "pickup" | undefined))
}

/** The short status line under the method on the Payment card. */
function onlineStatusLine(paymentStatus: string | null | undefined) {
  switch (paymentStatus) {
    case "paid":
      return "Payment confirmed"
    case "awaiting_receipt":
      return "Waiting for your screenshot"
    case "verification_pending":
      return "The restaurant is checking your payment"
    case "rejected":
      return "Could not be confirmed"
    case "failed":
      return "Payment failed"
    default:
      return "Pending"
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
  cancellationReason,
  paymentRejectionReason,
  paymentInstructions,
  onUploadReceipt,
  successTitle = "Order Received",
  successMessage = "Your order is being processed.",
  riderEtaLabel = "",
  riderEtaValue = "",
  mapImageUrl,
  deliveryAddress = "",
  trackingSteps,
  items = [],
  deliveryFee = 0,
  discountAmount = 0,
  totalAmount,
  tax = 0,
  currencyLabel = "Rs.",
  restaurantName,
  restaurantPhone,
  restaurantWhatsapp,
  placedAt,
  customerName,
  customerPhone,
  isOpeningWhatsApp = false,
  onWhatsAppConfirmation,
  onMobileTabChange,
  className,
}: CustomerOrderTrackingPageProps) {
  const isCancelled = status === "cancelled"
  const isUnknown = status === "unknown"
  const modeSteps = trackingStepsFor(isDineIn ? "dine_in" : fulfillmentMode)
  const baseSteps = isDineIn ? modeSteps : (trackingSteps ?? modeSteps)
  const visibleTrackingSteps = isCancelled
    ? [{ id: "cancelled" as const, label: "Order cancelled", description: "This order will not be prepared" }]
    : isUnknown
      ? [{ id: "unknown" as const, label: "Order status unavailable", description: "Please contact the restaurant" }]
      : baseSteps
  const currentStatusIndex = STATUS_ORDER.indexOf(status)
  const effectiveMode = isDineIn ? "dine_in" : fulfillmentMode
  const dineInTitle = isCancelled
    ? "Order cancelled"
    : status === "completed"
      ? "Order served"
      : status === "ready"
        ? "Your order is ready"
        : status === "preparing"
          ? "Preparing your food"
          : status === "confirmed"
            ? "Order confirmed"
            : "Order received"

  const dineInMessage = isCancelled
    ? "This order was cancelled by the restaurant."
    : status === "completed"
      ? "Served. Enjoy your meal."
      : status === "ready"
        ? "Your order is coming to your table."
        : status === "preparing"
          ? "The kitchen is preparing your food."
          : status === "confirmed"
            ? "The restaurant accepted your order."
            : "Your order has been sent to the restaurant."

  // A web order paid online that is still waiting on its payment must not read "Order Received ... placed successfully".
  const paymentWait = !isDineIn && isOnlineMethod(paymentMethod) ? paymentWaitCopy(status, paymentStatus) : null
  const displayTitle = isDineIn ? dineInTitle : paymentWait?.title ?? trackingHeading(status, effectiveMode, successTitle)
  const displayMessage = isDineIn ? dineInMessage : paymentWait?.message ?? trackingMessage(status, effectiveMode, successMessage)
  const nextStep = isDineIn || paymentWait ? null : nextStepLine(status, effectiveMode)
  const subtotal = items.reduce((total, item) => total + item.unitPrice * item.quantity, 0)
  const appliedDiscount = Math.min(Math.max(discountAmount, 0), subtotal)
  const total = Math.max(subtotal - appliedDiscount + deliveryFee + tax, 0)
  const displayTotal = totalAmount ?? (isDineIn ? subtotal - appliedDiscount + tax : total)
  const itemCount = items.reduce((count, item) => count + item.quantity, 0)
  const phone = restaurantPhone?.trim()
  const whatsappDigits = restaurantWhatsapp?.replace(/\D/g, "") ?? ""
  const showWhatsAppButton = !isDineIn && Boolean(onWhatsAppConfirmation)
  const hasHelp = Boolean(phone) || Boolean(whatsappDigits) || showWhatsAppButton
  const placed = formatPlacedAt(placedAt)
  const customer = customerName?.trim()
  const customerContact = customerPhone?.trim()
  const orderTypeLabel = isDineIn ? "Table Order" : fulfillmentMode === "pickup" ? "Take Away" : fulfillmentMode === "delivery" ? "Delivery" : ""
  const OrderTypeIcon = isDineIn ? UtensilsIcon : fulfillmentMode === "pickup" ? ShoppingBagIcon : TruckIcon
  const methodLabel = paymentLabel(paymentMethod, isDineIn, effectiveMode)
  const showPayment = Boolean(methodLabel)
  const isOnlinePayment = !isDineIn && isOnlineMethod(paymentMethod)
  const isRejected = paymentStatus === "rejected"
  // No payment instructions means the restaurant switched this method off (or it is verified): show the status, not the upload form.
  const canUpload = Boolean(paymentInstructions) && Boolean(onUploadReceipt)
  const needsScreenshot = isOnlinePayment && ((paymentStatus === "awaiting_receipt" && canUpload) || isRejected)
  const isChecking = isOnlinePayment && paymentStatus === "verification_pending"
  const showPaymentStatus = isDineIn || Boolean(paymentStatus)
  const isFinished = status === "completed"
  const payLater = isDineIn && isFinished && paymentStatus !== "paid"
  const hasDetails = Boolean(restaurantName) || Boolean(placed) || Boolean(orderId) || Boolean(orderTypeLabel) || Boolean(customer) || Boolean(customerContact)

  return (
    <div className={cn("min-h-svh animate-page-in bg-counter pb-10 text-ink", className)}>
      <main className="mx-auto w-full max-w-[1200px] px-4 py-5 sm:px-6 lg:py-8">
        <div className="mb-5 flex items-center gap-3 sm:mb-6">
          {onMobileTabChange ? (
            <button className={cn(pillLight, "shrink-0 pl-4")} onClick={() => onMobileTabChange("menu")} type="button">
              <ArrowLeftIcon aria-hidden="true" className="size-4" />
              Back to menu
            </button>
          ) : null}
          {restaurantName ? <p className="min-w-0 truncate text-lg font-bold tracking-tight">{restaurantName}</p> : null}
        </div>

        <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-[3fr_2fr] lg:gap-6">
          <div className="flex min-w-0 flex-col gap-5 lg:gap-6">
            <header className={card}>
              <h1 className={cn("flex items-center gap-3 text-3xl font-bold tracking-tight sm:text-4xl", isCancelled ? "text-danger" : "text-ink")}>
                {isFinished ? <CheckCircle2Icon aria-hidden="true" className="size-8 shrink-0 text-success sm:size-9" /> : null}
                {displayTitle}
              </h1>
              <p className="mt-2 text-base text-ink-muted">{displayMessage}</p>
              {isCancelled ? (
                <p className="mt-1 text-base font-medium text-ink" data-testid="cancellation-reason">
                  {cancellationReasonLine(cancellationReason)}
                </p>
              ) : null}
              {nextStep ? (
                <p className={cn("mt-5 border-t border-line pt-5 text-base font-semibold", isCancelled ? "text-danger" : "text-ink")} data-testid="next-step" role="status">
                  {nextStep}
                </p>
              ) : null}
            </header>

            {needsScreenshot ? (
              <section aria-label="Send your payment screenshot" className={cn(card, "border-2 border-accent")} data-testid="payment-upload-card">
                <h2 className={cardTitle}>{isRejected ? "Send a new screenshot" : "Send your payment screenshot"}</h2>
                {isRejected ? (
                  <div className="mt-3 flex gap-3 rounded-control border border-danger/30 bg-danger-soft p-3.5" role="alert">
                    <CircleAlertIcon aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-danger" />
                    <div className="min-w-0 text-sm text-ink">
                      <p className="font-semibold">The restaurant could not confirm this payment</p>
                      {paymentRejectionReason ? <p className="mt-0.5 text-ink-muted" data-testid="payment-rejection-reason">{paymentRejectionReason}</p> : null}
                    </div>
                  </div>
                ) : (
                  <p className="mt-1 text-sm text-ink-muted">Pay {formatMoney(displayTotal, currencyLabel)} to the account below, then send us a screenshot. The restaurant starts your order once it checks the payment.</p>
                )}
                {paymentInstructions ? (
                  <div className="mt-4 rounded-control bg-counter p-4">
                    <p className="text-base font-semibold">Pay with {paymentInstructions.methodName}</p>
                    <PaymentAccountDetails
                      account={{ bankName: paymentInstructions.bankName, accountTitle: paymentInstructions.accountTitle, accountNumber: paymentInstructions.accountNumber, iban: paymentInstructions.iban }}
                      instructions={paymentInstructions.instructions}
                    />
                  </div>
                ) : null}
                {canUpload && onUploadReceipt ? (
                  <div className="mt-4">
                    <PaymentReceiptUpload chooseLabel="Choose screenshot" onUpload={onUploadReceipt} />
                  </div>
                ) : null}
              </section>
            ) : null}

            {isChecking ? (
              <section aria-label="Payment check" className={card} data-testid="payment-checking-card">
                <h2 className={cardTitle}>Checking your payment</h2>
                <p className="mt-1 text-base text-ink-muted">We got your screenshot. The restaurant is checking your payment.</p>
              </section>
            ) : null}

            <section aria-label={isDineIn ? "Live Order Status" : "Order Tracking"} className={card}>
              <h2 className={cardTitle}>{isDineIn ? "Live Order Status" : "Order Tracking"}</h2>
              <p className="mb-5 mt-1 text-sm text-ink-muted">
                {paymentWait
                  ? "Order tracking starts once your payment is verified."
                  : isDineIn
                    ? status === "ready"
                      ? "Ready to be served at your table"
                      : status === "preparing"
                        ? "Food is being prepared in the kitchen"
                        : status === "confirmed"
                          ? "Restaurant accepted your order"
                          : status === "completed"
                            ? "Your order has been served"
                            : "Order received by restaurant"
                    : "Order status updates from the restaurant"}
              </p>

              <ol aria-label="Order status">
                {visibleTrackingSteps.map((step, index) => {
                  const canonicalIndex = STATUS_ORDER.indexOf(step.id)
                  const waitingPaymentHold = Boolean(paymentWait)
                  const isCompleted = !isCancelled && !waitingPaymentHold && (canonicalIndex < currentStatusIndex || (isFinished && canonicalIndex === currentStatusIndex))
                  const isCurrent = !waitingPaymentHold && canonicalIndex === currentStatusIndex
                  const isReached = isCancelled || (!waitingPaymentHold && !isUnknown && canonicalIndex <= currentStatusIndex)
                  const isLast = index === visibleTrackingSteps.length - 1

                  return (
                    <li className="flex gap-3.5" key={step.id}>
                      <div className="flex flex-col items-center">
                        <span
                          aria-current={isCurrent ? "step" : undefined}
                          className={cn(
                            "flex size-7 shrink-0 items-center justify-center rounded-full border-2 text-sm font-bold",
                            isCancelled
                              ? "border-danger bg-danger text-white"
                              : isReached
                                ? "border-ink bg-ink text-paper"
                                : "border-line-strong bg-paper text-ink-subtle",
                            isCurrent && !isCancelled && "ring-4 ring-ink/10",
                          )}
                        >
                          {isCompleted ? <CheckIcon aria-hidden="true" className="size-4" strokeWidth={3} /> : <span aria-hidden="true">{isCancelled ? "×" : index + 1}</span>}
                        </span>
                        {!isLast ? <span aria-hidden="true" className={cn("my-1 min-h-6 w-0.5 flex-1", !waitingPaymentHold && canonicalIndex < currentStatusIndex ? "bg-ink" : "bg-line")} /> : null}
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
            </section>

            {hasDetails ? (
              <section aria-label="Order details" className={card}>
                <h2 className={cardTitle}>Order details</h2>
                <ul className="mt-5 space-y-5">
                  {restaurantName || placed ? (
                    <DetailRow icon={StoreIcon}>
                      {restaurantName ? <p className="font-semibold">{restaurantName}</p> : null}
                      {placed ? <p className="text-sm text-ink-muted">{placed}</p> : null}
                    </DetailRow>
                  ) : null}
                  {orderId ? (
                    <DetailRow icon={ReceiptTextIcon}>
                      <div className="flex items-center justify-between gap-3">
                        <div className="min-w-0">
                          <p className="text-sm text-ink-muted">Order reference</p>
                          <p className="break-all font-mono text-base font-semibold" data-testid="order-reference">{orderId}</p>
                        </div>
                        <CopyReferenceButton value={orderId} />
                      </div>
                    </DetailRow>
                  ) : null}
                  {orderTypeLabel ? (
                    <DetailRow icon={OrderTypeIcon}>
                      <p className="font-semibold">{orderTypeLabel}</p>
                      {isDineIn && tableNumber ? <p className="text-sm text-ink-muted">Table {tableNumber}</p> : null}
                    </DetailRow>
                  ) : null}
                  {customer || customerContact ? (
                    <DetailRow icon={UserIcon}>
                      {customer ? <p className="font-semibold">{customer}</p> : null}
                      {customerContact ? <p className="text-sm text-ink-muted">{customerContact}</p> : null}
                    </DetailRow>
                  ) : null}
                </ul>
              </section>
            ) : null}

            {hasHelp ? (
              <section aria-label="Need help?" className={card}>
                <h2 className={cardTitle}>Need help?</h2>
                <div className="mt-4 flex flex-wrap gap-3">
                  {phone ? (
                    <a className={pillDark} href={`tel:${phone.replace(/[^\d+]/g, "")}`}>
                      <PhoneIcon aria-hidden="true" className="size-4" />
                      Call {restaurantName || "the restaurant"}
                    </a>
                  ) : null}
                  {whatsappDigits ? (
                    <a className={pillLight} href={`https://wa.me/${whatsappDigits}`} rel="noreferrer" target="_blank">
                      <MessageCircleIcon aria-hidden="true" className="size-4" />
                      WhatsApp
                    </a>
                  ) : null}
                  {showWhatsAppButton ? (
                    <button className={pillLight} disabled={isOpeningWhatsApp} onClick={onWhatsAppConfirmation} type="button">
                      {isOpeningWhatsApp ? <LoaderCircleIcon aria-hidden="true" className="size-4 animate-spin" /> : <MessageCircleIcon aria-hidden="true" className="size-4" />}
                      {isOpeningWhatsApp ? "Opening WhatsApp..." : "WhatsApp Confirmation"}
                    </button>
                  ) : null}
                </div>
              </section>
            ) : null}
          </div>

          <div className="flex min-w-0 flex-col gap-5 lg:sticky lg:top-6 lg:gap-6 lg:self-start">
            <section aria-label="Order Summary" className={card}>
              <div className="flex items-baseline justify-between gap-3">
                <h2 className={cardTitle}>Order Summary</h2>
                <span className="text-sm text-ink-muted">
                  {itemCount} {itemCount === 1 ? "item" : "items"}
                </span>
              </div>
              <ul className="mt-5 space-y-4">
                {items.map((item) => (
                  <li className="flex items-start gap-3.5" key={item.id}>
                    <span className="flex size-8 shrink-0 items-center justify-center rounded-control border border-line-strong text-sm font-semibold tabular-nums">
                      {item.quantity}
                      <span className="sr-only">x</span>
                    </span>
                    <span className="min-w-0 flex-1 pt-1 text-base font-medium">{item.name}</span>
                    <span className="shrink-0 pt-1 text-base font-semibold tabular-nums">{formatMoney(item.unitPrice * item.quantity, currencyLabel)}</span>
                  </li>
                ))}
              </ul>
            </section>

            <section aria-label="Order total" className={card}>
              <h2 className={cardTitle}>Order total</h2>
              <dl className="mt-5 space-y-3 text-base">
                <div className="flex justify-between gap-4">
                  <dt className="text-ink-muted">Subtotal</dt>
                  <dd className="tabular-nums">{formatMoney(subtotal, currencyLabel)}</dd>
                </div>
                {appliedDiscount > 0 ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Discount</dt>
                    <dd className="tabular-nums">- {formatMoney(appliedDiscount, currencyLabel)}</dd>
                  </div>
                ) : null}
                {isDineIn ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Dine-In</dt>
                    <dd className="font-medium">Included</dd>
                  </div>
                ) : fulfillmentMode === "pickup" ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Pickup</dt>
                    <dd className="font-medium">Included</dd>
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
                <div className="flex items-baseline justify-between gap-4 border-t border-line pt-4 text-xl font-bold">
                  <dt>Total</dt>
                  <dd className="tabular-nums">{formatMoney(displayTotal, currencyLabel)}</dd>
                </div>
              </dl>
            </section>

            {showPayment ? (
              <section aria-label="Payment" className={card}>
                <h2 className={cardTitle}>Payment</h2>
                <div className="mt-5 flex items-center gap-3.5">
                  <span aria-hidden="true" className="flex size-9 shrink-0 items-center justify-center rounded-full bg-counter text-ink-muted">
                    <WalletIcon className="size-[1.125rem]" />
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="font-semibold">{methodLabel}</p>
                    {showPaymentStatus ? (
                      <p className="text-sm text-ink-muted">
                        <span className="sr-only">Payment status: </span>
                        {isOnlinePayment ? onlineStatusLine(paymentStatus) : paymentStatus === "paid" ? "Paid" : payLater ? "Pay at the table when you are ready" : "Pending"}
                      </p>
                    ) : null}
                  </div>
                  <span className="shrink-0 text-base font-bold tabular-nums">{formatMoney(displayTotal, currencyLabel)}</span>
                </div>
              </section>
            ) : null}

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

            {isDineIn ? (
              <section className={card}>
                <h2 className="text-base font-semibold">Dine-In • Table {tableNumber || ""}</h2>
                <p className="mt-1 text-sm text-ink-muted">Food will be served directly to your table. Pay at your table or counter.</p>
              </section>
            ) : deliveryAddress ? (
              <section className={card}>
                <h2 className="text-base font-semibold">Delivery Address</h2>
                <p className="mt-1 text-base text-ink-muted">{deliveryAddress}</p>
              </section>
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
