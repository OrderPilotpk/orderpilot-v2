import { useEffect, useMemo, useRef, useState } from "react"
import {
  ChevronDownIcon,
  ChevronLeftIcon,
  ChevronRightIcon,
  ClockIcon,
  ReceiptTextIcon,
  MapPinIcon,
  MinusIcon,
  PhoneIcon,
  PlusIcon,
  SearchIcon,
  ShoppingBasketIcon,
  StarIcon,
  StoreIcon,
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
import { useFocusReturn } from "@/lib/focus"
import { onlineOrderingPausedMessage, type OnlineOrdering } from "@/lib/onlineOrdering"
import type { StorefrontDeliveryZone } from "@/lib/api"
import { suggestForCart } from "./mealSuggestions"
import { AnnouncementBar } from "./announcement-bar"
import defaultBanner from "@/assets/default-banner.svg"
import { SCROLL_SPY_CLICK_LOCK_MS, SCROLL_SPY_TOLERANCE, barScrollLeftFor, pickActiveCategory } from "./categoryScrollSpy"

type FulfillmentMode = "delivery" | "pickup" | "dine_in"
type MobileMenuTab = "menu" | "deals" | "cart"

type RestaurantSummary = {
  name: string
  imageUrl?: string | null
  /**
   * A wide cover photo for the top of the menu (the restaurant's banner). The API falls back to the logo when there is no
   * banner: a logo stretched across the top looks wrong, so it is only used when it is a different picture from the logo.
   */
  heroImageUrl?: string | null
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
  /** Slider banner addresses (the owner's choice); empty shows the default picture. */
  banners?: string[]
  /** The announcement bar; null or empty text shows none. */
  announcement?: { text: string } | null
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
  /** A table guest's orders that are still going: shown as an "orders in progress" card with a View all button. */
  ordersInProgress?: { count: number; summary: string }
  onViewOrders?: () => void
  /** The areas the restaurant delivers to. With them, choosing Delivery asks for the area and shows its fee straight away. */
  deliveryZones?: StorefrontDeliveryZone[]
  deliveryArea?: string
  onDeliveryAreaChange?: (name: string) => void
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
  quantityInCart = 0,
  onSelect,
  onAdd,
  onDecrease,
  orderingClosed = false,
  closedTitle = CLOSED_TITLE,
}: {
  orderingClosed?: boolean
  closedTitle?: string
  product: MenuProduct
  currencyLabel: string
  /** How many of this dish are already in the cart: shown on the add button in place of the plus. */
  quantityInCart?: number
  onSelect?: (product: MenuProduct) => void
  onAdd?: (product: MenuProduct) => void
  /** One fewer of this dish (the trash / minus on the pill). */
  onDecrease?: (product: MenuProduct) => void
}) {
  const hasPhoto = typeof product.imageUrl === "string" && product.imageUrl.trim() !== ""
  return (
    <li
      className="flex cursor-pointer items-start gap-4 py-5 first:pt-1 last:pb-1 lg:items-stretch lg:gap-0 lg:overflow-hidden lg:rounded-surface lg:border lg:border-line lg:bg-paper lg:py-0 lg:transition-colors lg:first:pt-0 lg:last:pb-0 lg:hover:border-line-strong"
      data-testid="product-row"
      onClick={() => onSelect?.(product)}
    >
      <div className="min-w-0 flex-1 lg:p-4">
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
      <div className={cn("relative shrink-0 lg:min-h-32 lg:w-40 lg:p-0", hasPhoto ? "pb-5 pr-2" : "lg:bg-counter")}>
        {hasPhoto ? <DishImage alt={product.name} className="size-24 rounded-surface object-cover lg:absolute lg:inset-0 lg:size-full lg:rounded-none" src={product.imageUrl} /> : null}
        {/* The add button sits on the photo's corner (or alone when there is no photo). With dishes already in the cart it shows how many. */}
        {/* With the dish in the cart this is one pill: [trash or minus] [how many] [plus]. */}
        <div
          className={cn(
            "inline-flex h-11 items-center rounded-full border border-line-strong bg-paper text-ink shadow-raised",
            hasPhoto && "absolute bottom-0 right-0",
            "lg:absolute lg:bottom-3 lg:right-3",
          )}
        >
          {quantityInCart > 0 ? (
            <button
              aria-label={`Remove one ${product.name}`}
              className="inline-flex size-11 items-center justify-center rounded-full transition-all hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent active:scale-90"
              onClick={(event) => {
                event.stopPropagation()
                onDecrease?.(product)
              }}
              type="button"
            >
              {quantityInCart === 1 ? <Trash2Icon aria-hidden="true" className="size-5" /> : <MinusIcon aria-hidden="true" className="size-5" />}
            </button>
          ) : null}
          <button
            aria-disabled={orderingClosed || undefined}
            aria-label={`Add ${product.name} to cart`}
            className={cn(
              "inline-flex h-11 items-center justify-center rounded-full transition-all hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent active:scale-90 disabled:pointer-events-none disabled:opacity-50",
              quantityInCart > 0 ? "gap-2 pl-1 pr-3" : "size-11",
            )}
            disabled={orderingClosed}
            onClick={(event) => {
              event.stopPropagation()
              onAdd?.(product)
            }}
            title={orderingClosed ? closedTitle : undefined}
            type="button"
          >
            {quantityInCart > 0 ? (
              <span aria-hidden="true" className="animate-pop min-w-4 text-center text-base font-bold tabular-nums" data-testid="in-cart-count" key={quantityInCart}>
                {quantityInCart > 99 ? "99+" : quantityInCart}
              </span>
            ) : null}
            <PlusIcon aria-hidden="true" className="size-5" />
          </button>
        </div>
        {quantityInCart > 0 ? <span className="sr-only">{quantityInCart} in your cart</span> : null}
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
  onCartItemRemove,
  onCartItemQuantityChange,
  onCheckout,
  isDineIn,
  tableNumber,
  orderingClosed = false,
  closedTitle = CLOSED_TITLE,
  suggestions = [],
  onAddSuggestion,
  deliveryFeeAmount = null,
}: {
  /** The fee of the delivery area the customer chose, when there is one. */
  deliveryFeeAmount?: number | null
  orderingClosed?: boolean
  closedTitle?: string
  /** Dishes to offer under the cart ("Complete your meal"). Only passed while the cart is open. */
  suggestions?: MenuProduct[]
  onAddSuggestion?: (product: MenuProduct) => void
} & Pick<
  CustomerMenuPageProps,
  | "restaurant"
  | "cartItems"
  | "currencyLabel"
  | "tax"
  | "fulfillmentMode"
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
  const areaFee = mode === "delivery" && !isDineInActive && typeof deliveryFeeAmount === "number" ? deliveryFeeAmount : null
  const total = subtotal + (areaFee ?? 0) + (tax ?? 0)

  const deliveryEnabled = restaurant.deliveryEnabled ?? true
  const takeawayEnabled = restaurant.takeawayEnabled ?? true
  const isBothChannelsDisabled = !isDineInActive && !deliveryEnabled && !takeawayEnabled

  return (
    <section aria-label="Your cart" className="flex flex-1 flex-col bg-paper">
      <div className="px-4 pb-4">
        <h2 className="text-2xl font-bold tracking-tight text-ink">{restaurant.name}</h2>
        <p className="mt-0.5 text-sm text-ink-muted">Your order</p>
        {isDineInActive ? (
          <div className="mt-3 flex items-center justify-between gap-2 rounded-control bg-accent-soft px-3.5 py-2.5 text-sm font-semibold text-accent">
            <span className="flex items-center gap-2">
              <UtensilsCrossedIcon aria-hidden="true" className="size-4" />
              <span>Dine-In • Table {tableNumber || ""}</span>
            </span>
            <span className="text-sm font-medium text-ink-muted">Serving at table</span>
          </div>
        ) : isBothChannelsDisabled ? null : (
          <p className="mt-3 text-sm font-semibold text-ink" data-testid="cart-order-type">
            {mode === "pickup" ? `Pick-up from ${restaurant.address?.trim() || restaurant.name}` : "Delivery to your address"}
          </p>
        )}
      </div>

      <div className="flex-1 border-t border-line p-4">
        {items.length ? (
          <ul className="divide-y divide-line">
            {items.map((item) => (
              <li className="flex items-start gap-3 py-3 first:pt-0 last:pb-0" key={item.id}>
                {item.imageUrl ? <DishImage alt="" className="size-16 shrink-0 rounded-control object-cover" src={item.imageUrl} /> : null}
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

        {items.length && suggestions.length && !orderingClosed ? (
          <div className="mt-6" data-testid="complete-your-meal">
            <h3 className="text-lg font-bold text-ink">Complete your meal</h3>
            <ul className="mt-3 space-y-3">
              {suggestions.map((product) => {
                const hasPhoto = typeof product.imageUrl === "string" && product.imageUrl.trim() !== ""
                return (
                  <li className="relative flex min-h-24 overflow-hidden rounded-surface border border-line bg-paper" key={product.id}>
                    <div className="min-w-0 flex-1 p-3">
                      <p className="text-base font-medium text-ink">{product.name}</p>
                      <p className="mt-0.5 text-sm tabular-nums text-ink-muted">{formatMoney(product.price, currency)}</p>
                    </div>
                    <div className={cn("relative w-28 shrink-0", hasPhoto ? "" : "bg-counter")}>
                      {hasPhoto ? <DishImage alt="" className="absolute inset-0 size-full object-cover" src={product.imageUrl} /> : null}
                      <button
                        aria-label={`Add ${product.name} to your meal`}
                        className="absolute bottom-2 right-2 inline-flex size-11 items-center justify-center rounded-full bg-paper text-ink shadow-raised transition-colors hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                        onClick={() => onAddSuggestion?.(product)}
                        type="button"
                      >
                        <PlusIcon aria-hidden="true" className="size-5" />
                      </button>
                    </div>
                  </li>
                )
              })}
            </ul>
          </div>
        ) : null}
      </div>

      <div className="sticky bottom-0 space-y-3 border-t border-line bg-paper p-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
        <dl className="space-y-1.5 text-sm">
          <div className="flex justify-between gap-3">
            <dt className="text-ink-muted">Subtotal</dt>
            <dd className="font-semibold tabular-nums text-ink">{formatMoney(subtotal, currency)}</dd>
          </div>
          <div className="flex justify-between gap-3">
            <dt className="text-ink-muted">{isDineInActive ? "Dine-In" : mode === "pickup" ? "Pickup" : "Delivery"}</dt>
            <dd className="font-semibold tabular-nums text-ink">{isDineInActive || mode === "pickup" ? "Included" : areaFee !== null ? (areaFee > 0 ? formatMoney(areaFee, currency) : "Free") : "Calculated at checkout"}</dd>
          </div>
          {tax ? (
            <div className="flex justify-between gap-3">
              <dt className="text-ink-muted">Tax</dt>
              <dd className="font-semibold tabular-nums text-ink">{formatMoney(tax, currency)}</dd>
            </div>
          ) : null}
        </dl>
        <div className="flex items-baseline justify-between gap-3 border-t border-line pt-3">
          <span className="text-base text-ink-muted">{mode === "delivery" && !isDineInActive && areaFee === null ? "Subtotal before delivery" : "Total"}</span>
          <span className="text-xl font-bold tabular-nums text-ink">{formatMoney(total, currency)}</span>
        </div>
        <Button
          aria-disabled={orderingClosed || undefined}
          className="h-12 w-full bg-ink text-base text-paper hover:bg-ink/90"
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

/** At most this many banners slide; each stays for this long. */
/** True on a wide screen (1024 px and up). Where the browser cannot tell (tests, old engines) it counts as wide. */
function useIsDesktop() {
  const query = "(min-width: 1024px)"
  const read = () => (typeof window.matchMedia === "function" ? window.matchMedia(query).matches : true)
  const [wide, setWide] = useState(read)
  useEffect(() => {
    if (typeof window.matchMedia !== "function") return
    const list = window.matchMedia(query)
    const onChange = () => setWide(list.matches)
    onChange()
    list.addEventListener("change", onChange)
    return () => list.removeEventListener("change", onChange)
  }, [])
  return wide
}

const MAX_BANNERS = 5
const BANNER_INTERVAL_MS = 5000

/**
 * The wide banner at the top: the restaurant's own banners, sliding one after another, or one default picture when it has
 * none (or none of them loads). It stops while a finger or the pointer is on it, and does not move at all for people who
 * asked their device for less motion.
 */
function CoverCarousel({ banners, desktop }: { banners: string[]; desktop: boolean }) {
  const [index, setIndex] = useState(0)
  const [paused, setPaused] = useState(false)
  // A photo that fails to load is dropped, so the browser's broken-image icon never shows; with none left the tinted band stays.
  const [failed, setFailed] = useState<string[]>([])
  const own = banners.filter((url) => !failed.includes(url))
  const slides = own.length ? own : [defaultBanner].filter((url) => !failed.includes(url))
  const count = slides.length
  const current = count ? index % count : 0

  useEffect(() => {
    if (count < 2 || paused) return
    const reduced = typeof window.matchMedia === "function" && window.matchMedia("(prefers-reduced-motion: reduce)").matches
    if (reduced) return
    const timer = window.setInterval(() => setIndex((value) => value + 1), BANNER_INTERVAL_MS)

    return () => window.clearInterval(timer)
  }, [count, paused])

  return (
    <div
      className={cn("group relative w-full overflow-hidden bg-accent-soft", desktop ? "h-36 rounded-surface sm:h-52 lg:h-72" : "h-48 sm:h-60")}
      data-testid="menu-cover"
      onBlur={() => setPaused(false)}
      onFocus={() => setPaused(true)}
      onPointerEnter={() => setPaused(true)}
      onPointerLeave={() => setPaused(false)}
    >
      {count ? (
        <div className="flex size-full transition-transform duration-700 ease-out" style={{ transform: `translateX(-${current * 100}%)` }}>
          {slides.map((url) => (
            <div className="size-full shrink-0 basis-full" key={url}>
              <img alt="" className="size-full object-cover" draggable={false} onError={() => setFailed((value) => (value.includes(url) ? value : [...value, url]))} src={url} />
            </div>
          ))}
        </div>
      ) : null}
      {count > 1 ? (
        <>
          <button
            aria-label="Previous photo"
            className="absolute left-3 top-1/2 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full bg-paper/90 text-ink shadow-raised transition-all hover:bg-paper focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent active:scale-90 max-sm:hidden"
            onClick={() => setIndex((value) => (value % count) + count - 1)}
            type="button"
          >
            <ChevronLeftIcon aria-hidden="true" className="size-5" />
          </button>
          <button
            aria-label="Next photo"
            className="absolute right-3 top-1/2 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full bg-paper/90 text-ink shadow-raised transition-all hover:bg-paper focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent active:scale-90 max-sm:hidden"
            onClick={() => setIndex((value) => value + 1)}
            type="button"
          >
            <ChevronRightIcon aria-hidden="true" className="size-5" />
          </button>
          <div aria-hidden="true" className="absolute inset-x-0 bottom-3 flex justify-center gap-1.5">
            {slides.map((url, position) => (
              <span className={cn("h-1.5 rounded-full bg-paper transition-all", position === current ? "w-5" : "w-1.5 opacity-60")} key={url} />
            ))}
          </div>
        </>
      ) : null}
    </div>
  )
}

/**
 * How the customer wants the order: one choice, made once, at the top of the menu. Everything after it (delivery fee, address,
 * times) follows from it. A table guest sees where they sit instead, and a closed channel is shown but cannot be picked.
 */
function OrderTypeSwitch({
  restaurant,
  mode,
  isDineIn,
  tableNumber,
  onChange,
}: {
  restaurant: RestaurantSummary
  mode: FulfillmentMode
  isDineIn: boolean
  tableNumber?: string | null
  onChange?: (mode: FulfillmentMode) => void
}) {
  const deliveryEnabled = restaurant.deliveryEnabled ?? true
  const takeawayEnabled = restaurant.takeawayEnabled ?? true

  if (isDineIn || mode === "dine_in") {
    return (
      <div className="flex items-center gap-2 rounded-surface bg-accent-soft px-4 py-3 text-sm font-semibold text-accent" data-testid="order-type-dine-in">
        <UtensilsCrossedIcon aria-hidden="true" className="size-4" />
        Dine-in{tableNumber ? ` · Table ${tableNumber}` : ""}
      </div>
    )
  }

  if (!deliveryEnabled && !takeawayEnabled) {
    return <Notice tone="warning">Online delivery and pickup ordering is currently unavailable for this restaurant.</Notice>
  }

  return (
    <div className="grid grid-cols-2 gap-1 rounded-surface bg-line/60 p-1" role="group" aria-label="How you want your order">
      {(["pickup", "delivery"] as const).map((modeOption) => {
        const isDisabled = (modeOption === "delivery" && !deliveryEnabled) || (modeOption === "pickup" && !takeawayEnabled)
        const selected = mode === modeOption && !isDisabled
        return (
          <button
            aria-pressed={selected}
            className={cn(
              "min-h-11 rounded-control px-2 text-base font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2",
              selected ? "bg-ink text-paper" : "text-ink-muted hover:bg-paper",
              isDisabled && "pointer-events-none opacity-50",
            )}
            disabled={isDisabled}
            key={modeOption}
            onClick={() => !isDisabled && onChange?.(modeOption)}
            type="button"
          >
            {modeOption === "delivery" ? (deliveryEnabled ? "Delivery" : "Delivery Disabled") : takeawayEnabled ? "Pick-up" : "Pick-up Disabled"}
          </button>
        )
      })}
    </div>
  )
}

export function CustomerMenuPage({
  restaurant,
  banners,
  announcement,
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
  ordersInProgress,
  onViewOrders,
  deliveryZones,
  deliveryArea = "",
  onDeliveryAreaChange,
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
  const [searchOpen, setSearchOpen] = useState(false)
  const [overlayQuery, setOverlayQuery] = useState("")
  // Set once the customer has confirmed how they want the order (Done in Order details); until then the first add asks.
  const [orderTypeChosen, setOrderTypeChosen] = useState(false)
  const [pendingAction, setPendingAction] = useState<(() => void) | null>(null)
  const isDesktop = useIsDesktop()
  // On a phone the cart is a view of this page (never a jump to the checkout form): the person can change quantities first.
  const [cartOpen, setCartOpen] = useState(activeMobileTab === "cart")
  // The "Order details" window (opened from the pill at the top): how the order is received, and where from.
  const [detailsOpen, setDetailsOpen] = useState(false)
  // Closing the cart or the order details window (Escape or a button) puts focus back on the button that opened it.
  useFocusReturn(cartOpen)
  useFocusReturn(detailsOpen)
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
  // After a click on a category the page scrolls there by itself; until it arrives the scroll-spy must not flip through the categories on the way.
  const clickScrollRef = useRef<{ id: string } | null>(null)
  const categoriesRef = useRef<HTMLDivElement>(null)
  const dealsRef = useRef<HTMLDivElement>(null)
  // The deal arrows only make sense when the deals do not all fit in the row.
  const [dealsOverflow, setDealsOverflow] = useState(false)
  // The arrows stop at the ends of the row: "previous" at the start, "next" at the end.
  const [dealsAtStart, setDealsAtStart] = useState(true)
  const [dealsAtEnd, setDealsAtEnd] = useState(false)
  const [canScrollCategoriesLeft, setCanScrollCategoriesLeft] = useState(false)
  const [canScrollCategoriesRight, setCanScrollCategoriesRight] = useState(false)

  const filteredProducts = useMemo(() => {
    const query = searchQuery.trim().toLocaleLowerCase()
    if (!query) return products

    return products.filter((product) =>
      [product.name, product.description, ...(product.variations ?? [])].join(" ").toLocaleLowerCase().includes(query),
    )
  }, [products, searchQuery])

  const overlayProducts = useMemo(() => {
    const query = overlayQuery.trim().toLocaleLowerCase()
    if (!query) return products
    return products.filter((product) => [product.name, product.description, ...(product.variations ?? [])].join(" ").toLocaleLowerCase().includes(query))
  }, [products, overlayQuery])

  const visibleCategories = menuCategories
    .map((category) => ({
      category,
      products: filteredProducts.filter((product) => product.categoryId === category.id),
    }))
    .filter(({ products: categoryProducts }) => categoryProducts.length > 0)

  // While a search is active the deals row is hidden and the category bar lists only the categories that still have a match.
  const searching = searchQuery.trim() !== ""
  const barCategories = searching ? visibleCategories.map(({ category }) => category) : menuCategories
  const barCategoryKey = barCategories.map((category) => category.id).join(",")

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
  }, [barCategoryKey])

  // The category bar follows the page: the category being read is the active one, on every screen size (side list on a wide screen, bar
  // across the top on a phone).
  useEffect(() => {
    const categoryIds = barCategoryKey === "" ? [] : barCategoryKey.split(",")
    if (categoryIds.length === 0) return

    let frame = 0

    const update = () => {
      frame = 0
      const sections = categoryIds
        .map((id) => ({ id, element: document.getElementById(`menu-category-${id}`) }))
        .filter((entry): entry is { id: string; element: HTMLElement } => entry.element !== null)
      if (sections.length === 0) return

      const offset = Number.parseFloat(window.getComputedStyle(sections[0].element).scrollMarginTop) || 160
      const tops = sections.map(({ id, element }) => ({ id, top: element.getBoundingClientRect().top }))
      const atBottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4

      const lock = clickScrollRef.current
      if (lock) {
        const target = tops.find((section) => section.id === lock.id)
        const arrived = !target || Math.abs(target.top - offset) <= SCROLL_SPY_TOLERANCE || atBottom
        if (arrived) clickScrollRef.current = null
        else return
      }

      const next = pickActiveCategory(tops, offset, atBottom)
      if (next) setActiveCategoryId((current) => (current === next ? current : next))
    }

    const schedule = () => {
      if (frame === 0) frame = window.requestAnimationFrame(update)
    }
    // The customer took the scroll back (wheel, finger, keys): stop waiting for the click's scroll.
    const takeOver = () => {
      clickScrollRef.current = null
    }

    schedule()
    window.addEventListener("scroll", schedule, { passive: true })
    window.addEventListener("resize", schedule)
    window.addEventListener("wheel", takeOver, { passive: true })
    window.addEventListener("touchstart", takeOver, { passive: true })
    window.addEventListener("keydown", takeOver)

    return () => {
      if (frame !== 0) window.cancelAnimationFrame(frame)
      window.removeEventListener("scroll", schedule)
      window.removeEventListener("resize", schedule)
      window.removeEventListener("wheel", takeOver)
      window.removeEventListener("touchstart", takeOver)
      window.removeEventListener("keydown", takeOver)
    }
  }, [barCategoryKey])

  // On a phone the bar scrolls sideways: keep the active category's button in view.
  useEffect(() => {
    const bar = categoriesRef.current
    const button = bar?.querySelector<HTMLElement>('[aria-pressed="true"]')
    if (!bar || !button) return

    const left = barScrollLeftFor(button, bar)
    if (left !== null) bar.scrollTo?.({ left, behavior: "smooth" })
  }, [activeCategoryId, barCategoryKey])

  const dealCount = deals.length
  useEffect(() => {
    const dealsContainer = dealsRef.current

    if (!dealsContainer) return

    const updateDealArrows = () => {
      const maximumScrollLeft = dealsContainer.scrollWidth - dealsContainer.clientWidth

      setDealsOverflow(maximumScrollLeft > 2)
      setDealsAtStart(dealsContainer.scrollLeft <= 2)
      setDealsAtEnd(dealsContainer.scrollLeft >= maximumScrollLeft - 2)
    }

    const animationFrame = window.requestAnimationFrame(updateDealArrows)
    dealsContainer.addEventListener("scroll", updateDealArrows, { passive: true })
    window.addEventListener("resize", updateDealArrows)

    const resizeObserver = typeof ResizeObserver !== "undefined" ? new ResizeObserver(updateDealArrows) : null

    resizeObserver?.observe(dealsContainer)

    return () => {
      window.cancelAnimationFrame(animationFrame)
      dealsContainer.removeEventListener("scroll", updateDealArrows)
      window.removeEventListener("resize", updateDealArrows)
      resizeObserver?.disconnect()
    }
  }, [dealCount, searching])

  const cartItemCount = cartItems.reduce((total, item) => total + item.quantity, 0)
  const cartSubtotal = cartItems.reduce((total, item) => total + item.price * item.quantity, 0)
  // How many of each dish are in the cart, so the dish row can show a count instead of a plus.
  const quantityByProduct = useMemo(() => {
    const counts = new Map<string, number>()
    for (const item of cartItems) counts.set(item.productId, (counts.get(item.productId) ?? 0) + item.quantity)

    return counts
  }, [cartItems])

  // On a phone the open cart covers the screen as a sheet: the page behind it must not scroll, and Escape closes it.
  useEffect(() => {
    if (!cartOpen) return

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") setCartOpen(false)
    }
    const previousOverflow = document.body.style.overflow
    document.body.style.overflow = "hidden"
    window.addEventListener("keydown", onKeyDown)

    return () => {
      document.body.style.overflow = previousOverflow
      window.removeEventListener("keydown", onKeyDown)
    }
  }, [cartOpen])

  useEffect(() => {
    if (!detailsOpen) return

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") setDetailsOpen(false)
    }
    const previousOverflow = document.body.style.overflow
    document.body.style.overflow = "hidden"
    window.addEventListener("keydown", onKeyDown)

    return () => {
      document.body.style.overflow = previousOverflow
      window.removeEventListener("keydown", onKeyDown)
    }
  }, [detailsOpen])

  // "Complete your meal": what the cart is missing (bread with a karahi, fries or a drink with a burger ...), from the restaurant's own menu
  // (shown only while the cart is open).
  const suggestions = useMemo(
    () => (cartOpen ? suggestForCart(products, categories, new Set(quantityByProduct.keys()), 3) : []),
    [cartOpen, products, categories, quantityByProduct],
  )

  // The minus / trash on a dish's pill. A dish that is in the cart as several lines (two sizes, say) is edited in the cart.
  function decreaseProduct(product: MenuProduct) {
    const lines = cartItems.filter((item) => item.productId === product.id)
    if (lines.length !== 1) {
      setCartOpen(true)
      return
    }
    const [line] = lines
    if (line.quantity > 1) onCartItemQuantityChange?.(line, line.quantity - 1)
    else onCartItemRemove?.(line)
  }

  function selectCategory(categoryId: string) {
    setActiveCategoryId(categoryId)
    clickScrollRef.current = { id: categoryId }
    // If the page never arrives (the customer scrolls away, the page is too short), stop waiting after a while.
    window.setTimeout(() => {
      if (clickScrollRef.current?.id === categoryId) clickScrollRef.current = null
    }, SCROLL_SPY_CLICK_LOCK_MS)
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

  const coverUrl = restaurant.heroImageUrl && restaurant.heroImageUrl !== restaurant.imageUrl ? restaurant.heroImageUrl : null
  // The banners are what the owner chose in the dashboard (the server already puts the old cover in when there are none).
  // A server that sends no list at all still shows the restaurant's cover; with neither, the carousel shows its default picture.
  const coverSlides = useMemo(
    () => [...new Set((banners ?? (coverUrl ? [coverUrl] : [])).map((url) => url.trim()).filter(Boolean))].slice(0, MAX_BANNERS),
    [banners, coverUrl],
  )
  const deliveryOn = restaurant.deliveryEnabled ?? true
  const pickupOn = restaurant.takeawayEnabled ?? true
  const dineInActive = Boolean(isDineIn) || fulfillmentMode === "dine_in"
  const zones = deliveryZones ?? []
  const selectedZone = zones.find((zone) => zone.name === deliveryArea) ?? null
  const orderTypeText = dineInActive
    ? tableNumber ? `Table ${tableNumber}` : "Dine-in"
    : fulfillmentMode === "pickup"
      ? `Pick-up from ${restaurant.address?.trim() || restaurant.name}`
      : selectedZone
        ? `Delivery to ${selectedZone.name}`
        : zones.length
          ? "Choose delivery area"
          : `Delivery from ${restaurant.address?.trim() || restaurant.name}`

  // Choosing Delivery when the restaurant has delivery areas: ask for the area right away (in the Order details window).
  function changeMode(mode: FulfillmentMode) {
    onFulfillmentModeChange?.(mode)
    if (mode === "delivery" && zones.length > 0 && !selectedZone) setDetailsOpen(true)
  }
  // A new order starts by choosing pick-up or delivery (and the area), so a dish is never put together for a place the restaurant does not serve.
  const needsOrderType = !dineInActive && !orderTypeChosen && cartItemCount === 0
  function whenOrderTypeKnown(action: () => void) {
    if (needsOrderType) {
      setPendingAction(() => action)
      setDetailsOpen(true)
      return
    }
    action()
  }
  function closeDetails(confirmed: boolean) {
    setDetailsOpen(false)
    const action = pendingAction
    setPendingAction(null)
    if (!confirmed) return
    setOrderTypeChosen(true)
    action?.()
  }
  const addProduct = (product: MenuProduct) => whenOrderTypeKnown(() => onAddProduct?.(product))
  const selectProduct = (product: MenuProduct) => whenOrderTypeKnown(() => onProductSelect?.(product))
  const selectDeal = (deal: MenuDeal) => whenOrderTypeKnown(() => onDealSelect?.(deal))
  const needsArea = fulfillmentMode === "delivery" && !dineInActive && zones.length > 0 && !selectedZone

  const serviceLine = [
    deliveryOn ? (typeof restaurant.deliveryFee === "number" ? `Delivery ${formatMoney(restaurant.deliveryFee, currencyLabel)}` : "Delivery") : null,
    pickupOn ? "Pick-up" : null,
  ]
    .filter(Boolean)
    .join(" · ")

  const ordersCard = (
    <>
            {ordersInProgress && ordersInProgress.count > 0 && onViewOrders ? (
              <button
                aria-label="View my table's orders"
                className="mt-3 flex min-h-16 w-full items-center gap-3 rounded-surface border border-line bg-paper px-4 py-3 text-left transition-colors hover:bg-line/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                data-testid="orders-in-progress"
                onClick={onViewOrders}
                type="button"
              >
                <span className="grid size-10 shrink-0 place-items-center rounded-full bg-counter text-ink">
                  <ReceiptTextIcon aria-hidden="true" className="size-5" />
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block text-base font-semibold text-ink">
                    {ordersInProgress.count === 1 ? "1 order in progress" : `${ordersInProgress.count} orders in progress`}
                  </span>
                  <span className="block truncate text-sm text-ink-muted">{ordersInProgress.summary}</span>
                </span>
                <span className="flex shrink-0 items-center gap-1 text-sm font-semibold text-ink">
                  View all
                  <ChevronRightIcon aria-hidden="true" className="size-4" />
                </span>
              </button>
            ) : onTrackLastOrder ? (
              <button
                aria-label="Track my last order"
                className="mt-3 flex min-h-16 w-full items-center gap-3 rounded-surface border border-line bg-paper px-4 py-3 text-left transition-colors hover:bg-line/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                onClick={onTrackLastOrder}
                type="button"
              >
                <span className="grid size-10 shrink-0 place-items-center rounded-full bg-counter text-ink">
                  <ReceiptTextIcon aria-hidden="true" className="size-5" />
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block text-base font-semibold text-ink">Your last order</span>
                  <span className="block text-sm text-ink-muted">See where it is</span>
                </span>
                <span className="flex shrink-0 items-center gap-1 text-sm font-semibold text-ink">
                  Track
                  <ChevronRightIcon aria-hidden="true" className="size-4" />
                </span>
              </button>
            ) : null}
    </>
  )

  return (
    <div className={cn("animate-page-in min-h-svh bg-counter pb-24 text-ink lg:pb-0", className)}>
      {announcement?.text ? <AnnouncementBar text={announcement.text} /> : null}
      <main className={cn("relative mx-auto w-full max-w-[1200px] px-4 pb-6", isDesktop ? "pt-4 lg:pt-6" : "pt-0")}>
        {orderingClosed ? (
          <div className={cn("mb-4", !isDesktop && "mt-4")} data-testid={pausedMessage ? "online-ordering-paused" : undefined}>
            <Notice tone="warning">{pausedMessage ?? CLOSED_BANNER}</Notice>
          </div>
        ) : null}

        {isDesktop ? (
          <>
        <div className="mb-4 flex items-center justify-between gap-3" data-testid="menu-topbar">
          <div className="flex min-w-0 items-center gap-3">
            <RestaurantLogo className="size-11 shrink-0 rounded-full object-cover" name={restaurant.name} src={restaurant.imageUrl} />
          </div>
          <button
            aria-label={cartItemCount > 0 ? `Open cart, ${cartItemCount} items` : "Open cart"}
            className="relative inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-paper text-ink shadow-raised transition-colors hover:bg-line focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
            data-testid="top-cart-button"
            onClick={() => openTab("cart")}
            type="button"
          >
            <ShoppingBasketIcon aria-hidden="true" className="size-5" />
            {cartItemCount > 0 ? (
              <span aria-hidden="true" className="absolute -right-1 -top-1 inline-flex min-w-5 items-center justify-center rounded-full bg-ink px-1 text-xs font-bold tabular-nums text-paper">
                {cartItemCount > 99 ? "99+" : cartItemCount}
              </span>
            ) : null}
          </button>
        </div>

        <header className="mb-6" data-testid="menu-header">
          {/* A wide rounded cover photo when the restaurant has one; otherwise a plain tinted band, so the page still has a top. */}
          <CoverCarousel banners={coverSlides} desktop={isDesktop} />
          <div className="mt-4 grid grid-cols-[200px_minmax(0,1fr)] gap-x-8">
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                  <h1 className="text-3xl font-bold tracking-tight text-ink">{restaurant.name}</h1>
                  {restaurant.isOpen === null || restaurant.isOpen === undefined ? null : (
                    <Badge tone={restaurant.isOpen ? "success" : "danger"}>{restaurant.isOpen ? "Open now" : "Closed"}</Badge>
                  )}
                </div>
                {restaurant.address?.trim() ? (
                  <p className="mt-1.5 flex items-start gap-1.5 text-sm text-ink-muted">
                    <MapPinIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
                    <span className="min-w-0">{restaurant.address}</span>
                  </p>
                ) : null}
                <div className="mt-0.5 flex flex-wrap items-center gap-x-4 gap-y-0 text-sm text-ink-muted">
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
              </div>
            <div className="min-w-0">
            <div className="relative ml-auto w-full max-w-xl">
              <SearchIcon aria-hidden="true" className="pointer-events-none absolute left-4 top-1/2 size-5 -translate-y-1/2 text-ink-subtle" />
              <Input
                aria-label="Search menu"
                className="h-14 rounded-full !border-transparent !bg-line/60 pl-12 pr-12 text-base [&::-webkit-search-cancel-button]:appearance-none"
                onChange={(event) => setSearchQuery(event.target.value)}
                placeholder={`Search in ${restaurant.name}`}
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

              <div className="mt-4 flex flex-wrap items-center gap-3">
                <div className="w-80 max-w-full">
                  <OrderTypeSwitch isDineIn={Boolean(isDineIn)} mode={fulfillmentMode} onChange={changeMode} restaurant={restaurant} tableNumber={tableNumber} />
                </div>
                <button
                  aria-haspopup="dialog"
                  aria-label={`${orderTypeText}, order details`}
                  className="inline-flex min-h-14 min-w-0 max-w-full items-center gap-3 rounded-surface border border-line-strong bg-paper px-4 text-lg font-medium text-ink transition-colors hover:bg-line/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                  data-testid="order-details-pill"
                  onClick={() => setDetailsOpen(true)}
                  type="button"
                >
                  {fulfillmentMode === "pickup" && !dineInActive ? <StoreIcon aria-hidden="true" className="size-6 shrink-0" /> : <MapPinIcon aria-hidden="true" className="size-6 shrink-0" />}
                  <span className="truncate">{orderTypeText}</span>
                  <ChevronDownIcon aria-hidden="true" className="size-5 shrink-0" />
                </button>
              </div>

              {ordersCard}
            </div>
          </div>
        </header>
          </>
        ) : (
          <>
        <div className="pointer-events-none absolute inset-x-4 top-3 z-20 flex items-center justify-end gap-2 lg:pointer-events-auto lg:static lg:mb-4" data-testid="menu-topbar">
          <button
            aria-label="Search the menu"
            className="pointer-events-auto inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-ink/55 text-paper backdrop-blur transition-colors hover:bg-ink/70 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent lg:hidden"
            onClick={() => setSearchOpen(true)}
            type="button"
          >
            <SearchIcon aria-hidden="true" className="size-5" />
          </button>
          <button
            aria-label={cartItemCount > 0 ? `Open cart, ${cartItemCount} items` : "Open cart"}
            className="pointer-events-auto relative inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-ink/55 text-paper backdrop-blur transition-colors hover:bg-ink/70 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent lg:bg-paper lg:text-ink lg:shadow-raised lg:backdrop-blur-none lg:hover:bg-line"
            data-testid="top-cart-button"
            onClick={() => openTab("cart")}
            type="button"
          >
            <ShoppingBasketIcon aria-hidden="true" className="size-5" />
            {cartItemCount > 0 ? (
              <span aria-hidden="true" className="absolute -right-1 -top-1 inline-flex min-w-5 items-center justify-center rounded-full bg-paper px-1 text-xs font-bold tabular-nums text-ink shadow-raised lg:bg-ink lg:text-paper">
                {cartItemCount > 99 ? "99+" : cartItemCount}
              </span>
            ) : null}
          </button>
        </div>

        <header className="mb-6" data-testid="menu-header">
          {/* Edge to edge on a phone, a wide rounded photo on a big screen. */}
          <div className="-mx-4 lg:mx-0">
            <CoverCarousel banners={coverSlides} desktop={isDesktop} />
          </div>
          <div className="relative z-10 -mt-10">
            <RestaurantLogo className="size-20 rounded-2xl border-4 border-counter object-cover shadow-raised" name={restaurant.name} src={restaurant.imageUrl} />
            <div className="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1">
              <h1 className="text-3xl font-bold tracking-tight text-ink lg:text-4xl">{restaurant.name}</h1>
              {restaurant.isOpen === null || restaurant.isOpen === undefined ? null : (
                <Badge tone={restaurant.isOpen ? "success" : "danger"}>{restaurant.isOpen ? "Open now" : "Closed"}</Badge>
              )}
            </div>
            {restaurant.address?.trim() ? (
              <p className="mt-1.5 flex items-start gap-1.5 text-sm text-ink-muted">
                <MapPinIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
                <span className="min-w-0">{restaurant.address}</span>
              </p>
            ) : null}
            <div className="mt-0.5 flex flex-wrap items-center gap-x-4 gap-y-0 text-sm text-ink-muted">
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

            <div className="mt-3 space-y-3">
              <OrderTypeSwitch isDineIn={Boolean(isDineIn)} mode={fulfillmentMode} onChange={changeMode} restaurant={restaurant} tableNumber={tableNumber} />
              <button
                aria-haspopup="dialog"
                aria-label={`${orderTypeText}, order details`}
                className="flex min-h-12 w-full items-center gap-2 rounded-surface border border-line-strong bg-paper px-4 text-left text-base text-ink transition-colors hover:bg-line/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                data-testid="order-details-pill"
                onClick={() => setDetailsOpen(true)}
                type="button"
              >
                <MapPinIcon aria-hidden="true" className="size-4 shrink-0 text-ink-muted" />
                <span className="min-w-0 flex-1 truncate">{orderTypeText}</span>
                <ChevronDownIcon aria-hidden="true" className="size-5 shrink-0 text-ink-muted" />
              </button>
            </div>

            {ordersCard}
          </div>
        </header>
          </>
        )}

        <div className="grid grid-cols-1 lg:grid-cols-[200px_minmax(0,1fr)] lg:items-start lg:gap-x-8">
        <div className="contents" data-testid="menu-search-view">
          <div className="sticky top-0 z-30 -mx-4 mb-2 border-b border-line bg-counter px-4 pt-2 lg:contents">
            <div className="relative mt-1 lg:sticky lg:top-6 lg:col-start-1 lg:row-span-2 lg:row-start-1 lg:mt-0 lg:self-start">
              <p className="mb-1 hidden px-3 text-base font-semibold text-ink lg:block">Menu</p>
              <div
                className="flex min-w-0 items-center gap-1 overflow-x-auto scroll-smooth [scrollbar-width:none] lg:flex-col lg:items-stretch lg:gap-0 lg:overflow-visible [&::-webkit-scrollbar]:hidden"
                ref={categoriesRef}
              >
                {barCategories.map((category) => {
                  const isActive = activeCategoryId === category.id

                  return (
                    <button
                      aria-pressed={isActive}
                      className={cn(
                        "relative min-h-11 shrink-0 px-3 text-base font-semibold transition-colors lg:pl-6 lg:pr-4 lg:text-left lg:font-medium",
                        isActive
                          ? "text-ink after:absolute after:inset-x-3 after:bottom-0 after:h-0.5 after:rounded-full after:bg-ink lg:bg-line/60 lg:after:inset-x-auto lg:after:left-0 lg:after:top-0 lg:after:h-full lg:after:w-1 lg:after:rounded-none"
                          : "text-ink-muted hover:text-ink lg:hover:bg-line/30",
                      )}
                      key={category.id}
                      onClick={() => selectCategory(category.id)}
                      type="button"
                    >
                      {category.name}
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

          <div className="min-w-0 lg:col-start-2 lg:row-start-2" data-testid="menu-view">
            {deals.length && !searching ? (
              <section className="mb-8" id="exclusive-deals">
                <div className="mb-3 flex items-center justify-between gap-2">
                  <h2 className="text-xl font-semibold text-ink">Exclusive Deals</h2>
                  {dealsOverflow ? (
                    <div className="flex gap-2">
                      <Button
                        aria-label="Previous deals"
                        aria-disabled={dealsAtStart}
                        disabled={dealsAtStart}
                        onClick={() => dealsRef.current?.scrollBy({ left: -320, behavior: "smooth" })}
                        size="icon"
                        type="button"
                        variant="secondary"
                      >
                        <ChevronLeftIcon className="size-5" />
                      </Button>
                      <Button
                        aria-label="Next deals"
                        aria-disabled={dealsAtEnd}
                        disabled={dealsAtEnd}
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
                      onClick={() => selectDeal(deal)}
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
                    <h2 className="mb-1 text-2xl font-bold tracking-tight text-ink">{category.name}</h2>
                    <ul className="divide-y divide-line lg:grid lg:grid-cols-2 lg:gap-4 lg:divide-y-0">
                      {categoryProducts.map((product) => (
                        <ProductRow
                          closedTitle={closedTitle}
                          currencyLabel={currencyLabel}
                          key={product.id}
                          onAdd={addProduct}
                          onDecrease={decreaseProduct}
                          onSelect={selectProduct}
                          orderingClosed={orderingClosed}
                          product={product}
                          quantityInCart={quantityByProduct.get(product.id) ?? 0}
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
        </div>
      </main>

      <aside
        aria-label={cartOpen ? "Cart" : undefined}
        aria-modal={cartOpen ? true : undefined}
        className={cn(cartOpen ? "animate-overlay-in fixed inset-0 z-50 block overflow-y-auto bg-paper lg:bg-ink/40" : "hidden")}
        data-testid="cart-view"
        onClick={(event) => {
          if (event.target === event.currentTarget) setCartOpen(false)
        }}
        role={cartOpen ? "dialog" : undefined}
      >
            <div className="animate-sheet-in flex min-h-full flex-col bg-paper lg:ml-auto lg:w-[440px] lg:max-w-full lg:animate-drawer-in">
              <div className="sticky top-0 z-10 flex items-center bg-paper px-2 py-1">
                <button
                  aria-label="Back to the menu"
                  className="inline-flex size-11 items-center justify-center rounded-full bg-counter text-ink transition-colors hover:bg-line focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                  onClick={() => openTab("menu")}
                  type="button"
                >
                  <XIcon aria-hidden="true" className="size-5" />
                </button>
              </div>
              <CartSummary
                cartItems={cartItems}
                closedTitle={closedTitle}
                currencyLabel={currencyLabel}
                fulfillmentMode={fulfillmentMode}
                isDineIn={isDineIn}
                onCartItemQuantityChange={onCartItemQuantityChange}
                onCartItemRemove={onCartItemRemove}
                onCheckout={onCheckout}
                deliveryFeeAmount={selectedZone ? selectedZone.fee : null}
                onAddSuggestion={onAddProduct}
                orderingClosed={orderingClosed}
                restaurant={restaurant}
                suggestions={suggestions}
                tableNumber={tableNumber}
                tax={tax}
              />
            </div>
      </aside>

      {detailsOpen ? (
        <div
          aria-label="Order details"
          aria-modal="true"
          className="animate-overlay-in fixed inset-0 z-50 flex items-end justify-center bg-ink/40 sm:items-center sm:p-6"
          data-testid="order-details-dialog"
          onClick={(event) => {
            if (event.target === event.currentTarget) closeDetails(false)
          }}
          role="dialog"
        >
          <div className="animate-sheet-in flex max-h-full w-full max-w-xl flex-col overflow-y-auto rounded-t-surface bg-paper sm:rounded-surface">
            <div className="flex items-center gap-4 p-4">
              <button
                aria-label="Close order details"
                className="inline-flex size-11 items-center justify-center rounded-full bg-counter text-ink transition-colors hover:bg-line focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                onClick={() => closeDetails(false)}
                type="button"
              >
                <XIcon aria-hidden="true" className="size-5" />
              </button>
              <h2 className="text-2xl font-bold tracking-tight text-ink">Order details</h2>
            </div>
            <div className="px-4">
              <OrderTypeSwitch isDineIn={Boolean(isDineIn)} mode={fulfillmentMode} onChange={changeMode} restaurant={restaurant} tableNumber={tableNumber} />
            </div>
            {fulfillmentMode === "delivery" && !dineInActive && zones.length > 0 ? (
              <div className="px-4 pt-5" data-testid="delivery-area-picker">
                <h3 className="text-lg font-bold text-ink" id="delivery-area-heading">
                  Delivery area
                </h3>
                <p className="mt-0.5 text-sm text-ink-muted">Choose where we deliver to. The delivery fee shows right away.</p>
                <div aria-labelledby="delivery-area-heading" className="mt-3 grid gap-2" role="radiogroup">
                  {zones.map((zone) => {
                    const selected = zone.name === deliveryArea
                    return (
                      <button
                        aria-checked={selected}
                        className={cn(
                          "flex min-h-14 w-full items-center justify-between gap-3 rounded-surface border bg-paper px-4 py-3 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent",
                          selected ? "border-ink ring-1 ring-ink" : "border-line hover:bg-counter",
                        )}
                        key={zone.name}
                        onClick={() => onDeliveryAreaChange?.(zone.name)}
                        role="radio"
                        type="button"
                      >
                        <span className="min-w-0">
                          <span className="block text-base font-semibold text-ink">{zone.name}</span>
                          {zone.minOrder ? <span className="block text-sm text-ink-muted">Minimum order {formatMoney(zone.minOrder, currencyLabel)}</span> : null}
                        </span>
                        <span className="shrink-0 text-base font-bold tabular-nums text-ink">{zone.fee > 0 ? formatMoney(zone.fee, currencyLabel) : "Free"}</span>
                      </button>
                    )
                  })}
                </div>
              </div>
            ) : null}
            <div className="space-y-1 px-4 py-5">
              <p className="text-lg font-bold text-ink">{restaurant.name}</p>
              {restaurant.isOpen === null || restaurant.isOpen === undefined ? null : (
                <p className={cn("flex items-center gap-1.5 text-base font-medium", restaurant.isOpen ? "text-success" : "text-danger")}>
                  <ClockIcon aria-hidden="true" className="size-4" />
                  {restaurant.isOpen ? "Open now" : "Closed right now"}
                </p>
              )}
              <p className="text-base text-ink-muted">{restaurant.address}</p>
            </div>
            <div className="border-t border-line p-4">
              <Button className="h-12 w-full bg-ink text-base text-paper hover:bg-ink/90" disabled={needsArea} onClick={() => closeDetails(true)} type="button">
                Done
              </Button>
            </div>
          </div>
        </div>
      ) : null}

      {searchOpen && !isDesktop ? (
        <div aria-label="Search the menu" aria-modal="true" className="animate-overlay-in fixed inset-0 z-50 overflow-y-auto bg-counter" data-testid="search-screen" role="dialog">
          <div className="sticky top-0 z-10 flex items-center gap-2 bg-counter px-3 py-2">
            <button
              aria-label="Close search"
              className="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-paper text-ink shadow-raised focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
              onClick={() => {
                setSearchOpen(false)
                setOverlayQuery("")
              }}
              type="button"
            >
              <ChevronLeftIcon aria-hidden="true" className="size-5" />
            </button>
            <div className="relative min-w-0 flex-1">
              <SearchIcon aria-hidden="true" className="pointer-events-none absolute left-3.5 top-1/2 size-5 -translate-y-1/2 text-ink-subtle" />
              <Input
                aria-label="Search dishes"
                autoFocus
                className="rounded-full bg-paper pl-11 [&::-webkit-search-cancel-button]:appearance-none"
                onChange={(event) => setOverlayQuery(event.target.value)}
                placeholder={`Search in ${restaurant.name}`}
                type="search"
                value={overlayQuery}
              />
            </div>
          </div>
          <div className="px-4 pb-24 pt-2">
            {overlayProducts.length ? (
              <>
                <h2 className="mb-1 text-xl font-bold text-ink">{overlayQuery.trim() ? "Results" : "Dishes to try"}</h2>
                <ul className="divide-y divide-line">
                  {overlayProducts.map((product) => (
                    <ProductRow
                      closedTitle={closedTitle}
                      currencyLabel={currencyLabel}
                      key={product.id}
                      onAdd={addProduct}
                      onDecrease={decreaseProduct}
                      onSelect={(item) => {
                        setSearchOpen(false)
                        setOverlayQuery("")
                        selectProduct(item)
                      }}
                      orderingClosed={orderingClosed}
                      product={product}
                      quantityInCart={quantityByProduct.get(product.id) ?? 0}
                    />
                  ))}
                </ul>
              </>
            ) : (
              <EmptyState description={`Nothing on the menu matches "${overlayQuery.trim()}". Try another word.`} title="No items found" />
            )}
          </div>
        </div>
      ) : null}

      {cartItemCount > 0 && !cartOpen ? (
        <div className="animate-bar-in fixed inset-x-0 bottom-0 z-40 px-4 pb-[max(0.75rem,env(safe-area-inset-bottom))] pt-2 lg:hidden" data-testid="view-cart-bar">
          <button
            className="flex min-h-14 w-full items-center justify-between gap-3 rounded-surface bg-ink px-5 text-paper shadow-raised transition-all hover:opacity-90 active:scale-[0.98] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2"
            onClick={() => openTab("cart")}
            type="button"
          >
            <span className="flex items-center gap-2 text-base font-semibold">
              <ShoppingBasketIcon aria-hidden="true" className="size-5" />
              View cart ({cartItemCount > 99 ? "99+" : cartItemCount})
            </span>
            <span className="text-base font-bold tabular-nums">{formatMoney(cartSubtotal, currencyLabel)}</span>
          </button>
        </div>
      ) : null}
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
