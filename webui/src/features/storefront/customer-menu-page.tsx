import { useEffect, useMemo, useRef, useState } from "react"
import {
  ChevronLeftIcon,
  ChevronRightIcon,
  MapPinIcon,
  MenuIcon,
  PhoneIcon,
  PlusIcon,
  SearchIcon,
  ShoppingBasketIcon,
  StarIcon,
  TagIcon,
  Trash2Icon,
  UtensilsCrossedIcon,
  XIcon,
} from "lucide-react"

import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Notice, EmptyState } from "@/components/ui/notice"
import { Stepper } from "@/components/ui/stepper"
import { DishImage, RestaurantLogo } from "@/components/dish-image"
import { cn } from "@/lib/utils"
import { onlineOrderingPausedMessage, type OnlineOrdering } from "@/lib/onlineOrdering"

type FulfillmentMode = "delivery" | "pickup" | "dine_in"
type MobileMenuTab = "menu" | "deals" | "cart"

type RestaurantSummary = {
  name: string
  imageUrl?: string | null
  address: string
  phone: string
  rating?: number | null
  isOpen?: boolean | null
  deliveryEnabled?: boolean
  takeawayEnabled?: boolean
  /** Shown in the header when the API sends it ("Delivery Rs. 150"). */
  deliveryFee?: number | null
  onlineOrdering?: OnlineOrdering | null
}

type MenuCategory = {
  id: string
  name: string
  itemCount: number
}

type MenuProduct = {
  id: string
  categoryId: string
  name: string
  description: string
  price: number
  imageUrl?: string | null
  variations?: string[]
  variants?: Array<{ id: string; name: string; price: number }>
  addOns?: Array<{ id: string; name: string; price: number; imageUrl?: string }>
  badge?: string
}

type MenuDeal = {
  id: string
  title: string
  description: string
  imageUrl?: string | null
  price?: number
  originalPrice?: number
  badge?: string
  products?: Array<{
    id: string
    name: string
    quantity?: number
    description?: string
    imageUrl?: string | null
  }>
  terms?: string[]
  frequentlyBoughtTogether?: Array<{
    id: string
    name: string
    price: number
    imageUrl?: string | null
  }>
}

type CustomerCartItem = {
  id: string
  productId: string
  name: string
  details?: string
  imageUrl?: string | null
  price: number
  quantity: number
  variantId?: string
  selectedAddOns?: Array<{ id: string; name: string; price: number }>
}

type CustomerMenuPageProps = {
  restaurant: RestaurantSummary
  categories: MenuCategory[]
  products: MenuProduct[]
  deals: MenuDeal[]
  cartItems: CustomerCartItem[]
  currencyLabel?: string
  deliveryFee?: number
  tax?: number
  fulfillmentMode?: FulfillmentMode
  isDineIn?: boolean
  tableNumber?: string | null
  activeMobileTab?: MobileMenuTab
  onFulfillmentModeChange?: (mode: FulfillmentMode) => void
  onProductSelect?: (product: MenuProduct) => void
  onAddProduct?: (product: MenuProduct) => void
  onDealSelect?: (deal: MenuDeal) => void
  onCartItemRemove?: (item: CustomerCartItem) => void
  onCartItemQuantityChange?: (item: CustomerCartItem, quantity: number) => void
  onCheckout?: () => void
  /** Shown as a "Track my last order" link when set. */
  onTrackLastOrder?: () => void
  onMobileTabChange?: (tab: MobileMenuTab) => void
  className?: string
}

const CLOSED_TITLE = "We are closed right now. Online orders are paused until we open."
const CLOSED_BANNER =
  "We are closed right now. You can look at the menu, but online orders are paused until we open."

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

/**
 * One dish as a row: name, two lines of description, price, and the add button. A photo appears only when the dish has one, so a
 * menu without photos is a short, dense list (not a column of empty picture blocks).
 */
function ProductRow({
  product,
  currencyLabel,
  onSelect,
  onAdd,
  orderingClosed = false,
  closedTitle = CLOSED_TITLE,
}: {
  orderingClosed?: boolean
  closedTitle?: string
  product: MenuProduct
  currencyLabel: string
  onSelect?: (product: MenuProduct) => void
  onAdd?: (product: MenuProduct) => void
}) {
  const hasPhoto = typeof product.imageUrl === "string" && product.imageUrl.trim() !== ""
  return (
    <li
      className="flex cursor-pointer items-start gap-3 py-4 first:pt-0 last:pb-0"
      data-testid="product-row"
      onClick={() => onSelect?.(product)}
    >
      <div className="min-w-0 flex-1">
        <button
          className="block w-full min-w-0 text-left"
          onClick={(event) => {
            event.stopPropagation()
            onSelect?.(product)
          }}
          type="button"
        >
          <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
            <h3 className="text-base font-semibold leading-6 text-ink">{product.name}</h3>
            {product.badge ? <Badge tone="accent">{product.badge}</Badge> : null}
          </span>
          {product.description ? <span className="mt-0.5 line-clamp-2 block text-sm text-ink-muted">{product.description}</span> : null}
        </button>
        {product.variations?.length ? <p className="mt-1 text-sm text-ink-muted">{product.variations.join(" · ")}</p> : null}
        <p className="mt-1.5 text-base font-bold tabular-nums text-ink">
          {product.variations?.length ? <span className="font-normal text-ink-muted">from </span> : null}
          {formatMoney(product.price, currencyLabel)}
        </p>
      </div>
      <div className="flex shrink-0 flex-col items-end gap-2">
        {hasPhoto ? <DishImage alt={product.name} className="size-20 rounded-control object-cover" src={product.imageUrl} /> : null}
        <Button
          aria-disabled={orderingClosed || undefined}
          aria-label={`Add ${product.name} to cart`}
          disabled={orderingClosed}
          onClick={(event) => {
            event.stopPropagation()
            onAdd?.(product)
          }}
          size="icon"
          title={orderingClosed ? closedTitle : undefined}
          type="button"
          variant="secondary"
        >
          <PlusIcon className="size-5 text-accent" />
        </Button>
      </div>
    </li>
  )
}

function CartSummary({
  restaurant,
  cartItems,
  currencyLabel,
  tax,
  fulfillmentMode,
  onFulfillmentModeChange,
  onCartItemRemove,
  onCartItemQuantityChange,
  onCheckout,
  isDineIn,
  tableNumber,
  orderingClosed = false,
  closedTitle = CLOSED_TITLE,
}: {
  orderingClosed?: boolean
  closedTitle?: string
} & Pick<
  CustomerMenuPageProps,
  | "restaurant"
  | "cartItems"
  | "currencyLabel"
  | "tax"
  | "fulfillmentMode"
  | "onFulfillmentModeChange"
  | "onCartItemRemove"
  | "onCartItemQuantityChange"
  | "onCheckout"
  | "isDineIn"
  | "tableNumber"
>) {
  const items = cartItems ?? []
  const currency = currencyLabel ?? "Rs."
  const mode = fulfillmentMode ?? "delivery"
  const isDineInActive = Boolean(isDineIn || mode === "dine_in")
  const subtotal = items.reduce((total, item) => total + item.price * item.quantity, 0)
  const total = subtotal + (tax ?? 0)

  const deliveryEnabled = restaurant.deliveryEnabled ?? true
  const takeawayEnabled = restaurant.takeawayEnabled ?? true
  const isBothChannelsDisabled = !isDineInActive && !deliveryEnabled && !takeawayEnabled

  return (
    <section aria-label="Your cart" className="overflow-hidden rounded-surface border border-line bg-paper">
      <div className="border-b border-line p-4">
        <h2 className="mb-3 text-lg font-semibold text-ink">Your order</h2>
        {isDineInActive ? (
          <div className="flex items-center justify-between gap-2 rounded-control bg-accent-soft px-3.5 py-2.5 text-sm font-semibold text-accent">
            <span className="flex items-center gap-2">
              <UtensilsCrossedIcon aria-hidden="true" className="size-4" />
              <span>Dine-In • Table {tableNumber || ""}</span>
            </span>
            <span className="text-sm font-medium text-ink-muted">Serving at table</span>
          </div>
        ) : isBothChannelsDisabled ? (
          <Notice tone="warning">Online delivery and pickup ordering is currently unavailable for this restaurant.</Notice>
        ) : (
          <div className="grid grid-cols-2 gap-1 rounded-control border border-line bg-counter p-1" role="group" aria-label="How you want your order">
            {(["delivery", "pickup"] as const).map((modeOption) => {
              const isDisabled = (modeOption === "delivery" && !deliveryEnabled) || (modeOption === "pickup" && !takeawayEnabled)
              const selected = mode === modeOption && !isDisabled
              return (
                <button
                  aria-pressed={selected}
                  className={cn(
                    "min-h-11 rounded-control px-2 text-sm font-semibold transition-colors",
                    selected ? "bg-paper text-accent ring-1 ring-accent" : "text-ink-muted hover:bg-paper",
                    isDisabled && "pointer-events-none opacity-50",
                  )}
                  disabled={isDisabled}
                  key={modeOption}
                  onClick={() => !isDisabled && onFulfillmentModeChange?.(modeOption)}
                  type="button"
                >
                  {modeOption === "delivery" ? (deliveryEnabled ? "Delivery" : "Delivery Disabled") : takeawayEnabled ? "Pick-up" : "Pick-up Disabled"}
                </button>
              )
            })}
          </div>
        )}
      </div>

      <div className="p-4">
        {items.length ? (
          <ul className="divide-y divide-line">
            {items.map((item) => (
              <li className="flex items-start gap-3 py-3 first:pt-0 last:pb-0" key={item.id}>
                <div className="min-w-0 flex-1">
                  <h3 className="text-base font-semibold text-ink">{item.name}</h3>
                  {item.details ? <p className="line-clamp-2 text-sm text-ink-muted">{item.details}</p> : null}
                  <div className="mt-2 flex items-center gap-2">
                    <Stepper
                      label={item.name}
                      min={1}
                      onChange={(next) => onCartItemQuantityChange?.(item, next)}
                      value={item.quantity}
                    />
                    <Button
                      aria-label={`Remove ${item.name} from cart`}
                      onClick={() => onCartItemRemove?.(item)}
                      size="icon"
                      type="button"
                      variant="ghost"
                    >
                      <Trash2Icon className="size-4 text-ink-muted" />
                    </Button>
                  </div>
                </div>
                <span className="shrink-0 text-base font-bold tabular-nums text-ink">{formatMoney(item.price * item.quantity, currency)}</span>
              </li>
            ))}
          </ul>
        ) : (
          <div className="py-6 text-center">
            <ShoppingBasketIcon aria-hidden="true" className="mx-auto size-8 text-ink-subtle" />
            <p className="mt-2 text-base font-semibold text-ink">Your cart is empty</p>
            <p className="text-sm text-ink-muted">Add a dish from the menu and it will appear here.</p>
          </div>
        )}
      </div>

      <div className="space-y-3 border-t border-line bg-counter p-4 max-lg:sticky max-lg:bottom-14">
        <dl className="space-y-1.5 text-sm">
          <div className="flex justify-between gap-3">
            <dt className="text-ink-muted">Subtotal</dt>
            <dd className="font-semibold tabular-nums text-ink">{formatMoney(subtotal, currency)}</dd>
          </div>
          <div className="flex justify-between gap-3">
            <dt className="text-ink-muted">{isDineInActive ? "Dine-In" : mode === "pickup" ? "Pickup" : "Delivery"}</dt>
            <dd className="font-semibold text-ink">{isDineInActive || mode === "pickup" ? "Included" : "Calculated at checkout"}</dd>
          </div>
          {tax ? (
            <div className="flex justify-between gap-3">
              <dt className="text-ink-muted">Tax</dt>
              <dd className="font-semibold tabular-nums text-ink">{formatMoney(tax, currency)}</dd>
            </div>
          ) : null}
        </dl>
        <div className="flex items-baseline justify-between gap-3 border-t border-line pt-3">
          <span className="text-base text-ink-muted">{mode === "delivery" && !isDineInActive ? "Subtotal before delivery" : "Total"}</span>
          <span className="text-xl font-bold tabular-nums text-ink">{formatMoney(total, currency)}</span>
        </div>
        <Button
          aria-disabled={orderingClosed || undefined}
          className="w-full text-base"
          disabled={!items.length || isBothChannelsDisabled || orderingClosed}
          onClick={onCheckout}
          title={orderingClosed ? closedTitle : undefined}
          type="button"
        >
          Proceed to Checkout
          <ChevronRightIcon aria-hidden="true" className="size-5" />
        </Button>
      </div>
    </section>
  )
}

export function CustomerMenuPage({
  restaurant,
  categories,
  products,
  deals,
  cartItems,
  currencyLabel = "Rs.",
  tax = 0,
  fulfillmentMode = "delivery",
  isDineIn = false,
  tableNumber,
  activeMobileTab = "menu",
  onFulfillmentModeChange,
  onProductSelect,
  onAddProduct,
  onDealSelect,
  onCartItemRemove,
  onCartItemQuantityChange,
  onCheckout,
  onTrackLastOrder,
  onMobileTabChange,
  className,
}: CustomerMenuPageProps) {
  // Only delivery/pickup web ordering is paused by opening hours; table guests
  // are never blocked and a missing schedule (isOpen null) is not "closed".
  const closedByHours = restaurant.isOpen === false && !isDineIn && fulfillmentMode !== "dine_in"
  // Phase 8: a channel the server paused (commercial access policy) blocks ordering too, with the server's own message.
  const pausedMessage = onlineOrderingPausedMessage(restaurant.onlineOrdering, Boolean(isDineIn) || fulfillmentMode === "dine_in")
  const orderingClosed = closedByHours || pausedMessage !== null
  const closedTitle = pausedMessage ?? CLOSED_TITLE
  const [searchQuery, setSearchQuery] = useState("")
  // On a phone the cart is a view of this page (never a jump to the checkout form): the person can change quantities first.
  const [cartOpen, setCartOpen] = useState(activeMobileTab === "cart")
  // Categories with no dishes are not shown (no empty chips, no empty sections).
  const menuCategories = useMemo(
    () =>
      categories
        .map((category) => ({
          ...category,
          itemCount: products.filter((product) => product.categoryId === category.id).length,
        }))
        .filter((category) => category.itemCount > 0),
    [categories, products],
  )
  const [activeCategoryId, setActiveCategoryId] = useState(menuCategories[0]?.id ?? "")
  const categoriesRef = useRef<HTMLDivElement>(null)
  const dealsRef = useRef<HTMLDivElement>(null)
  // The deal arrows only make sense when the deals do not all fit in the row.
  const [dealsOverflow, setDealsOverflow] = useState(false)
  const [canScrollCategoriesLeft, setCanScrollCategoriesLeft] = useState(false)
  const [canScrollCategoriesRight, setCanScrollCategoriesRight] = useState(false)

  const filteredProducts = useMemo(() => {
    const query = searchQuery.trim().toLocaleLowerCase()
    if (!query) return products

    return products.filter((product) =>
      [product.name, product.description, ...(product.variations ?? [])].join(" ").toLocaleLowerCase().includes(query),
    )
  }, [products, searchQuery])

  const visibleCategories = menuCategories
    .map((category) => ({
      category,
      products: filteredProducts.filter((product) => product.categoryId === category.id),
    }))
    .filter(({ products: categoryProducts }) => categoryProducts.length > 0)

  useEffect(() => {
    const categoryContainer = categoriesRef.current

    if (!categoryContainer) return

    const updateCategoryArrows = () => {
      const maximumScrollLeft = categoryContainer.scrollWidth - categoryContainer.clientWidth
      const hasOverflow = maximumScrollLeft > 2

      setCanScrollCategoriesLeft(hasOverflow && categoryContainer.scrollLeft > 2)
      setCanScrollCategoriesRight(hasOverflow && categoryContainer.scrollLeft < maximumScrollLeft - 2)
    }

    const animationFrame = window.requestAnimationFrame(updateCategoryArrows)

    categoryContainer.addEventListener("scroll", updateCategoryArrows, { passive: true })
    window.addEventListener("resize", updateCategoryArrows)

    const resizeObserver = typeof ResizeObserver !== "undefined" ? new ResizeObserver(updateCategoryArrows) : null

    resizeObserver?.observe(categoryContainer)

    return () => {
      window.cancelAnimationFrame(animationFrame)
      categoryContainer.removeEventListener("scroll", updateCategoryArrows)
      window.removeEventListener("resize", updateCategoryArrows)
      resizeObserver?.disconnect()
    }
  }, [menuCategories])

  const dealCount = deals.length
  useEffect(() => {
    const dealsContainer = dealsRef.current

    if (!dealsContainer) return

    const updateDealArrows = () => setDealsOverflow(dealsContainer.scrollWidth - dealsContainer.clientWidth > 2)

    const animationFrame = window.requestAnimationFrame(updateDealArrows)
    window.addEventListener("resize", updateDealArrows)

    const resizeObserver = typeof ResizeObserver !== "undefined" ? new ResizeObserver(updateDealArrows) : null

    resizeObserver?.observe(dealsContainer)

    return () => {
      window.cancelAnimationFrame(animationFrame)
      window.removeEventListener("resize", updateDealArrows)
      resizeObserver?.disconnect()
    }
  }, [dealCount])

  const cartItemCount = cartItems.reduce((total, item) => total + item.quantity, 0)

  function selectCategory(categoryId: string) {
    setActiveCategoryId(categoryId)
    document.getElementById(`menu-category-${categoryId}`)?.scrollIntoView({ behavior: "smooth", block: "start" })
  }

  function scrollCategories(direction: "left" | "right") {
    const categoryContainer = categoriesRef.current

    if (!categoryContainer) return

    const scrollDistance = Math.max(categoryContainer.clientWidth * 0.7, 280)

    categoryContainer.scrollBy({
      left: direction === "left" ? -scrollDistance : scrollDistance,
      behavior: "smooth",
    })
  }

  function openTab(tab: MobileMenuTab) {
    if (tab === "cart") {
      setCartOpen(true)
      window.scrollTo?.({ top: 0 })
      return
    }
    setCartOpen(false)
    onMobileTabChange?.(tab)
    if (tab === "deals") {
      // Wait for the menu view to be back on screen before scrolling to the deals.
      window.setTimeout(() => document.getElementById("exclusive-deals")?.scrollIntoView({ behavior: "smooth", block: "start" }), 0)
    }
  }

  const deliveryOn = restaurant.deliveryEnabled ?? true
  const pickupOn = restaurant.takeawayEnabled ?? true
  const serviceLine = [
    deliveryOn ? (typeof restaurant.deliveryFee === "number" ? `Delivery ${formatMoney(restaurant.deliveryFee, currencyLabel)}` : "Delivery") : null,
    pickupOn ? "Pick-up" : null,
  ]
    .filter(Boolean)
    .join(" · ")

  return (
    <div className={cn("min-h-svh bg-counter pb-20 text-ink md:pb-0", className)}>
      <main className="mx-auto w-full max-w-[1100px] px-4 pb-6 pt-4 lg:pt-6">
        {orderingClosed ? (
          <div className="mb-4" data-testid={pausedMessage ? "online-ordering-paused" : undefined}>
            <Notice tone="warning">{pausedMessage ?? CLOSED_BANNER}</Notice>
          </div>
        ) : null}

        <header className="mb-4 flex items-start gap-3 border-b border-line pb-4">
          <RestaurantLogo className="size-16 shrink-0 rounded-surface object-cover" name={restaurant.name} src={restaurant.imageUrl} />
          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
              <h1 className="text-2xl font-bold tracking-tight text-ink">{restaurant.name}</h1>
              {restaurant.isOpen === null || restaurant.isOpen === undefined ? null : (
                <Badge tone={restaurant.isOpen ? "success" : "danger"}>{restaurant.isOpen ? "Open now" : "Closed"}</Badge>
              )}
            </div>
            <p className="mt-1 flex items-start gap-1.5 text-sm text-ink-muted">
              <MapPinIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
              <span className="min-w-0">{restaurant.address}</span>
            </p>
            <div className="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-ink-muted">
              <a className="inline-flex min-h-11 items-center gap-1.5 font-medium text-accent hover:text-accent-strong" href={`tel:${restaurant.phone.replace(/\s/g, "")}`}>
                <PhoneIcon aria-hidden="true" className="size-4" />
                {restaurant.phone}
              </a>
              {typeof restaurant.rating === "number" ? (
                <span className="inline-flex items-center gap-1">
                  <StarIcon aria-hidden="true" className="size-4 fill-current text-warning" />
                  <span>({restaurant.rating.toFixed(1)})</span>
                </span>
              ) : null}
              {!isDineIn && serviceLine ? <span>{serviceLine}</span> : null}
            </div>
            {onTrackLastOrder ? (
              <Button className="mt-2 -ml-2" onClick={onTrackLastOrder} type="button" variant="link">
                Track my last order
              </Button>
            ) : null}
          </div>
        </header>

        <div className={cn(cartOpen && "hidden lg:block")} data-testid="menu-search-view">
          <div className="sticky top-0 z-30 -mx-4 mb-4 border-b border-line bg-counter px-4 py-2">
            <div className="relative">
              <SearchIcon aria-hidden="true" className="pointer-events-none absolute left-3.5 top-1/2 size-5 -translate-y-1/2 text-ink-subtle" />
              <Input
                aria-label="Search menu"
                className="pl-11 pr-12"
                onChange={(event) => setSearchQuery(event.target.value)}
                placeholder="Search the menu"
                type="search"
                value={searchQuery}
              />
              {searchQuery ? (
                <Button
                  aria-label="Clear menu search"
                  className="absolute right-0 top-1/2 -translate-y-1/2"
                  onClick={() => setSearchQuery("")}
                  size="icon"
                  type="button"
                  variant="ghost"
                >
                  <XIcon className="size-4" />
                </Button>
              ) : null}
            </div>

            <div className="relative mt-2">
              <div
                className="flex min-w-0 items-center gap-2 overflow-x-auto scroll-smooth [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
                ref={categoriesRef}
              >
                {menuCategories.map((category) => {
                  const isActive = activeCategoryId === category.id

                  return (
                    <button
                      aria-pressed={isActive}
                      className={cn(
                        "min-h-11 shrink-0 rounded-control border px-4 text-sm font-semibold transition-colors",
                        isActive ? "border-accent bg-accent-soft text-accent" : "border-line-strong bg-paper text-ink hover:bg-counter",
                      )}
                      key={category.id}
                      onClick={() => selectCategory(category.id)}
                      type="button"
                    >
                      {category.name} ({category.itemCount})
                    </button>
                  )
                })}
              </div>

              {canScrollCategoriesLeft ? (
                <Button
                  aria-label="View previous categories"
                  className="absolute left-0 top-1/2 z-20 hidden -translate-y-1/2 md:inline-flex"
                  onClick={() => scrollCategories("left")}
                  size="icon"
                  type="button"
                  variant="secondary"
                >
                  <ChevronLeftIcon className="size-5" />
                </Button>
              ) : null}

              {canScrollCategoriesRight ? (
                <Button
                  aria-label="View next categories"
                  className="absolute right-0 top-1/2 z-20 hidden -translate-y-1/2 md:inline-flex"
                  onClick={() => scrollCategories("right")}
                  size="icon"
                  type="button"
                  variant="secondary"
                >
                  <ChevronRightIcon className="size-5" />
                </Button>
              ) : null}
            </div>
          </div>
        </div>

        <div className="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_360px]">
          <div className={cn("min-w-0", cartOpen && "hidden lg:block")} data-testid="menu-view">
            {deals.length ? (
              <section className="mb-8" id="exclusive-deals">
                <div className="mb-3 flex items-center justify-between gap-2">
                  <h2 className="text-xl font-semibold text-ink">Exclusive Deals</h2>
                  {dealsOverflow ? (
                    <div className="flex gap-2">
                      <Button
                        aria-label="Previous deals"
                        onClick={() => dealsRef.current?.scrollBy({ left: -320, behavior: "smooth" })}
                        size="icon"
                        type="button"
                        variant="secondary"
                      >
                        <ChevronLeftIcon className="size-5" />
                      </Button>
                      <Button
                        aria-label="Next deals"
                        onClick={() => dealsRef.current?.scrollBy({ left: 320, behavior: "smooth" })}
                        size="icon"
                        type="button"
                        variant="secondary"
                      >
                        <ChevronRightIcon className="size-5" />
                      </Button>
                    </div>
                  ) : null}
                </div>
                <div
                  className="grid snap-x snap-mandatory auto-cols-[86%] grid-flow-col gap-3 overflow-x-auto pb-1 [scrollbar-width:none] sm:auto-cols-[46%] [&::-webkit-scrollbar]:hidden"
                  ref={dealsRef}
                >
                  {deals.map((deal) => (
                    <button
                      className="flex snap-start items-center gap-3 rounded-surface border border-accent/40 bg-accent-soft p-3 text-left"
                      key={deal.id}
                      onClick={() => onDealSelect?.(deal)}
                      type="button"
                    >
                      <DishImage alt={deal.title} className="size-16 shrink-0 rounded-control object-cover" src={deal.imageUrl} />
                      <span className="min-w-0 flex-1">
                        <span className="block text-base font-semibold text-ink">{deal.title}</span>
                        <span className="line-clamp-2 block text-sm text-ink-muted">{deal.description}</span>
                        {typeof deal.price === "number" ? (
                          <span className="mt-0.5 block text-base font-bold tabular-nums text-ink">{formatMoney(deal.price, currencyLabel)}</span>
                        ) : null}
                      </span>
                    </button>
                  ))}
                </div>
              </section>
            ) : null}

            {visibleCategories.length ? (
              <div className="space-y-8">
                {visibleCategories.map(({ category, products: categoryProducts }) => (
                  <section className="scroll-mt-40" id={`menu-category-${category.id}`} key={category.id}>
                    <h2 className="mb-3 text-xl font-semibold text-ink">{category.name}</h2>
                    <ul className="divide-y divide-line rounded-surface border border-line bg-paper p-4">
                      {categoryProducts.map((product) => (
                        <ProductRow
                          closedTitle={closedTitle}
                          currencyLabel={currencyLabel}
                          key={product.id}
                          onAdd={onAddProduct}
                          onSelect={onProductSelect}
                          orderingClosed={orderingClosed}
                          product={product}
                        />
                      ))}
                    </ul>
                  </section>
                ))}
              </div>
            ) : (
              <EmptyState
                action={
                  searchQuery ? (
                    <Button onClick={() => setSearchQuery("")} type="button" variant="secondary">
                      Clear search
                    </Button>
                  ) : undefined
                }
                description={searchQuery ? `Nothing on the menu matches "${searchQuery.trim()}". Try another word, or clear the search to see everything.` : "This restaurant has not added any dishes yet."}
                title="No items found"
              />
            )}
          </div>

          <aside className={cn("lg:block", cartOpen ? "block" : "hidden")} data-testid="cart-view">
            <div className="sticky top-4">
              <Button className="mb-3 -ml-2 lg:hidden" onClick={() => openTab("menu")} type="button" variant="link">
                <ChevronLeftIcon aria-hidden="true" className="size-4" />
                Back to the menu
              </Button>
              <CartSummary
                cartItems={cartItems}
                closedTitle={closedTitle}
                currencyLabel={currencyLabel}
                fulfillmentMode={fulfillmentMode}
                isDineIn={isDineIn}
                onCartItemQuantityChange={onCartItemQuantityChange}
                onCartItemRemove={onCartItemRemove}
                onCheckout={onCheckout}
                onFulfillmentModeChange={onFulfillmentModeChange}
                orderingClosed={orderingClosed}
                restaurant={restaurant}
                tableNumber={tableNumber}
                tax={tax}
              />
            </div>
          </aside>
        </div>
      </main>

      <nav
        aria-label="Customer menu navigation"
        className={cn(
          "fixed inset-x-0 bottom-0 z-40 grid border-t border-line bg-paper pb-[max(0.25rem,env(safe-area-inset-bottom))] md:hidden",
          deals.length ? "grid-cols-3" : "grid-cols-2",
        )}
      >
        {(
          [
            { id: "menu", label: "Menu", icon: MenuIcon },
            { id: "deals", label: "Deals", icon: TagIcon },
            { id: "cart", label: "Cart", icon: ShoppingBasketIcon },
          ] as const
        )
          .filter((tab) => tab.id !== "deals" || deals.length > 0)
          .map((tab) => {
            const Icon = tab.icon
            const isActive = tab.id === "cart" ? cartOpen : tab.id === "menu" ? !cartOpen : false

            return (
              <button
                aria-current={isActive ? "page" : undefined}
                className={cn(
                  "flex min-h-14 flex-col items-center justify-center gap-0.5 border-t-2 px-2 text-sm font-semibold",
                  isActive ? "border-accent text-accent" : "border-transparent text-ink-muted",
                )}
                key={tab.id}
                onClick={() => openTab(tab.id)}
                type="button"
              >
                <Icon aria-hidden="true" className="size-5" />
                <span>
                  {tab.label}
                  {tab.id === "cart" && cartItemCount > 0 ? <span className="tabular-nums"> ({cartItemCount > 99 ? "99+" : cartItemCount})</span> : null}
                </span>
              </button>
            )
          })}
      </nav>
    </div>
  )
}

export type {
  CustomerCartItem,
  CustomerMenuPageProps,
  FulfillmentMode,
  MenuCategory,
  MenuDeal,
  MenuProduct,
  MobileMenuTab,
  RestaurantSummary,
}
