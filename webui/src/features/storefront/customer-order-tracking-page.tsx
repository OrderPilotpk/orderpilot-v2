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
} from "lucide-react"

import { Button } from "@/components/ui/button"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { cn } from "@/lib/utils"

type OrderTrackingStatus =
  | "order_placed"
  | "preparing"
  | "out_for_delivery"
  | "delivered"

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
  tax?: number
  currencyLabel?: string
  isOpeningWhatsApp?: boolean
  activeMobileTab?: TrackingMobileTab
  onWhatsAppConfirmation?: () => void
  onMobileTabChange?: (tab: TrackingMobileTab) => void
  className?: string
}

const DEFAULT_MAP_IMAGE =
  "https://lh3.googleusercontent.com/aida-public/AB6AXuBuo4GLo2exoJjcUZV9llMKXIhyc_JTfWrzQCv6e_21xvuE9WhVcPZdQmfa-g45qFeK1rHkbmDl2sjVicLV0_cjkjCJqKmNn8pJRILw7xg4SlmEd9wSF9qNYbsjf14mhgqglFwAzpoNBTY6gA1khHgO1Umw5GHEaLwkQkwSFleoMsXzeWs2Aa5Z7WahAtew-NojCLytYhGEoe4ANjnWQBmieh_SairjUK0rmQESt1Cg5_vLsXShhBURMujBCKfy0V_Hcs9Z6RDa3Pyb"

const DEFAULT_TRACKING_STEPS: OrderTrackingStep[] = [
  {
    id: "order_placed",
    label: "Order Placed",
    timestamp: "12:45 PM",
  },
  {
    id: "preparing",
    label: "Preparing",
    description: "Kitchen is crafting your order",
  },
  {
    id: "out_for_delivery",
    label: "Out for Delivery",
    description: "Your rider is heading to you",
  },
  {
    id: "delivered",
    label: "Delivered",
    description: "Order delivered successfully",
  },
]

const DEFAULT_ITEMS: TrackedOrderItem[] = [
  {
    id: "large-bbq-chicken-pizza",
    name: "Large BBQ Chicken Pizza",
    quantity: 1,
    unitPrice: 1850,
  },
  {
    id: "garlic-knots",
    name: "Garlic Knots (4pc)",
    quantity: 2,
    unitPrice: 450,
  },
  {
    id: "coke-15l",
    name: "Coke 1.5L",
    quantity: 1,
    unitPrice: 350,
  },
]

const STATUS_ORDER: OrderTrackingStatus[] = [
  "order_placed",
  "preparing",
  "out_for_delivery",
  "delivered",
]

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

function StatusIcon({
  stepId,
  completed,
}: {
  stepId: OrderTrackingStatus
  completed: boolean
}) {
  if (completed) return <CheckIcon className="size-3.5" />
  if (stepId === "preparing") return <UtensilsCrossedIcon className="size-3" />
  if (stepId === "out_for_delivery") return <BikeIcon className="size-3.5" />
  if (stepId === "delivered") return <PackageCheckIcon className="size-3.5" />
  return <Clock3Icon className="size-3" />
}

export function CustomerOrderTrackingPage({
  orderId = "#OP-12345",
  status = "preparing",
  successTitle = "Order Successful!",
  successMessage = "Your order has been placed successfully.",
  estimatedArrival = "35 mins",
  riderEtaLabel = "Rider arriving in",
  riderEtaValue = "8 mins to delivery point",
  mapImageUrl = DEFAULT_MAP_IMAGE,
  deliveryAddress = "Main Auto Bhan Road, Hyderabad, Sindh, Pakistan",
  trackingSteps = DEFAULT_TRACKING_STEPS,
  items = DEFAULT_ITEMS,
  deliveryFee = 250,
  discountAmount = 0,
  tax = 0,
  currencyLabel = "Rs.",
  isOpeningWhatsApp = false,
  activeMobileTab = "cart",
  onWhatsAppConfirmation,
  onMobileTabChange,
  className,
}: CustomerOrderTrackingPageProps) {
  const currentStatusIndex = STATUS_ORDER.indexOf(status)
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
                  <CheckCircle2Icon className="size-12 fill-[#196E19] text-white" />
                </div>
                <h1 className="text-2xl font-semibold tracking-tight text-[#196E19] sm:text-[30px] sm:leading-[38px]">
                  {successTitle}
                </h1>
                <p className="mt-1 text-base text-[#40493c]">
                  {successMessage}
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
                    Live Tracking
                  </CardTitle>
                  <p className="mt-1 text-sm text-[#40493c]">
                    Estimated arrival:{" "}
                    <span className="font-semibold text-[#196E19]">
                      {estimatedArrival}
                    </span>
                  </p>
                </div>
                <div className="flex size-10 items-center justify-center rounded-full bg-[#196E19]/10 text-[#196E19]">
                  <RouteIcon className="size-5" />
                </div>
              </CardHeader>

              <CardContent className="px-5 pb-6 sm:px-8">
                <ol aria-label="Order status" className="space-y-0">
                  {trackingSteps.map((step, index) => {
                    const canonicalIndex = STATUS_ORDER.indexOf(step.id)
                    const isCompleted = canonicalIndex < currentStatusIndex
                    const isCurrent = canonicalIndex === currentStatusIndex
                    const isReached = canonicalIndex <= currentStatusIndex
                    const isLast = index === trackingSteps.length - 1

                    return (
                      <li className="flex gap-5" key={step.id}>
                        <div className="flex flex-col items-center">
                          <div
                            aria-current={isCurrent ? "step" : undefined}
                            className={cn(
                              "relative z-10 flex size-7 shrink-0 items-center justify-center rounded-full border-2 transition-colors",
                              isReached
                                ? "border-[#196E19] bg-[#196E19] text-white"
                                : "border-[#bfcab8] bg-white text-[#95a093]",
                              isCurrent &&
                                "ring-4 ring-[#196E19]/15 after:absolute after:inset-0 after:animate-ping after:rounded-full after:bg-[#196E19]/25",
                            )}
                          >
                            <StatusIcon
                              completed={isCompleted}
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
              </CardContent>
            </Card>
          </div>

          <div className="flex flex-col gap-8 lg:col-span-5">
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
                  <div className="flex justify-between gap-4">
                    <span className="text-[#40493c]">Delivery Fee</span>
                    <span>{formatMoney(deliveryFee, currencyLabel)}</span>
                  </div>
                  {tax > 0 ? (
                    <div className="flex justify-between gap-4">
                      <span className="text-[#40493c]">Tax</span>
                      <span>{formatMoney(tax, currencyLabel)}</span>
                    </div>
                  ) : null}
                  <div className="flex justify-between gap-4 pt-2 text-xl font-bold text-[#196E19]">
                    <span>Total</span>
                    <span>{formatMoney(total, currencyLabel)}</span>
                  </div>
                </div>
              </CardContent>
            </Card>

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
