import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import App from "../App"
import { saveOrderTracking } from "../lib/trackingStorage"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

function jsonResponse(data: unknown, status = 200) {
  return new Response(JSON.stringify({ data }), { status, headers: { "Content-Type": "application/json" } })
}

const menu = {
  restaurant: {
    id: "r1",
    name: "Arab Cuisine",
    slug: "arab-cuisine",
    currencyLabel: "Rs.",
    isOpen: true,
    deliveryFee: 150,
    deliveryEnabled: true,
    takeawayEnabled: true,
    address: "x",
    phone: "0300",
    rating: 4.5,
    imageUrl: "https://example.com/logo.png",
    heroImageUrl: null,
    webOnlinePayments: true,
    paymentMethods: [{ code: "cod", name: "Cash on Delivery" }],
    paymentInstructions: null,
    bankDetails: null,
  },
  categories: [{ id: "cat-1", name: "Grills", itemCount: 1 }],
  products: [{ id: "prod-1", categoryId: "cat-1", name: "Chicken Mandi", description: "d", price: 1200, imageUrl: null }],
  deals: [],
}

function mockOrderFetch(overrides: Record<string, unknown> = {}) {
  saveOrderTracking("arab-cuisine", "o1", "tok-123")
  vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
    const url = String(input)
    if (url.includes("/resolve")) return jsonResponse({ slug: "arab-cuisine" })
    if (url.includes("/menu")) return jsonResponse(menu)
    if (url.includes("/orders/o1/status")) {
      return jsonResponse({
        id: "o1",
        orderNumber: "OP-42",
        status: "completed",
        fulfillmentType: "delivery",
        paymentMethod: "cod",
        paymentStatus: "paid",
        tableNumber: "",
        items: [{ name: "Chicken Mandi", quantity: 1, unitPrice: 1200 }],
        subtotal: 1200,
        deliveryFee: 150,
        total: 1350,
        placedAt: new Date().toISOString(),
        createdAt: new Date().toISOString(),
        ...overrides,
      })
    }
    return jsonResponse({})
  })
}

describe("Completed storefront order screen", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    window.localStorage.clear()
    window.sessionStorage.clear()
  })

  afterEach(cleanup)

  it("shows a centered completion card with Last order and Next order when a delivery order completes", async () => {
    mockOrderFetch()
    window.history.pushState({}, "", "/order/o1/track")
    render(<App />)

    const card = await screen.findByTestId("storefront-order-completed")
    expect(card.textContent).toContain("Arab Cuisine")
    expect(card.textContent).toContain("Order delivered")
    expect(card.textContent).toContain("Order #OP-42")
    expect(screen.queryByRole("region", { name: "Order Summary" })).toBeNull()

    fireEvent.click(screen.getByRole("button", { name: "Last order" }))
    expect(await screen.findByRole("region", { name: "Order Summary" })).toBeTruthy()
    expect(screen.getByRole("heading", { level: 1, name: "Order delivered" })).toBeTruthy()
  })

  it("navigates to the storefront when Next order is clicked", async () => {
    mockOrderFetch({ fulfillmentType: "pickup" })
    window.history.pushState({}, "", "/order/o1/track")
    render(<App />)

    const card = await screen.findByTestId("storefront-order-completed")
    expect(card.textContent).toContain("Order collected")

    fireEvent.click(screen.getByRole("button", { name: "Next order" }))
    await waitFor(() => expect(window.location.pathname).toBe("/"))
  })

  it("keeps active and dine-in orders on the full tracking page directly", async () => {
    mockOrderFetch({ status: "preparing" })
    window.history.pushState({}, "", "/order/o1/track")
    render(<App />)

    expect(await screen.findByRole("region", { name: "Order Summary" })).toBeTruthy()
    expect(screen.queryByTestId("storefront-order-completed")).toBeNull()

    cleanup()
    mockOrderFetch({ status: "completed", fulfillmentType: "dine_in", tableNumber: "3" })
    window.history.pushState({}, "", "/order/o1/track")
    render(<App />)

    expect(await screen.findByRole("heading", { level: 1, name: "Order served" })).toBeTruthy()
    expect(screen.queryByTestId("storefront-order-completed")).toBeNull()
  })
})
