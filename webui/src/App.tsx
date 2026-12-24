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

import { StoreMessage, StorefrontLoading } from "@/components/store-message"
import { readBrand, saveBrand } from "@/lib/brand-cache"
import { Button } from "@/components/ui/button"
import { TableVisitMessage } from "@/components/table-visit-message"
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
  uploadPaymentReceipt,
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
import { applyTheme, readThemeFromPayload } from "@/lib/theme"
import { isPreviewMode, subscribePreview, type PreviewDraft } from "@/lib/previewMode"
import { clearCart, loadCart, reconcileCartWithCatalog, saveCart } from "@/lib/cartStorage"
import { loadCheckoutDraft, saveCheckoutDraft } from "@/lib/checkoutDraft"
import { getLastTrackedOrderId, readOrderTrackingToken, saveOrderTracking } from "@/lib/trackingStorage"
import { CustomerOrderTrackingPage } from "@/features/storefront/customer-order-tracking-page"
import { trackingHeading } from "@/features/storefront/trackingCopy"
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

/** How often an open table Hub refreshes while the tab is visible (it pauses while hidden). */
const TABLE_HUB_POLL_MS = 10_000

const isAuthoritativeSessionFailure = (error: unknown) => error instanceof StorefrontApiError && [401, 403, 404].includes(error.status ?? 0)

type StoreContact = { name?: string | null; phone?: string | null; address?: string | null }

function StoreUnavailable({ restaurant }: { restaurant?: StoreContact | null }) {
  return (
    <StoreMessage restaurant={restaurant} testId="store-unavailable" title="Online ordering is paused right now">
      <p>
        {restaurant?.name ? `${restaurant.name} is` : "This restaurant is"} not taking online orders at the moment.
      </p>
      <p>You can still call the restaurant to place your order.</p>
    </StoreMessage>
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
    <div className="flex min-h-svh items-center justify-center bg-counter px-4" data-testid="trial-expired-page">
      <Card className="w-full max-w-xl border-line">
        <CardHeader>
          <CardTitle className="text-2xl text-ink">Online ordering is paused</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4 text-ink-muted">
          <p>
            The free trial of <strong className="text-ink">{restaurantName}</strong> has ended, so the web menu and
            table QR ordering are switched off for now.
          </p>
          <p>Customers: please contact the restaurant directly to place your order.</p>
          <div className="rounded-surface border border-line bg-counter p-4 space-y-3">
            <p className="text-sm font-medium text-ink">Are you the restaurant owner?</p>
            <p className="text-sm">Talk to OrderPilot to activate your plan and bring online ordering back.</p>
            {supportWhatsapp ? (
              <a
                className="inline-flex h-11 items-center justify-center rounded-control bg-accent px-5 text-sm font-semibold text-on-accent transition hover:bg-accent-strong"
                href={`https://wa.me/${supportWhatsapp}?text=${encodeURIComponent(message)}`}
                rel="noopener noreferrer"
                target="_blank"
              >
                Contact us on WhatsApp
              </a>
            ) : supportEmail ? (
              <a className="text-sm font-semibold text-accent underline" href={`mailto:${supportEmail}`}>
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
    <StoreMessage testId="store-not-found" title="We couldn't find this restaurant">
      <p>The link may be incomplete or out of date.</p>
      <p>Ask the restaurant for its ordering link, or scan its QR code again.</p>
    </StoreMessage>
  )
}

function StoreLoadError({ onRetry }: { onRetry: () => void }) {
  return (
    <StoreMessage
      actions={<Button onClick={onRetry}>Try Again</Button>}
      testId="store-load-error"
      title="We couldn't load the menu"
      tone="warning"
    >
      <p>Check your connection and try again.</p>
    </StoreMessage>
  )
}

function TableQrValidationLoading() {
  return (
    <div className="flex min-h-svh items-center justify-center px-4 bg-counter">
      <Card className="w-full max-w-md border-line bg-paper">
        <CardContent className="flex items-center justify-center gap-3 py-12 text-sm text-ink">
          <div className="w-5 h-5 border-2 border-accent border-t-transparent rounded-full animate-spin" />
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
    <div className="flex min-h-svh items-center justify-center px-4 bg-counter">
      <Card className="w-full max-w-md border-danger/30 bg-paper">
        <CardHeader>
          <CardTitle className="text-xl text-danger">
            {temporary ? "Unable to verify table QR" : "Invalid table QR"}
          </CardTitle>
        </CardHeader>
        <CardContent className="space-y-4 text-sm text-ink-muted">
          <p>
            {temporary
              ? "We couldn't verify this table right now. Please try again."
              : invalidTableQrMessage(code)}
          </p>
          {temporary && (
            <Button onClick={onRetry} className="w-full">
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
  restaurantLogoUrl,
  restaurantName,
  restaurantPhone,
  tableNumber,
  searchParams,
}: {
  currencyLabel: string
  restaurantLogoUrl?: string | null
  restaurantName?: string
  restaurantPhone?: string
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
  // Which order the person chose to open from the completion card. Keyed by order id, so another order starts on the card again.
  const [lastOrderOpenedFor, setLastOrderOpenedFor] = useState<string | null>(null)
  const showLastOrder = lastOrderOpenedFor !== null && lastOrderOpenedFor === activeOrderId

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

  async function sendReceipt(file: File) {
    let result: { paymentStatus: string }
    try {
      result = await uploadPaymentReceipt(activeOrderId, trackingToken, file)
    } catch (err) {
      // Already under review or already verified: the page is out of date, so refresh it, then still tell the customer.
      if (err instanceof StorefrontApiError && (err.code === "RECEIPT_ALREADY_SUBMITTED" || err.code === "PAYMENT_ALREADY_VERIFIED")) {
        try {
          setOrderData(await fetchOrderStatus(activeOrderId, trackingToken))
        } catch {
          // the next poll refreshes it
        }
      }
      throw err
    }
    // Show the new state at once, then take the server's word for it.
    setOrderData((current) => (current ? { ...current, paymentStatus: result.paymentStatus || "verification_pending", paymentRejectionReason: null } : current))
    try {
      setOrderData(await fetchOrderStatus(activeOrderId, trackingToken))
    } catch {
      // the next poll refreshes it
    }
  }

  if (loading) {
    return <StorefrontLoading restaurantName={restaurantName} />
  }

  if (error || !orderData) {
    return (
      <StoreMessage
        actions={
          <Button onClick={() => navigate(withTenantQuery("/", searchParams))} type="button">
            Return to Store Menu
          </Button>
        }
        restaurant={{ name: restaurantName, phone: restaurantPhone }}
        testId="order-not-found"
        title="We could not find this order"
      >
        <p>The tracking link may be incomplete or out of date. Go back to the menu, or call the restaurant with your order number.</p>
      </StoreMessage>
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
  const displayTable = orderData.tableNumber || tableNumber
  const fulfillmentMode = orderData.fulfillmentType as "delivery" | "pickup" | "dine_in" | undefined

  if (!isDineIn && trackingStatus.status === "completed" && !showLastOrder) {
    return (
      <TableVisitMessage
        actions={
          <div className="flex flex-wrap justify-center gap-3">
            <Button onClick={() => setLastOrderOpenedFor(activeOrderId ?? null)} variant="outline">
              Last order
            </Button>
            <Button onClick={() => navigate(withTenantQuery("/", searchParams))}>
              Next order
            </Button>
          </div>
        }
        logoUrl={restaurantLogoUrl}
        restaurantName={restaurantName}
        testId="storefront-order-completed"
        title={trackingHeading("completed", fulfillmentMode, "Order delivered")}
      >
        <p>Order #{orderData.orderNumber} is complete.</p>
        <p>Thanks for ordering with us. Enjoy your meal.</p>
      </TableVisitMessage>
    )
  }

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
      fulfillmentMode={fulfillmentMode}
      isOpeningWhatsApp={false}
      items={trackingItems}
      onMobileTabChange={(tab) => {
        if (tab === "menu") navigate(withTenantQuery("/", searchParams))
      }}
      orderId={`#${orderData.orderNumber}`}
      placedAt={orderData.placedAt}
      restaurantName={restaurantName}
      restaurantPhone={restaurantPhone}
      paymentMethod={orderData.paymentMethod}
      paymentStatus={orderData.paymentStatus}
      cancellationReason={orderData.cancellationReason}
      paymentRejectionReason={orderData.paymentRejectionReason}
      paymentInstructions={orderData.paymentInstructions}
      onUploadReceipt={trackingToken ? sendReceipt : undefined}
      riderEtaValue={isDineIn ? "" : ""}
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
  // Preview mode (the dashboard's Website tab shows this page in a frame). Read once: later navigation drops the ?preview=1.
  const [previewActive] = useState(isPreviewMode)
  const [previewDraft, setPreviewDraft] = useState<PreviewDraft>({})
  // A phone has no visible scrollbars, so the framed preview shows none either.
  useEffect(() => {
    if (!previewActive) return
    document.documentElement.classList.add("preview-frame")
    return () => document.documentElement.classList.remove("preview-frame")
  }, [previewActive])
  useEffect(() => {
    if (!previewActive) return
    return subscribePreview((draft) => setPreviewDraft((current) => ({ ...current, ...draft })))
  }, [previewActive])
  // In preview nothing may reach the restaurant or a customer's phone: WhatsApp and phone links do nothing.
  useEffect(() => {
    if (!previewActive) return
    const block = (event: MouseEvent) => {
      const link = event.target instanceof Element ? event.target.closest("a") : null
      if (link && /^(https?:\/\/(wa\.me|api\.whatsapp\.com|web\.whatsapp\.com)|whatsapp:|tel:)/i.test(link.getAttribute("href") ?? "")) event.preventDefault()
    }
    document.addEventListener("click", block, true)
    return () => document.removeEventListener("click", block, true)
  }, [previewActive])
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
  // Why the last Place Order did not go through, shown next to the button (never in a browser pop-up box).
  const [orderError, setOrderError] = useState<string | null>(null)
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
  // The delivery area the customer chose (remembered on this device, per restaurant).
  const [deliveryArea, setDeliveryArea] = useState(() => {
    try {
      return window.localStorage.getItem(`op:delivery-area:${initialSlug}`) ?? ""
    } catch {
      return ""
    }
  })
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
  // The table's orders that are still going, for the "orders in progress" card on the menu.
  const ordersInProgress = useMemo(() => {
    const open = (tableHubData?.orders ?? []).filter((order) => !["completed", "cancelled", "rejected", "delivered", "paid"].includes(String(order.status).toLowerCase()))
    if (!open.length) return undefined
    const numbers = open.slice(0, 3).map((order) => `#${order.orderNumber}`)

    return { count: open.length, summary: open.length > 3 ? `${numbers.join(", ")} and ${open.length - 3} more` : numbers.join(", ") }
  }, [tableHubData])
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

  const deliveryZones = storeCatalog?.restaurant.deliveryZones
  // An area the restaurant no longer serves is not treated as chosen.
  const chosenDeliveryArea = (deliveryZones ?? []).some((zone) => zone.name === deliveryArea) ? deliveryArea : ""
  useEffect(() => {
    try {
      if (deliveryArea) window.localStorage.setItem(`op:delivery-area:${currentSlug}`, deliveryArea)
      else window.localStorage.removeItem(`op:delivery-area:${currentSlug}`)
    } catch {
      // not remembered: the customer simply chooses again next time
    }
  }, [currentSlug, deliveryArea])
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

  // The restaurant's own look (accent, font, corners). Until the server sends a theme every store uses OrderPilot's default.
  useEffect(() => {
    applyTheme(previewDraft.theme ?? readThemeFromPayload(storeCatalog))
  }, [storeCatalog, previewDraft.theme])

  // The browser tab icon is the restaurant's own logo (different for every restaurant). A restaurant without an
  // uploaded logo gets no icon at all, never a default one.
  const faviconUrl = storeCatalog?.restaurant.imageUrl?.trim() || null
  // Remember the logo and name so the next visit's loading screen can show them straight away.
  const brandName = storeCatalog?.restaurant.name
  useEffect(() => {
    if (currentSlug && brandName) saveBrand(currentSlug, { name: brandName, logoUrl: faviconUrl })
  }, [currentSlug, brandName, faviconUrl])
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

  // After a refresh, bring back the Delivery / Pick-up choice the customer made. Never for a table visit.
  const restoredModeFor = useRef("")
  useEffect(() => {
    if (!currentSlug || tableNumber || restoredModeFor.current === currentSlug) return
    restoredModeFor.current = currentSlug
    const mode = loadCheckoutDraft(currentSlug)?.mode
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (mode) setFulfillmentMode(mode)
  }, [currentSlug, tableNumber])
  function chooseFulfillmentMode(mode: "delivery" | "pickup") {
    setFulfillmentMode(mode)
    setOrderError(null)
    if (currentSlug && !isDineInMode) saveCheckoutDraft(currentSlug, { mode })
  }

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
    // After a "too many requests" answer the poll quietly skips a growing number of ticks (10 s each, at most 60 s) and
    // then carries on; the Hub stays as it was and nothing is shown to the guest.
    let skipTicks = 0
    let backoffTicks = 0
    const refresh = async () => {
      if (document.visibilityState !== "visible") return
      try {
        const data = await fetchTableSessionHub(currentSlug, tableNumber, credential.token)
        backoffTicks = 0
        if (active) setTableHubData(data)
      } catch (error) {
        if (!active) return
        if (error instanceof StorefrontApiError && error.status === 429) {
          backoffTicks = Math.min(backoffTicks === 0 ? 1 : backoffTicks * 2, 6)
          skipTicks = backoffTicks
          return
        }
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
    const tick = () => {
      if (skipTicks > 0) {
        skipTicks -= 1
        return
      }
      void refresh()
    }
    const interval = window.setInterval(tick, TABLE_HUB_POLL_MS)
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
    /** The delivery area picked in the checkout list. */
    area?: string
    /** The method code the customer chose ("cod", "jazzcash", "easypaisa", "bank_transfer"). */
    paymentMethod?: string
    notes?: string
  }) {
    if (previewActive) {
      setOrderError("Orders are switched off in the preview.")
      return
    }
    if (isDineInMode && (!tableNumber || (!isSessionOrdering && !tableToken))) return
    if (cartItems.length === 0 || cartItems.length > MAX_ORDER_LINES) return
    if (cartReviewRequired) return

    setOrderError(null)
    setIsSubmittingOrder(true)

    try {
      const paymentMethod = orderData?.paymentMethod || "cod"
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
        ...(effectiveFulfillmentMode === "delivery" && orderData?.area ? { area: orderData.area } : {}),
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
      // The note belonged to this order; the choice and contact details are kept for the next one.
      if (!isDineInMode) saveCheckoutDraft(currentSlug, { note: "" })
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
        setOrderError(err.message || "The selected service channel is currently disabled for this restaurant.")
        return
      }
      if (err instanceof StorefrontApiError && err.code === "PAYMENT_METHOD_INVALID") {
        // The owner switched that method off or it is not set up: reload what is offered so the customer can pick another.
        try {
          const refreshedCatalog = await fetchStorefrontMenu(currentSlug)
          setStoreCatalog(refreshedCatalog)
          setTenantState("active")
        } catch {
          // ignore error
        }
        setOrderError(err.message || "That payment method is not available right now. Choose another way to pay.")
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
        setOrderError(err.message || ONLINE_ORDERING_PAUSED_FALLBACK)
        return
      }
      if (err instanceof StorefrontApiError && err.code === "RESTAURANT_CLOSED") {
        setOrderError("The restaurant is closed right now, so your order was not placed.")
        return
      }
      const errorObj = err as { message?: string }
      console.error("Order placement failed:", err)
      setOrderError(errorObj.message || "Order placement failed. Please try again.")
    } finally {
      setIsSubmittingOrder(false)
    }
  }

  if (trialExpired) return <StoreTrialExpired {...trialExpired} />
  if (isResolvingHost || (isSanitizedTableVisit && tableVisitState === "idle") || tableVisitState === "resolving") return <TableQrValidationLoading />
  if (tableVisitState === "hub" && tableHubData) return <CustomerTableHubPage data={tableHubData} onAddMore={handleAddMoreItems} onCreateRequest={handleCreateTableServiceRequest} onCreateOrderRequest={handleCreateOrderChangeRequest} />
  const visitBrand = tableVisitState === "ended" || tableVisitState === "recovery" ? (storeCatalog?.restaurant ? { name: storeCatalog.restaurant.name, logoUrl: storeCatalog.restaurant.imageUrl } : currentSlug ? readBrand(currentSlug) : null) : null
  if (tableVisitState === "ended") return (
    <TableVisitMessage logoUrl={visitBrand?.logoUrl} restaurantName={visitBrand?.name} testId="table-visit-ended" title="Table visit ended">
      <p>Thanks for dining with us.</p>
      <p>Scan the table QR again to start a new visit.</p>
    </TableVisitMessage>
  )
  if (tableVisitState === "recovery") {
    return isSanitizedTableVisit ? (
      <TableVisitMessage logoUrl={visitBrand?.logoUrl} restaurantName={visitBrand?.name} testId="table-in-use" title={`Table ${tableNumber} visit unavailable`}>
        <p>This table visit needs to be reopened from the table QR. Scan the QR code on your table again, or ask restaurant staff for help.</p>
      </TableVisitMessage>
    ) : (
      <TableVisitMessage
        actions={<Button onClick={() => setTableQrRetry((count) => count + 1)}>Try Again</Button>}
        logoUrl={visitBrand?.logoUrl}
        restaurantName={visitBrand?.name}
        testId="table-in-use"
        title={`Table ${tableNumber} is in use`}
      >
        <p>Someone is already ordering at this table. If you are sitting here, please ask a staff member to help you. Otherwise scan the QR of another table.</p>
      </TableVisitMessage>
    )
  }
  if (!isSanitizedTableVisit && hasTableQrParams && tableQrState === "validating") return <TableQrValidationLoading />
  if (!isSanitizedTableVisit && hasTableQrParams && tableQrState === "invalid") return <InvalidTableQr temporary={false} onRetry={() => undefined} code={tableQrValidation?.code} />
  if (!isSanitizedTableVisit && hasTableQrParams && tableQrState === "error") {
    return <InvalidTableQr temporary onRetry={() => setTableQrRetry((count) => count + 1)} />
  }
  if (tenantState === "loading") {
    const brand = readBrand(currentSlug)
    return <StorefrontLoading logoUrl={storeCatalog?.restaurant.imageUrl ?? brand?.logoUrl} restaurantName={storeCatalog?.restaurant.name ?? brand?.name} />
  }

  // Only delivery/pickup web ordering is paused by opening hours. Table (dine-in)
  // guests are never blocked, and isOpen === null (hours not set) is not "closed".
  const isOrderingClosed = !isDineInMode && storeCatalog?.restaurant.isOpen === false
  // Phase 8: the server may pause new orders of this channel (commercial access policy). Display only: the server decides.
  const orderingPausedMessage = onlineOrderingPausedMessage(storeCatalog?.restaurant.onlineOrdering, isDineInMode)
  const isOrderingBlocked = isOrderingClosed || orderingPausedMessage !== null
  if (tenantState === "unavailable") return <StoreUnavailable restaurant={storeCatalog?.restaurant} />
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
                <div className="mx-auto flex max-w-3xl items-center justify-between gap-3 border-b border-warning/30 bg-warning-soft px-4 py-3 text-sm text-ink">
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
              {cartLimitMessage && (
                <div className="mx-auto max-w-7xl px-4 pt-3 text-center text-sm font-medium text-warning">
                  {cartLimitMessage}
                </div>
              )}
              <CustomerMenuPage
                activeMobileTab="menu"
                announcement={previewDraft.announcement !== undefined ? previewDraft.announcement : (storeCatalog?.announcement ?? null)}
                banners={previewDraft.banners ?? storeCatalog?.banners}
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
                onViewOrders={isSessionOrdering ? () => { setCartItems([]); setTableVisitState("hub"); navigate(`/?table=${encodeURIComponent(tableNumber || "")}&visit=1`, { replace: true }) } : undefined}
                ordersInProgress={isSessionOrdering ? ordersInProgress : undefined}
                deliveryArea={chosenDeliveryArea}
                deliveryZones={deliveryZones}
                onDeliveryAreaChange={setDeliveryArea}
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
              paymentInstructions={storeCatalog?.restaurant.paymentInstructions}
              paymentMethods={storeCatalog?.restaurant.paymentMethods}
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
              deliveryArea={chosenDeliveryArea}
              deliveryZones={deliveryZones}
              onDeliveryAreaChange={setDeliveryArea}
              onFulfillmentModeChange={chooseFulfillmentMode}
              deliveryEnabled={storeCatalog?.restaurant.deliveryEnabled ?? true}
              pickupEnabled={storeCatalog?.restaurant.takeawayEnabled ?? true}
              draftSlug={isDineInMode || isSessionOrdering ? undefined : currentSlug}
              orderError={orderError}
              onDismissOrderError={() => setOrderError(null)}
              restaurantAddress={storeCatalog?.restaurant.address}
              restaurantLogoUrl={storeCatalog?.restaurant.imageUrl}
              restaurantName={storeCatalog?.restaurant.name}
              items={checkoutItems}
              onMobileTabChange={(tab) => {
                if (tab === "menu") navigate(withTenantQuery("/", searchParams))
              }}
              onDeliveryQuote={(address, area) => fetchStorefrontDeliveryQuote(currentSlug, address, area)}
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
              restaurantLogoUrl={storeCatalog?.restaurant.imageUrl}
              restaurantName={storeCatalog?.restaurant.name}
              restaurantPhone={storeCatalog?.restaurant.phone}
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
              restaurantLogoUrl={storeCatalog?.restaurant.imageUrl}
              restaurantName={storeCatalog?.restaurant.name}
              restaurantPhone={storeCatalog?.restaurant.phone}
              searchParams={searchParams}
              tableNumber={tableNumber}
            />
          }
          path="/order/:publicOrderId/success"
        />
        <Route element={<StoreUnavailable restaurant={storeCatalog?.restaurant} />} path="/store-unavailable" />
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
                    className="inline-flex h-10 items-center justify-center rounded-control bg-accent px-4 py-2 text-sm font-medium text-on-accent transition hover:bg-accent-strong"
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
