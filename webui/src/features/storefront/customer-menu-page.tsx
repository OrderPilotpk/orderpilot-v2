import { useEffect, useMemo, useRef, useState } from "react"
import {
  ChevronLeftIcon,
  ChevronRightIcon,
  CircleUserRoundIcon,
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
  XIcon,
} from "lucide-react"

import { Button } from "@/components/ui/button"
import { Card, CardContent } from "@/components/ui/card"
import { Input } from "@/components/ui/input"
import { cn } from "@/lib/utils"

type FulfillmentMode = "delivery" | "pickup"
type MobileMenuTab = "menu" | "deals" | "cart" | "account"

type RestaurantSummary = {
  name: string
  imageUrl: string
  address: string
  phone: string
  rating: number
  isOpen: boolean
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
  imageUrl: string
  variations?: string[]
  badge?: string
}

type MenuDeal = {
  id: string
  title: string
  description: string
  imageUrl: string
  price?: number
  originalPrice?: number
  badge?: string
  products?: Array<{
    id: string
    name: string
    quantity?: number
    description?: string
    imageUrl?: string
  }>
  terms?: string[]
  frequentlyBoughtTogether?: Array<{
    id: string
    name: string
    price: number
    imageUrl?: string
  }>
}

type CustomerCartItem = {
  id: string
  productId: string
  name: string
  details?: string
  imageUrl: string
  price: number
  quantity: number
}

type CustomerMenuPageProps = {
  restaurant?: RestaurantSummary
  categories?: MenuCategory[]
  products?: MenuProduct[]
  deals?: MenuDeal[]
  cartItems?: CustomerCartItem[]
  currencyLabel?: string
  deliveryFee?: number
  tax?: number
  fulfillmentMode?: FulfillmentMode
  activeMobileTab?: MobileMenuTab
  onFulfillmentModeChange?: (mode: FulfillmentMode) => void
  onProductSelect?: (product: MenuProduct) => void
  onAddProduct?: (product: MenuProduct) => void
  onDealSelect?: (deal: MenuDeal) => void
  onCartItemRemove?: (item: CustomerCartItem) => void
  onCartItemQuantityChange?: (item: CustomerCartItem, quantity: number) => void
  onCheckout?: () => void
  onMobileTabChange?: (tab: MobileMenuTab) => void
  className?: string
}

const IMAGE_1 =
  "https://lh3.googleusercontent.com/aida-public/AB6AXuC0exodvfWABH8f_Cogle-WMjYgfP4gBIfx3x0cV0IgvGW3yhdSqY5mDlmhQDnvYTVluCZdYUj10fc4YiRq_JK_P0-z_6sFTxXuKhF9MgEiK_9SyXume6Ubm8d6WXHhGsHVAYqrJf1cyl48vRv8agC78KHQl1xhrkEqgk5XJ-uKGnEaZcyAAYYCasQdJcLwzCxI1g5AJfqxD0yEXkoI_kJyqlo0aj4fg7D4Vmild5fgxKq4914xE90Zg9GULEG8uLEph-c7nJXgQATP"
const IMAGE_2 =
  "https://lh3.googleusercontent.com/aida-public/AB6AXuDCMvg8oNsgAvlEZGe85VsCARpu5gVTz4flK-qT7z6n8j6R74mX1-b__tM7yci6hUdJStoMhLF8bNeuU9CHgl7ZlZJw96-1pY-hFB7-y_zj38zjAqkStK8E6XRlryxW4sLIht0YZnGHTbqbGCjb2AlqWTQQdmhjheVn_WCSWyfO7qPsXnZo9bl8PN9hA81wzOPr3R7jNlCPugA01ZjeboeSoU07Dhu6TVZb6gPJBzk2k_GKYUsqgZ5JEESgUDSsgWDy8Lw6sNZMfhuM"
const IMAGE_3 =
  "https://lh3.googleusercontent.com/aida-public/AB6AXuDn6Co2F5381vcatgxNioXzAxujXnsT6EacDjs1h81Ho-eFPfx7hUcYVKIkdH4jq8fui9JvJqQIGTO_VqsDiwX5qVtcC4avwL8wIveIlyhdv2xwFM_ycThdxb29rRtBycEma6PPAooGyPY-fAZ-7oYRU6h3gkez5H5RfwXBEJUCLajuOq9B7ybl61Ke8XKlMrO5Wt7i2FCJ20E_XPCAD8EJFZVBzez92RV0q77XUph_8Ar7fvmYMlNbtWSs8kemp3Ojbh397WTmR6DZ"
const IMAGE_4 =
  "https://lh3.googleusercontent.com/aida-public/AB6AXuAeHLWtsWfMTNbbVsR5XD_zWTTKfq2YrN0Sqjl2cvvgyTnjBW6eCmKE6MsTvn79fSX0rNIsrYzRPF2jKhjzB0VKC7qNiH6O9NOwfASU5W7GwkP72FQSevLl-v0nkBsmMiVozVlCx3dXXeoy3cVsY-Bz-I4QNlKu-PtDoC8hNj4lQqLvTnzR73plcCuvCA-8De9zid3rvfxyPoVl7L9vIWsh9Q3zONyit7bIe479GDR9rvi8PPFJqNiaU6ThwYRclwFKr3rifrapl-qR"
const IMAGE_5 =
  "https://lh3.googleusercontent.com/aida-public/AB6AXuCuxUVB57NwRpjbvOwtk4IcAhApB-DAhoKRabHTI2hRgPiej9YyDBD0YD5Twh2bqerJzcrTbBmqzvkCFLS-I6WiRwzNwbG5UmbcLHgtfpj5VXrK69aQADE7Gt-SkGioZ9__0HBPRocSrLUb-mNqFUQA2xVb7lTopA-Euyab8q9YXM2T-Tj-r8eRUJcatMLNYMURWAcqqj1Exq48OqGX_-KO4N9-9l6SXlqGERN46CSsM7VSEAXmqqzN8gJ7b30y2RIIY6OVScm5l5qq"
const IMAGE_6 =
  "https://lh3.googleusercontent.com/aida-public/AB6AXuAVum3VkArOQoMJ511ORx6IkDk2zE4KYlU0sGCTniZ1zF6gHvgTa5ssluaaqTpWe6PoMA3Shcp8TyCv0H5lfEICeqzeRMdgBqC-j-hsJK_it0WWGnPtf0LrXTXkB3dFp2SggzWsQ20H_TLHZ-Y0uC-GlU7BWmNElBHCbh4KdlaKAW_3H2d8m3g_egDI5qJZs5rCFlnAx4K_p3wqLTKkDdOwh8nLo5u0q9pE42a5XZLfI8sCzLin4abr4xP6idfwkvX1QN17SREzu6ZY"

const DEFAULT_RESTAURANT: RestaurantSummary = {
  name: "Kababjees Fried Chicken – DHA Phase 5",
  imageUrl:
    "https://lh3.googleusercontent.com/aida-public/AB6AXuATY8qxDSskCnGYmbdy-IwZ4x7iilDHoCLtXUC14G-vZKWJ_vkvPqqdDg-GBrHDCdCnTEoU3n2a0H563ryk4X7H9tO6VeMoQhCQXMze6PtLHuop_JLE_hFGWUa6Z0YqtCEGFCNzfLyrwiO5QPZkjfQUDLcVxFNF8e1_AY8pWKb7_bmaomwW8xdKpOOUCI8K0KDgcOLsnSEQu50q6-Li6gdH_kPxhoYV1xqv4DYfF5HdOv3DMWYn88vJraw-F7bGe8hEpKqAZYwchCBb",
  address: "Main Auto Bhan Road, Hyderabad",
  phone: "+92 22 1234567",
  rating: 5,
  isOpen: true,
}

const DEFAULT_CATEGORIES: MenuCategory[] = [
  { id: "popular", name: "Popular", itemCount: 6 },
  { id: "pizza", name: "Pizza", itemCount: 12 },
  { id: "burgers", name: "Burgers", itemCount: 8 },
  { id: "wraps", name: "Wraps", itemCount: 5 },
  { id: "sides", name: "Sides", itemCount: 4 },
  { id: "drinks", name: "Drinks", itemCount: 10 },
  { id: "desserts", name: "Desserts", itemCount: 6 },
]

const DEFAULT_PRODUCTS: MenuProduct[] = [
  {
    id: "chicken-fajita",
    categoryId: "popular",
    name: "Chicken Fajita",
    description:
      "Spiced fajita chicken, onions, bell peppers, and a signature tomato sauce blend.",
    price: 1699,
    imageUrl: IMAGE_1,
    badge: "Best Seller",
  },
  {
    id: "pepperoni",
    categoryId: "popular",
    name: "Pepperoni",
    description:
      "Generous layers of beef pepperoni and extra mozzarella cheese on our original crust.",
    price: 1549,
    imageUrl: IMAGE_2,
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "tikka-delight",
    categoryId: "pizza",
    name: "Tikka Delight",
    description:
      "Authentic chicken tikka chunks with onions and a spicy yogurt drizzle.",
    price: 1799,
    imageUrl: IMAGE_5,
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "cheese-lover",
    categoryId: "pizza",
    name: "Cheese Lover",
    description:
      "A rich blend of mozzarella, cheddar, and parmesan for the ultimate cheese experience.",
    price: 1499,
    imageUrl: IMAGE_6,
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "zinger-burger",
    categoryId: "burgers",
    name: "Zinger Burger",
    description:
      "Our signature crispy chicken fillet with fresh lettuce and spicy mayo.",
    price: 799,
    imageUrl: IMAGE_5,
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "beef-smash",
    categoryId: "burgers",
    name: "Beef Smash",
    description:
      "Two smashed beef patties, caramelized onions, and house-made special sauce.",
    price: 949,
    imageUrl: IMAGE_3,
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "chicken-twister",
    categoryId: "wraps",
    name: "Chicken Twister",
    description:
      "Crispy chicken strips wrapped in a soft tortilla with fresh salad and mayo.",
    price: 699,
    imageUrl: IMAGE_4,
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "fajita-wrap",
    categoryId: "wraps",
    name: "Fajita Wrap",
    description:
      "Grilled fajita chicken with peppers and onions in a toasted wrap.",
    price: 749,
    imageUrl: IMAGE_6,
    variations: ["Large", "Medium", "Small"],
  },
  {
    id: "garlic-bread",
    categoryId: "sides",
    name: "Garlic Bread",
    description: "Buttery toasted bread with garlic herbs and melted cheese.",
    price: 399,
    imageUrl: IMAGE_1,
    variations: ["Standard"],
  },
  {
    id: "potato-wedges",
    categoryId: "sides",
    name: "Potato Wedges",
    description: "Crispy seasoned potato wedges served with garlic mayo dip.",
    price: 449,
    imageUrl: IMAGE_5,
    variations: ["Standard"],
  },
  {
    id: "coke-15l",
    categoryId: "drinks",
    name: "Coke 1.5L",
    description: "Chilled 1.5 liter Coca-Cola bottle.",
    price: 250,
    imageUrl: IMAGE_2,
    variations: ["1.5L"],
  },
  {
    id: "mineral-water",
    categoryId: "drinks",
    name: "Mineral Water",
    description: "Refreshing 500ml purified mineral water.",
    price: 100,
    imageUrl: IMAGE_3,
    variations: ["500ml"],
  },
  {
    id: "choco-lava-cake",
    categoryId: "desserts",
    name: "Choco Lava Cake",
    description: "Warm chocolate cake with a gooey molten center.",
    price: 599,
    imageUrl: IMAGE_4,
    variations: ["Standard"],
  },
  {
    id: "ice-cream-cup",
    categoryId: "desserts",
    name: "Ice Cream Cup",
    description: "Creamy vanilla ice cream served with chocolate syrup.",
    price: 349,
    imageUrl: IMAGE_1,
    variations: ["Standard"],
  },
]

const DEFAULT_DEALS: MenuDeal[] = [
  {
    id: "bogo",
    title: "Buy 1 Get 1 Free",
    description: "On all medium pizzas",
    imageUrl: IMAGE_1,
    badge: "Limited Time",
    price: 1899,
    originalPrice: 3098,
    products: [
      {
        id: "bogo-medium-1",
        name: "Medium Chicken Fajita Pizza",
        quantity: 1,
        description: "Original crust with signature sauce and mozzarella.",
      },
      {
        id: "bogo-medium-2",
        name: "Medium Pepperoni Pizza",
        quantity: 1,
        description: "Beef pepperoni and extra cheese on original crust.",
      },
    ],
    terms: [
      "Valid on selected medium pizzas only.",
      "Extra toppings are charged separately.",
      "Cannot be combined with additional coupon discounts.",
    ],
    frequentlyBoughtTogether: [
      { id: "bogo-pepsi", name: "Pepsi - 345 ml", price: 100, imageUrl: IMAGE_2 },
      { id: "bogo-dip", name: "Garlic Mayo Dip", price: 100, imageUrl: IMAGE_6 },
      { id: "bogo-wedges", name: "Potato Wedges", price: 349, imageUrl: IMAGE_5 },
    ],
  },
  {
    id: "family-feast",
    title: "Family Feast",
    description: "2 Large + 1.5L Drink",
    imageUrl: IMAGE_2,
    badge: "Best Value",
    price: 3399,
    originalPrice: 4148,
    products: [
      {
        id: "family-feast-1",
        name: "Large Chicken Fajita Pizza",
        quantity: 1,
        description: "Loaded with fajita chicken, onions, and peppers.",
      },
      {
        id: "family-feast-2",
        name: "Large Pepperoni Pizza",
        quantity: 1,
        description: "Beef pepperoni layered with extra mozzarella.",
      },
      {
        id: "family-feast-3",
        name: "Coke 1.5L",
        quantity: 1,
        description: "Chilled family-size drink included in the bundle.",
      },
    ],
    terms: [
      "Crust upgrade pricing applies if selected in-store.",
      "Flavor combination may vary by availability.",
      "Available while daily allocation lasts.",
    ],
    frequentlyBoughtTogether: [
      { id: "family-coleslaw", name: "Coleslaw", price: 180, imageUrl: IMAGE_4 },
      { id: "family-bread", name: "Garlic Bread", price: 299, imageUrl: IMAGE_1 },
      { id: "family-cake", name: "Choco Lava Cake", price: 499, imageUrl: IMAGE_4 },
    ],
  },
  {
    id: "weekday-special",
    title: "Weekday Special",
    description: "Flat 20% Off on Burgers",
    imageUrl: IMAGE_3,
    badge: "Weekday Only",
    price: 759,
    originalPrice: 949,
    products: [
      {
        id: "weekday-special-1",
        name: "Beef Smash Burger",
        quantity: 1,
        description: "Two smashed patties with onions and special sauce.",
      },
      {
        id: "weekday-special-2",
        name: "Fries",
        quantity: 1,
        description: "Crispy side served with burger meals.",
      },
    ],
    terms: [
      "Available Monday to Thursday only.",
      "Add-ons and drinks are billed separately.",
      "Not available on public holidays.",
    ],
    frequentlyBoughtTogether: [
      { id: "weekday-fries", name: "Fries", price: 150, imageUrl: IMAGE_4 },
      { id: "weekday-drink", name: "7up - 345 ml", price: 100, imageUrl: IMAGE_2 },
    ],
  },
  {
    id: "lunch-deal",
    title: "Lunch Deal",
    description: "Personal Pizza + Drink",
    imageUrl: IMAGE_4,
    badge: "Lunch Hours",
    price: 999,
    originalPrice: 1249,
    products: [
      {
        id: "lunch-deal-1",
        name: "Personal Pizza",
        quantity: 1,
        description: "Choose from selected personal pizza flavors.",
      },
      {
        id: "lunch-deal-2",
        name: "345 ml Soft Drink",
        quantity: 1,
        description: "Pepsi, 7up, Mirinda, or Mountain Dew.",
      },
    ],
    terms: [
      "Available from 12 PM to 4 PM.",
      "Drink flavor is subject to stock availability.",
      "Upgrade to larger pizza is not included in this price.",
    ],
    frequentlyBoughtTogether: [
      { id: "lunch-water", name: "Mineral Water - 500 ml", price: 80, imageUrl: IMAGE_3 },
      { id: "lunch-cake", name: "Choco Lava Cake", price: 499, imageUrl: IMAGE_4 },
    ],
  },
]

const DEFAULT_CART_ITEMS: CustomerCartItem[] = [
  {
    id: "cart-chicken-fajita",
    productId: "chicken-fajita",
    name: "Chicken Fajita",
    details: "Small • Thin Crust",
    imageUrl: IMAGE_5,
    price: 1699,
    quantity: 1,
  },
  {
    id: "cart-zinger",
    productId: "zinger-burger",
    name: "Zinger",
    details: "No Mayo",
    imageUrl: IMAGE_4,
    price: 799,
    quantity: 1,
  },
]

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

function ProductCard({
  product,
  currencyLabel,
  onSelect,
  onAdd,
}: {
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
        <img
          alt={product.name}
          className="size-full object-cover transition-transform duration-300 group-hover:scale-105"
          loading="lazy"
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
            aria-label={`Add ${product.name} to cart`}
            className="size-9 rounded-lg shadow-sm transition-transform hover:scale-105"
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
  cartItems,
  currencyLabel,
  deliveryFee,
  tax,
  fulfillmentMode,
  onFulfillmentModeChange,
  onCartItemRemove,
  onCartItemQuantityChange,
  onCheckout,
}: Pick<
  CustomerMenuPageProps,
  | "cartItems"
  | "currencyLabel"
  | "deliveryFee"
  | "tax"
  | "fulfillmentMode"
  | "onFulfillmentModeChange"
  | "onCartItemRemove"
  | "onCartItemQuantityChange"
  | "onCheckout"
>) {
  const items = cartItems ?? []
  const currency = currencyLabel ?? "Rs."
  const mode = fulfillmentMode ?? "delivery"
  const subtotal = items.reduce(
    (total, item) => total + item.price * item.quantity,
    0,
  )
  const appliedDeliveryFee = mode === "delivery" ? (deliveryFee ?? 0) : 0
  const total = subtotal + appliedDeliveryFee + (tax ?? 0)

  return (
    <Card className="gap-0 overflow-hidden rounded-xl border border-[#d9e4d6] bg-white py-0 shadow-md">
      <div className="border-b border-[#d9e4d6] bg-[#e5f1e5] p-5">


        <div className=" grid grid-cols-2 gap-1 rounded-lg bg-[#ebf7eb] p-1">
          {(["delivery", "pickup"] as const).map((modeOption) => (
            <Button
              className={cn(
                "h-9 rounded-md border text-sm shadow-none",
                mode === modeOption
                  ? "border-[#196E19] bg-white text-[#196E19] hover:bg-white"
                  : "border-transparent bg-transparent text-[#59635a] hover:bg-[#e0ebe0]",
              )}
              key={modeOption}
              onClick={() => onFulfillmentModeChange?.(modeOption)}
              type="button"
              variant="ghost"
            >
              {modeOption === "delivery" ? "Delivery" : "Pick-up"}
            </Button>
          ))}
        </div>
      </div>

      <CardContent className="space-y-4 p-5">
        {items.length ? (
          items.map((item) => (
            <div className="flex items-center gap-3" key={item.id}>
              <img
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
            <p className="text-xs text-[#59635a]">Delivery</p>
            <p className="mt-0.5 font-semibold text-[#141e17]">
              {formatMoney(appliedDeliveryFee, currency)}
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
          <span className="text-sm text-[#59635a]">Total</span>
          <span className="text-xl font-bold text-[#141e17]">
            {formatMoney(total, currency)}
          </span>
        </div>

        <Button
          className="h-12 w-full rounded-lg text-base font-semibold"
          disabled={!items.length}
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
  restaurant = DEFAULT_RESTAURANT,
  categories = DEFAULT_CATEGORIES,
  products = DEFAULT_PRODUCTS,
  deals = DEFAULT_DEALS,
  cartItems = DEFAULT_CART_ITEMS,
  currencyLabel = "Rs.",
  deliveryFee = 150,
  tax = 0,
  fulfillmentMode = "delivery",
  activeMobileTab = "menu",
  onFulfillmentModeChange,
  onProductSelect,
  onAddProduct,
  onDealSelect,
  onCartItemRemove,
  onCartItemQuantityChange,
  onCheckout,
  onMobileTabChange,
  className,
}: CustomerMenuPageProps) {
  const [searchQuery, setSearchQuery] = useState("")
  const [activeCategoryId, setActiveCategoryId] = useState(
    categories[0]?.id ?? "",
  )
  const categoriesRef = useRef<HTMLDivElement>(null)
  const dealsRef = useRef<HTMLDivElement>(null)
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

  const visibleCategories = categories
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
  }, [categories])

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


        <Card className="mb-10 gap-0 rounded-xl border border-[#e6ece5] bg-white py-0 shadow-md transition-shadow hover:shadow-lg">
          <CardContent className="flex flex-col gap-5 p-5 sm:flex-row sm:items-center sm:p-6">
            <img
              alt={restaurant.name}
              className="size-28 shrink-0 rounded-lg object-cover sm:size-32"
              src={restaurant.imageUrl}
            />
            <div className="min-w-0">
              <div className="flex flex-wrap items-center gap-3">
                <h1 className="text-2xl font-bold tracking-tight sm:text-3xl">
                  {restaurant.name}
                </h1>
                <span
                  className={cn(
                    "inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold text-white",
                    restaurant.isOpen ? "bg-[#196E19]" : "bg-red-600",
                  )}
                >
                  <span className="size-2 rounded-full bg-white" />
                  {restaurant.isOpen ? "Open" : "Closed"}
                </span>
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
                <span className="inline-flex items-center gap-1.5">
                  <span className="inline-flex text-amber-400">
                    {Array.from({ length: 5 }).map((_, index) => (
                      <StarIcon
                        className={cn(
                          "size-4",
                          index < Math.round(restaurant.rating) &&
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
              </div>
            </div>
          </CardContent>
        </Card>

        <section className="mb-10" id="exclusive-deals">
          <div className="mb-4 flex items-center justify-between">
            <h2 className="text-xl font-semibold sm:text-2xl">
              Exclusive Deals
            </h2>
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
                <img
                  alt={deal.title}
                  className="h-44 w-full object-cover transition-transform duration-300 group-hover:scale-105"
                  loading="lazy"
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
              {categories.map((category) => {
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
                cartItems={cartItems}
                currencyLabel={currencyLabel}
                deliveryFee={deliveryFee}
                fulfillmentMode={fulfillmentMode}
                onCartItemQuantityChange={onCartItemQuantityChange}
                onCartItemRemove={onCartItemRemove}
                onCheckout={onCheckout}
                onFulfillmentModeChange={onFulfillmentModeChange}
                tax={tax}
              />
            </div>
          </aside>
        </div>
      </main>

      <nav
        aria-label="Customer menu navigation"
        className="fixed inset-x-0 bottom-0 z-50 grid grid-cols-4 rounded-t-2xl border-t border-[#d9e4d6] bg-white px-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] pt-2 shadow-[0_-8px_28px_rgba(15,23,42,0.10)] md:hidden"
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
