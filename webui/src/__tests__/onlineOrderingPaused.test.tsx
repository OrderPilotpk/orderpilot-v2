import { afterEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import { onlineOrderingPausedMessage, ONLINE_ORDERING_PAUSED_FALLBACK } from "../lib/onlineOrdering"
import App from "../App"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

/**
 * Phase 8: the storefront shows the server's `onlineOrdering` (Phase 7) — a paused channel keeps the menu readable, blocks adding
 * and checkout with the server's customer-safe message, and never mentions billing. Missing = open (the server enforces).
 */
const PAUSED = "This restaurant is not taking online orders right now. Please contact the restaurant directly."
const CLOSED_BANNER = "We are closed right now. You can look at the menu, but online orders are paused until we open."

const product = { id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "Juicy", price: 500, imageUrl: null }
const menuProps = {
  categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
  products: [product],
  deals: [],
  cartItems: [{ id: "c1", productId: "prod-1", name: "Classic Burger", imageUrl: "", price: 500, quantity: 1 }],
}
const restaurant = (onlineOrdering?: unknown, isOpen: boolean | null = true) => ({
  name: "Burger Joint", imageUrl: "", address: "1 Main St", phone: "+923001112233", rating: null, isOpen,
  ...(onlineOrdering === undefined ? {} : { onlineOrdering }),
}) as never

function mockFetch(onlineOrdering: unknown, orderError?: { code: string; message: string }) {
  const menus: unknown[] = []
  vi.spyOn(globalThis, "fetch").mockImplementation(async (input, init) => {
    const url = String(input)
    const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { "Content-Type": "application/json" } })
    if (url.includes("/resolve")) return json({ data: { slug: "burger-joint" } })
    if (url.includes("/table/validate")) return json({ data: { valid: true, table: "07" } })
    if (url.includes("/menu")) {
      const data = {
        restaurant: {
          id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true, deliveryFee: 0, deliveryEnabled: true,
          takeawayEnabled: true, address: "1 Main St", phone: "+923001112233", rating: null, imageUrl: null, heroImageUrl: null,
          ...(onlineOrdering === undefined ? {} : { onlineOrdering }),
        },
        categories: menuProps.categories, products: [product], deals: [],
      }
      menus.push(data)
      return json({ data })
    }
    if (orderError && init?.method === "POST") return json({ success: false, error: orderError }, 403)
    return json({ data: {} })
  })
  return menus
}

afterEach(() => { cleanup(); vi.restoreAllMocks() })

describe("the channel decision", () => {
  it("follows the visitor's channel and the server's own text; a missing or malformed field never pauses", () => {
    const webPaused = { tableQr: true, web: false, pausedMessage: PAUSED }
    expect(onlineOrderingPausedMessage(webPaused, false)).toBe(PAUSED)
    expect(onlineOrderingPausedMessage(webPaused, true)).toBeNull()
    expect(onlineOrderingPausedMessage({ tableQr: false, web: true, pausedMessage: PAUSED }, true)).toBe(PAUSED)
    expect(onlineOrderingPausedMessage({ tableQr: true, web: false, pausedMessage: null }, false)).toBe(ONLINE_ORDERING_PAUSED_FALLBACK)
    expect(onlineOrderingPausedMessage(undefined, false)).toBeNull()
    expect(onlineOrderingPausedMessage(null, true)).toBeNull()
    expect(onlineOrderingPausedMessage({} as never, false)).toBeNull()
    expect(onlineOrderingPausedMessage("paused" as never, false)).toBeNull()
  })
})

describe("menu and checkout", () => {
  it("a paused web channel: menu readable, server message shown, add and checkout disabled, no billing words", () => {
    render(<CustomerMenuPage {...menuProps} restaurant={restaurant({ tableQr: true, web: false, pausedMessage: PAUSED })} />)
    const banner = screen.getByTestId("online-ordering-paused")
    expect(banner.textContent).toBe(PAUSED)
    expect(banner.textContent).not.toMatch(/wallet|billing|top.?up|commission/i)
    expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0)
    const add = screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement
    expect([add.disabled, add.title]).toEqual([true, PAUSED])
    expect((screen.getByRole("button", { name: /Proceed to Checkout/i }) as HTMLButtonElement).disabled).toBe(true)
    expect(screen.queryByText(CLOSED_BANNER)).toBeNull()
  })

  it("a dine-in guest is blocked only when table QR is paused", () => {
    render(<CustomerMenuPage {...menuProps} isDineIn tableNumber="07" restaurant={restaurant({ tableQr: true, web: false, pausedMessage: PAUSED })} />)
    expect(screen.queryByTestId("online-ordering-paused")).toBeNull()
    expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(false)
    cleanup()
    render(<CustomerMenuPage {...menuProps} isDineIn tableNumber="07" restaurant={restaurant({ tableQr: false, web: true, pausedMessage: PAUSED })} />)
    expect(screen.getByTestId("online-ordering-paused").textContent).toBe(PAUSED)
  })

  it("without the field, or with both channels open, nothing changes", () => {
    for (const ordering of [undefined, { tableQr: true, web: true, pausedMessage: null }]) {
      render(<CustomerMenuPage {...menuProps} restaurant={restaurant(ordering)} />)
      expect(screen.queryByTestId("online-ordering-paused")).toBeNull()
      expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(false)
      cleanup()
    }
  })

  it("checkout shows the pause and refuses to place the order, for web and dine-in alike", () => {
    const items = [{ id: "c1", name: "Classic Burger", price: 500, quantity: 1 }] as never
    render(<CustomerCheckoutPage fulfillmentMode="pickup" orderingPausedMessage={PAUSED} items={items} />)
    expect(screen.getByTestId("online-ordering-paused").textContent).toBe(PAUSED)
    expect((screen.getByRole("button", { name: /Ordering Unavailable/i }) as HTMLButtonElement).disabled).toBe(true)
    cleanup()
    render(<CustomerCheckoutPage isDineIn tableNumber="07" orderingPausedMessage={PAUSED} items={items} />)
    expect((screen.getByRole("button", { name: /Ordering Unavailable/i }) as HTMLButtonElement).disabled).toBe(true)
  })
})

describe("the whole storefront", () => {
  it("loads a paused restaurant as a readable menu with the pause message, not an error page", async () => {
    mockFetch({ tableQr: false, web: false, pausedMessage: PAUSED })
    window.history.pushState({}, "", "/")
    render(<App />)
    await waitFor(() => expect(screen.getByTestId("online-ordering-paused").textContent).toBe(PAUSED))
    expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0)
    expect(screen.queryByText("Store unavailable")).toBeNull()
    expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(true)
  })

  it("an order refused by the server because the menu was stale re-reads the menu, shows the pause and keeps the cart", async () => {
    let menuReads = 0
    const alert = vi.spyOn(window, "alert").mockImplementation(() => undefined)
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } })
      if (url.includes("/resolve")) return json({ data: { slug: "burger-joint" } })
      if (url.includes("/delivery-quote")) return json({ data: { fee: 0, area: "Area", minimumOrder: null } })
      if (url.includes("/web-orders")) return json({ success: false, error: { code: "ONLINE_ORDERING_PAUSED", message: PAUSED, details: { restaurant_name: "Burger Joint" } } }, 403)
      if (url.includes("/menu")) {
        menuReads++
        return json({ data: {
          restaurant: {
            id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true, deliveryFee: 0, deliveryEnabled: true,
            takeawayEnabled: true, address: "x", phone: "0300", rating: null, imageUrl: null, heroImageUrl: null,
            // Open when the guest arrived; paused by the time the order is placed.
            onlineOrdering: menuReads === 1 ? { tableQr: true, web: true, pausedMessage: null } : { tableQr: false, web: false, pausedMessage: PAUSED },
          },
          categories: menuProps.categories, products: [product], deals: [],
        } })
      }
      return json({ data: {} })
    })
    window.history.pushState({}, "", "/")
    render(<App />)
    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.change(await screen.findByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
    fireEvent.change(screen.getByPlaceholderText("Street, Sector, Apartment/House No."), { target: { value: "House 1, Street 2" } })
    await waitFor(() => expect((screen.getByRole("button", { name: /Place Order/i }) as HTMLButtonElement).disabled).toBe(false))
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))

    await waitFor(() => expect(menuReads).toBe(2))
    await waitFor(() => expect(screen.getByTestId("online-ordering-paused").textContent).toBe(PAUSED))
    expect(alert).not.toHaveBeenCalled() // the pause is shown on the page, not in a browser box
    expect((screen.getByRole("button", { name: /Ordering Unavailable/i }) as HTMLButtonElement).disabled).toBe(true)
    expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0) // the cart is kept
  })

  it("an open restaurant is unchanged", async () => {
    mockFetch({ tableQr: true, web: true, pausedMessage: null })
    window.history.pushState({}, "", "/")
    render(<App />)
    await waitFor(() => expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0))
    expect(screen.queryByTestId("online-ordering-paused")).toBeNull()
  })
})
