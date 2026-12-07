import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import App from "../App"
import {
  CART_TTL_MS,
  cartStorageKey,
  loadCart,
  reconcileCartWithCatalog,
  saveCart,
} from "../lib/cartStorage"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

const line = (over: Record<string, unknown> = {}) => ({
  id: "line-1",
  productId: "prod-1",
  name: "Classic Burger",
  imageUrl: "",
  price: 500,
  quantity: 2,
  ...over,
})

const catalog = {
  products: [
    {
      id: "prod-1", categoryId: "c", name: "Classic Burger", description: "d", price: 500, imageUrl: "",
      variants: [{ id: "v-large", name: "Large", price: 700 }],
      addOns: [{ id: "a-cheese", name: "Cheese", price: 50 }],
    },
  ],
  deals: [{ id: "deal-1", title: "Combo", description: "d", price: 900, imageUrl: "" }],
}

beforeEach(() => {
  window.localStorage.clear()
  window.sessionStorage.clear()
})
afterEach(cleanup)

describe("cartStorage", () => {
  it("restores a saved cart", () => {
    saveCart("burger-joint", null, [line()])
    expect(loadCart("burger-joint", null)).toHaveLength(1)
    expect(window.localStorage.getItem("orderpilot:cart:v1:burger-joint:web")).toBeTruthy()
  })

  it("uses a separate cart per table", () => {
    saveCart("burger-joint", "07", [line()])
    expect(loadCart("burger-joint", null)).toHaveLength(0)
    expect(loadCart("burger-joint", "07")).toHaveLength(1)
    expect(cartStorageKey("burger-joint", "07")).toBe("orderpilot:cart:v1:burger-joint:07")
  })

  it("expires after 12 hours and removes the entry", () => {
    const now = Date.now()
    saveCart("burger-joint", null, [line()], now - CART_TTL_MS - 1000)
    expect(loadCart("burger-joint", null, now)).toEqual([])
    expect(window.localStorage.getItem(cartStorageKey("burger-joint", null))).toBeNull()
  })

  it("ignores corrupt data", () => {
    window.localStorage.setItem(cartStorageKey("burger-joint", null), "{oops")
    expect(loadCart("burger-joint", null)).toEqual([])
  })

  it("drops a product that no longer exists", () => {
    const result = reconcileCartWithCatalog([line({ productId: "gone" }), line({ id: "l2" })], catalog)
    expect(result.items.map((item) => item.id)).toEqual(["l2"])
    expect(result.changed).toBe(true)
  })

  it("re-prices from the catalog and flags the change", () => {
    const result = reconcileCartWithCatalog([line({ price: 400 })], catalog)
    expect(result.items[0].price).toBe(500)
    expect(result.changed).toBe(true)
  })

  it("prices size and extras from the catalog and keeps an unchanged cart unflagged", () => {
    const result = reconcileCartWithCatalog(
      [line({ variantId: "v-large", addOnIds: ["a-cheese"], price: 750 })],
      catalog,
    )
    expect(result.items[0].price).toBe(750)
    expect(result.changed).toBe(false)
  })

  it("drops a line whose size or extra was removed, and handles deals", () => {
    const result = reconcileCartWithCatalog(
      [
        line({ variantId: "v-gone" }),
        line({ id: "l3", addOnIds: ["a-gone"] }),
        line({ id: "l4", productId: "deal-1", dealId: "deal-1", isDeal: true, price: 900 }),
      ],
      catalog,
    )
    expect(result.items.map((item) => item.id)).toEqual(["l4"])
  })
})

describe("cart persistence in the app", () => {
  function mockStore(price = 500) {
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      const json = (data: unknown) =>
        new Response(JSON.stringify({ data }), { status: 200, headers: { "Content-Type": "application/json" } })
      if (url.includes("/resolve")) return json({ slug: "burger-joint" })
      if (url.includes("/menu")) {
        return json({
          restaurant: {
            id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true, deliveryFee: 150,
            deliveryEnabled: true, takeawayEnabled: true, address: "x", phone: "0300", rating: 4.5, imageUrl: "", heroImageUrl: "",
          },
          categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
          products: [{ id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "d", price, imageUrl: "" }],
          deals: [],
        })
      }
      return json({})
    })
  }

  beforeEach(() => vi.restoreAllMocks())

  it("restores the cart after a refresh and saves changes", async () => {
    mockStore()
    window.history.pushState({}, "", "/")
    const first = render(<App />)
    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    await waitFor(() => expect(loadCart("burger-joint", null)).toHaveLength(1))
    first.unmount()

    render(<App />)
    await screen.findByLabelText("Add Classic Burger to cart")
    await waitFor(() => expect(screen.getByLabelText("Remove Classic Burger from cart")).toBeTruthy())
  })

  it("re-prices a restored line and asks the customer to review", async () => {
    saveCart("burger-joint", null, [line({ price: 400, quantity: 1 })])
    mockStore(500)
    window.history.pushState({}, "", "/")
    render(<App />)
    await screen.findByText(/One or more items changed since you opened the menu/)
    expect(loadCart("burger-joint", null)[0].price).toBe(500)
  })

  it("removes the saved cart when the cart is emptied", async () => {
    saveCart("burger-joint", null, [line({ quantity: 1 })])
    mockStore()
    window.history.pushState({}, "", "/")
    render(<App />)
    fireEvent.click(await screen.findByLabelText("Remove Classic Burger from cart"))
    await waitFor(() => expect(window.localStorage.getItem(cartStorageKey("burger-joint", null))).toBeNull())
  })
})

describe("cart is cleared after a successful order", () => {
  beforeEach(() => vi.restoreAllMocks())

  it("empties storage once the order is placed", async () => {
    let placed = false
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      const json = (data: unknown, status = 200) =>
        new Response(JSON.stringify({ data }), { status, headers: { "Content-Type": "application/json" } })
      if (url.includes("/resolve")) return json({ slug: "burger-joint" })
      if (url.includes("/delivery-quote")) return json({ fee: 100, area: "Area", minimumOrder: null })
      if (url.includes("/web-orders")) {
        placed = true
        return json({ id: "o1", orderNumber: "OP-1", status: "new", trackingToken: "tok" }, 201)
      }
      if (url.includes("/menu")) {
        return json({
          restaurant: {
            id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true, deliveryFee: 150,
            deliveryEnabled: true, takeawayEnabled: true, address: "x", phone: "0300", rating: 4.5, imageUrl: "", heroImageUrl: "",
          },
          categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
          products: [{ id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "d", price: 500, imageUrl: "" }],
          deals: [],
        })
      }
      return json({})
    })
    window.history.pushState({}, "", "/")
    render(<App />)
    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    await waitFor(() => expect(loadCart("burger-joint", null)).toHaveLength(1))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.change(await screen.findByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
    fireEvent.change(screen.getByPlaceholderText("Street, Sector, Apartment/House No."), { target: { value: "House 1, Street 2" } })
    await waitFor(() => expect((screen.getByRole("button", { name: /Place Order/i }) as HTMLButtonElement).disabled).toBe(false))
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))
    await waitFor(() => expect(placed).toBe(true))
    await waitFor(() => expect(window.localStorage.getItem(cartStorageKey("burger-joint", null))).toBeNull())
  })
})
