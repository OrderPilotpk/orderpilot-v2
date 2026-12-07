import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import App from "../App"
import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CHECKOUT_DRAFT_TTL_MS, checkoutDraftKey, loadCheckoutDraft, saveCheckoutDraft } from "../lib/checkoutDraft"
import { isAcceptablePhone } from "../lib/phone"

const items = [{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]

describe("phone check", () => {
  it("catches obvious junk and accepts every shape the server accepts", () => {
    for (const bad of ["", "   ", "abc", "12345", "0300-12", "1111111111111111"]) expect(isAcceptablePhone(bad), bad).toBe(false)
    for (const good of ["03001234567", "0300 1234567", "+92 300 1234567", "923001234567", "3001234567", "+92 0300 1234567", "0300-123-4567", "92211234567", "TEST-1", "table-4"]) {
      expect(isAcceptablePhone(good), good).toBe(true)
    }
  })
})

describe("checkout draft storage", () => {
  beforeEach(() => window.localStorage.clear())

  it("saves, merges and removes fields", () => {
    saveCheckoutDraft("pizza", { mode: "pickup", fullName: "Ali" })
    saveCheckoutDraft("pizza", { phone: "0300 1234567", note: "no onions" })
    expect(loadCheckoutDraft("pizza")).toEqual({ mode: "pickup", fullName: "Ali", phone: "0300 1234567", note: "no onions" })
    saveCheckoutDraft("pizza", { note: "" })
    expect(loadCheckoutDraft("pizza")?.note).toBeUndefined()
    expect(loadCheckoutDraft("other")).toBeNull()
  })

  it("never trusts what it reads: junk, wrong types, odd modes and old drafts", () => {
    const key = checkoutDraftKey("pizza")
    window.localStorage.setItem(key, "not json")
    expect(loadCheckoutDraft("pizza")).toBeNull()
    expect(window.localStorage.getItem(key)).toBeNull()

    window.localStorage.setItem(key, JSON.stringify({ savedAt: Date.now(), mode: "dine_in", fullName: 5, phone: { x: 1 }, note: "x".repeat(900) }))
    expect(loadCheckoutDraft("pizza")).toEqual({ note: "x".repeat(500) })

    window.localStorage.setItem(key, JSON.stringify({ savedAt: Date.now() - CHECKOUT_DRAFT_TTL_MS - 1000, fullName: "Ali" }))
    expect(loadCheckoutDraft("pizza")).toBeNull()

    window.localStorage.setItem(key, JSON.stringify(["a"]))
    expect(loadCheckoutDraft("pizza")).toBeNull()
  })
})

describe("the checkout page keeps what was typed", () => {
  beforeEach(() => window.localStorage.clear())
  afterEach(cleanup)

  it("restores name, phone and note after a refresh, and saves them as they are typed", () => {
    saveCheckoutDraft("pizza", { fullName: "Ali Khan", phone: "03001234567", note: "ring the bell" })
    render(<CustomerCheckoutPage draftSlug="pizza" fulfillmentMode="delivery" items={items} />)
    // Saved contact details show as the compact row; Edit opens the fields.
    fireEvent.click(screen.getByRole("button", { name: "Edit contact details" }))
    expect((screen.getByLabelText(/full name/i) as HTMLInputElement).value).toBe("Ali Khan")
    expect((screen.getByLabelText(/phone/i) as HTMLInputElement).value).toBe("03001234567")
    expect((screen.getByLabelText(/note/i) as HTMLTextAreaElement).value).toBe("ring the bell")

    fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Sara" } })
    expect(loadCheckoutDraft("pizza")?.fullName).toBe("Sara")
  })

  it("a table order neither reads nor writes the web draft", () => {
    saveCheckoutDraft("pizza", { fullName: "Web Customer", phone: "03001234567" })
    render(<CustomerCheckoutPage draftSlug="pizza" isDineIn fulfillmentMode="dine_in" items={items} tableNumber="4" />)
    expect((screen.getByLabelText(/name/i) as HTMLInputElement).value).toBe("")
    fireEvent.change(screen.getByLabelText(/name/i), { target: { value: "Table Guest" } })
    expect(loadCheckoutDraft("pizza")?.fullName).toBe("Web Customer")
  })

  it("does not keep anything when no restaurant is given", () => {
    render(<CustomerCheckoutPage fulfillmentMode="delivery" items={items} />)
    fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Ali" } })
    expect(window.localStorage.length).toBe(0)
  })
})

describe("checkout validation and inline order errors", () => {
  afterEach(cleanup)

  const fill = (phone: string) => {
    fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: phone } })
  }

  it("refuses an obviously wrong phone number before sending, and sends a good one", () => {
    const onPlaceOrder = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} onPlaceOrder={onPlaceOrder} />)
    fill("abc")
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))
    expect(onPlaceOrder).not.toHaveBeenCalled()
    expect(screen.getByText("Enter a valid phone number, for example 0300 1234567.")).toBeTruthy()

    fill("0300 1234567")
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))
    expect(onPlaceOrder).toHaveBeenCalledTimes(1)
  })

  it("shows the order error next to the button as an alert and dismisses it when the customer edits", () => {
    const dismiss = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} onDismissOrderError={dismiss} orderError="Enter a valid phone number." />)
    const box = screen.getByTestId("order-error")
    expect(box.querySelector('[role="alert"]')).toBeTruthy()
    expect(box.textContent).toContain("Enter a valid phone number.")
    fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Ali" } })
    expect(dismiss).toHaveBeenCalled()
  })
})

describe("the app: refresh and server refusals", () => {
  const menu = {
    restaurant: {
      id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true,
      deliveryFee: 150, deliveryEnabled: true, takeawayEnabled: true, address: "x", phone: "0300", rating: 4.5,
      imageUrl: null, heroImageUrl: null, paymentMethods: [{ code: "cod", name: "Cash on Delivery" }],
    },
    categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
    products: [{ id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "d", price: 500, imageUrl: null }],
    deals: [],
  }
  const json = (data: unknown, status = 200) => new Response(JSON.stringify({ data }), { status, headers: { "Content-Type": "application/json" } })

  beforeEach(() => {
    vi.restoreAllMocks()
    window.localStorage.clear()
    window.sessionStorage.clear()
  })
  afterEach(cleanup)

  function mockServer(webOrder?: () => Response) {
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      if (url.includes("/resolve")) return json({ slug: "burger-joint" })
      if (url.includes("/delivery-quote")) return json({ fee: 100, area: "Area", minimumOrder: null })
      if (url.includes("/web-orders")) return webOrder ? webOrder() : json({})
      if (url.includes("/menu")) return json(menu)
      return json({})
    })
  }

  it("a refresh on the checkout page keeps Pick-up, the name, the phone and the note", async () => {
    mockServer()
    window.history.pushState({}, "", "/")
    const first = render(<App />)
    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.click(await screen.findByRole("button", { name: "Pick-up" }))
    fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Ali Khan" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
    fireEvent.change(screen.getByLabelText(/note/i), { target: { value: "ring the bell" } })
    first.unmount() // the refresh

    window.history.pushState({}, "", "/checkout")
    render(<App />)
    const pickup = await screen.findByRole("button", { name: "Pick-up" })
    await waitFor(() => expect(pickup.getAttribute("aria-pressed")).toBe("true"))
    fireEvent.click(screen.getByRole("button", { name: "Edit contact details" }))
    expect((screen.getByLabelText(/full name/i) as HTMLInputElement).value).toBe("Ali Khan")
    expect((screen.getByLabelText(/phone/i) as HTMLInputElement).value).toBe("03001234567")
    expect((screen.getByLabelText(/note/i) as HTMLTextAreaElement).value).toBe("ring the bell")
  })

  it("a server refusal of the phone shows inline, never in a browser box, and clears when the customer edits", async () => {
    const alertSpy = vi.spyOn(window, "alert").mockImplementation(() => undefined)
    mockServer(() => new Response(JSON.stringify({ error: { code: "CUSTOMER_PHONE_INVALID", message: "Enter a valid phone number." } }), { status: 422, headers: { "Content-Type": "application/json" } }))
    window.history.pushState({}, "", "/")
    render(<App />)
    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.click(await screen.findByRole("button", { name: "Pick-up" }))
    fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "0300 1234567" } })
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))

    const box = await screen.findByTestId("order-error")
    expect(box.textContent).toContain("Enter a valid phone number.")
    expect(alertSpy).not.toHaveBeenCalled()

    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "0300 7654321" } })
    await waitFor(() => expect(screen.queryByTestId("order-error")).toBeNull())
  })
})
