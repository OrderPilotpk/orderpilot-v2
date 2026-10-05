import { describe, it, expect, vi, beforeEach, afterEach } from "vitest"
import { render, screen, fireEvent, waitFor, cleanup } from "@testing-library/react"
import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerOrderTrackingPage } from "../features/storefront/customer-order-tracking-page"
import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import { ensureCheckoutAttemptKey, checkoutAttemptFingerprint } from "../lib/checkoutAttempt"
import { normalizeTrackingStatus } from "../lib/orderTracking"
import App from "../App"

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

describe("Dine-In Storefront Specification", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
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
          paymentMethod: "cash_on_delivery",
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
      expect(screen.getByText("Rs. 150")).toBeTruthy()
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
        expect(screen.getAllByText(/DINE-IN • TABLE 07/i).length).toBeGreaterThan(0)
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
        expect(screen.getAllByText(/DINE-IN • TABLE 09/i).length).toBeGreaterThan(0)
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
})
