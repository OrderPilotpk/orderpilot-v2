import { useEffect, useMemo, useState } from "react"
import {
  BrowserRouter,
  Link,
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
  fetchStorefrontMenu,
  placeStorefrontOrder,
  type OrderStatusResponse,
  type PlaceOrderPayload,
  type StorefrontCatalog,
} from "@/lib/api"
import { CustomerOrderTrackingPage } from "@/features/storefront/customer-order-tracking-page"
import {
  CustomerProductCustomizationDialog,
  type CustomizableProduct,
  type ProductPriceOption,
} from "@/features/storefront/customer-product-customization-dialog"
import {
  CustomerWebLoginPage,
  type LoginMethod,
} from "@/features/storefront/customer-web-login-page"

type TenantState = "loading" | "active" | "unavailable" | "not_found"

type RestaurantContext = {
  slug: string
  hostname: string
  name: string
  logoUrl: string
  heroImageUrl: string
}

const restaurant: RestaurantContext = {
  slug: "webui-test",
  hostname: "webui-test.orderpilot.pk",
  name: "Kababjees Fried Chicken – DHA Phase 5",
  logoUrl:
    "https://lh3.googleusercontent.com/aida-public/AB6AXuATY8qxDSskCnGYmbdy-IwZ4x7iilDHoCLtXUC14G-vZKWJ_vkvPqqdDg-GBrHDCdCnTEoU3n2a0H563ryk4X7H9tO6VeMoQhCQXMze6PtLHuop_JLE_hFGWUa6Z0YqtCEGFCNzfLyrwiO5QPZkjfQUDLcVxFNF8e1_AY8pWKb7_bmaomwW8xdKpOOUCI8K0KDgcOLsnSEQu50q6-Li6gdH_kPxhoYV1xqv4DYfF5HdOv3DMWYn88vJraw-F7bGe8hEpKqAZYwchCBb",
  heroImageUrl:
    "https://lh3.googleusercontent.com/aida-public/AB6AXuATY8qxDSskCnGYmbdy-IwZ4x7iilDHoCLtXUC14G-vZKWJ_vkvPqqdDg-GBrHDCdCnTEoU3n2a0H563ryk4X7H9tO6VeMoQhCQXMze6PtLHuop_JLE_hFGWUa6Z0YqtCEGFCNzfLyrwiO5QPZkjfQUDLcVxFNF8e1_AY8pWKb7_bmaomwW8xdKpOOUCI8K0KDgcOLsnSEQu50q6-Li6gdH_kPxhoYV1xqv4DYfF5HdOv3DMWYn88vJraw-F7bGe8hEpKqAZYwchCBb",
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

function getStoreSlug(searchParams: URLSearchParams): string {
  const param = searchParams.get("restaurant") || searchParams.get("tenant")
  if (param) return param

  const host = window.location.hostname
  if (host !== "localhost" && host !== "127.0.0.1") {
    const parts = host.split(".")
    if (parts.length > 2) {
      return parts[0]
    }
  }

  return "abdul-wajid-khans-business-m6DZ8"
}

function withTenantQuery(pathname: string, searchParams: URLSearchParams, currentSlug: string = "abdul-wajid-khans-business-m6DZ8") {
  const params = new URLSearchParams(searchParams)
  if (!params.get("restaurant") && (window.location.hostname === "localhost" || window.location.hostname === "127.0.0.1")) {
    params.set("restaurant", currentSlug)
  }

  const query = params.toString()
  return query ? `${pathname}?${query}` : pathname
}

function StoreUnavailable() {
  return (
    <div className="flex min-h-svh items-center justify-center px-4">
      <Card className="w-full max-w-xl border-[#d9e4d6]">
        <CardHeader>
          <CardTitle className="text-3xl text-[#141e17]">Store unavailable</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4 text-[#59635a]">
          <p>This restaurant is not currently accepting web orders.</p>
          <p>The store is paused by the restaurant management.</p>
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

function LiveOrderTrackingRoute({
  currencyLabel,
  restaurantName,
  tableNumber,
  isDineInMode,
  searchParams,
  currentSlug,
}: {
  currencyLabel: string
  restaurantName?: string
  tableNumber?: string | null
  isDineInMode: boolean
  searchParams: URLSearchParams
  currentSlug: string
}) {
  const navigate = useNavigate()
  const { orderId, publicOrderId } = useParams()
  const activeOrderId = orderId || publicOrderId || ""
  const trackingToken = searchParams.get("token") || ""

  const [orderData, setOrderData] = useState<OrderStatusResponse | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let active = true

    if (!activeOrderId) {
      setError("No order ID specified.")
      setLoading(false)
      return
    }

    function loadStatus() {
      fetchOrderStatus(activeOrderId, trackingToken)
        .then((data) => {
          if (!active) return
          setOrderData(data)
          setError(null)
          setLoading(false)
        })
        .catch((err) => {
          if (!active) return
          setError((err as { message?: string })?.message || "Unable to verify order tracking credential.")
          setLoading(false)
        })
    }

    loadStatus()
    const interval = window.setInterval(loadStatus, 10000)

    return () => {
      active = false
      window.clearInterval(interval)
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
              onClick={() => navigate(withTenantQuery("/", searchParams, currentSlug))}
              className="w-full bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl"
            >
              Return to Store Menu
            </Button>
          </CardContent>
        </Card>
      </div>
    )
  }

  const mappedStatus: "order_placed" | "preparing" | "out_for_delivery" | "delivered" =
    orderData.status === "completed"
      ? "delivered"
      : orderData.status === "ready"
      ? "out_for_delivery"
      : orderData.status === "preparing"
      ? "preparing"
      : "order_placed"

  const trackingItems = (orderData.items || []).map((item, idx) => ({
    id: `item-${idx}`,
    name: item.name + (item.variant ? ` (${item.variant})` : ""),
    quantity: item.quantity,
    unitPrice: item.unitPrice,
  }))

  const isDineIn = Boolean(orderData.tableNumber || isDineInMode)
  const displayTable = orderData.tableNumber || tableNumber

  return (
    <CustomerOrderTrackingPage
      activeMobileTab="cart"
      currencyLabel={currencyLabel}
      deliveryAddress={isDineIn ? `Table ${displayTable} (Dine-In)` : ""}
      deliveryFee={0}
      discountAmount={0}
      estimatedArrival={isDineIn ? "Coming to your table" : "35 mins"}
      isOpeningWhatsApp={false}
      items={trackingItems}
      onMobileTabChange={(tab) => {
        if (tab === "menu") navigate(withTenantQuery("/", searchParams, currentSlug))
        if (tab === "account") navigate(withTenantQuery("/login", searchParams, currentSlug))
      }}
      onWhatsAppConfirmation={() => undefined}
      orderId={`#${orderData.orderNumber}`}
      riderEtaValue={isDineIn ? "Your food is being crafted in the kitchen" : ""}
      status={mappedStatus}
      successTitle={isDineIn ? `Table ${displayTable} Order Active` : (restaurantName ? `${restaurantName} — Order Confirmed!` : "Order Confirmed!")}
      successMessage={
        isDineIn
          ? `Your dine-in order for Table ${displayTable} has been received and is being prepared.`
          : "Your order has been placed successfully."
      }
    />
  )
}

function StoreApp() {
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const [storeCatalog, setStoreCatalog] = useState<StorefrontCatalog | null>(null)
  const [tenantState, setTenantState] = useState<TenantState>("loading")
  const [loadingMethod, setLoadingMethod] = useState<LoginMethod | null>(null)
  const [cartItems, setCartItems] = useState<CustomerCartItem[]>([])
  const [selectedProduct, setSelectedProduct] = useState<MenuProduct | null>(null)
  const [selectedDeal, setSelectedDeal] = useState<MenuDeal | null>(null)
  const [fulfillmentMode, setFulfillmentMode] = useState<"delivery" | "pickup" | "dine_in">("delivery")
  const [isSubmittingOrder, setIsSubmittingOrder] = useState(false)

  const currentSlug = useMemo(() => getStoreSlug(searchParams), [searchParams])

  // Read table ordering params from QR code URL
  const tableNumber = searchParams.get("table")
  const tableToken = searchParams.get("token")
  const isDineInMode = Boolean(tableNumber && tableToken)

  // Auto-set fulfillment mode to dine_in when QR params present
  useEffect(() => {
    if (isDineInMode && fulfillmentMode !== "dine_in") {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setFulfillmentMode("dine_in")
    }
  }, [isDineInMode, fulfillmentMode])

  useEffect(() => {
    let isMounted = true

    fetchStorefrontMenu(currentSlug)
      .then((data) => {
        if (!isMounted) return
        setStoreCatalog(data)
        setTenantState(data.restaurant.isOpen ? "active" : "unavailable")
      })
      .catch((err) => {
        if (!isMounted) return
        console.error("Storefront API error:", err)
        setTenantState("not_found")
      })

    return () => {
      isMounted = false
    }
  }, [currentSlug])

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
    setCartItems((current) => {
      const existing = current.find((item) => item.productId === product.id && !item.details)
      if (existing) {
        return current.map((item) =>
          item.id === existing.id ? { ...item, quantity: item.quantity + 1 } : item,
        )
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

  async function handlePlaceOrder(orderData?: {
    customer?: { fullName: string; phone: string }
    paymentMethod?: string
  }) {
    if (!isDineInMode || !tableNumber || !tableToken) return
    if (cartItems.length === 0) return

    setIsSubmittingOrder(true)

    try {
      const payload: PlaceOrderPayload = {
        table_number: tableNumber,
        token: tableToken,
        customer_name: orderData?.customer?.fullName || undefined,
        customer_phone: orderData?.customer?.phone || undefined,
        payment_method: orderData?.paymentMethod === "bank_transfer" ? "bank_transfer" : "cod",
        items: cartItems.map((item) => {
          const customItem = item as typeof item & {
            variantId?: string
            isDeal?: boolean
            dealId?: string
            specialInstructions?: string
          }
          if (customItem.isDeal || customItem.dealId) {
            return {
              menu_deal_id: customItem.dealId || item.productId,
              quantity: item.quantity,
              special_instructions: customItem.specialInstructions || null,
            }
          }
          return {
            menu_item_id: item.productId,
            quantity: item.quantity,
            variant_id: (customItem.variantId && customItem.variantId !== "standard") ? customItem.variantId : null,
            special_instructions: customItem.specialInstructions || null,
          }
        }),
        idempotency_key: crypto.randomUUID(),
      }

      const result = await placeStorefrontOrder(currentSlug, payload)

      setCartItems([])
      const tokenQuery = result.trackingToken ? `&token=${encodeURIComponent(result.trackingToken)}` : ""
      navigate(withTenantQuery(`/order/${result.id}/track`, searchParams, currentSlug) + tokenQuery)
    } catch (err: unknown) {
      const errorObj = err as { message?: string }
      console.error("Order placement failed:", err)
      alert(errorObj.message || "Order placement failed. Please try again.")
    } finally {
      setIsSubmittingOrder(false)
    }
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

  if (tenantState === "unavailable") return <StoreUnavailable />
  if (tenantState === "not_found") return <StoreNotFound />

  return (
    <>
      <Routes>
        <Route
          element={
            <CustomerWebLoginPage
              backgroundImageUrl={storeCatalog?.restaurant.heroImageUrl || restaurant.heroImageUrl}
              loadingMethod={loadingMethod}
              onContinueAsGuest={() => {
                setLoadingMethod("guest")
                window.setTimeout(() => navigate(withTenantQuery("/", searchParams, currentSlug)), 500)
              }}
              onFacebookLogin={() => {
                setLoadingMethod("facebook")
                window.setTimeout(() => navigate(withTenantQuery("/", searchParams, currentSlug)), 600)
              }}
              onGoogleLogin={() => {
                setLoadingMethod("google")
                window.setTimeout(() => navigate(withTenantQuery("/", searchParams, currentSlug)), 600)
              }}
              restaurantLogoUrl={storeCatalog?.restaurant.imageUrl || restaurant.logoUrl}
              restaurantName={storeCatalog?.restaurant.name || restaurant.name}
            />
          }
          path="/login"
        />
        <Route
          element={
            <>
              {/* Dine-in table banner */}
              {isDineInMode && (
                <div className="sticky top-0 z-50 flex items-center justify-center gap-2 bg-[#16A34A] px-4 py-2.5 text-white text-sm font-semibold shadow-md">
                  <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" /></svg>
                  <span>Dine-In — Table {tableNumber}</span>
                </div>
              )}
              <CustomerMenuPage
                activeMobileTab="menu"
                cartItems={cartItems}
                currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
                deals={storeCatalog?.deals as unknown as MenuDeal[]}
                deliveryFee={isDineInMode ? 0 : (fulfillmentMode === "delivery" ? (storeCatalog?.restaurant.deliveryFee ?? 150) : 0)}
                fulfillmentMode={fulfillmentMode as "delivery" | "pickup"}
                onAddProduct={addSimpleProduct}
                onCartItemQuantityChange={(item, quantity) =>
                  setCartItems((current) =>
                    current.map((entry) =>
                      entry.id === item.id ? { ...entry, quantity: Math.max(1, quantity) } : entry,
                    ),
                  )
                }
                onCartItemRemove={(item) =>
                  setCartItems((current) => current.filter((entry) => entry.id !== item.id))
                }
                onCheckout={() => navigate(withTenantQuery("/checkout", searchParams, currentSlug))}
                onFulfillmentModeChange={isDineInMode ? () => {} : setFulfillmentMode}
                onMobileTabChange={(tab) => {
                  if (tab === "cart") navigate(withTenantQuery("/checkout", searchParams, currentSlug))
                  if (tab === "account") navigate(withTenantQuery("/login", searchParams, currentSlug))
                }}
                onDealSelect={setSelectedDeal}
                onProductSelect={setSelectedProduct}
                products={storeCatalog?.products as unknown as MenuProduct[]}
                restaurant={storeCatalog?.restaurant as unknown as React.ComponentProps<typeof CustomerMenuPage>["restaurant"]}
                tax={0}
              />
              <CustomerDealDialog
                currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
                deal={selectedDeal as DealDetails | null}
                key={selectedDeal?.id ?? "deal-dialog-closed"}
                onAddDealToCart={(deal) => {
                  setCartItems((current) => [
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
                  ])
                  setSelectedDeal(null)
                }}
                onOpenChange={(open) => {
                  if (!open) setSelectedDeal(null)
                }}
                open={Boolean(selectedDeal)}
              />
              <CustomerProductCustomizationDialog
                currencyLabel={storeCatalog?.restaurant.currencyLabel || "Rs."}
                extras={[]}
                frequentlyBoughtTogether={[]}
                initialSizeId={(selectedProduct as unknown as { variants?: ProductPriceOption[] })?.variants?.[0]?.id || "standard"}
                key={selectedProduct?.id ?? "dialog-closed"}
                onAddToCart={(payload) => {
                  const product = selectedProduct ?? (storeCatalog?.products[0] as unknown as MenuProduct)
                  const variants = ((product as unknown as { variants?: ProductPriceOption[] })?.variants || []) as ProductPriceOption[]
                  const sizeLabel = variants.find((size) => size.id === payload.sizeId)?.name

                  setCartItems((current) => [
                    ...current,
                    {
                      id: crypto.randomUUID(),
                      productId: product.id,
                      variantId: payload.sizeId,
                      specialInstructions: payload.specialInstructions,
                      name: product.name,
                      imageUrl: product.imageUrl,
                      price: payload.unitPrice,
                      quantity: payload.quantity,
                      details: formatDetails({
                        sizeLabel,
                        extras: [],
                        suggestions: [],
                        notes: payload.specialInstructions,
                      }),
                    },
                  ])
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
                  (selectedProduct as unknown as { variants?: ProductPriceOption[] })?.variants?.length
                    ? (selectedProduct as unknown as { variants: ProductPriceOption[] }).variants
                    : [{ id: "standard", name: "Standard", price: selectedProduct?.price ?? 0 }]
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
              deliveryFee={isDineInMode ? 0 : (fulfillmentMode === "delivery" ? (storeCatalog?.restaurant.deliveryFee ?? 150) : 0)}
              initialCustomerDetails={{
                fullName: "",
                phone: "",
                deliveryAddress: isDineInMode ? `Table ${tableNumber}` : "",
              }}
              isApplyingCoupon={false}
              isDineIn={isDineInMode}
              isSubmitting={isSubmittingOrder}
              isWebOrderingDisabled={!isDineInMode}
              items={checkoutItems}
              onApplyCoupon={() => undefined}
              onMobileTabChange={(tab) => {
                if (tab === "menu") navigate(withTenantQuery("/", searchParams, currentSlug))
                if (tab === "account") navigate(withTenantQuery("/login", searchParams, currentSlug))
              }}
              onPlaceOrder={isDineInMode ? handlePlaceOrder : () => {}}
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
              currentSlug={currentSlug}
              isDineInMode={isDineInMode}
              restaurantName={storeCatalog?.restaurant.name || "Restaurant"}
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
              currentSlug={currentSlug}
              isDineInMode={isDineInMode}
              restaurantName={storeCatalog?.restaurant.name || "Restaurant"}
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
                  <Link
                    className="inline-flex h-10 items-center justify-center rounded-lg bg-[#ebf7eb] px-4 py-2 text-sm font-medium text-[#196E19] transition hover:bg-[#d9f1dc]"
                    to="/login"
                  >
                    Login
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
