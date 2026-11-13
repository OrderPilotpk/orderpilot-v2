import { useEffect, useMemo, useRef, useState } from "react"
import {
  BrowserRouter,
  Link,
  Navigate,
  Route,
  Routes,
  useNavigate,
  useParams,
  useSearchParams,
} from "react-router-dom"

import { Button } from "@/components/ui/button"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { CustomerCheckoutPage } from "@/features/storefront/customer-checkout-page"
import {
  CustomerDealDialog,
  type DealDetails,
} from "@/features/storefront/customer-deal-dialog"
import {
  CustomerMenuPage,
  type CustomerCartItem,
  type MenuDeal,
  type MenuProduct,
} from "@/features/storefront/customer-menu-page"
import {
  fetchOrderStatus,
  fetchTableSessionHub,
  createTableServiceRequest,
  createTableOrderRequest,
  fetchStorefrontMenu,
  fetchStorefrontDeliveryQuote,
  placeWebStorefrontOrder,
  resolveStorefrontHost,
  placeStorefrontOrder,
  resolveTableSession,
  StorefrontApiError,
  validateTableQr,
  type OrderStatusResponse,
  type PlaceOrderPayload,
  type StorefrontCatalog,
  type TableSessionHubResponse,
} from "@/lib/api"
import { CustomerTableHubPage } from "@/features/storefront/customer-table-hub-page"
import { clearTableSessionCredential, getTableSessionCredential, saveTableSessionCredential } from "@/lib/tableSessionStorage"
import { clearCart, loadCart, reconcileCartWithCatalog, saveCart } from "@/lib/cartStorage"
import { getLastTrackedOrderId, readOrderTrackingToken, saveOrderTracking } from "@/lib/trackingStorage"
import { CustomerOrderTrackingPage } from "@/features/storefront/customer-order-tracking-page"
import { normalizeTrackingStatus } from "@/lib/orderTracking"
import { ONLINE_ORDERING_PAUSED_FALLBACK, onlineOrderingPausedMessage } from "@/lib/onlineOrdering"
import {
  CustomerProductCustomizationDialog,
  type CustomizableProduct,
} from "@/features/storefront/customer-product-customization-dialog"
import {
  ensureCheckoutAttemptKey,
  type CheckoutAttemptState,
} from "@/lib/checkoutAttempt"
import {
  MAX_ADDONS_PER_LINE,
  MAX_ORDER_LINES,
  MAX_PUBLIC_ORDER_REQUEST_BYTES,
  MAX_QUANTITY_PER_LINE,
} from "@/lib/storefrontLimits"

type TenantState = "loading" | "active" | "unavailable" | "not_found" | "error"
type TableQrState = "none" | "validating" | "valid" | "invalid" | "error"
type TableQrValidation = {
  key: string
  state: Exclude<TableQrState, "none" | "validating">
  /** Error code from the API when the QR was rejected (e.g. DINE_IN_DISABLED). */
  code?: string
}

function formatDetails(item: {
  sizeLabel?: string
  extras?: string[]
  suggestions?: string[]
  notes?: string
}) {
  return [item.sizeLabel, ...(item.extras ?? []), ...(item.suggestions ?? []), item.notes]
    .filter(Boolean)
    .join(" • ")
}

function formatCurrency(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

function getStoreSlug(): string {
  const host = window.location.hostname.toLowerCase()

  const isLocal = host === "localhost" || host === "127.0.0.1"

  if (isLocal) {
    return (import.meta.env.VITE_STOREFRONT_SLUG || "").trim()
  }

  const stagingSuffix = ".staging.orderpilot.pk"

  if (host.endsWith(stagingSuffix)) {
    const slug = host.slice(0, -stagingSuffix.length)

    if (slug && !slug.includes(".")) {
      return slug
    }
  }

  const productionSuffix = ".orderpilot.pk"

  if (host.endsWith(productionSuffix)) {
    const slug = host.slice(0, -productionSuffix.length)

    if (slug && !slug.includes(".")) {
      return slug
    }
  }

  return ""
}

function withTenantQuery(pathname: string, searchParams: URLSearchParams) {
  const query = new URLSearchParams(searchParams).toString()
  return query ? `${pathname}?${query}` : pathname
}

const isAuthoritativeSessionFailure = (error: unknown) => error instanceof StorefrontApiError && [401, 403, 404].includes(error.status ?? 0)

function StoreUnavailable() {
  return (
    <div className="flex min-h-svh items-center justify-center px-4">
      <Card className="w-full max-w-xl border-[#d9e4d6]">
        <CardHeader>
          <CardTitle className="text-3xl text-[#141e17]">Store unavailable</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4 text-[#59635a]">
          <p>This restaurant is not taking online orders right now.</p>
        </CardContent>
      </Card>
    </div>
  )
}

type TrialExpiredInfo = {
  restaurantName: string
  supportWhatsapp: string | null
  supportEmail: string | null
}

/** The restaurant's free trial has ended: the web menu and table QR ordering are switched off. */
function trialExpiredInfoFrom(error: unknown): TrialExpiredInfo | null {
  if (!(error instanceof StorefrontApiError) || error.code !== "TRIAL_EXPIRED") return null
  const details = error.details ?? {}
  const text = (value: unknown) => (typeof value === "string" && value.trim() !== "" ? value.trim() : null)
  return {
    restaurantName: text(details.restaurant_name) ?? "This restaurant",
    supportWhatsapp: text(details.support_whatsapp),
    supportEmail: text(details.support_email),
  }
}

function StoreTrialExpired({ restaurantName, supportWhatsapp, supportEmail }: TrialExpiredInfo) {
  const message = `Hello OrderPilot, the free trial of ${restaurantName} has ended. I would like to activate my plan.`
  return (
    <div className="flex min-h-svh items-center justify-center bg-[#f1fcf1] px-4" data-testid="trial-expired-page">
      <Card className="w-full max-w-xl border-[#d9e4d6]">
        <CardHeader>
          <CardTitle className="text-2xl text-[#141e17]">Online ordering is paused</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4 text-[#59635a]">
          <p>
            The free trial of <strong className="text-[#141e17]">{restaurantName}</strong> has ended, so the web menu and
            table QR ordering are switched off for now.
          </p>
          <p>Customers: please contact the restaurant directly to place your order.</p>
          <div className="rounded-xl border border-[#d9e4d6] bg-[#f4f7f4] p-4 space-y-3">
            <p className="text-sm font-medium text-[#141e17]">Are you the restaurant owner?</p>
            <p className="text-sm">Talk to OrderPilot to activate your plan and bring online ordering back.</p>
            {supportWhatsapp ? (
              <a
                className="inline-flex h-11 items-center justify-center rounded-lg bg-[#25D366] px-5 text-sm font-semibold text-white transition hover:bg-[#1ebe5b]"
                href={`https://wa.me/${supportWhatsapp}?text=${encodeURIComponent(message)}`}
                rel="noopener noreferrer"
                target="_blank"
              >
                Contact us on WhatsApp
              </a>
            ) : supportEmail ? (
              <a className="text-sm font-semibold text-[#196E19] underline" href={`mailto:${supportEmail}`}>
                Email {supportEmail}
              </a>
            ) : null}
          </div>
        </CardContent>
      </Card>
    </div>
  )
}

function StoreNotFound() {
  return (
    <div className="flex min-h-svh items-center justify-center px-4">
      <Card className="w-full max-w-xl border-[#d9e4d6]">
        <CardHeader>
          <CardTitle className="text-3xl text-[#141e17]">Store not found</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4 text-[#59635a]">
          <p>The requested restaurant store could not be found.</p>
          <p>Please check the URL or use a valid restaurant link.</p>
        </CardContent>
      </Card>
    </div>
  )
}

function StoreLoadError({ onRetry }: { onRetry: () => void }) {
  return (
    <div className="flex min-h-svh items-center justify-center px-4">
      <Card className="w-full max-w-xl border-amber-200 bg-white">
        <CardHeader>
          <CardTitle className="text-3xl text-amber-700">Store temporarily unavailable</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4 text-[#59635a]">
          <p>We couldn&apos;t load this restaurant right now. Please try again.</p>
          <Button onClick={onRetry} className="bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl">
            Try Again
          </Button>
        </CardContent>
      </Card>
    </div>
  )
}

function TableQrValidationLoading() {
  return (
    <div className="flex min-h-svh items-center justify-center px-4 bg-[#f1fcf1]">
      <Card className="w-full max-w-md border-[#d9e4d6] bg-white">
        <CardContent className="flex items-center justify-center gap-3 py-12 text-sm text-slate-700">
          <div className="w-5 h-5 border-2 border-[#16A34A] border-t-transparent rounded-full animate-spin" />
          <span>Verifying table...</span>
        </CardContent>
      </Card>
    </div>
  )
}

function invalidTableQrMessage(code?: string) {
  if (code === "DINE_IN_DISABLED") {
    return "Table ordering is switched off for this restaurant right now. Please ask restaurant staff for assistance."
  }
  if (code === "NOT_FOUND" || code === "RESTAURANT_NOT_FOUND") {
    return "We could not find this restaurant. Please ask restaurant staff for assistance."
  }
  return "This table QR is no longer active. Please ask restaurant staff for assistance."
}

function InvalidTableQr({ temporary, onRetry, code }: { temporary: boolean; onRetry: () => void; code?: string }) {
  return (
    <div className="flex min-h-svh items-center justify-center px-4 bg-[#f1fcf1]">
      <Card className="w-full max-w-md border-rose-200 bg-white">
        <CardHeader>
          <CardTitle className="text-xl text-rose-700">
            {temporary ? "Unable to verify table QR" : "Invalid table QR"}
          </CardTitle>
        </CardHeader>
        <CardContent className="space-y-4 text-sm text-slate-600">
          <p>
            {temporary
              ? "We couldn't verify this table right now. Please try again."
              : invalidTableQrMessage(code)}
          </p>
          {temporary && (
            <Button onClick={onRetry} className="w-full bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl">
              Try Again
            </Button>
          )}
        </CardContent>
      </Card>
    </div>
  )
}

function LiveOrderTrackingRoute({
  currencyLabel,
  restaurantName,
  tableNumber,
  searchParams,
}: {
  currencyLabel: string
  restaurantName?: string
  tableNumber?: string | null
  isDineInMode: boolean
  searchParams: URLSearchParams
}) {
  const navigate = useNavigate()
  const { orderId, publicOrderId } = useParams()
  const activeOrderId = orderId || publicOrderId || ""
  const trackingToken = readOrderTrackingToken(orderId || "")

  const [orderData, setOrderData] = useState<OrderStatusResponse | null>(null)
  const [loading, setLoading] = useState(Boolean(activeOrderId))
  const [error, setError] = useState<string | null>(
    activeOrderId ? null : "No order ID specified.",
  )

  useEffect(() => {
    let active = true
    let timer: number | undefined
    let terminal = false

    if (!activeOrderId) {
      return
    }

    function scheduleNextPoll() {
      if (active && !terminal) timer = window.setTimeout(loadStatus, 10000)
    }

    function loadStatus() {
      fetchOrderStatus(activeOrderId, trackingToken)
        .then((data) => {
          if (!active) return
          setOrderData(data)
          setError(null)
          setLoading(false)
          terminal = normalizeTrackingStatus(data.status).terminal
          scheduleNextPoll()
        })
        .catch((err: { message?: string; status?: number }) => {
          if (!active) return
          setError((err as { message?: string })?.message || "Unable to verify order tracking credential.")
          setLoading(false)
          if (err.status !== 404) scheduleNextPoll()
        })
    }

    loadStatus()
    return () => {
      active = false
      terminal = true
      if (timer !== undefined) window.clearTimeout(timer)
    }
  }, [activeOrderId, trackingToken])

  if (loading) {
    return (
      <div className="flex min-h-svh items-center justify-center px-4 bg-[#f1fcf1]">
        <div className="flex items-center gap-2 text-sm text-slate-700">
          <div className="w-5 h-5 border-2 border-[#16A34A] border-t-transparent rounded-full animate-spin" />
          <span>Fetching real-time order status...</span>
        </div>
      </div>
    )
  }

  if (error || !orderData) {
    return (
      <div className="flex min-h-svh items-center justify-center px-4 bg-[#f1fcf1]">
        <Card className="w-full max-w-md border-rose-200 bg-white">
          <CardHeader>
            <CardTitle className="text-xl text-rose-700">Order Not Found</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4 text-slate-600 text-sm">
            <p>Order could not be found or tracking link is invalid.</p>
            <Button
              onClick={() => navigate(withTenantQuery("/", searchParams))}
              className="w-full bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl"
            >
              Return to Store Menu
            </Button>
          </CardContent>
        </Card>
      </div>
    )
  }

  const trackingStatus = normalizeTrackingStatus(orderData.status)

  const trackingItems = (orderData.items || []).map((item, idx) => ({
    id: `item-${idx}`,
    name: item.name + (item.variant ? ` (${item.variant})` : ""),
    quantity: item.quantity,
    unitPrice: item.unitPrice,
  }))

  const isDineIn = orderData.fulfillmentType === "dine_in"
  const isPickup = orderData.fulfillmentType === "pickup"
  const displayTable = orderData.tableNumber || tableNumber

  return (
    <CustomerOrderTrackingPage
      activeMobileTab="cart"
      currencyLabel={currencyLabel}
      deliveryAddress={isDineIn ? `Table ${displayTable}` : (orderData.fulfillmentType === "delivery" ? orderData.deliveryAddress || "" : "")}
      deliveryFee={orderData.deliveryFee ?? 0}
      discountAmount={orderData.discount ?? 0}
      totalAmount={orderData.total}
      estimatedArrival={isDineIn ? "Coming to your table" : "Status updates are shown here"}
      isDineIn={isDineIn}
      fulfillmentMode={orderData.fulfillmentType as "delivery" | "pickup" | "dine_in" | undefined}
      isOpeningWhatsApp={false}
      items={trackingItems}
      onMobileTabChange={(tab) => {
        if (tab === "menu") navigate(withTenantQuery("/", searchParams))
      }}
      onWhatsAppConfirmation={() => undefined}
      orderId={`#${orderData.orderNumber}`}
      paymentMethod={orderData.paymentMethod}
      paymentStatus={orderData.paymentStatus}
      riderEtaValue={isDineIn ? "" : ""}
      trackingSteps={isPickup ? [
        { id: "pending_confirmation", label: "Order Received", description: "Order received by restaurant" },
        { id: "confirmed", label: "Order Confirmed", description: "Restaurant confirmed your order" },
        { id: "preparing", label: "Preparing", description: "Kitchen is preparing your order" },
        { id: "ready", label: "Ready for Pickup", description: "Your order is ready at the counter" },
        { id: "completed", label: "Picked Up / Completed", description: "Order completed" },
      ] : undefined}
      status={trackingStatus.status}
      successMessage={
        isDineIn
          ? `Your dine-in order for Table ${displayTable} has been received and is being prepared.`
          : "Your order has been placed successfully."
      }
      successTitle={isDineIn ? `Table ${displayTable} Order Active` : trackingStatus.status === "confirmed" ? (restaurantName ? `${restaurantName} — Order Confirmed` : "Order Confirmed") : "Order Received"}
      tableNumber={displayTable}
    />
  )
}

function StoreApp() {
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const [storeCatalog, setStoreCatalog] = useState<StorefrontCatalog | null>(null)
  const [tenantState, setTenantState] = useState<TenantState>("loading")
  // Set when the server says this restaurant's free trial has ended (from the menu, a table QR, an order or a visit).
  const [trialExpired, setTrialExpired] = useState<TrialExpiredInfo | null>(null)
  const [cartItems, setCartItems] = useState<CustomerCartItem[]>([])
  const [cartLimitMessage, setCartLimitMessage] = useState<string | null>(null)
  const [cartReviewRequired, setCartReviewRequired] = useState(false)
  const [selectedProduct, setSelectedProduct] = useState<MenuProduct | null>(null)
  const [selectedDeal, setSelectedDeal] = useState<MenuDeal | null>(null)
  const [fulfillmentMode, setFulfillmentMode] = useState<"delivery" | "pickup" | "dine_in">("delivery")
  const [isSubmittingOrder, setIsSubmittingOrder] = useState(false)
  const [tableQrValidation, setTableQrValidation] = useState<TableQrValidation | null>(null)
  const [tableQrRetry, setTableQrRetry] = useState(0)
  const [tableVisitState, setTableVisitState] = useState<"idle" | "resolving" | "hub" | "ordering" | "recovery" | "ended">("idle")
  const [tableHubData, setTableHubData] = useState<TableSessionHubResponse | null>(null)
  const [tenantRetry, setTenantRetry] = useState(0)
  const checkoutAttemptRef = useRef<CheckoutAttemptState>({
    fingerprint: null,
    idempotencyKey: null,
  })

  const initialSlug = useMemo(() => getStoreSlug(), [])
  const [currentSlug, setCurrentSlug] = useState(initialSlug)
  const [isResolvingHost, setIsResolvingHost] = useState(!initialSlug)

  // Read table ordering params from QR code URL
  const tableNumber = searchParams.get("table")
  const tableToken = searchParams.get("table_token") || searchParams.get("token")
  const isSanitizedTableVisit = searchParams.get("visit") === "1" && Boolean(tableNumber)
  const hasTableQrParams = tableNumber !== null || tableToken !== null
  const tableQrValidationKey = `${currentSlug}:${tableNumber}:${tableToken}:${tableQrRetry}`
  const tableQrState: TableQrState = !hasTableQrParams
    ? "none"
    : !tableNumber || !tableToken
      ? "invalid"
      : tableQrValidation?.key === tableQrValidationKey
        ? tableQrValidation.state
        : "validating"
  const isSessionOrdering = tableVisitState === "ordering"
  const isDineInMode = tableQrState === "valid" || isSessionOrdering
  const lastTrackedOrderId = isDineInMode ? "" : getLastTrackedOrderId(currentSlug)

  // Keep the cart across a page refresh. Restoring waits for the fresh catalog so
  // removed dishes are dropped and prices are re-checked (never trust saved prices).
  const cartScopeKey = `${currentSlug}|${tableNumber || "web"}`
  const [hydratedCartScope, setHydratedCartScope] = useState<string | null>(null)
  useEffect(() => {
    if (!currentSlug || !storeCatalog || hydratedCartScope === cartScopeKey) return
    const saved = loadCart(currentSlug, tableNumber)
    if (saved.length) {
      const { items, changed } = reconcileCartWithCatalog(saved, storeCatalog)
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setCartItems((current) => (current.length ? current : items))
      if (changed) setCartReviewRequired(true)
    }
    setHydratedCartScope(cartScopeKey)
  }, [cartScopeKey, currentSlug, hydratedCartScope, storeCatalog, tableNumber])
  useEffect(() => {
    if (!currentSlug || hydratedCartScope !== cartScopeKey) return
    if (cartItems.length) saveCart(currentSlug, tableNumber, cartItems)
    else clearCart(currentSlug, tableNumber)
  }, [cartItems, cartScopeKey, currentSlug, hydratedCartScope, tableNumber])

  const documentTitle = storeCatalog?.restaurant.name
    ? isDineInMode && tableNumber
      ? `Table ${tableNumber} | ${storeCatalog.restaurant.name}`
      : `${storeCatalog.restaurant.name} | Menu`
    : null
  useEffect(() => {
    if (!documentTitle) return
    const previousTitle = document.title
    document.title = documentTitle
    return () => {
      document.title = previousTitle
    }
  }, [documentTitle])

  // The browser tab icon is the restaurant's own logo (different for every restaurant). A restaurant without an
  // uploaded logo gets no icon at all, never a default one.
  const faviconUrl = storeCatalog?.restaurant.imageUrl?.trim() || null
  useEffect(() => {
    if (!faviconUrl) return
    const link = document.querySelector<HTMLLinkElement>('link[rel~="icon"]')
    if (!link) return
    const previousHref = link.getAttribute("href")
    const previousType = link.getAttribute("type")
    link.setAttribute("href", faviconUrl)
    link.removeAttribute("type") // the browser works out the image type itself
    return () => {
      if (previousHref === null) link.removeAttribute("href")
      else link.setAttribute("href", previousHref)
      if (previousType === null) link.removeAttribute("type")
      else link.setAttribute("type", previousType)
    }
  }, [faviconUrl])

  const effectiveFulfillmentMode: "delivery" | "pickup" | "dine_in" = useMemo(() => {
    if (isDineInMode) return "dine_in"
    const deliveryEnabled = storeCatalog?.restaurant.deliveryEnabled ?? true
    const takeawayEnabled = storeCatalog?.restaurant.takeawayEnabled ?? true

    if (!deliveryEnabled && takeawayEnabled) {
      return "pickup"
    }
    if (!takeawayEnabled && deliveryEnabled) {
      return "delivery"
    }
    return fulfillmentMode === "pickup" ? "pickup" : "delivery"
  }, [isDineInMode, storeCatalog?.restaurant.deliveryEnabled, storeCatalog?.restaurant.takeawayEnabled, fulfillmentMode])

  useEffect(() => {
    if (currentSlug) return
    let isMounted = true
    resolveStorefrontHost()
      .then((slug) => {
        if (!isMounted) return
        setCurrentSlug(slug)
      })
      .catch(() => {
        if (isMounted) setTenantState("not_found")
      })
      .finally(() => {
        if (isMounted) setIsResolvingHost(false)
      })
    return () => {
      isMounted = false
    }
  }, [currentSlug])

  useEffect(() => {
    let isMounted = true

    if (!currentSlug) return () => {
      isMounted = false
    }

    if (!tableNumber || !tableToken) {
      return () => {
        isMounted = false
      }
    }

    validateTableQr(currentSlug, tableNumber, tableToken)
      .then(() => {
        if (isMounted) setTableQrValidation({ key: tableQrValidationKey, state: "valid" })
      })
      .catch((error: { status?: number; code?: string }) => {
        if (!isMounted) return
        const expired = trialExpiredInfoFrom(error)
        if (expired) setTrialExpired(expired)
        setTableQrValidation({
          key: tableQrValidationKey,
          state: error.status && error.status >= 400 && error.status < 500 ? "invalid" : "error",
          code: error.code,
        })
      })

    return () => {
      isMounted = false
    }
  }, [currentSlug, tableNumber, tableToken, tableQrValidationKey])

  useEffect(() => {
    if (!currentSlug || !tableNumber || !isSanitizedTableVisit) return
    let active = true

    void Promise.resolve().then(() => {
      if (!active) return

      const credential = getTableSessionCredential(currentSlug, tableNumber)
      if (!credential) {
        setTableVisitState("recovery")
        return
      }

      setTableVisitState("resolving")
      fetchTableSessionHub(currentSlug, tableNumber, credential.token)
        .then((data) => {
          if (!active) return
          setTableHubData(data)
          setTableVisitState("hub")
        })
        .catch((error) => {
          if (!active) return
          if (isAuthoritativeSessionFailure(error)) clearTableSessionCredential(currentSlug, tableNumber)
          setTableVisitState("recovery")
        })
    })

    return () => {
      active = false
    }
  }, [currentSlug, tableNumber, isSanitizedTableVisit])

  useEffect(() => {
    if (!currentSlug || !tableNumber || !tableToken || tableQrState !== "valid" || isSanitizedTableVisit) return
    let active = true

    void Promise.resolve().then(() => {
      if (!active) return

      const credential = getTableSessionCredential(currentSlug, tableNumber)
      setTableVisitState("resolving")
      resolveTableSession(currentSlug, tableNumber, tableToken, credential?.token)
        .then(async (resolution) => {
          if (!active) return
          if (resolution.state === "available") {
            clearTableSessionCredential(currentSlug, tableNumber)
            setTableVisitState("idle")
            return
          }
          if (resolution.state === "active_requires_recovery") {
            if (credential) clearTableSessionCredential(currentSlug, tableNumber)
            setTableVisitState("recovery")
            return
          }
          if (resolution.state !== "active_authorized") {
            setTableVisitState("idle")
            return
          }
          if (!credential) {
            setTableVisitState("recovery")
            return
          }
          const data = await fetchTableSessionHub(currentSlug, tableNumber, credential.token)
          if (!active) return
          setTableHubData(data)
          setTableVisitState("hub")
          navigate(`/?table=${encodeURIComponent(tableNumber)}&visit=1`, { replace: true })
        })
        .catch(() => {
          if (!active) return
          if (credential) clearTableSessionCredential(currentSlug, tableNumber)
          setTableVisitState("recovery")
        })
    })

    return () => {
      active = false
    }
  }, [currentSlug, tableNumber, tableToken, tableQrState, isSanitizedTableVisit, navigate])

  useEffect(() => {
    if (tableVisitState !== "hub" || !currentSlug || !tableNumber) return
    const credential = getTableSessionCredential(currentSlug, tableNumber)
    if (!credential) return
    let active = true
    const refresh = async () => {
      if (document.visibilityState !== "visible") return
      try {
        const data = await fetchTableSessionHub(currentSlug, tableNumber, credential.token)
        if (active) setTableHubData(data)
      } catch (error) {
        if (!active) return
        const expired = trialExpiredInfoFrom(error)
        if (expired) {
          setTrialExpired(expired)
          return
        }
        if (isAuthoritativeSessionFailure(error)) {
          clearTableSessionCredential(currentSlug, tableNumber)
          setTableHubData(null)
          setTableVisitState("ended")
        }
      }
    }
    const interval = window.setInterval(() => void refresh(), 5000)
    const onVisibilityChange = () => {
      if (document.visibilityState === "visible") void refresh()
    }
    document.addEventListener("visibilitychange", onVisibilityChange)
    return () => {
      active = false
      window.clearInterval(interval)
      document.removeEventListener("visibilitychange", onVisibilityChange)
    }
  }, [tableVisitState, currentSlug, tableNumber])

  // Auto-set fulfillment mode only after backend QR validation succeeds.
  useEffect(() => {
    if (isDineInMode && fulfillmentMode !== "dine_in") {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setFulfillmentMode("dine_in")
    }
  }, [isDineInMode, fulfillmentMode])

  useEffect(() => {
    let isMounted = true

    if (hasTableQrParams && tableQrState !== "valid") return () => {
      isMounted = false
    }

    if (!currentSlug) return () => {
      isMounted = false
    }

    fetchStorefrontMenu(currentSlug)
      .then((data) => {
        if (!isMounted) return
        setStoreCatalog(data)
        setTenantState("active")
      })
      .catch((err) => {
        if (!isMounted) return
        const expired = trialExpiredInfoFrom(err)
        if (expired) {
          setTrialExpired(expired)
          return
        }
        console.error("Storefront API error:", err)
        setTenantState(err instanceof StorefrontApiError && err.status === 404 ? "not_found" : "error")
      })

    return () => {
      isMounted = false
    }
  }, [currentSlug, hasTableQrParams, tableQrState, tenantRetry])

  const checkoutItems = useMemo(
    () =>
      cartItems.map((item) => ({
        id: item.id,
        name: item.name,
        details: item.details,
        imageUrl: item.imageUrl,
        quantity: item.quantity,
        unitPrice: item.price,
      })),
    [cartItems],
  )

  function addSimpleProduct(product: MenuProduct) {
    setCartReviewRequired(false)
    setCartItems((current) => {
      const existing = current.find((item) => item.productId === product.id && !item.details)
      if (existing) {
        return current.map((item) =>
          item.id === existing.id
            ? { ...item, quantity: Math.min(MAX_QUANTITY_PER_LINE, item.quantity + 1) }
            : item,
        )
      }

      if (current.length >= MAX_ORDER_LINES) {
        setCartLimitMessage(`You can add up to ${MAX_ORDER_LINES} different items to one order.`)
        return current
      }

      return [
        ...current,
        {
          id: crypto.randomUUID(),
          productId: product.id,
          name: product.name,
          imageUrl: product.imageUrl,
          price: product.price,
          quantity: 1,
        },
      ]
    })
  }

  function handleProductAdd(product: MenuProduct) {
    if (product.variants?.length || product.addOns?.length) {
      setSelectedProduct(product)
      return
    }

    addSimpleProduct(product)
  }

  async function handleAddMoreItems() {
    if (!currentSlug || !tableNumber) return
    setTableVisitState("resolving")
    try {
      const catalog = storeCatalog ?? await fetchStorefrontMenu(currentSlug)
      setStoreCatalog(catalog)
      setTenantState("active")
      setFulfillmentMode("dine_in")
      setCartItems([])
      setTableVisitState("ordering")
      navigate(`/?table=${encodeURIComponent(tableNumber)}&visit=1`, { replace: true })
    } catch {
      setTableVisitState("hub")
    }
  }

  async function handleCreateTableServiceRequest(type: "call_waiter" | "request_bill", reason?: string) {
    if (!currentSlug || !tableNumber) return
    const credential = getTableSessionCredential(currentSlug, tableNumber)
    if (!credential) { setTableVisitState("recovery"); return }
    const created = await createTableServiceRequest(currentSlug, tableNumber, type, credential.token, reason)
    setTableHubData((current) => current ? {
      ...current,
      requests: [...(current.requests ?? []).filter((request) => request.id !== created.id), created],
    } : current)
  }

  async function handleCreateOrderChangeRequest(payload: {
    orderId: string
    type: "change_order" | "cancel_order"
    customerNote?: string
    reasonCode?: string
  }) {
    if (!currentSlug || !tableNumber) return
    const credential = getTableSessionCredential(currentSlug, tableNumber)
    if (!credential) {
      clearTableSessionCredential(currentSlug, tableNumber)
      setTableHubData(null)
      setTableVisitState("recovery")
      return
    }
    try {
      await createTableOrderRequest(
        currentSlug,
        tableNumber,
        payload.orderId,
        payload.type,
        credential.token,
        {
          customer_note: payload.customerNote,
          reason_code: payload.reasonCode,
        },
      )
      const refreshedHub = await fetchTableSessionHub(currentSlug, tableNumber, credential.token)
      setTableHubData(refreshedHub)
    } catch (err) {
      if (err instanceof StorefrontApiError && (err.status === 401 || err.status === 403 || err.status === 404)) {
        clearTableSessionCredential(currentSlug, tableNumber)
        setTableHubData(null)
        setTableVisitState("recovery")
      }
      throw err
    }
  }

  async function handlePlaceOrder(orderData?: {
    customer?: { fullName: string; phone: string; deliveryAddress: string }
    paymentMethod?: string
    notes?: string
  }) {
    if (isDineInMode && (!tableNumber || (!isSessionOrdering && !tableToken))) return
    if (cartItems.length === 0 || cartItems.length > MAX_ORDER_LINES) return
    if (cartReviewRequired) return

    setIsSubmittingOrder(true)

    try {
      const paymentMethod = "cod"
      const orderItems = cartItems.map((item) => {
        const customItem = item as typeof item & {
          variantId?: string
          addOnIds?: string[]
          selectedAddOns?: Array<{ id: string; name: string; price: number }>
          isDeal?: boolean
          dealId?: string
          specialInstructions?: string
        }
        if (customItem.isDeal || customItem.dealId) {
          return {
            menu_deal_id: customItem.dealId || item.productId,
            quantity: item.quantity,
            expected_unit_price: item.price,
            special_instructions: customItem.specialInstructions || null,
          }
        }
          return {
            menu_item_id: item.productId,
            quantity: item.quantity,
            expected_unit_price: item.price,
            variant_id: customItem.variantId || null,
            add_on_ids: customItem.addOnIds ?? [],
            special_instructions: customItem.specialInstructions || null,
          }
      })

      const orderNote = orderData?.notes?.trim() || ""
      const existingSession = tableNumber ? getTableSessionCredential(currentSlug, tableNumber) : null
      checkoutAttemptRef.current = ensureCheckoutAttemptKey(checkoutAttemptRef.current, {
        tableNumber: tableNumber || "web-storefront",
        tableToken: isSessionOrdering ? (existingSession?.sessionId || "active-session") : (tableToken || ""),
        customerName: isSessionOrdering ? "" : (orderData?.customer?.fullName?.trim() || ""),
        customerPhone: isSessionOrdering ? "" : (orderData?.customer?.phone?.trim() || ""),
        paymentMethod,
        fulfillmentType: effectiveFulfillmentMode,
        deliveryAddress: effectiveFulfillmentMode === "delivery" ? (orderData?.customer?.deliveryAddress?.trim() || "") : "",
        notes: orderNote || undefined,
        items: orderItems,
      })

      const payload: PlaceOrderPayload = isDineInMode ? {
        table_number: tableNumber || undefined,
        ...(tableToken && !isSessionOrdering ? { table_token: tableToken } : {}),
        customer_name: isSessionOrdering ? undefined : (orderData?.customer?.fullName?.trim() || undefined),
        customer_phone: isSessionOrdering ? undefined : (orderData?.customer?.phone?.trim() || undefined),
        payment_method: paymentMethod,
        items: orderItems,
        ...(orderNote ? { notes: orderNote } : {}),
        idempotency_key: checkoutAttemptRef.current.idempotencyKey || undefined,
      } : {
        fulfillment_type: effectiveFulfillmentMode === "pickup" ? "pickup" : "delivery",
        customer_name: orderData?.customer?.fullName?.trim() || undefined,
        customer_phone: orderData?.customer?.phone?.trim() || undefined,
        delivery_address: effectiveFulfillmentMode === "delivery" ? orderData?.customer?.deliveryAddress?.trim() || undefined : undefined,
        payment_method: paymentMethod, items: orderItems,
        ...(orderNote ? { notes: orderNote } : {}),
        idempotency_key: checkoutAttemptRef.current.idempotencyKey || undefined,
      }

      if (orderItems.some((item) => item.quantity < 1 || item.quantity > MAX_QUANTITY_PER_LINE)) {
        throw new Error(`Each item quantity must be between 1 and ${MAX_QUANTITY_PER_LINE}.`)
      }
      if (orderItems.some((item) => (item.add_on_ids?.length ?? 0) > MAX_ADDONS_PER_LINE)) {
        throw new Error(`Each item can have up to ${MAX_ADDONS_PER_LINE} add-ons.`)
      }
      if (new TextEncoder().encode(JSON.stringify(payload)).byteLength > MAX_PUBLIC_ORDER_REQUEST_BYTES) {
        throw new Error("This order is too large. Please reduce item notes or cart details.")
      }

      const result = isDineInMode
        ? await placeStorefrontOrder(currentSlug, payload, existingSession?.token)
        : await placeWebStorefrontOrder(currentSlug, payload)

      checkoutAttemptRef.current = { fingerprint: null, idempotencyKey: null }
      setCartReviewRequired(false)
      setCartItems([])
      if (result.tableSession) {
        const activeTable = tableNumber || ""
        saveTableSessionCredential(currentSlug, activeTable, result.tableSession.id, result.tableSession.token)
        navigate(`/?table=${encodeURIComponent(activeTable)}&visit=1`, { replace: true })
        const refreshedHub = await fetchTableSessionHub(currentSlug, activeTable, result.tableSession.token)
        setTableHubData(refreshedHub)
        setTableVisitState("hub")
        return
      }
      if (result.trackingToken) {
        saveOrderTracking(currentSlug, result.id, result.trackingToken)
        navigate(`/order/${result.id}/track`)
      }
    } catch (err: unknown) {
      if (err instanceof StorefrontApiError && (err.code === "DELIVERY_DISABLED" || err.code === "TAKEAWAY_DISABLED")) {
        try {
          const refreshedCatalog = await fetchStorefrontMenu(currentSlug)
          setStoreCatalog(refreshedCatalog)
          setTenantState("active")
        } catch {
          // ignore error
        }
        alert(err.message || "The selected service channel is currently disabled for this restaurant.")
        return
      }
      if (err instanceof StorefrontApiError && err.code === "CART_CHANGED") {
        try {
          const refreshedCatalog = await fetchStorefrontMenu(currentSlug)
          setStoreCatalog(refreshedCatalog)
          setTenantState("active")
          setCartItems((current) => current.map((item) => {
            const customItem = item as typeof item & { isDeal?: boolean; dealId?: string; variantId?: string; addOnIds?: string[] }
            if (customItem.isDeal || customItem.dealId) {
              const deal = refreshedCatalog.deals.find((candidate) => candidate.id === (customItem.dealId || item.productId))
              return deal?.price === undefined ? item : { ...item, price: deal.price }
            }
            const product = refreshedCatalog.products.find((candidate) => candidate.id === item.productId)
            if (!product) return item
            const selectedVariant = customItem.variantId
              ? product.variants?.find((variant) => variant.id === customItem.variantId)
              : undefined
            const selectedAddOnTotal = (customItem.addOnIds ?? []).reduce((total, addOnId) => {
              const addOn = product.addOns?.find((candidate) => candidate.id === addOnId)
              return total + (addOn?.price ?? 0)
            }, 0)
            return { ...item, price: (selectedVariant?.price ?? product.price) + selectedAddOnTotal }
          }))
          setCartReviewRequired(true)
          navigate(withTenantQuery("/checkout", searchParams))
        } catch {
          setCartReviewRequired(true)
        }
        return
      }
      const expiredWhileOrdering = trialExpiredInfoFrom(err)
      if (expiredWhileOrdering) {
        setTrialExpired(expiredWhileOrdering)
        return
      }
      if (err instanceof StorefrontApiError && err.code === "ONLINE_ORDERING_PAUSED") {
        // The menu was older than the pause: re-read it so the page shows the pause, and keep the cart for later.
        try {
          setStoreCatalog(await fetchStorefrontMenu(currentSlug))
          setTenantState("active")
        } catch {
          // the refusal below still explains it
        }
        alert(err.message || ONLINE_ORDERING_PAUSED_FALLBACK)
        return
      }
      if (err instanceof StorefrontApiError && err.code === "RESTAURANT_CLOSED") {
        alert("The restaurant is closed right now, so your order was not placed.")
        return
      }
      const errorObj = err as { message?: string }
      console.error("Order placement failed:", err)
      alert(errorObj.message || "Order placement failed. Please try again.")
    } finally {
      setIsSubmittingOrder(false)
    }
  }

  if (trialExpired) return <StoreTrialExpired {...trialExpired} />
  if (isResolvingHost || (isSanitizedTableVisit && tableVisitState === "idle") || tableVisitState === "resolving") return <TableQrValidationLoading />
  if (tableVisitState === "hub" && tableHubData) return <CustomerTableHubPage data={tableHubData} onAddMore={handleAddMoreItems} onCreateRequest={handleCreateTableServiceRequest} onCreateOrderRequest={handleCreateOrderChangeRequest} />
  if (tableVisitState === "ended") return <div className="flex min-h-svh items-center justify-center px-4"><Card className="w-full max-w-md"><CardHeader><CardTitle>Table visit ended</CardTitle></CardHeader><CardContent className="space-y-3 text-[#59635a]"><p>Thanks for dining with us.</p><p>Scan the table QR again to start a new visit.</p></CardContent></Card></div>
  if (tableVisitState === "recovery") return <div className="flex min-h-svh items-center justify-center px-4"><Card className="w-full max-w-md"><CardHeader><CardTitle>Table {tableNumber} visit unavailable</CardTitle></CardHeader><CardContent className="space-y-4 text-[#59635a]">{isSanitizedTableVisit ? <p>This table visit needs to be reopened from the table QR. Scan the QR code on your table again, or ask restaurant staff for help.</p> : <><p>An active table session already exists. To protect the current guest&apos;s order, this QR alone cannot open the visit.</p><Button onClick={() => setTableQrRetry((count) => count + 1)}>Try Again</Button><p className="text-sm">Ask restaurant staff for help.</p></>}</CardContent></Card></div>
  if (!isSanitizedTableVisit && hasTableQrParams && tableQrState === "validating") return <TableQrValidationLoading />
  if (!isSanitizedTableVisit && hasTableQrParams && tableQrState === "invalid") return <InvalidTableQr temporary={false} onRetry={() => undefined} code={tableQrValidation?.code} />
  if (!isSanitizedTableVisit && hasTableQrParams && tableQrState === "error") {
    return <InvalidTableQr temporary onRetry={() => setTableQrRetry((count) => count + 1)} />
  }
  if (tenantState === "loading") {
    return (
      <div className="flex min-h-svh items-center justify-center px-4">
        <Card className="w-full max-w-xl border-[#d9e4d6]">
          <CardHeader>
            <CardTitle className="text-3xl text-[#141e17]">Resolving tenant</CardTitle>
          </CardHeader>
          <CardContent className="space-y-3 text-[#59635a]">
            <p>Hostname: {window.location.hostname || "localhost"}</p>
            <p>Matching the public store against the route contract.</p>
          </CardContent>
        </Card>
      </div>
    )
  }

  // Only delivery/pickup web ordering is paused by opening hours. Table (dine-in)
  // guests are never blocked, and isOpen === null (hours not set) is not "closed".
  const isOrderingClosed = !isDineInMode && storeCatalog?.restaurant.isOpen === false
  // Phase 8: the server may pause new orders of this channel (commercial access policy). Display only: the server decides.
  const orderingPausedMessage = onlineOrderingPausedMessage(storeCatalog?.restaurant.onlineOrdering, isDineInMode)
  const isOrderingBlocked = isOrderingClosed || orderingPausedMessage !== null
  if (tenantState === "unavailable") return <StoreUnavailable />
  if (tenantState === "not_found") return <StoreNotFound />
  if (tenantState === "error") return <StoreLoadError onRetry={() => {
    setTenantState("loading")
    setTenantRetry((count) => count + 1)
  }} />

  return (
    <>
      <Routes>
        {/* There are no customer accounts: an old /login link just opens the menu. */}
        <Route element={<Navigate replace to={withTenantQuery("/", searchParams)} />} path="/login" />
        <Route
          element={
            <>
              {cartReviewRequired && (
                <div className="mx-auto flex max-w-3xl items-center justify-between gap-3 border-b border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                  <span>One or more items changed since you opened the menu. Please review your cart.</span>
                  <span className="flex shrink-0 gap-2">
                    <Button type="button" variant="outline" onClick={() => navigate(withTenantQuery("/checkout", searchParams))}>
                      Review Cart
                    </Button>
                    <Button type="button" onClick={() => setCartReviewRequired(false)}>
                      Accept updated prices
                    </Button>
                  </span>
                </div>
              )}
              {/* Dine-in table banner */}
              {isDineInMode && (
                <div className="sticky top-0 z-50 flex items-center justify-center gap-2 bg-[#16A34A] px-4 py-2.5 text-white text-sm font-semibold shadow-md tracking-wide">
                  <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" /></svg>
                  <span>{`DINE-IN • TABLE ${tableNumber}`}</span>
                  {isSessionOrdering && (
                    <Button
                      className="ml-2 h-8 border-white/60 bg-transparent px-3 text-white hover:bg-white/15 hover:text-white"
                      onClick={() => { setCartItems([]); setTableVisitState("hub"); navigate(`/?table=${encodeURIComponent(tableNumber || "")}&visit=1`, { replace: true }) }}
                      type="button"
                      variant="outline"
                    >
                      Back to My Table
                    </Button>
                  )}
                </div>
              )}
              {cartLimitMessage && (
                <div className="mx-auto max-w-7xl px-4 pt-3 text-center text-sm font-medium text-amber-700">
                  {cartLimitMessage}
                </div>
              )}
              <CustomerMenuPage
                activeMobileTab="menu"
                cartItems={cartItems}
                categories={storeCatalog?.categories ?? []}
                currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
                deals={storeCatalog?.deals as unknown as MenuDeal[]}
                deliveryFee={0}
                fulfillmentMode={effectiveFulfillmentMode}
                isDineIn={isDineInMode}
                tableNumber={tableNumber || undefined}
                onAddProduct={handleProductAdd}
                onCartItemQuantityChange={(item, quantity) => {
                  setCartReviewRequired(false)
                  setCartItems((current) =>
                    current.map((entry) =>
                      entry.id === item.id
                        ? {
                            ...entry,
                            quantity: Math.min(MAX_QUANTITY_PER_LINE, Math.max(1, quantity)),
                          }
                        : entry,
                    ),
                  )
                }}
                onCartItemRemove={(item) => {
                  setCartReviewRequired(false)
                  setCartItems((current) => current.filter((entry) => entry.id !== item.id))
                }}
                onCheckout={() => navigate(withTenantQuery("/checkout", searchParams))}
                onTrackLastOrder={lastTrackedOrderId ? () => navigate(`/order/${lastTrackedOrderId}/track`) : undefined}
                onFulfillmentModeChange={isDineInMode ? () => {} : setFulfillmentMode}
                onMobileTabChange={(tab) => {
                  if (tab === "cart") navigate(withTenantQuery("/checkout", searchParams))
                }}
                onDealSelect={setSelectedDeal}
                onProductSelect={setSelectedProduct}
                products={storeCatalog?.products as unknown as MenuProduct[]}
                restaurant={storeCatalog?.restaurant as unknown as React.ComponentProps<typeof CustomerMenuPage>["restaurant"]}
                tax={0}
              />
              <CustomerDealDialog
                closedTitle={orderingPausedMessage ?? undefined}
                orderingClosed={isOrderingBlocked}
                currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
                deal={selectedDeal as DealDetails | null}
                key={selectedDeal?.id ?? "deal-dialog-closed"}
                onAddDealToCart={(deal) => {
                  setCartReviewRequired(false)
                  setCartItems((current) => {
                    if (current.length >= MAX_ORDER_LINES) {
                      setCartLimitMessage(`You can add up to ${MAX_ORDER_LINES} different items to one order.`)
                      return current
                    }
                    return [
                    ...current,
                    {
                      id: crypto.randomUUID(),
                      productId: deal.id,
                      dealId: deal.id,
                      isDeal: true,
                      name: deal.title,
                      imageUrl: deal.imageUrl,
                      price: deal.price ?? 0,
                      quantity: 1,
                      details: (deal.products ?? [])
                        .map((product) =>
                          `${product.quantity ? `${product.quantity}x ` : ""}${product.name}`,
                        )
                        .join(" • "),
                    },
                    ]
                  })
                  setSelectedDeal(null)
                }}
                onOpenChange={(open) => {
                  if (!open) setSelectedDeal(null)
                }}
                open={Boolean(selectedDeal)}
              />
              <CustomerProductCustomizationDialog
                closedTitle={orderingPausedMessage ?? undefined}
                orderingClosed={isOrderingBlocked}
                basePrice={selectedProduct?.price ?? 0}
                currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
                extras={selectedProduct?.addOns ?? []}
                frequentlyBoughtTogether={[]}
                key={selectedProduct?.id ?? "dialog-closed"}
                onAddToCart={(payload) => {
                  setCartReviewRequired(false)
                  const product = selectedProduct ?? (storeCatalog?.products[0] as unknown as MenuProduct)
                  const variants = product.variants || []
                  const sizeLabel = variants.find((size) => size.id === payload.sizeId)?.name

                  setCartItems((current) => {
                    if (current.length >= MAX_ORDER_LINES) {
                      setCartLimitMessage(`You can add up to ${MAX_ORDER_LINES} different items to one order.`)
                      return current
                    }
                    return [
                    ...current,
                    {
                      id: crypto.randomUUID(),
                      productId: product.id,
                      variantId: payload.sizeId,
                      addOnIds: payload.extraIds,
                      selectedAddOns: (product.addOns ?? [])
                        .filter((addOn) => payload.extraIds.includes(addOn.id))
                        .map((addOn) => ({ id: addOn.id, name: addOn.name, price: addOn.price })),
                      specialInstructions: payload.specialInstructions,
                      name: product.name,
                      imageUrl: product.imageUrl,
                      price: payload.unitPrice,
                      quantity: payload.quantity,
                      details: formatDetails({
                        sizeLabel,
                        extras: (product.addOns ?? [])
                          .filter((addOn) => payload.extraIds.includes(addOn.id))
                          .map((addOn) => `${addOn.name} (+${formatCurrency(addOn.price, storeCatalog?.restaurant.currencyLabel || "Rs.")})`),
                        suggestions: [],
                        notes: payload.specialInstructions,
                      }),
                    },
                    ]
                  })
                  setSelectedProduct(null)
                }}
                onOpenChange={(open) => {
                  if (!open) setSelectedProduct(null)
                }}
                open={Boolean(selectedProduct)}
                product={
                  selectedProduct
                    ? ({
                        id: selectedProduct.id,
                        name: selectedProduct.name,
                        description: selectedProduct.description,
                        imageUrl: selectedProduct.imageUrl,
                      } satisfies CustomizableProduct)
                    : undefined
                }
                sizeOptions={
                  selectedProduct?.variants ?? []
                }
              />
            </>
          }
          path="/"
        />
        <Route
          element={
            <CustomerCheckoutPage
              activeMobileTab="cart"
              bankDetails={storeCatalog?.restaurant.bankDetails ?? undefined}
              currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
              deliveryFee={effectiveFulfillmentMode === "delivery" ? (storeCatalog?.restaurant.deliveryFee ?? 150) : 0}
              initialCustomerDetails={{
                fullName: "",
                phone: "",
                deliveryAddress: isDineInMode ? `Table ${tableNumber}` : "",
              }}
              isDineIn={isDineInMode}
              isSupplementalOrder={isSessionOrdering}
              isSubmitting={isSubmittingOrder}
              isRestaurantClosed={isOrderingClosed}
              orderingPausedMessage={orderingPausedMessage}
              isWebOrderingDisabled={!isDineInMode && (
                (storeCatalog?.restaurant.deliveryEnabled === false && storeCatalog?.restaurant.takeawayEnabled === false) ||
                (effectiveFulfillmentMode === "delivery" && storeCatalog?.restaurant.deliveryEnabled === false) ||
                (effectiveFulfillmentMode === "pickup" && storeCatalog?.restaurant.takeawayEnabled === false)
              )}
              fulfillmentMode={effectiveFulfillmentMode}
              items={checkoutItems}
              onMobileTabChange={(tab) => {
                if (tab === "menu") navigate(withTenantQuery("/", searchParams))
              }}
              onDeliveryQuote={(address) => fetchStorefrontDeliveryQuote(currentSlug, address)}
              onPlaceOrder={handlePlaceOrder}
              tableNumber={tableNumber || undefined}
              tax={0}
            />
          }
          path="/checkout"
        />
        <Route
          element={
            <LiveOrderTrackingRoute
              currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
              isDineInMode={isDineInMode}
              restaurantName={storeCatalog?.restaurant.name}
              searchParams={searchParams}
              tableNumber={tableNumber}
            />
          }
          path="/order/:orderId/track"
        />
        <Route
          element={
            <LiveOrderTrackingRoute
              currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
              isDineInMode={isDineInMode}
              restaurantName={storeCatalog?.restaurant.name}
              searchParams={searchParams}
              tableNumber={tableNumber}
            />
          }
          path="/order/:publicOrderId/success"
        />
        <Route element={<StoreUnavailable />} path="/store-unavailable" />
        <Route element={<StoreNotFound />} path="/store-not-found" />
        <Route
          element={
            <div className="flex min-h-svh items-center justify-center px-4">
              <Card className="w-full max-w-2xl">
                <CardHeader>
                  <CardTitle>Store Links</CardTitle>
                </CardHeader>
                <CardContent className="flex flex-wrap gap-3">
                  <Link
                    className="inline-flex h-10 items-center justify-center rounded-lg bg-[#196E19] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#145c14]"
                    to="/"
                  >
                    Menu
                  </Link>
                </CardContent>
              </Card>
            </div>
          }
          path="*"
        />
      </Routes>
    </>
  )
}

function App() {
  return (
    <BrowserRouter>
      <StoreApp />
    </BrowserRouter>
  )
}

export default App
