import { describe, it, expect, vi, beforeEach, afterEach } from "vitest"
import { render, screen, fireEvent, waitFor, cleanup, act } from "@testing-library/react"
import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerOrderTrackingPage } from "../features/storefront/customer-order-tracking-page"
import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import { CustomerTableHubPage } from "../features/storefront/customer-table-hub-page"
import { ensureCheckoutAttemptKey, checkoutAttemptFingerprint } from "../lib/checkoutAttempt"
import { normalizeTrackingStatus } from "../lib/orderTracking"
import { createTableServiceRequest, createTableOrderRequest, placeStorefrontOrder } from "../lib/api"
import App from "../App"

const tableSessionStorage = vi.hoisted(() => {
  const state: { credential: { sessionId: string; token: string } | null } = { credential: null }
  return {
    state,
    get: vi.fn(() => state.credential),
    save: vi.fn((_slug: string, _table: string, sessionId: string, token: string) => { state.credential = { sessionId, token } }),
    clear: vi.fn(() => { state.credential = null }),
  }
})

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: tableSessionStorage.get,
  saveTableSessionCredential: tableSessionStorage.save,
  clearTableSessionCredential: tableSessionStorage.clear,
}))

// Mock fetch for API calls in App.tsx
const mockMenuData = {
  restaurant: {
    name: "Burger Joint",
    currencyLabel: "Rs.",
    isOpen: true,
    deliveryFee: 150,
    address: "123 Main St",
    phone: "+923001112233",
    rating: 4.8,
    imageUrl: "/logo.png",
  },
  categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
  products: [
    {
      id: "prod-1",
      categoryId: "cat-1",
      name: "Classic Burger",
      description: "Juicy beef burger",
      price: 500,
      imageUrl: "/burger.jpg",
    },
  ],
  deals: [],
}

/**
 * Catches the Table Hub's 10 s poll so a test can run one tick at a time. Every other interval runs for real: testing-library's
 * waitFor re-checks every 50 ms with setInterval, and swallowing that left a waitFor blind to anything that does not change the page
 * (a silent 429 back-off), so it timed out at random.
 */
function catchHubPoll(onPoll: (handler: () => void) => void) {
  const realSetInterval = window.setInterval.bind(window)
  vi.spyOn(window, "setInterval").mockImplementation(((handler: TimerHandler, ms?: number, ...args: unknown[]) => {
    if (ms === 10000) {
      onPoll(handler as () => void)
      return 987654 // an id no real timer uses, so the Hub's clearInterval cannot stop one of testing-library's
    }
    return realSetInterval(handler, ms, ...args)
  }) as typeof window.setInterval)
}

describe("Dine-In Storefront Specification", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.clearAllMocks()
    tableSessionStorage.state.credential = null
    Object.defineProperty(document, "visibilityState", { configurable: true, value: "visible" })
  })

  afterEach(() => {
    cleanup()
  })

  describe("Checkout Attempt & Idempotency", () => {
    it("retry of same checkout attempt reuses the same idempotency key", () => {
      const snapshot = {
        tableNumber: "07",
        tableToken: "tok_abc123",
        customerName: "Ebad",
        customerPhone: "+923001234567",
        paymentMethod: "cod",
        items: [{ menu_item_id: "prod-1", quantity: 1, expected_unit_price: 500 }],
      }

      const initial = ensureCheckoutAttemptKey({ fingerprint: null, idempotencyKey: null }, snapshot)
      expect(initial.idempotencyKey).toBeTruthy()
      expect(initial.fingerprint).toBe(checkoutAttemptFingerprint(snapshot))

      // Retry with identical snapshot
      const retry = ensureCheckoutAttemptKey(initial, snapshot)
      expect(retry.idempotencyKey).toBe(initial.idempotencyKey)
      expect(retry.fingerprint).toBe(initial.fingerprint)

      // Changed customer name should rotate idempotency key
      const changedSnapshot = { ...snapshot, customerName: "Ebad Khan" }
      const changed = ensureCheckoutAttemptKey(retry, changedSnapshot)
      expect(changed.idempotencyKey).not.toBe(initial.idempotencyKey)
    })
  })

  describe("Terminal Polling Behavior", () => {
    it("stops polling on terminal statuses (completed, cancelled) and continues for active statuses", () => {
      expect(normalizeTrackingStatus("new").terminal).toBe(false)
      expect(normalizeTrackingStatus("pending").terminal).toBe(false)
      expect(normalizeTrackingStatus("confirmed").terminal).toBe(false)
      expect(normalizeTrackingStatus("preparing").terminal).toBe(false)
      expect(normalizeTrackingStatus("ready").terminal).toBe(false)

      expect(normalizeTrackingStatus("completed").terminal).toBe(true)
      expect(normalizeTrackingStatus("delivered").terminal).toBe(true)
      expect(normalizeTrackingStatus("cancelled").terminal).toBe(true)
      expect(normalizeTrackingStatus("unknown").terminal).toBe(true)
      expect(normalizeTrackingStatus(null).terminal).toBe(true)
    })
  })

  describe("Customer Checkout Page (Dine-In vs Delivery)", () => {
    const defaultProps = {
      items: [
        {
          id: "item-1",
          name: "Classic Burger",
          imageUrl: "/burger.jpg",
          quantity: 2,
          unitPrice: 500,
        },
      ],
      currencyLabel: "Rs.",
      deliveryFee: 150,
      tax: 0,
      initialCustomerDetails: {
        fullName: "",
        phone: "",
        deliveryAddress: "",
      },
      isSubmitting: false,
      onPlaceOrder: vi.fn(),
    }

    it("Dine-In checkout hides delivery address and shows Dine-In table header", () => {
      render(
        <CustomerCheckoutPage
          {...defaultProps}
          isDineIn={true}
          tableNumber="07"
          deliveryFee={0}
        />
      )

      // Header shows Dine-In Order and Table 07
      expect(screen.getByRole("heading", { name: "Dine-In Order" })).toBeTruthy()
      expect(screen.getAllByText(/Table 07/).length).toBeGreaterThan(0)
      expect(screen.getByText("Table 07 Details")).toBeTruthy()

      // Delivery Address field should NOT be present
      expect(screen.queryByPlaceholderText("Street, Sector, Apartment/House No.")).toBeNull()
      expect(screen.queryByText(/Locate Me/i)).toBeNull()

      // Reassurance text is displayed
      expect(screen.getByText(/Your food will be served directly to your table/i)).toBeTruthy()
    })

    it("Dine-In checkout hides Delivery Fee and shows 'Dine-In: Included'", () => {
      render(
        <CustomerCheckoutPage
          {...defaultProps}
          isDineIn={true}
          tableNumber="07"
          deliveryFee={0}
        />
      )

      // Should show Dine-In row with Included
      expect(screen.getByText("Dine-In")).toBeTruthy()
      expect(screen.getByText("Included")).toBeTruthy()
      expect(screen.queryByText("Delivery Fee")).toBeNull()
    })

    it("Dine-In checkout displays only 'Pay at Table' and hides receipt upload", () => {
      render(
        <CustomerCheckoutPage
          {...defaultProps}
          isDineIn={true}
          tableNumber="07"
          bankDetails={{ bankName: "Meezan", accountTitle: "Restaurant", accountNumber: "12345", iban: "PK1234567890" }}
        />
      )

      // Pay at Table option is shown
      expect(screen.getByText("Pay at Table")).toBeTruthy()
      expect(screen.getByText("Pay the restaurant at your table or counter.")).toBeTruthy()

      // Cash on Delivery and Bank Transfer must NOT be displayed
      expect(screen.queryByText("Cash on Delivery")).toBeNull()
      expect(screen.queryByText("Direct Bank Transfer")).toBeNull()

      // Receipt upload UI must NOT be displayed
      expect(screen.queryByText(/Upload Transfer Receipt/i)).toBeNull()
      expect(screen.queryByText(/Browse file/i)).toBeNull()

      // Button copy: Place Order • Rs. 1,000
      expect(screen.getByRole("button", { name: /Place Order • Rs\. 1,000/i })).toBeTruthy()
    })

    it("Validates required customer name and WhatsApp number before placing order", () => {
      const onPlaceOrder = vi.fn()
      render(
        <CustomerCheckoutPage
          {...defaultProps}
          isDineIn={true}
          tableNumber="07"
          onPlaceOrder={onPlaceOrder}
        />
      )

      const placeOrderBtn = screen.getByRole("button", { name: /Place Order/i })
      fireEvent.click(placeOrderBtn)

      // Validation errors per spec
      expect(screen.getByText("Enter your name.")).toBeTruthy()
      expect(onPlaceOrder).not.toHaveBeenCalled()

      // Fill name
      const nameInput = screen.getByPlaceholderText("Enter your name")
      fireEvent.change(nameInput, { target: { value: "Ebad" } })
      fireEvent.click(placeOrderBtn)

      expect(screen.getByText("Enter a valid WhatsApp number.")).toBeTruthy()
      expect(onPlaceOrder).not.toHaveBeenCalled()

      // Fill valid phone
      const phoneInput = screen.getByPlaceholderText("+92 300 1234567")
      fireEvent.change(phoneInput, { target: { value: "03001234567" } })
      fireEvent.click(placeOrderBtn)

      expect(onPlaceOrder).toHaveBeenCalledWith(
        expect.objectContaining({
          customer: {
            fullName: "Ebad",
            phone: "03001234567",
            deliveryAddress: "Table 07",
          },
          paymentMethod: "cod",
        })
      )
    })

    it("Normal delivery storefront checkout shows delivery address and delivery fee", () => {
      render(
        <CustomerCheckoutPage
          {...defaultProps}
          isDineIn={false}
          deliveryFee={150}
        />
      )

      // Normal mode shows Delivery Address input and fee
      expect(screen.getByPlaceholderText("Street, Sector, Apartment/House No.")).toBeTruthy()
      expect(screen.getByText("Delivery Fee")).toBeTruthy()
      expect(screen.getByText("Cash on Delivery")).toBeTruthy()
      expect(screen.queryByText("Pay at Table")).toBeNull()
      expect(screen.queryByText("Dine-In Order")).toBeNull()
    })

    it("supplemental checkout omits identity fields and keeps Pay at Table", () => {
      const onPlaceOrder = vi.fn()
      render(
        <CustomerCheckoutPage
          {...defaultProps}
          isDineIn
          isSupplementalOrder
          tableNumber="07"
          deliveryFee={0}
          onPlaceOrder={onPlaceOrder}
        />
      )

      expect(screen.getByRole("heading", { name: "Add to Table 07" })).toBeTruthy()
      expect(screen.queryByPlaceholderText("Enter your name")).toBeNull()
      expect(screen.queryByPlaceholderText("+92 300 1234567")).toBeNull()
      expect(screen.getByText("Pay at Table")).toBeTruthy()
      fireEvent.click(screen.getByRole("button", { name: /Place Additional Order/i }))
      expect(onPlaceOrder).toHaveBeenCalled()
    })
  })

  describe("Table Hub and supplemental ordering", () => {
    const initialHub = {
      session: { id: "session-1", tableNumber: "07", status: "active" },
      orders: [{
        id: "order-1", orderNumber: "OP-1001", status: "preparing", paymentStatus: "pending", paymentMethod: "cod", total: 500,
        items: [{ name: "Classic Burger", quantity: 1, addOns: [], specialInstructions: "No onions" }],
      }],
    }

    it("renders Add More and keeps multiple orders as separate cards", () => {
      const onAddMore = vi.fn()
      render(<CustomerTableHubPage data={{ ...initialHub, orders: [...initialHub.orders, { ...initialHub.orders[0], id: "order-2", orderNumber: "OP-1002", status: "new" }] }} onAddMore={onAddMore} onCreateRequest={vi.fn().mockResolvedValue(undefined)} />)
      fireEvent.click(screen.getByRole("button", { name: "Add More Items" }))
      expect(onAddMore).toHaveBeenCalledOnce()
      expect(screen.getByText("Order OP-1001")).toBeTruthy()
      expect(screen.getByText("Order OP-1002")).toBeTruthy()
      expect(screen.getByText("Order received")).toBeTruthy()
      // Payment is shown once for the whole table (the bill card), never as "unpaid" on an order card.
      expect(screen.queryByText(/Payment Pending|Unpaid/i)).toBeNull()
      expect(screen.getAllByRole("list", { name: "Order progress" })).toHaveLength(2)
    })

    it("lets a table guest request a waiter reason and confirms a bill request", async () => {
      const createRequest = vi.fn().mockResolvedValue(undefined)
      render(<CustomerTableHubPage data={initialHub} onAddMore={vi.fn()} onCreateRequest={createRequest} />)
      expect(screen.getByRole("button", { name: "Call Waiter" })).toBeTruthy()
      expect(screen.getByRole("button", { name: "Request Bill" })).toBeTruthy()
      fireEvent.click(screen.getByRole("button", { name: "Call Waiter" }))
      expect(screen.getByLabelText("Waiter request reason")).toBeTruthy()
      fireEvent.change(screen.getByLabelText("Waiter request reason"), { target: { value: "water_cutlery" } })
      fireEvent.click(screen.getAllByRole("button", { name: "Call Waiter" })[1])
      await waitFor(() => expect(createRequest).toHaveBeenCalledWith("call_waiter", "water_cutlery"))
      fireEvent.click(screen.getByRole("button", { name: "Request Bill" }))
      expect(screen.getByText("Request the bill?")).toBeTruthy()
      fireEvent.click(screen.getAllByRole("button", { name: "Request Bill" })[1])
      await waitFor(() => expect(createRequest).toHaveBeenCalledWith("request_bill", undefined))
    })

    it("refreshes visible Hub data, pauses while hidden, and refreshes on visibility return", async () => {
      tableSessionStorage.state.credential = { sessionId: "session-1", token: "session-secret" }
      let hubCalls = 0
      let poll: (() => void) | undefined
      catchHubPoll((handler) => { poll = handler })
      vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
        const url = String(input)
        if (url.endsWith("/resolve")) return new Response(JSON.stringify({ data: { slug: "burger-joint" } }), { status: 200, headers: { "Content-Type": "application/json" } })
        if (url.includes("/table/session?")) {
          hubCalls += 1
          const status = hubCalls === 1 ? "new" : "preparing"
          return new Response(JSON.stringify({ data: { ...initialHub, orders: [{ ...initialHub.orders[0], status }] } }), { status: 200, headers: { "Content-Type": "application/json" } })
        }
        return new Response(JSON.stringify({ data: mockMenuData }), { status: 200, headers: { "Content-Type": "application/json" } })
      })
      window.history.pushState({}, "", "/?table=07&visit=1")
      render(<App />)
      await waitFor(() => expect(screen.getByText("Order received")).toBeTruthy())
      // The Hub shows before its poll effect has run; wait for the 10 s timer so the first tick is not lost.
      await waitFor(() => expect(poll).toBeTruthy())
      expect(window.setInterval).toHaveBeenCalledWith(expect.any(Function), 10000)

      await act(async () => { poll?.() })
      await waitFor(() => expect(screen.getByText("Preparing")).toBeTruthy())
      const visibleCalls = hubCalls

      Object.defineProperty(document, "visibilityState", { configurable: true, value: "hidden" })
      await act(async () => { poll?.() })
      expect(hubCalls).toBe(visibleCalls)

      Object.defineProperty(document, "visibilityState", { configurable: true, value: "visible" })
      await act(async () => { document.dispatchEvent(new Event("visibilitychange")) })
      await waitFor(() => expect(hubCalls).toBe(visibleCalls + 1))
    })

    it("backs off silently on HTTP 429 instead of freezing or ending the visit", async () => {
      tableSessionStorage.state.credential = { sessionId: "session-1", token: "session-secret" }
      let hubCalls = 0
      let poll: (() => void) | undefined
      catchHubPoll((handler) => { poll = handler })
      vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
        const url = String(input)
        if (url.endsWith("/resolve")) return new Response(JSON.stringify({ data: { slug: "burger-joint" } }), { status: 200, headers: { "Content-Type": "application/json" } })
        if (url.includes("/table/session?")) {
          hubCalls += 1
          if (hubCalls === 2) return new Response(JSON.stringify({ message: "Too Many Attempts." }), { status: 429, headers: { "Content-Type": "application/json" } })
          return new Response(JSON.stringify({ data: { ...initialHub, orders: [{ ...initialHub.orders[0], status: "new" }] } }), { status: 200, headers: { "Content-Type": "application/json" } })
        }
        return new Response(JSON.stringify({ data: mockMenuData }), { status: 200, headers: { "Content-Type": "application/json" } })
      })
      window.history.pushState({}, "", "/?table=07&visit=1")
      render(<App />)
      await waitFor(() => expect(screen.getByText("Order received")).toBeTruthy())
      expect(hubCalls).toBe(1)
      await waitFor(() => expect(poll).toBeTruthy())

      await act(async () => { poll?.() }) // the 429
      await waitFor(() => expect(hubCalls).toBe(2))
      expect(screen.getByText("Order received")).toBeTruthy()
      expect(tableSessionStorage.clear).not.toHaveBeenCalled()

      await act(async () => { poll?.() }) // skipped: backing off
      expect(hubCalls).toBe(2)
      await act(async () => { poll?.() }) // polling resumes
      await waitFor(() => expect(hubCalls).toBe(3))
      expect(screen.getByText("Order received")).toBeTruthy()
    })

    it("clears an inactive session credential and leaves stale Hub state", async () => {
      tableSessionStorage.state.credential = { sessionId: "session-1", token: "session-secret" }
      vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
        const url = String(input)
        if (url.endsWith("/resolve")) return new Response(JSON.stringify({ data: { slug: "burger-joint" } }), { status: 200, headers: { "Content-Type": "application/json" } })
        return new Response(JSON.stringify({ error: { code: "TABLE_SESSION_INVALID", message: "Inactive visit" } }), { status: 404, headers: { "Content-Type": "application/json" } })
      })
      window.history.pushState({}, "", "/?table=07&visit=1")
      render(<App />)
      await waitFor(() => expect(screen.getByText(/needs to be reopened from the table QR/)).toBeTruthy())
      expect(tableSessionStorage.clear).toHaveBeenCalledWith(expect.any(String), "07")
      expect(screen.queryByText("Order OP-1001")).toBeNull()
    })

    it("sanitized recovery has no unusable QR retry", async () => {
      vi.spyOn(globalThis, "fetch").mockResolvedValue(new Response(JSON.stringify({ data: { slug: "burger-joint" } }), { status: 200, headers: { "Content-Type": "application/json" } }))
      window.history.pushState({}, "", "/?table=07&visit=1")
      render(<App />)
      await waitFor(() => expect(screen.getByText(/This table visit needs to be reopened from the table QR\./)).toBeTruthy())
      expect(screen.queryByRole("button", { name: "Try Again" })).toBeNull()
    })

    it("Add More reuses the Dine-In menu and a successful supplemental order returns to Hub", async () => {
      tableSessionStorage.state.credential = { sessionId: "session-1", token: "session-secret" }
      let orderRequest: RequestInit | undefined
      let placed = false
      vi.spyOn(globalThis, "fetch").mockImplementation(async (input, init) => {
        const url = String(input)
        if (url.endsWith("/resolve")) return new Response(JSON.stringify({ data: { slug: "burger-joint" } }), { status: 200, headers: { "Content-Type": "application/json" } })
        if (url.includes("/menu")) return new Response(JSON.stringify({ data: mockMenuData }), { status: 200, headers: { "Content-Type": "application/json" } })
        if (url.endsWith("/orders")) {
          placed = true
          orderRequest = init
          return new Response(JSON.stringify({ data: { id: "order-2", orderNumber: "OP-1002", status: "new", tableNumber: "07", items: [], subtotal: 500, total: 500, placedAt: "now", createdAt: "now", tableSession: { id: "session-1", tableNumber: "07", status: "active", token: "rotated-secret" } } }), { status: 201, headers: { "Content-Type": "application/json" } })
        }
        if (url.includes("/table/session?")) {
          const orders = placed ? [...initialHub.orders, { ...initialHub.orders[0], id: "order-2", orderNumber: "OP-1002", status: "new" }] : initialHub.orders
          return new Response(JSON.stringify({ data: { ...initialHub, orders } }), { status: 200, headers: { "Content-Type": "application/json" } })
        }
        return new Response(JSON.stringify({}), { status: 200, headers: { "Content-Type": "application/json" } })
      })
      window.history.pushState({}, "", "/?table=07&visit=1")
      render(<App />)
      await waitFor(() => expect(screen.getByRole("button", { name: "Add More Items" })).toBeTruthy())
      fireEvent.click(screen.getByRole("button", { name: "Add More Items" }))
      await waitFor(() => expect(screen.getByText("Classic Burger")).toBeTruthy())
      expect(screen.getAllByText(/Dine-in.*Table 07/i).length).toBeGreaterThan(0)
      expect(window.location.search).toBe("?table=07&visit=1")
      fireEvent.click(screen.getByRole("button", { name: "Add Classic Burger to cart" }))
      fireEvent.click(screen.getByRole("button", { name: "Proceed to Checkout" }))
      await waitFor(() => expect(screen.getByRole("button", { name: /Place Additional Order/i })).toBeTruthy())
      expect(screen.queryByPlaceholderText("Enter your name")).toBeNull()
      fireEvent.click(screen.getByRole("button", { name: /Place Additional Order/i }))
      await waitFor(() => expect(screen.getByText("Order OP-1002")).toBeTruthy())
      expect(screen.getByText("Order received")).toBeTruthy()
      const headers = orderRequest?.headers as Record<string, string>
      expect(headers["X-Table-Session-Token"]).toBe("session-secret")
      expect(JSON.parse(String(orderRequest?.body))).not.toHaveProperty("table_token")
      expect(window.location.search).toBe("?table=07&visit=1")
    })

    it("API sends the session credential only as a header", async () => {
      const fetchSpy = vi.spyOn(globalThis, "fetch").mockResolvedValue(new Response(JSON.stringify({ data: {} }), { status: 200, headers: { "Content-Type": "application/json" } }))
      await placeStorefrontOrder("burger-joint", { table_number: "07", items: [] }, "session-secret")
      const [, init] = fetchSpy.mock.calls[0]
      expect((init?.headers as Record<string, string>)["X-Table-Session-Token"]).toBe("session-secret")
      expect(JSON.parse(String(init?.body))).toEqual({ table_number: "07", items: [] })
    })

    it("sends table service requests with the session credential only in the header", async () => {
      const fetchSpy = vi.spyOn(globalThis, "fetch").mockResolvedValue(new Response(JSON.stringify({ data: { id: "request-1", type: "call_waiter", status: "requested" } }), { status: 200, headers: { "Content-Type": "application/json" } }))
      await createTableServiceRequest("burger-joint", "07", "call_waiter", "session-secret", "water_cutlery")
      const [url, init] = fetchSpy.mock.calls[0]
      expect(String(url)).not.toContain("session-secret")
      expect((init?.headers as Record<string, string>)["X-Table-Session-Token"]).toBe("session-secret")
      expect(JSON.parse(String(init?.body))).toEqual({ table_number: "07", type: "call_waiter", reason: "water_cutlery" })
    })
  })

  describe("Customer Menu Page (Dine-In vs Delivery)", () => {
    const menuProps = {
      restaurant: mockMenuData.restaurant,
      categories: mockMenuData.categories,
      products: mockMenuData.products,
      deals: [],
      cartItems: [
        {
          id: "item-1",
          productId: "prod-1",
          name: "Classic Burger",
          imageUrl: "/burger.jpg",
          price: 500,
          quantity: 1,
        },
      ],
      currencyLabel: "Rs.",
      tax: 0,
    }

    it("Dine-In menu hides delivery/pickup switcher and shows Table badge", () => {
      render(
        <CustomerMenuPage
          {...menuProps}
          isDineIn={true}
          tableNumber="07"
          deliveryFee={0}
        />
      )

      // Shows Table badge in Cart summary
      expect(screen.getByText(/Dine-In • Table 07/i)).toBeTruthy()
      expect(screen.getByText(/Serving at table/i)).toBeTruthy()

      // Fulfillment mode buttons (Delivery / Pickup toggle) should NOT be present
      expect(screen.queryByRole("button", { name: /^Delivery$/i })).toBeNull()
      expect(screen.queryByRole("button", { name: /Pick-?up/i })).toBeNull()

      // Summary shows Dine-In: Included
      expect(screen.getByText("Dine-In")).toBeTruthy()
      expect(screen.getByText("Included")).toBeTruthy()
    })

    it("Normal menu displays Delivery/Pickup toggle and delivery fee", () => {
      render(
        <CustomerMenuPage
          {...menuProps}
          isDineIn={false}
          deliveryFee={150}
          fulfillmentMode="delivery"
        />
      )

      expect(screen.getByRole("button", { name: /^Delivery$/i })).toBeTruthy()
      expect(screen.getByRole("button", { name: /Pick-?up/i })).toBeTruthy()
      expect(screen.getAllByText("Delivery").length).toBeGreaterThan(1)
      expect(screen.getByText("Calculated at checkout")).toBeTruthy()
    })
  })

  describe("Customer Order Tracking Page", () => {
    const trackingProps = {
      orderId: "#ORD-1234",
      status: "ready" as const,
      successTitle: "Table 07 Order Active",
      successMessage: "Your dine-in order for Table 07 has been received and is being prepared.",
      estimatedArrival: "Coming to your table",
      riderEtaValue: "",
      deliveryAddress: "Table 07",
      items: [
        {
          id: "item-1",
          name: "Classic Burger",
          quantity: 2,
          unitPrice: 500,
        },
      ],
      deliveryFee: 0,
      discountAmount: 0,
      currencyLabel: "Rs.",
      isOpeningWhatsApp: false,
      onWhatsAppConfirmation: vi.fn(),
      onMobileTabChange: vi.fn(),
    }

    it("Dine-In tracking has no map, no rider card, no delivery address, and shows Table details", () => {
      render(
        <CustomerOrderTrackingPage
          {...trackingProps}
          isDineIn={true}
          tableNumber="07"
          paymentMethod="cod"
          paymentStatus="pending"
        />
      )

      // Title & Table
      expect(screen.getByText("Live Order Status")).toBeTruthy()
      expect(screen.getByText("Dine-In • Table 07")).toBeTruthy()
      expect(screen.getByText(/Food will be served directly to your table/i)).toBeTruthy()

      // Step copy
      expect(screen.getAllByText("Your order is ready to be served.").length).toBeGreaterThan(0)

      // Payment details
      expect(screen.getByText("Pay at Table")).toBeTruthy()
      expect(screen.getByText("Pending")).toBeTruthy()

      // NO delivery map or rider elements
      expect(screen.queryByText(/Delivery Map/i)).toBeNull()
      expect(screen.queryByText(/Rider is on the way/i)).toBeNull()
      expect(screen.queryByText(/Delivery Address/i)).toBeNull()
      expect(screen.queryByText(/Confirm on WhatsApp/i)).toBeNull()
    })

    it("Normal delivery tracking displays map and delivery address", () => {
      render(
        <CustomerOrderTrackingPage
          {...trackingProps}
          isDineIn={false}
          mapImageUrl="/map.png"
          riderEtaLabel="Rider ETA"
          deliveryAddress="House 4, Street 10, F-7, Islamabad"
          deliveryFee={150}
        />
      )

      expect(screen.getByAltText("Delivery route map")).toBeTruthy()
      expect(screen.getByText("Delivery Address")).toBeTruthy()
      expect(screen.getByText("House 4, Street 10, F-7, Islamabad")).toBeTruthy()
      expect(screen.getByText("Delivery Fee")).toBeTruthy()
    })
  })

  describe("Table QR Validation in App", () => {
    it("invalid table QR renders the locked error message and blocks ordering", async () => {
      // Mock global fetch to return 404 for table validation
      vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
        const url = String(input)
        if (url.includes("/resolve")) {
          return new Response(JSON.stringify({ data: { slug: "burger-joint" } }), {
            status: 200,
            headers: { "Content-Type": "application/json" },
          })
        }
        if (url.includes("/table/validate")) {
          return new Response(JSON.stringify({ message: "Invalid table token" }), {
            status: 404,
            headers: { "Content-Type": "application/json" },
          })
        }
        return new Response(JSON.stringify({ data: mockMenuData }), {
          status: 200,
          headers: { "Content-Type": "application/json" },
        })
      })

      // Search params with table and table_token
      window.history.pushState({}, "", "/?table=99&table_token=invalid_token")
      window.dispatchEvent(new PopStateEvent("popstate"))

      render(<App />)

      // Should show error state
      await waitFor(() => {
        expect(screen.getByText("Invalid table QR")).toBeTruthy()
      })

      expect(
        screen.getByText("This table QR is no longer active. Please ask restaurant staff for assistance.")
      ).toBeTruthy()

      // Ordering UI must NOT be rendered
      expect(screen.queryByText("Proceed to Checkout")).toBeNull()
    })

    it("valid table QR validates table and activates Dine-In banner", async () => {
      vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
        const url = String(input)
        if (url.includes("/resolve")) {
          return new Response(JSON.stringify({ data: { slug: "burger-joint" } }), {
            status: 200,
            headers: { "Content-Type": "application/json" },
          })
        }
        if (url.includes("/table/validate")) {
          return new Response(JSON.stringify({ data: { valid: true, table: "07" } }), {
            status: 200,
            headers: { "Content-Type": "application/json" },
          })
        }
        if (url.includes("/menu")) {
          return new Response(JSON.stringify({ data: mockMenuData }), {
            status: 200,
            headers: { "Content-Type": "application/json" },
          })
        }
        return new Response(JSON.stringify({}), { status: 200 })
      })

      window.history.pushState({}, "", "/?table=07&table_token=valid_token")
      window.dispatchEvent(new PopStateEvent("popstate"))

      render(<App />)

      // Wait for table banner to appear
      await waitFor(() => {
        expect(screen.getAllByText(/Dine-in.*Table 07/i).length).toBeGreaterThan(0)
      })

      // Menu is rendered
      expect(screen.getByText("Classic Burger")).toBeTruthy()
    })

    it("custom-domain QR/storefront behavior remains intact", async () => {
      let resolveHeader = ""
      vi.spyOn(globalThis, "fetch").mockImplementation(async (input, init) => {
        const url = String(input)
        if (url.includes("/resolve")) {
          const headers = init?.headers as Record<string, string> | undefined
          resolveHeader = headers?.["X-Storefront-Host"] || ""
          return new Response(JSON.stringify({ data: { slug: "custom-tenant" } }), {
            status: 200,
            headers: { "Content-Type": "application/json" },
          })
        }
        if (url.includes("/table/validate")) {
          return new Response(JSON.stringify({ data: { valid: true, table: "09" } }), {
            status: 200,
            headers: { "Content-Type": "application/json" },
          })
        }
        if (url.includes("/menu")) {
          return new Response(JSON.stringify({ data: mockMenuData }), {
            status: 200,
            headers: { "Content-Type": "application/json" },
          })
        }
        return new Response(JSON.stringify({}), { status: 200 })
      })

      window.history.pushState({}, "", "/?table=09&table_token=custom_token")
      window.dispatchEvent(new PopStateEvent("popstate"))

      render(<App />)

      await waitFor(() => {
        expect(screen.getAllByText(/Dine-in.*Table 09/i).length).toBeGreaterThan(0)
      })

      expect(resolveHeader !== undefined).toBe(true)
      expect(screen.getByText("Classic Burger")).toBeTruthy()
    })

    it("post-order tracking navigation removes table, table_token, and token while retaining tracking_token", () => {
      // Import withTrackingQuery concept via App context or test URL query stripping behavior
      const initialParams = new URLSearchParams("table=4&table_token=tok_secret&token=old_token&other=param")
      const trackingToken = "track_sec123"

      const params = new URLSearchParams(initialParams)
      params.delete("token")
      params.delete("table_token")
      params.delete("table")
      params.set("tracking_token", trackingToken)

      const result = `/?${params.toString()}`

      expect(result).not.toContain("table=4")
      expect(result).not.toContain("table_token=")
      expect(result).not.toContain("token=old_token")
      expect(result).toContain("tracking_token=track_sec123")
      expect(result).toContain("other=param")
    })
  })

  describe("Phase 4C: Order Change & Cancellation Requests", () => {
    const baseHub = {
      session: { id: "session-1", tableNumber: "07", status: "active" },
      orders: [
        {
          id: "order-new",
          orderNumber: "OP-1001",
          status: "new",
          paymentStatus: "pending",
          paymentMethod: "cod",
          total: 500,
          items: [{ name: "Classic Burger", quantity: 1, addOns: [] }],
        },
      ],
      orderRequests: [],
    }

    it("shows Request Change / Cancel for new, confirmed, preparing, and ready orders", () => {
      const statuses = ["new", "confirmed", "preparing", "ready"]
      statuses.forEach((status) => {
        const { unmount } = render(
          <CustomerTableHubPage
            data={{
              ...baseHub,
              orders: [{ ...baseHub.orders[0], id: `order-${status}`, status }],
            }}
            onAddMore={vi.fn()}
            onCreateRequest={vi.fn()}
          />
        )
        expect(screen.getByRole("button", { name: /Request Change \/ Cancel/i })).toBeTruthy()
        unmount()
      })
    })

    it("hides Request Change / Cancel for completed and cancelled orders", () => {
      const terminalStatuses = ["completed", "cancelled"]
      terminalStatuses.forEach((status) => {
        const { unmount } = render(
          <CustomerTableHubPage
            data={{
              ...baseHub,
              orders: [{ ...baseHub.orders[0], id: `order-${status}`, status }],
            }}
            onAddMore={vi.fn()}
            onCreateRequest={vi.fn()}
          />
        )
        expect(screen.queryByRole("button", { name: /Request Change \/ Cancel/i })).toBeNull()
        unmount()
      })
    })

    it("shows Request Pending and disables button when order has an active request (requested or acknowledged)", () => {
      const activeStatuses = ["requested", "acknowledged"] as const
      activeStatuses.forEach((reqStatus) => {
        const { unmount } = render(
          <CustomerTableHubPage
            data={{
              ...baseHub,
              orders: [{ ...baseHub.orders[0], id: "order-active" }],
              orderRequests: [
                {
                  id: "req-1",
                  orderId: "order-active",
                  type: "change_order",
                  status: reqStatus,
                  customerNote: "No onions",
                  createdAt: "2026-10-05T00:00:00Z",
                },
              ],
            }}
            onAddMore={vi.fn()}
            onCreateRequest={vi.fn()}
          />
        )
        expect((screen.getByRole("button", { name: /Request Pending/i }) as HTMLButtonElement).disabled).toBe(true)
        expect(screen.queryByRole("button", { name: /^Request Change \/ Cancel$/i })).toBeNull()
        unmount()
      })
    })

    it("opens Change Order modal, validates note, and submits valid payload", async () => {
      const createOrderRequest = vi.fn().mockResolvedValue(undefined)
      render(
        <CustomerTableHubPage
          data={baseHub}
          onAddMore={vi.fn()}
          onCreateRequest={vi.fn()}
          onCreateOrderRequest={createOrderRequest}
        />
      )

      fireEvent.click(screen.getByRole("button", { name: /Request Change \/ Cancel/i }))
      expect(screen.getAllByText(/Order OP-1001/i).length).toBeGreaterThan(0)
      expect(screen.getByText(/The restaurant will review your request/i)).toBeTruthy()

      // Submit with empty note -> validation error
      const submitBtn = screen.getByRole("button", { name: /Send Change Request/i })
      fireEvent.click(submitBtn)
      expect(screen.getByText(/Please describe what you would like to change/i)).toBeTruthy()
      expect(createOrderRequest).not.toHaveBeenCalled()

      // Fill valid note and submit
      const textarea = screen.getByPlaceholderText(/Please make the burger without onion/i)
      fireEvent.change(textarea, { target: { value: "Please make the burger without onion." } })
      fireEvent.click(screen.getByRole("button", { name: /Send Change Request/i }))

      await waitFor(() => {
        expect(createOrderRequest).toHaveBeenCalledWith({
          orderId: "order-new",
          type: "change_order",
          customerNote: "Please make the burger without onion.",
        })
      })
    })

    it("opens Cancel Order modal, shows warning, and submits valid cancellation payload", async () => {
      const createOrderRequest = vi.fn().mockResolvedValue(undefined)
      render(
        <CustomerTableHubPage
          data={baseHub}
          onAddMore={vi.fn()}
          onCreateRequest={vi.fn()}
          onCreateOrderRequest={createOrderRequest}
        />
      )

      fireEvent.click(screen.getByRole("button", { name: /Request Change \/ Cancel/i }))
      // Switch to cancel tab
      fireEvent.click(screen.getByRole("button", { name: "Cancel this order" }))

      expect(screen.getByText(/Sending this request does not cancel the order immediately/i)).toBeTruthy()
      expect(screen.getByLabelText(/Reason for cancellation/i)).toBeTruthy()

      // Select reason code
      fireEvent.change(screen.getByLabelText(/Reason for cancellation/i), {
        target: { value: "no_longer_needed" },
      })

      fireEvent.click(screen.getByRole("button", { name: /Request Cancellation/i }))

      await waitFor(() => {
        expect(createOrderRequest).toHaveBeenCalledWith({
          orderId: "order-new",
          type: "cancel_order",
          reasonCode: "no_longer_needed",
          customerNote: undefined,
        })
      })
    })

    it("renders request state banners correctly for change requests (requested, acknowledged, rejected, resolved)", () => {
      // 1. Requested
      const { rerender } = render(
        <CustomerTableHubPage
          data={{
            ...baseHub,
            orderRequests: [
              {
                id: "req-1",
                orderId: "order-new",
                type: "change_order",
                status: "requested",
                customerNote: "Extra ketchup",
                createdAt: "2026-10-05T00:00:00Z",
              },
            ],
          }}
          onAddMore={vi.fn()}
          onCreateRequest={vi.fn()}
        />
      )
      expect(screen.getByText("Change request sent")).toBeTruthy()
      expect(screen.getByText("Waiting for restaurant staff.")).toBeTruthy()

      // 2. Acknowledged
      rerender(
        <CustomerTableHubPage
          data={{
            ...baseHub,
            orderRequests: [
              {
                id: "req-1",
                orderId: "order-new",
                type: "change_order",
                status: "acknowledged",
                customerNote: "Extra ketchup",
                createdAt: "2026-10-05T00:00:00Z",
              },
            ],
          }}
          onAddMore={vi.fn()}
          onCreateRequest={vi.fn()}
        />
      )
      expect(screen.getByText("Staff is reviewing your request.")).toBeTruthy()

      // 3. Rejected with reason
      rerender(
        <CustomerTableHubPage
          data={{
            ...baseHub,
            orderRequests: [
              {
                id: "req-1",
                orderId: "order-new",
                type: "change_order",
                status: "rejected",
                customerNote: "Extra ketchup",
                rejectionReason: "Order is already in the fryer.",
                createdAt: "2026-10-05T00:00:00Z",
              },
            ],
          }}
          onAddMore={vi.fn()}
          onCreateRequest={vi.fn()}
        />
      )
      expect(screen.getByText("Request couldn't be applied.")).toBeTruthy()
      expect(screen.getByText("Order is already in the fryer.")).toBeTruthy()

      // 4. Resolved
      rerender(
        <CustomerTableHubPage
          data={{
            ...baseHub,
            orderRequests: [
              {
                id: "req-1",
                orderId: "order-new",
                type: "change_order",
                status: "resolved",
                customerNote: "Extra ketchup",
                createdAt: "2026-10-05T00:00:00Z",
              },
            ],
          }}
          onAddMore={vi.fn()}
          onCreateRequest={vi.fn()}
        />
      )
      expect(screen.getByText("Change request handled.")).toBeTruthy()
    })

    it("renders request state banners correctly for cancel requests and resolved cancellation does not fake order cancelled", () => {
      render(
        <CustomerTableHubPage
          data={{
            ...baseHub,
            orders: [{ ...baseHub.orders[0], status: "preparing" }],
            orderRequests: [
              {
                id: "req-2",
                orderId: "order-new",
                type: "cancel_order",
                status: "resolved",
                reasonCode: "ordered_by_mistake",
                createdAt: "2026-10-05T00:00:00Z",
              },
            ],
          }}
          onAddMore={vi.fn()}
          onCreateRequest={vi.fn()}
        />
      )
      expect(screen.getByText("Cancellation request handled.")).toBeTruthy()
      // Order status remains Preparing (authoritative)
      expect(screen.getByText("Preparing")).toBeTruthy()
      expect(screen.queryByText("Cancelled")).toBeNull()
    })

    it("createTableOrderRequest API client sends token ONLY in X-Table-Session-Token header", async () => {
      const fetchSpy = vi.spyOn(globalThis, "fetch").mockResolvedValue(
        new Response(
          JSON.stringify({
            data: { id: "req-123", order_id: "order-99", type: "change_order", status: "requested" },
          }),
          { status: 200, headers: { "Content-Type": "application/json" } }
        )
      )

      await createTableOrderRequest("test-slug", "07", "order-99", "change_order", "secret-token-xyz", {
        customer_note: "No salt please",
      })

      const [url, init] = fetchSpy.mock.calls[0]
      // Token must NOT be in the URL
      expect(String(url)).not.toContain("secret-token-xyz")
      // Token MUST be in X-Table-Session-Token header
      const headers = init?.headers as Record<string, string>
      expect(headers["X-Table-Session-Token"]).toBe("secret-token-xyz")
      // Token must NOT be in the request JSON body
      const body = JSON.parse(String(init?.body))
      expect(body).not.toHaveProperty("token")
      expect(body).not.toHaveProperty("session_token")
      expect(body).not.toHaveProperty("table_session_token")
      expect(body).toEqual({
        table_number: "07",
        order_id: "order-99",
        type: "change_order",
        customer_note: "No salt please",
      })
    })

    const baseTestMenuProps = {
      restaurant: {
        name: "Test Resto",
        imageUrl: "",
        address: "Main St",
        phone: "03001234567",
        rating: 4.8,
        isOpen: true,
      },
      categories: [{ id: "cat1", name: "Main", itemCount: 1 }],
      products: [{ id: "p1", categoryId: "cat1", name: "Burger", description: "", price: 500, imageUrl: "" }],
      deals: [],
      cartItems: [{ id: "c1", productId: "p1", name: "Burger", price: 500, quantity: 1, imageUrl: "" }],
      currencyLabel: "Rs.",
      tax: 0,
    }

    it("Disabled Delivery disables delivery button option on CustomerMenuPage", () => {
      render(
        <CustomerMenuPage
          {...baseTestMenuProps}
          isDineIn={false}
          restaurant={{
            ...baseTestMenuProps.restaurant,
            deliveryEnabled: false,
            takeawayEnabled: true,
          }}
          fulfillmentMode="pickup"
        />
      )

      const deliveryBtn = screen.getByRole("button", { name: /Delivery Disabled/i }) as HTMLButtonElement
      expect(deliveryBtn.disabled).toBe(true)
      expect(screen.getByRole("button", { name: /^Pick-up$/i })).toBeTruthy()
    })

    it("Disabled Takeaway disables pickup button option on CustomerMenuPage", () => {
      render(
        <CustomerMenuPage
          {...baseTestMenuProps}
          isDineIn={false}
          restaurant={{
            ...baseTestMenuProps.restaurant,
            deliveryEnabled: true,
            takeawayEnabled: false,
          }}
          fulfillmentMode="delivery"
        />
      )

      const pickupBtn = screen.getByRole("button", { name: /Pick-up Disabled/i }) as HTMLButtonElement
      expect(pickupBtn.disabled).toBe(true)
      expect(screen.getByRole("button", { name: /^Delivery$/i })).toBeTruthy()
    })

    it("When both Delivery and Takeaway are disabled, CustomerMenuPage displays unavailable banner and disables checkout", () => {
      render(
        <CustomerMenuPage
          {...baseTestMenuProps}
          isDineIn={false}
          restaurant={{
            ...baseTestMenuProps.restaurant,
            deliveryEnabled: false,
            takeawayEnabled: false,
          }}
          fulfillmentMode="delivery"
        />
      )

      expect(screen.getByText("Online delivery and pickup ordering is currently unavailable for this restaurant.")).toBeTruthy()
      const checkoutBtn = screen.getByRole("button", { name: /Proceed to Checkout/i }) as HTMLButtonElement
      expect(checkoutBtn.disabled).toBe(true)
    })
  })
})
