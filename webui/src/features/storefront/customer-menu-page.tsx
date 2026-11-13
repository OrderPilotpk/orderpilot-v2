import { useEffect, useMemo, useRef, useState } from "react"
import {
  ChevronLeftIcon,
  ChevronRightIcon,
  MapPinIcon,
  MenuIcon,
  MinusIcon,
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

import { Button } from "@/components/ui/button"
import { Card, CardContent } from "@/components/ui/card"
import { Input } from "@/components/ui/input"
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

function ProductCard({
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
  return (
    <Card
      className="group relative flex cursor-pointer flex-col overflow-hidden rounded-xl border border-[#d9e4d6] bg-white py-0 shadow-none transition-all duration-200 hover:-translate-y-0.5 hover:shadow-md"
      onClick={() => onSelect?.(product)}
    >
      <div className="relative aspect-16/10 w-full overflow-hidden bg-[#f4f7f4]">
        <DishImage
          alt={product.name}
          className="size-full object-cover transition-transform duration-300 group-hover:scale-105"
          src={product.imageUrl}
        />
        {product.badge ? (
          <span className="absolute left-3 top-3 rounded-full bg-[#196E19] px-2.5 py-1 text-xs font-medium text-white shadow-sm">
            {product.badge}
          </span>
        ) : null}
      </div>

      <CardContent className="flex flex-1 flex-col p-4">
        <h3 className="text-base font-semibold leading-6 text-[#141e17] sm:text-lg">
          {product.name}
        </h3>

        {product.variations?.length ? (
          <div className="mt-2 flex flex-wrap gap-1">
            {product.variations.map((variation) => (
              <span
                className="rounded-full bg-[#dae6da] px-2 py-0.5 text-[10px] font-medium text-[#40493c]"
                key={variation}
              >
                {variation}
              </span>
            ))}
          </div>
        ) : null}

        <div className="mt-auto flex items-center justify-between pt-3">
          <p className="text-base font-bold text-[#196E19]">
            {product.variations?.length ? "from " : ""}
            {formatMoney(product.price, currencyLabel)}
          </p>

          <Button
            aria-disabled={orderingClosed || undefined}
            aria-label={`Add ${product.name} to cart`}
            className="size-9 rounded-lg shadow-sm transition-transform hover:scale-105"
            disabled={orderingClosed}
            title={orderingClosed ? closedTitle : undefined}
            onClick={(event) => {
              event.stopPropagation()
              onAdd?.(product)
            }}
            size="icon"
            type="button"
          >
            <PlusIcon className="size-5" />
          </Button>
        </div>
      </CardContent>
    </Card>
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
  const subtotal = items.reduce(
    (total, item) => total + item.price * item.quantity,
    0,
  )
  const total = subtotal + (tax ?? 0)

  const deliveryEnabled = restaurant.deliveryEnabled ?? true
  const takeawayEnabled = restaurant.takeawayEnabled ?? true
  const isBothChannelsDisabled = !isDineInActive && !deliveryEnabled && !takeawayEnabled

  return (
    <Card className="gap-0 overflow-hidden rounded-xl border border-[#d9e4d6] bg-white py-0 shadow-md">
      <div className="border-b border-[#d9e4d6] bg-[#e5f1e5] p-5">
        {isDineInActive ? (
          <div className="flex items-center justify-between rounded-lg bg-[#ebf7eb] px-3.5 py-2.5 text-sm font-semibold text-[#196E19]">
            <span className="flex items-center gap-2">
              <UtensilsCrossedIcon className="size-4" />
              <span>Dine-In • Table {tableNumber || ""}</span>
            </span>
            <span className="rounded-full bg-white px-2 py-0.5 text-xs font-medium text-[#196E19] shadow-xs">
              Serving at table
            </span>
          </div>
        ) : isBothChannelsDisabled ? (
          <div className="rounded-lg bg-amber-50 border border-amber-200 p-3 text-xs font-medium text-amber-800 text-center">
            Online delivery and pickup ordering is currently unavailable for this restaurant.
          </div>
        ) : (
          <div className=" grid grid-cols-2 gap-1 rounded-lg bg-[#ebf7eb] p-1">
            {(["delivery", "pickup"] as const).map((modeOption) => {
              const isDisabled = (modeOption === "delivery" && !deliveryEnabled) || (modeOption === "pickup" && !takeawayEnabled)
              return (
                <Button
                  className={cn(
                    "h-9 rounded-md border text-sm shadow-none",
                    mode === modeOption && !isDisabled
                      ? "border-[#196E19] bg-white text-[#196E19] hover:bg-white"
                      : "border-transparent bg-transparent text-[#59635a] hover:bg-[#e0ebe0]",
                    isDisabled && "opacity-50 cursor-not-allowed pointer-events-none text-slate-400"
                  )}
                  disabled={isDisabled}
                  key={modeOption}
                  onClick={() => !isDisabled && onFulfillmentModeChange?.(modeOption)}
                  type="button"
                  variant="ghost"
                >
                  {modeOption === "delivery" ? (deliveryEnabled ? "Delivery" : "Delivery Disabled") : (takeawayEnabled ? "Pick-up" : "Pick-up Disabled")}
                </Button>
              )
            })}
          </div>
        )}
      </div>

      <CardContent className="space-y-4 p-5">
        {items.length ? (
          items.map((item) => (
            <div className="flex items-center gap-3" key={item.id}>
              <DishImage
                alt={item.name}
                className="size-14 shrink-0 rounded-lg object-cover"
                src={item.imageUrl}
              />
              <div className="min-w-0 flex-1">
                <h3 className="truncate text-sm font-semibold text-[#141e17]">
                  {item.name}
                </h3>
                {item.details ? (
                  <p className="truncate text-xs text-[#59635a]">
                    {item.details}
                  </p>
                ) : null}
                <div className="mt-1.5 flex items-center gap-1">
                  <Button
                    aria-label={`Decrease ${item.name} quantity`}
                    className="size-6 rounded-md"
                    disabled={item.quantity <= 1}
                    onClick={() =>
                      onCartItemQuantityChange?.(item, item.quantity - 1)
                    }
                    size="icon-xs"
                    type="button"
                    variant="outline"
                  >
                    <MinusIcon className="size-3" />
                  </Button>
                  <span className="w-6 text-center text-xs font-semibold text-[#141e17]">
                    {item.quantity}
                  </span>
                  <Button
                    aria-label={`Increase ${item.name} quantity`}
                    className="size-6 rounded-md"
                    onClick={() =>
                      onCartItemQuantityChange?.(item, item.quantity + 1)
                    }
                    size="icon-xs"
                    type="button"
                    variant="outline"
                  >
                    <PlusIcon className="size-3" />
                  </Button>
                </div>
              </div>
              <div className="flex shrink-0 flex-col items-end gap-2">
                <span className="text-sm font-semibold text-[#141e17]">
                  {formatMoney(item.price * item.quantity, currency)}
                </span>
                <Button
                  aria-label={`Remove ${item.name} from cart`}
                  className="size-7 text-[#707a6b] hover:bg-red-50 hover:text-red-600"
                  onClick={() => onCartItemRemove?.(item)}
                  size="icon-xs"
                  type="button"
                  variant="ghost"
                >
                  <Trash2Icon className="size-3.5" />
                </Button>
              </div>
            </div>
          ))
        ) : (
          <div className="py-8 text-center">
            <ShoppingBasketIcon className="mx-auto size-9 text-[#95a093]" />
            <p className="mt-3 text-sm font-medium text-[#40493c]">
              Your cart is empty
            </p>
          </div>
        )}
      </CardContent>

      <div className="space-y-4 border-t border-[#d9e4d6] bg-[#ebf7eb] p-5">
        <div className="grid grid-cols-3 gap-3 text-sm">
          <div>
            <p className="text-xs text-[#59635a]">Subtotal</p>
            <p className="mt-0.5 font-semibold text-[#141e17]">
              {formatMoney(subtotal, currency)}
            </p>
          </div>
          <div className="text-center">
            <p className="text-xs text-[#59635a]">{isDineInActive ? "Dine-In" : mode === "pickup" ? "Pickup" : "Delivery"}</p>
            <p className="mt-0.5 font-semibold text-[#141e17]">
              {isDineInActive || mode === "pickup" ? "Included" : "Calculated at checkout"}
            </p>
          </div>
          <div className="text-right">
            <p className="text-xs text-[#59635a]">Tax</p>
            <p className="mt-0.5 font-semibold text-[#141e17]">
              {formatMoney(tax ?? 0, currency)}
            </p>
          </div>
        </div>

        <div className="flex items-center justify-between border-t border-[#bfcab8] pt-4">
          <span className="text-sm text-[#59635a]">{mode === "delivery" && !isDineInActive ? "Subtotal before delivery" : "Total"}</span>
          <span className="text-xl font-bold text-[#141e17]">
            {formatMoney(total, currency)}
          </span>
        </div>

        <Button
          className="h-12 w-full rounded-lg text-base font-semibold"
          aria-disabled={orderingClosed || undefined}
          disabled={!items.length || isBothChannelsDisabled || orderingClosed}
          title={orderingClosed ? closedTitle : undefined}
          onClick={onCheckout}
          type="button"
        >
          Proceed to Checkout
          <ChevronRightIcon className="size-5" />
        </Button>
      </div>
    </Card>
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
  const closedByHours =
    restaurant.isOpen === false && !isDineIn && fulfillmentMode !== "dine_in"
  // Phase 8: a channel the server paused (commercial access policy) blocks ordering too, with the server's own message.
  const pausedMessage = onlineOrderingPausedMessage(restaurant.onlineOrdering, Boolean(isDineIn) || fulfillmentMode === "dine_in")
  const orderingClosed = closedByHours || pausedMessage !== null
  const closedTitle = pausedMessage ?? CLOSED_TITLE
  const [searchQuery, setSearchQuery] = useState("")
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
  const [activeCategoryId, setActiveCategoryId] = useState(
    menuCategories[0]?.id ?? "",
  )
  const categoriesRef = useRef<HTMLDivElement>(null)
  const dealsRef = useRef<HTMLDivElement>(null)
  // The deal arrows only make sense when the deals do not all fit in the row.
  const [dealsOverflow, setDealsOverflow] = useState(false)
  const [canScrollCategoriesLeft, setCanScrollCategoriesLeft] = useState(false)
  const [canScrollCategoriesRight, setCanScrollCategoriesRight] =
    useState(false)

  const filteredProducts = useMemo(() => {
    const query = searchQuery.trim().toLocaleLowerCase()
    if (!query) return products

    return products.filter((product) =>
      [product.name, product.description, ...(product.variations ?? [])]
        .join(" ")
        .toLocaleLowerCase()
        .includes(query),
    )
  }, [products, searchQuery])

  const visibleCategories = menuCategories
    .map((category) => ({
      category,
      products: filteredProducts.filter(
        (product) => product.categoryId === category.id,
      ),
    }))
    .filter(({ products: categoryProducts }) => categoryProducts.length > 0)

  useEffect(() => {
    const categoryContainer = categoriesRef.current

    if (!categoryContainer) return

    const updateCategoryArrows = () => {
      const maximumScrollLeft =
        categoryContainer.scrollWidth - categoryContainer.clientWidth
      const hasOverflow = maximumScrollLeft > 2

      setCanScrollCategoriesLeft(hasOverflow && categoryContainer.scrollLeft > 2)
      setCanScrollCategoriesRight(
        hasOverflow &&
        categoryContainer.scrollLeft < maximumScrollLeft - 2,
      )
    }

    const animationFrame = window.requestAnimationFrame(updateCategoryArrows)

    categoryContainer.addEventListener("scroll", updateCategoryArrows, {
      passive: true,
    })
    window.addEventListener("resize", updateCategoryArrows)

    const resizeObserver =
      typeof ResizeObserver !== "undefined"
        ? new ResizeObserver(updateCategoryArrows)
        : null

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

    const updateDealArrows = () =>
      setDealsOverflow(dealsContainer.scrollWidth - dealsContainer.clientWidth > 2)

    const animationFrame = window.requestAnimationFrame(updateDealArrows)
    window.addEventListener("resize", updateDealArrows)

    const resizeObserver =
      typeof ResizeObserver !== "undefined"
        ? new ResizeObserver(updateDealArrows)
        : null

    resizeObserver?.observe(dealsContainer)

    return () => {
      window.cancelAnimationFrame(animationFrame)
      window.removeEventListener("resize", updateDealArrows)
      resizeObserver?.disconnect()
    }
  }, [dealCount])

  const cartItemCount = cartItems.reduce(
    (total, item) => total + item.quantity,
    0,
  )

  function selectCategory(categoryId: string) {
    setActiveCategoryId(categoryId)
    document
      .getElementById(`menu-category-${categoryId}`)
      ?.scrollIntoView({ behavior: "smooth", block: "start" })
  }

  function scrollCategories(direction: "left" | "right") {
    const categoryContainer = categoriesRef.current

    if (!categoryContainer) return

    const scrollDistance = Math.max(
      categoryContainer.clientWidth * 0.7,
      280,
    )

    categoryContainer.scrollBy({
      left: direction === "left" ? -scrollDistance : scrollDistance,
      behavior: "smooth",
    })
  }

  return (
    <div
      className={cn(
        "min-h-svh bg-[#f7fbf7] pb-20 font-sans text-[#141e17] md:pb-0",
        className,
      )}
    >
      <main className="mx-auto w-full max-w-[1340px] px-3 py-6 sm:px-4 lg:px-3 lg:py-8">
        {orderingClosed ? (
          <div
            className="mb-6 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4 text-sm font-medium text-amber-900"
            data-testid={pausedMessage ? "online-ordering-paused" : undefined}
            role="status"
          >
            {pausedMessage ?? CLOSED_BANNER}
          </div>
        ) : null}
        {onTrackLastOrder ? (
          <div className="mb-6">
            <Button onClick={onTrackLastOrder} type="button" variant="outline">
              Track my last order
            </Button>
          </div>
        ) : null}

        <Card className="mb-10 gap-0 rounded-xl border border-[#e6ece5] bg-white py-0 shadow-md transition-shadow hover:shadow-lg">
          <CardContent className="flex flex-col gap-5 p-5 sm:flex-row sm:items-center sm:p-6">
            <RestaurantLogo
              className="size-28 shrink-0 rounded-lg object-cover sm:size-32"
              name={restaurant.name}
              src={restaurant.imageUrl}
            />
            <div className="min-w-0">
              <div className="flex flex-wrap items-center gap-3">
                <h1 className="text-2xl font-bold tracking-tight sm:text-3xl">
                  {restaurant.name}
                </h1>
                {restaurant.isOpen === null || restaurant.isOpen === undefined ? null : (
                  <span
                    className={cn(
                      "inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold text-white",
                      restaurant.isOpen ? "bg-[#196E19]" : "bg-red-600",
                    )}
                  >
                    <span className="size-2 rounded-full bg-white" />
                    {restaurant.isOpen ? "Open" : "Closed"}
                  </span>
                )}
              </div>
              <div className="mt-4 flex flex-wrap items-center gap-x-5 gap-y-3 text-sm text-[#59635a]">
                <span className="inline-flex items-center gap-1.5">
                  <MapPinIcon className="size-4" />
                  {restaurant.address}
                </span>
                <a
                  className="inline-flex items-center gap-1.5 hover:text-[#196E19]"
                  href={`tel:${restaurant.phone.replace(/\s/g, "")}`}
                >
                  <PhoneIcon className="size-4" />
                  {restaurant.phone}
                </a>
                {typeof restaurant.rating === "number" ? (
                  <span className="inline-flex items-center gap-1.5">
                    <span className="inline-flex text-amber-400">
                      {Array.from({ length: 5 }).map((_, index) => (
                        <StarIcon
                          className={cn(
                            "size-4",
                            index < Math.round(restaurant.rating as number) &&
                            "fill-current",
                          )}
                          key={index}
                        />
                      ))}
                    </span>
                    <span className="text-xs font-medium">
                      ({restaurant.rating.toFixed(1)})
                    </span>
                  </span>
                ) : null}
              </div>
            </div>
          </CardContent>
        </Card>

        {deals.length ? (
        <section className="mb-10" id="exclusive-deals">
          <div className="mb-4 flex items-center justify-between">
            <h2 className="text-xl font-semibold sm:text-2xl">
              Exclusive Deals
            </h2>
            {dealsOverflow ? (
            <div className="flex gap-2">
              <Button
                aria-label="Previous deals"
                className="size-8 border-[#d9e4d6] bg-white text-[#141e17] shadow-sm"
                onClick={() =>
                  dealsRef.current?.scrollBy({ left: -320, behavior: "smooth" })
                }
                size="icon-sm"
                type="button"
                variant="outline"
              >
                <ChevronLeftIcon className="size-4" />
              </Button>
              <Button
                aria-label="Next deals"
                className="size-8 border-[#d9e4d6] bg-white text-[#141e17] shadow-sm"
                onClick={() =>
                  dealsRef.current?.scrollBy({ left: 320, behavior: "smooth" })
                }
                size="icon-sm"
                type="button"
                variant="outline"
              >
                <ChevronRightIcon className="size-4" />
              </Button>
            </div>
            ) : null}
          </div>
          <div
            className="grid snap-x snap-mandatory auto-cols-[84%] grid-flow-col gap-4 overflow-x-auto pb-2 [scrollbar-width:none] sm:auto-cols-[46%] lg:auto-cols-auto lg:grid-flow-row lg:grid-cols-4 lg:overflow-visible [&::-webkit-scrollbar]:hidden"
            ref={dealsRef}
          >
            {deals.map((deal) => (
              <Card
                className="group snap-start cursor-pointer gap-0 overflow-hidden rounded-xl border border-[#d9e4d6] bg-white py-0 shadow-none transition-shadow hover:shadow-md"
                key={deal.id}
                onClick={() => onDealSelect?.(deal)}
              >
                <DishImage
                  alt={deal.title}
                  className="h-44 w-full object-cover transition-transform duration-300 group-hover:scale-105"
                  src={deal.imageUrl}
                />
                <CardContent className="p-4 mt-3">
                  <h3 className="font-semibold text-[#141e17]">{deal.title}</h3>
                  <p className="mt-1 text-sm text-[#59635a]">
                    {deal.description}
                  </p>
                </CardContent>
              </Card>
            ))}
          </div>
        </section>
        ) : null}
        <div className="mb-4 flex w-full flex-col gap-3 sm:flex-row sm:items-center sm:gap-[14px]">
          <div className="relative w-full shrink-0 sm:w-[275px]">
            <SearchIcon
              aria-hidden="true"
              className="pointer-events-none absolute left-6 top-1/2 size-5 -translate-y-1/2 text-[#5f7497]"
              strokeWidth={2}
            />
            <Input
              aria-label="Search menu"
              className="h-[54px] w-full rounded-[14px] border bg-[#eef3ff] pl-[64px] pr-12 text-[15px] font-normal text-[#304665] shadow-none outline-none placeholder:text-[#647a9d] focus:border-0 "
              onChange={(event) => setSearchQuery(event.target.value)}
              placeholder="Search menu..."
              type="search"
              value={searchQuery}
            />
            {searchQuery ? (
              <Button
                aria-label="Clear menu search"
                className="absolute right-3 top-1/2 size-8 -translate-y-1/2 rounded-full bg-transparent p-0 text-[#647a9d] shadow-none hover:bg-white/60 hover:text-[#304665]"
                onClick={() => setSearchQuery("")}
                size="icon-sm"
                type="button"
              // variant="ghost"
              >
                <XIcon className="size-4" />
              </Button>
            ) : null}
          </div>

          <div className="relative min-w-0 flex-1">
            <div
              className="flex min-w-0 items-center gap-2.5 overflow-x-auto scroll-smooth [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
              ref={categoriesRef}
            >
              {menuCategories.map((category) => {
                const isActive = activeCategoryId === category.id

                return (
                  <Button
                    aria-pressed={isActive}
                    className={cn(
                      "h-[46px] shrink-0 rounded-[14px] px-[24px] text-[15px] font-medium leading-none shadow-none transition-colors",
                      isActive
                        ? "!bg-[#196e19] !text-white shadow-[0_3px_9px_rgba(0,0,0,0.25)] hover:!bg-[#000000] hover:!text-white"
                        : "!bg-[#eef3ff] !text-[#304665] hover:!bg-[#e7eeff] hover:!text-[#304665]",
                    )}
                    key={category.id}
                    onClick={() => selectCategory(category.id)}
                    type="button"
                    variant="ghost"
                  >
                    {category.name} ({category.itemCount})
                  </Button>
                )
              })}
            </div>

            {canScrollCategoriesLeft ? (
              <Button
                aria-label="View previous categories"
                className="absolute left-0 top-1/2 z-20 size-[38px] -translate-y-1/2 rounded-full border border-[#d8ddd2] bg-white p-0 text-[#26323f] shadow-[0_1px_6px_rgba(15,23,42,0.14)] hover:bg-white hover:text-[#005407]"
                onClick={() => scrollCategories("left")}
                size="icon"
                type="button"
                variant="outline"
              >
                <ChevronLeftIcon className="size-[18px]" strokeWidth={2.25} />
              </Button>
            ) : null}

            {canScrollCategoriesRight ? (
              <Button
                aria-label="View next categories"
                className="absolute right-0 top-1/2 z-20 size-[38px] -translate-y-1/2 rounded-full border border-[#d8ddd2] bg-white p-0 text-[#26323f] shadow-[0_1px_6px_rgba(15,23,42,0.14)] hover:bg-white hover:text-[#005407]"
                onClick={() => scrollCategories("right")}
                size="icon"
                type="button"
                variant="outline"
              >
                <ChevronRightIcon className="size-[18px]" strokeWidth={2.25} />
              </Button>
            ) : null}
          </div>
        </div>
        <div className="grid grid-cols-1 gap-8 lg:grid-cols-12">
          <div className="space-y-10 lg:col-span-8">
            {visibleCategories.length ? (
              visibleCategories.map(
                ({ category, products: categoryProducts }) => (
                  <section
                    className="scroll-mt-6"
                    id={`menu-category-${category.id}`}
                    key={category.id}
                  >
                    <h2 className="mb-4 text-xl font-semibold sm:text-2xl">
                      {category.name}
                    </h2>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 md:grid-cols-3">
                      {categoryProducts.map((product) => (
                        <ProductCard
                          currencyLabel={currencyLabel}
                          key={product.id}
                          closedTitle={closedTitle}
                          orderingClosed={orderingClosed}
                          onAdd={onAddProduct}
                          onSelect={onProductSelect}
                          product={product}
                        />
                      ))}
                    </div>
                  </section>
                ),
              )
            ) : (
              <Card className="border border-[#d9e4d6] bg-white py-12 text-center shadow-none">
                <CardContent>
                  <SearchIcon className="mx-auto size-10 text-[#95a093]" />
                  <h2 className="mt-4 text-lg font-semibold">No items found</h2>
                  <p className="mt-1 text-sm text-[#59635a]">
                    Try searching with a different item name.
                  </p>
                </CardContent>
              </Card>
            )}
          </div>

          <aside className="hidden lg:col-span-4 lg:block">
            <div className="sticky top-6">
              <CartSummary
                restaurant={restaurant}
                cartItems={cartItems}
                currencyLabel={currencyLabel}
                fulfillmentMode={fulfillmentMode}
                isDineIn={isDineIn}
                onCartItemQuantityChange={onCartItemQuantityChange}
                onCartItemRemove={onCartItemRemove}
                onCheckout={onCheckout}
                onFulfillmentModeChange={onFulfillmentModeChange}
                closedTitle={closedTitle}
                orderingClosed={orderingClosed}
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
          "fixed inset-x-0 bottom-0 z-50 grid rounded-t-2xl border-t border-[#d9e4d6] bg-white px-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] pt-2 shadow-[0_-8px_28px_rgba(15,23,42,0.10)] md:hidden",
          deals.length ? "grid-cols-3" : "grid-cols-2",
        )}
      >
        {(
          [
            { id: "menu", label: "Menu", icon: MenuIcon },
            { id: "deals", label: "Deals", icon: TagIcon },
            { id: "cart", label: "Cart", icon: ShoppingBasketIcon },
                      ] as const
        ).filter((tab) => tab.id !== "deals" || deals.length > 0).map((tab) => {
          const Icon = tab.icon
          const isActive = activeMobileTab === tab.id

          return (
            <Button
              className={cn(
                "relative h-auto min-h-12 flex-col gap-0.5 rounded-xl px-2 py-1 text-[11px] shadow-none",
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
              {tab.id === "cart" && cartItemCount > 0 ? (
                <span className="absolute left-1/2 top-0 ml-2 flex size-4 items-center justify-center rounded-full bg-red-600 text-[9px] font-bold text-white">
                  {cartItemCount > 99 ? "99+" : cartItemCount}
                </span>
              ) : null}
            </Button>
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
