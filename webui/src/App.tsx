import { useEffect, useMemo, useState } from "react"
import {
  BrowserRouter,
  Link,
  Navigate,
  Route,
  Routes,
  useNavigate,
  useSearchParams,
} from "react-router-dom"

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
import { CustomerOrderTrackingPage } from "@/features/storefront/customer-order-tracking-page"
import {
  CustomerProductCustomizationDialog,
  type CustomizableProduct,
  type ProductAddOnOption,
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

const menuProducts: MenuProduct[] = [
  {
    id: "fajita-large",
    categoryId: "popular",
    name: "Chicken Fajita",
    description: "Spiced fajita chicken, onions, peppers, and signature sauce.",
    price: 1699,
    imageUrl:
      "https://images.unsplash.com/photo-1513104890138-7c749659a591?auto=format&fit=crop&w=900&q=80",
    variations: ["Large", "Medium", "Small"],
    badge: "Best Seller",
  },
  {
    id: "pepperoni",
    categoryId: "popular",
    name: "Pepperoni Feast",
    description: "Beef pepperoni, mozzarella, and herb-seasoned crust.",
    price: 1549,
    imageUrl:
      "https://images.unsplash.com/photo-1534308983496-4fabb1a015ee?auto=format&fit=crop&w=900&q=80",
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "tikka",
    categoryId: "pizza",
    name: "Tikka Delight",
    description: "Chicken tikka chunks with onions and a spicy yogurt drizzle.",
    price: 1799,
    imageUrl:
      "https://images.unsplash.com/photo-1565299624946-b28f40a0ae38?auto=format&fit=crop&w=900&q=80",
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "zinger-burger",
    categoryId: "burgers",
    name: "Zinger Burger",
    description: "Crispy chicken fillet, fresh lettuce, and spicy mayo.",
    price: 799,
    imageUrl:
      "https://images.unsplash.com/photo-1568901346375-23c9450c58cd?auto=format&fit=crop&w=900&q=80",
    variations: ["Single"],
  },
]

const customizationSizes: ProductPriceOption[] = [
  { id: "small", name: "Small 9 inch", price: 1299 },
  { id: "medium", name: "Medium 12 inch", price: 1599 },
  { id: "large", name: "Large 15 inch", price: 1899 },
]

const customizationSuggestions: ProductAddOnOption[] = [
  { id: "pepsi", name: "Pepsi 345 ml", price: 100, imageUrl: restaurant.logoUrl },
  { id: "garlic-bread", name: "Garlic Bread", price: 299, imageUrl: restaurant.logoUrl },
  { id: "dip", name: "Garlic Mayo Dip", price: 100, imageUrl: restaurant.logoUrl },
  { id: "cake", name: "Choco Lava Cake", price: 499, imageUrl: restaurant.logoUrl },
]

const customizationExtras: ProductAddOnOption[] = [
  { id: "extra-cheese", name: "Extra Cheese", price: 200 },
  { id: "jalapenos", name: "Jalapenos", price: 120 },
  { id: "olives", name: "Olives", price: 100 },
  { id: "fries", name: "Fries", price: 150 },
]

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

function resolveTenant(hostname: string, searchParams: URLSearchParams): TenantState {
  const localSlug = searchParams.get("restaurant")
  if (hostname === "localhost" || hostname === "127.0.0.1") {
    return !localSlug || localSlug === restaurant.slug ? "active" : "not_found"
  }
  if (hostname === restaurant.hostname || hostname === restaurant.slug) return "active"
  if (hostname === "paused.orderpilot.pk") return "unavailable"
  return "not_found"
}

function withTenantQuery(pathname: string, searchParams: URLSearchParams) {
  const params = new URLSearchParams(searchParams)
  if (!params.get("restaurant") && window.location.hostname === "localhost") {
    params.set("restaurant", restaurant.slug)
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
          <p>PRD-safe behavior is active: the hostname stays live, but checkout is paused.</p>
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
          <p>The hostname did not resolve to a public restaurant store.</p>
          <p>Use `?restaurant=webui-test` locally to preview the tenant shell.</p>
        </CardContent>
      </Card>
    </div>
  )
}

function StoreApp() {
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const [tenantState, setTenantState] = useState<TenantState>("loading")
  const [loadingMethod, setLoadingMethod] = useState<LoginMethod | null>(null)
  const [cartItems, setCartItems] = useState<CustomerCartItem[]>([
    {
      id: "cart-chicken-fajita",
      productId: "chicken-fajita",
      name: "Chicken Fajita",
      details: "Small • Thin Crust",
      imageUrl:
        "https://lh3.googleusercontent.com/aida-public/AB6AXuCuxUVB57NwRpjbvOwtk4IcAhApB-DAhoKRabHTI2hRgPiej9YyDBD0YD5Twh2bqerJzcrTbBmqzvkCFLS-I6WiRwzNwbG5UmbcLHgtfpj5VXrK69aQADE7Gt-SkGioZ9__0HBPRocSrLUb-mNqFUQA2xVb7lTopA-Euyab8q9YXM2T-Tj-r8eRUJcatMLNYMURWAcqqj1Exq48OqGX_-KO4N9-9l6SXlqGERN46CSsM7VSEAXmqqzN8gJ7b30y2RIIY6OVScm5l5qq",
      price: 1699,
      quantity: 1,
    },
    {
      id: "cart-zinger",
      productId: "zinger-burger",
      name: "Zinger",
      details: "No Mayo",
      imageUrl:
        "https://lh3.googleusercontent.com/aida-public/AB6AXuAeHLWtsWfMTNbbVsR5XD_zWTTKfq2YrN0Sqjl2cvvgyTnjBW6eCmKE6MsTvn79fSX0rNIsrYzRPF2jKhjzB0VKC7qNiH6O9NOwfASU5W7GwkP72FQSevLl-v0nkBsmMiVozVlCx3dXXeoy3cVsY-Bz-I4QNlKu-PtDoC8hNj4lQqLvTnzR73plcCuvCA-8De9zid3rvfxyPoVl7L9vIWsh9Q3zONyit7bIe479GDR9rvi8PPFJqNiaU6ThwYRclwFKr3rifrapl-qR",
      price: 799,
      quantity: 1,
    },
  ])
  const [selectedProduct, setSelectedProduct] = useState<MenuProduct | null>(null)
  const [selectedDeal, setSelectedDeal] = useState<MenuDeal | null>(null)
  const [fulfillmentMode, setFulfillmentMode] = useState<"delivery" | "pickup">("delivery")

  useEffect(() => {
    const nextState = resolveTenant(window.location.hostname, searchParams)
    const timer = window.setTimeout(() => setTenantState(nextState), 450)
    return () => window.clearTimeout(timer)
  }, [searchParams])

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

  if (tenantState === "loading") {
    return (
      <div className="flex min-h-svh items-center justify-center px-4">
        <Card className="w-full max-w-xl border-[#d9e4d6]">
          <CardHeader>
            <CardTitle className="text-3xl text-[#141e17]">Resolving tenant</CardTitle>
          </CardHeader>
          <CardContent className="space-y-3 text-[#59635a]">
            <p>Hostname: {window.location.hostname || "localhost"}</p>
            <p>Prototype shell is matching the public store against the PRD route contract.</p>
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
              backgroundImageUrl={restaurant.heroImageUrl}
              loadingMethod={loadingMethod}
              onContinueAsGuest={() => {
                setLoadingMethod("guest")
                window.setTimeout(() => navigate(withTenantQuery("/", searchParams)), 500)
              }}
              onFacebookLogin={() => {
                setLoadingMethod("facebook")
                window.setTimeout(() => navigate(withTenantQuery("/", searchParams)), 600)
              }}
              onGoogleLogin={() => {
                setLoadingMethod("google")
                window.setTimeout(() => navigate(withTenantQuery("/", searchParams)), 600)
              }}
              restaurantLogoUrl={restaurant.logoUrl}
              restaurantName={restaurant.name}
            />
          }
          path="/login"
        />
        <Route
          element={
            <>
              <CustomerMenuPage
                activeMobileTab="menu"
                cartItems={cartItems}
                currencyLabel="Rs."
                deliveryFee={fulfillmentMode === "delivery" ? 150 : 0}
                fulfillmentMode={fulfillmentMode}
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
                onCheckout={() => navigate(withTenantQuery("/checkout", searchParams))}
                onFulfillmentModeChange={setFulfillmentMode}
                onMobileTabChange={(tab) => {
                  if (tab === "cart") navigate(withTenantQuery("/checkout", searchParams))
                  if (tab === "account") navigate(withTenantQuery("/login", searchParams))
                }}
                onDealSelect={setSelectedDeal}
                onProductSelect={setSelectedProduct}
                tax={0}
              />
              <CustomerDealDialog
                currencyLabel="Rs."
                deal={selectedDeal as DealDetails | null}
                key={selectedDeal?.id ?? "deal-dialog-closed"}
                onAddDealToCart={(deal) => {
                  setCartItems((current) => [
                    ...current,
                    {
                      id: crypto.randomUUID(),
                      productId: deal.id,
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
                currencyLabel="Rs."
                extras={customizationExtras}
                frequentlyBoughtTogether={customizationSuggestions}
                initialSizeId="medium"
                key={selectedProduct?.id ?? "dialog-closed"}
                onAddToCart={(payload) => {
                  const product = selectedProduct ?? menuProducts[0]
                  const sizeLabel = customizationSizes.find((size) => size.id === payload.sizeId)?.name
                  const extras = customizationExtras
                    .filter((entry) => payload.extraIds.includes(entry.id))
                    .map((entry) => entry.name)
                  const suggestions = customizationSuggestions
                    .filter((entry) => payload.frequentlyBoughtTogetherIds.includes(entry.id))
                    .map((entry) => entry.name)

                  setCartItems((current) => [
                    ...current,
                    {
                      id: crypto.randomUUID(),
                      productId: product.id,
                      name: product.name,
                      imageUrl: product.imageUrl,
                      price: payload.unitPrice,
                      quantity: payload.quantity,
                      details: formatDetails({
                        sizeLabel,
                        extras,
                        suggestions,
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
                sizeOptions={customizationSizes}
              />
            </>
          }
          path="/"
        />
        <Route
          element={
            <CustomerCheckoutPage
              activeMobileTab="cart"
              bankDetails={{
                bankName: "Meezan Bank",
                accountNumber: "0217-001245678",
                accountTitle: "Pizza 1111",
                iban: "PK15MEZN00021001245678",
              }}
              coupon={{
                code: "PIZZA15",
                description: "Coupon PIZZA15 applied: 15% discount",
                discountAmount: 345,
              }}
              deliveryFee={fulfillmentMode === "delivery" ? 150 : 0}
              initialCustomerDetails={{
                fullName: "Wajid Khan",
                phone: "+92 300 1234567",
                deliveryAddress:
                  fulfillmentMode === "delivery" ? "Street 5, Qasimabad, Hyderabad" : "",
              }}
              isApplyingCoupon={false}
              isSubmitting={false}
              items={checkoutItems}
              onApplyCoupon={() => undefined}
              onMobileTabChange={(tab) => {
                if (tab === "menu") navigate(withTenantQuery("/", searchParams))
                if (tab === "account") navigate(withTenantQuery("/login", searchParams))
              }}
              onPlaceOrder={() =>
                navigate(withTenantQuery("/order/OP-12345/success", searchParams))
              }
              tax={0}
            />
          }
          path="/checkout"
        />
        <Route
          element={
            <CustomerOrderTrackingPage
              activeMobileTab="cart"
              deliveryAddress="Street 5, Qasimabad, Hyderabad"
              deliveryFee={fulfillmentMode === "delivery" ? 150 : 0}
              discountAmount={345}
              estimatedArrival="35 mins"
              isOpeningWhatsApp={false}
              items={checkoutItems.map((item) => ({
                id: item.id,
                name: item.name,
                quantity: item.quantity,
                unitPrice: item.unitPrice,
              }))}
              onMobileTabChange={(tab) => {
                if (tab === "menu") navigate(withTenantQuery("/", searchParams))
                if (tab === "account") navigate(withTenantQuery("/login", searchParams))
              }}
              onWhatsAppConfirmation={() => undefined}
              orderId="#OP-12345"
              riderEtaValue="8 mins to delivery point"
              status="preparing"
              successMessage="Your order was created directly in OrderPilot without WhatsApp dependency."
            />
          }
          path="/order/:publicOrderId/success"
        />
        <Route
          element={<Navigate replace to="/order/OP-12345/success" />}
          path="/track/:trackingToken"
        />
        <Route element={<StoreUnavailable />} path="/store-unavailable" />
        <Route element={<StoreNotFound />} path="/store-not-found" />
        <Route
          element={
            <div className="flex min-h-svh items-center justify-center px-4">
              <Card className="w-full max-w-2xl">
                <CardHeader>
                  <CardTitle>Prototype links</CardTitle>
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
