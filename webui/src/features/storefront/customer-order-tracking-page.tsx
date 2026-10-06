import {
  BikeIcon,
  CheckCircle2Icon,
  CheckIcon,
  CircleUserRoundIcon,
  Clock3Icon,
  LoaderCircleIcon,
  MapPinIcon,
  MenuIcon,
  PackageCheckIcon,
  RouteIcon,
  ShoppingBasketIcon,
  TagIcon,
  UtensilsCrossedIcon,
  XCircleIcon,
} from "lucide-react"

import { Button } from "@/components/ui/button"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { cn } from "@/lib/utils"

type OrderTrackingStatus =
  | "pending_confirmation"
  | "confirmed"
  | "preparing"
  | "ready"
  | "completed"
  | "cancelled"
  | "unknown"

type TrackingMobileTab = "menu" | "deals" | "cart" | "account"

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
  isOpeningWhatsApp?: boolean
  activeMobileTab?: TrackingMobileTab
  onWhatsAppConfirmation?: () => void
  onMobileTabChange?: (tab: TrackingMobileTab) => void
  className?: string
}

const DEFAULT_TRACKING_STEPS: OrderTrackingStep[] = [
  {
    id: "pending_confirmation",
    label: "Pending Confirmation",
    description: "Order received by restaurant",
  },
  { id: "confirmed", label: "Confirmed", description: "Restaurant confirmed your order" },
  {
    id: "preparing",
    label: "Preparing",
    description: "Kitchen is crafting your order",
  },
  {
    id: "ready",
    label: "Ready",
    description: "Order is ready and being served",
  },
  {
    id: "completed",
    label: "Completed",
    description: "Order completed successfully",
  },
]

const DINE_IN_TRACKING_STEPS: OrderTrackingStep[] = [
  {
    id: "pending_confirmation",
    label: "Order Received",
    description: "Order received by restaurant",
  },
  {
    id: "confirmed",
    label: "Confirmed",
    description: "Restaurant accepted your order.",
  },
  {
    id: "preparing",
    label: "Preparing",
    description: "Kitchen is preparing your food.",
  },
  {
    id: "ready",
    label: "Ready",
    description: "Your order is ready to be served.",
  },
  {
    id: "completed",
    label: "Completed",
    description: "Order completed.",
  },
]

const STATUS_ORDER: OrderTrackingStatus[] = [
  "pending_confirmation",
  "confirmed",
  "preparing",
  "ready",
  "completed",
]

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

function StatusIcon({
  stepId,
  completed,
  isDineIn,
}: {
  stepId: OrderTrackingStatus
  completed: boolean
  isDineIn?: boolean
}) {
  if (completed) return <CheckIcon className="size-3.5" />
  if (stepId === "preparing") return <UtensilsCrossedIcon className="size-3" />
  if (stepId === "ready") return isDineIn ? <UtensilsCrossedIcon className="size-3.5" /> : <BikeIcon className="size-3.5" />
  if (stepId === "completed") return <PackageCheckIcon className="size-3.5" />
  if (stepId === "cancelled") return <XCircleIcon className="size-3.5" />
  return <Clock3Icon className="size-3" />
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
  isOpeningWhatsApp = false,
  activeMobileTab = "cart",
  onWhatsAppConfirmation,
  onMobileTabChange,
  className,
}: CustomerOrderTrackingPageProps) {
  const isCancelled = status === "cancelled"
  const isUnknown = status === "unknown"
  const baseSteps = isDineIn
    ? (status === "pending_confirmation"
        ? DINE_IN_TRACKING_STEPS
        : DINE_IN_TRACKING_STEPS.filter((s) => s.id !== "pending_confirmation"))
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
        : successTitle

  const displayMessage = isDineIn
    ? dineInMessage
    : isCancelled
      ? "This order was cancelled by the restaurant."
      : status === "completed"
        ? "This order has been completed."
        : successMessage
  const subtotal = items.reduce(
    (total, item) => total + item.unitPrice * item.quantity,
    0,
  )
  const appliedDiscount = Math.min(Math.max(discountAmount, 0), subtotal)
  const total = Math.max(subtotal - appliedDiscount + deliveryFee + tax, 0)

  return (
    <div
      className={cn(
        "min-h-svh bg-[#f1fcf1] pb-20 font-sans text-[#141e17] md:pb-10",
        className,
      )}
    >
      <main className="mx-auto w-full max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
        <div className="grid grid-cols-1 gap-8 lg:grid-cols-12">
          <div className="flex flex-col gap-8 lg:col-span-7">
            <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-white py-0 shadow-none">
              <CardContent className="flex flex-col items-center px-5 py-8 text-center sm:px-8">
                <div className="mb-4 flex size-20 animate-in items-center justify-center rounded-full bg-[#bfeec6] text-[#196E19] duration-500 zoom-in-50">
                  {isCancelled ? <XCircleIcon className="size-12 text-rose-700" /> : <CheckCircle2Icon className="size-12 fill-[#196E19] text-white" />}
                </div>
                <h1 className="text-2xl font-semibold tracking-tight text-[#196E19] sm:text-[30px] sm:leading-[38px]">
                  {displayTitle}
                </h1>
                {isDineIn && (
                  <div className="mt-2 inline-flex items-center gap-1.5 rounded-full bg-[#196E19]/10 px-3 py-1 text-sm font-semibold text-[#196E19]">
                    <UtensilsCrossedIcon className="size-4" />
                    <span>Table {tableNumber || ""}</span>
                  </div>
                )}
                <p className="mt-2 text-base text-[#40493c]">
                  {displayMessage}
                </p>
                <div className="mt-6 flex items-center gap-4 rounded-lg bg-[#e5f1e5] px-5 py-4">
                  <span className="text-xs font-semibold uppercase tracking-wider text-[#40493c]">
                    Order ID
                  </span>
                  <span className="text-xl font-bold text-[#141e17]">
                    {orderId}
                  </span>
                </div>
              </CardContent>
            </Card>

            <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-white py-0 shadow-none">
              <CardHeader className="flex flex-row items-start justify-between gap-4 px-5 py-6 sm:px-8">
                <div>
                  <CardTitle className="text-xl font-semibold">
                    {isDineIn ? "Live Order Status" : "Order Tracking"}
                  </CardTitle>
                  <p className="mt-1 text-sm text-[#40493c]">
                    {isDineIn ? (
                      <span className="font-semibold text-[#196E19]">
                        {status === "ready"
                          ? "Ready to be served at your table"
                          : status === "preparing"
                          ? "Food is being prepared in the kitchen"
                          : status === "confirmed"
                          ? "Restaurant accepted your order"
                          : status === "completed"
                          ? "Order completed"
                          : "Order received by restaurant"}
                      </span>
                    ) : <span className="font-semibold text-[#196E19]">Order status updates from the restaurant</span>}
                  </p>
                </div>
                <div className="flex size-10 items-center justify-center rounded-full bg-[#196E19]/10 text-[#196E19]">
                  {isDineIn ? <UtensilsCrossedIcon className="size-5" /> : <RouteIcon className="size-5" />}
                </div>
              </CardHeader>

              <CardContent className="px-5 pb-6 sm:px-8">
                <ol aria-label="Order status" className="space-y-0">
                  {visibleTrackingSteps.map((step, index) => {
                    const canonicalIndex = STATUS_ORDER.indexOf(step.id)
                    const isCompleted = !isCancelled && canonicalIndex < currentStatusIndex
                    const isCurrent = canonicalIndex === currentStatusIndex
                    const isReached = isCancelled || (!isUnknown && canonicalIndex <= currentStatusIndex)
                    const isLast = index === visibleTrackingSteps.length - 1

                    return (
                      <li className="flex gap-5" key={step.id}>
                        <div className="flex flex-col items-center">
                          <div
                            aria-current={isCurrent ? "step" : undefined}
                            className={cn(
                              "relative z-10 flex size-7 shrink-0 items-center justify-center rounded-full border-2 transition-colors",
                              isCancelled
                                ? "border-rose-600 bg-rose-600 text-white"
                                : isReached
                                ? "border-[#196E19] bg-[#196E19] text-white"
                                : "border-[#bfcab8] bg-white text-[#95a093]",
                              isCurrent &&
                                "ring-4 ring-[#196E19]/15 after:absolute after:inset-0 after:animate-ping after:rounded-full after:bg-[#196E19]/25",
                            )}
                          >
                            <StatusIcon
                              completed={isCompleted}
                              isDineIn={isDineIn}
                              stepId={step.id}
                            />
                          </div>
                          {!isLast ? (
                            <div
                              className={cn(
                                "h-14 w-0.5",
                                canonicalIndex < currentStatusIndex
                                  ? "bg-[#196E19]"
                                  : "bg-[#d9e4d6]",
                              )}
                            />
                          ) : null}
                        </div>

                        <div className={cn("min-w-0", !isLast && "pb-5")}>
                          <h3
                            className={cn(
                              "text-sm font-semibold",
                              isReached ? "text-[#141e17]" : "text-[#707a6b]",
                            )}
                          >
                            {step.label}
                          </h3>
                          {step.timestamp || step.description ? (
                            <p
                              className={cn(
                                "mt-0.5 text-sm",
                                isReached
                                  ? "text-[#40493c]"
                                  : "text-[#707a6b]/70",
                              )}
                            >
                              {step.timestamp ?? step.description}
                            </p>
                          ) : null}
                          {isCurrent ? (
                            <span className="mt-2 inline-flex rounded-full bg-[#196E19]/10 px-2 py-0.5 text-[11px] font-semibold text-[#196E19]">
                              Current status
                            </span>
                          ) : null}
                        </div>
                      </li>
                    )
                  })}
                </ol>

                {!isDineIn && onWhatsAppConfirmation ? (
                  <div className="mt-7 border-t border-[#bfcab8] pt-6">
                    <Button
                      className="h-12 w-full rounded-xl bg-[#25D366] text-base font-semibold text-white shadow-sm hover:bg-[#20bd5a]"
                      disabled={isOpeningWhatsApp}
                      onClick={onWhatsAppConfirmation}
                      type="button"
                    >
                      {isOpeningWhatsApp ? (
                        <LoaderCircleIcon className="size-5 animate-spin" />
                      ) : (
                        <svg
                          aria-hidden="true"
                          className="size-5 fill-current"
                          viewBox="0 0 24 24"
                        >
                          <path d="M12.04 2a9.84 9.84 0 0 0-8.43 14.91L2 22l5.22-1.57A9.94 9.94 0 1 0 12.04 2Zm0 17.92a8.03 8.03 0 0 1-4.1-1.12l-.3-.18-3.1.93.96-3.02-.2-.31a7.94 7.94 0 1 1 6.74 3.7Zm4.4-5.94c-.24-.12-1.43-.7-1.65-.78-.22-.08-.38-.12-.54.12-.16.24-.62.78-.76.94-.14.16-.28.18-.52.06-.24-.12-1.01-.37-1.93-1.19a7.2 7.2 0 0 1-1.33-1.65c-.14-.24-.01-.37.11-.49.11-.11.24-.28.36-.42.12-.14.16-.24.24-.4.08-.16.04-.3-.02-.42-.06-.12-.54-1.3-.74-1.78-.19-.47-.39-.41-.54-.42h-.46c-.16 0-.42.06-.64.3-.22.24-.84.82-.84 2s.86 2.32.98 2.48c.12.16 1.69 2.58 4.1 3.62.57.25 1.02.39 1.37.5.58.18 1.1.16 1.51.1.46-.07 1.43-.59 1.63-1.15.2-.56.2-1.04.14-1.15-.06-.1-.22-.16-.46-.28Z" />
                        </svg>
                      )}
                      {isOpeningWhatsApp
                        ? "Opening WhatsApp..."
                        : "WhatsApp Confirmation"}
                    </Button>
                  </div>
                ) : null}
              </CardContent>
            </Card>
          </div>

          <div className="flex flex-col gap-8 lg:col-span-5">
            {!isDineIn && mapImageUrl ? (
              <Card className="relative h-72 gap-0 overflow-hidden rounded-xl border border-[#bfcab8] bg-white py-0 shadow-none lg:h-80">
                <img
                  alt="Delivery route map"
                  className="size-full object-cover"
                  src={mapImageUrl}
                />
                <div className="absolute inset-x-4 bottom-4 flex items-center gap-3 rounded-lg border border-[#bfcab8] bg-white/92 p-4 shadow-md backdrop-blur-md">
                  <div className="flex size-11 shrink-0 items-center justify-center rounded-full bg-[#196E19] text-white">
                    <BikeIcon className="size-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-xs text-[#40493c]">{riderEtaLabel}</p>
                    <p className="truncate text-sm font-semibold text-[#141e17]">
                      {riderEtaValue}
                    </p>
                  </div>
                </div>
              </Card>
            ) : null}

            <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-white py-0 shadow-none">
              <CardHeader className="px-5 py-5 sm:px-6">
                <CardTitle className="text-xl font-semibold">
                  Order Summary
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4 px-5 pb-6 sm:px-6">
                <div className="space-y-3">
                  {items.map((item) => (
                    <div
                      className="flex items-start justify-between gap-4 text-sm sm:text-base"
                      key={item.id}
                    >
                      <span className="min-w-0 text-[#40493c]">
                        {item.quantity}x {item.name}
                      </span>
                      <span className="shrink-0 font-semibold">
                        {formatMoney(
                          item.unitPrice * item.quantity,
                          currencyLabel,
                        )}
                      </span>
                    </div>
                  ))}
                </div>

                <div className="space-y-2.5 border-t border-[#bfcab8] pt-4 text-sm sm:text-base">
                  <div className="flex justify-between gap-4">
                    <span className="text-[#40493c]">Subtotal</span>
                    <span>{formatMoney(subtotal, currencyLabel)}</span>
                  </div>
                  {appliedDiscount > 0 ? (
                    <div className="flex justify-between gap-4 text-[#196E19]">
                      <span>Discount</span>
                      <span>
                        - {formatMoney(appliedDiscount, currencyLabel)}
                      </span>
                    </div>
                  ) : null}
                  {isDineIn ? (
                    <div className="flex justify-between gap-4">
                      <span className="text-[#40493c]">Dine-In</span>
                      <span className="font-medium text-[#196E19]">Included</span>
                    </div>
                  ) : fulfillmentMode === "pickup" ? (
                    <div className="flex justify-between gap-4"><span className="text-[#40493c]">Pickup</span><span className="font-medium text-[#196E19]">Included</span></div>
                  ) : (
                    <div className="flex justify-between gap-4">
                      <span className="text-[#40493c]">Delivery Fee</span>
                      <span>{formatMoney(deliveryFee, currencyLabel)}</span>
                    </div>
                  )}
                  {tax > 0 ? (
                    <div className="flex justify-between gap-4">
                      <span className="text-[#40493c]">Tax</span>
                      <span>{formatMoney(tax, currencyLabel)}</span>
                    </div>
                  ) : null}
                  <div className="flex justify-between gap-4 pt-2 text-xl font-bold text-[#196E19]">
                    <span>Total</span>
                    <span>{formatMoney(totalAmount ?? (isDineIn ? subtotal - appliedDiscount + tax : total), currencyLabel)}</span>
                  </div>

                  {isDineIn && (
                    <div className="mt-3 space-y-1.5 border-t border-[#bfcab8] pt-3 text-sm">
                      <div className="flex justify-between gap-4">
                        <span className="text-[#40493c]">Payment</span>
                        <span className="font-semibold text-[#141e17]">
                          {paymentMethod === "bank_transfer" ? "Bank Transfer" : "Pay at Table"}
                        </span>
                      </div>
                      <div className="flex justify-between gap-4">
                        <span className="text-[#40493c]">Payment Status</span>
                        <span className={cn(
                          "font-semibold text-xs px-2 py-0.5 rounded-full capitalize",
                          paymentStatus === "paid" ? "bg-emerald-100 text-emerald-800" : "bg-amber-100 text-amber-800"
                        )}>
                          {paymentStatus === "paid" ? "Paid" : "Pending"}
                        </span>
                      </div>
                    </div>
                  )}
                </div>
              </CardContent>
            </Card>

            {isDineIn ? (
              <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-[#e5f1e5] py-0 shadow-none">
                <CardContent className="flex items-start gap-3 p-4">
                  <UtensilsCrossedIcon className="mt-0.5 size-5 shrink-0 text-[#196E19]" />
                  <div>
                    <h2 className="text-sm font-semibold">Dine-In • Table {tableNumber || ""}</h2>
                    <p className="mt-0.5 text-sm leading-5 text-[#40493c]">
                      Food will be served directly to your table. Pay at your table or counter.
                    </p>
                  </div>
                </CardContent>
              </Card>
            ) : deliveryAddress ? (
              <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-[#e5f1e5] py-0 shadow-none">
                <CardContent className="flex items-start gap-3 p-4">
                  <MapPinIcon className="mt-0.5 size-5 shrink-0 text-[#196E19]" />
                  <div>
                    <h2 className="text-sm font-semibold">Delivery Address</h2>
                    <p className="mt-0.5 text-sm leading-5 text-[#40493c]">
                      {deliveryAddress}
                    </p>
                  </div>
                </CardContent>
              </Card>
            ) : null}
          </div>
        </div>
      </main>

      <nav
        aria-label="Customer order tracking navigation"
        className="fixed inset-x-0 bottom-0 z-50 grid grid-cols-4 rounded-t-2xl border-t border-[#bfcab8] bg-white px-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] pt-2 shadow-[0_-8px_28px_rgba(15,23,42,0.10)] md:hidden"
      >
        {(
          [
            { id: "menu", label: "Menu", icon: MenuIcon },
            { id: "deals", label: "Deals", icon: TagIcon },
            { id: "cart", label: "Cart", icon: ShoppingBasketIcon },
            { id: "account", label: "Account", icon: CircleUserRoundIcon },
          ] as const
        ).map((tab) => {
          const Icon = tab.icon
          const isActive = activeMobileTab === tab.id

          return (
            <Button
              className={cn(
                "h-auto min-h-12 flex-col gap-0.5 rounded-xl px-2 py-1 text-[11px] shadow-none",
                isActive
                  ? "bg-[#bfeec6] text-[#24552f] hover:bg-[#bfeec6]"
                  : "bg-transparent text-[#59635a] hover:bg-[#ebf7eb]",
              )}
              key={tab.id}
              onClick={() => onMobileTabChange?.(tab.id)}
              type="button"
              variant="ghost"
            >
              <Icon className="size-5" />
              {tab.label}
            </Button>
          )
        })}
      </nav>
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
