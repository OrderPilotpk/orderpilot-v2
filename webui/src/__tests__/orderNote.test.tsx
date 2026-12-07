import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { checkoutAttemptFingerprint, ensureCheckoutAttemptKey } from "../lib/checkoutAttempt"
import App from "../App"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

const items = [{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]
const NOTE_LABEL = "Note for the restaurant (optional)"

describe("Order note (checkout page)", () => {
  afterEach(cleanup)

  function fillAndSubmit(onPlaceOrder: (payload: { notes: string }) => void, note?: string) {
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} onPlaceOrder={onPlaceOrder} />)
    fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
    if (note !== undefined) {
      fireEvent.change(screen.getByLabelText(NOTE_LABEL), { target: { value: note } })
    }
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))
  }

  it("passes the note to onPlaceOrder", () => {
    const onPlaceOrder = vi.fn()
    fillAndSubmit(onPlaceOrder, "  no onions, ring the bell ")
    expect(onPlaceOrder).toHaveBeenCalledWith(expect.objectContaining({ notes: "no onions, ring the bell" }))
  })

  it("passes an empty note when none was typed", () => {
    const onPlaceOrder = vi.fn()
    fillAndSubmit(onPlaceOrder)
    expect(onPlaceOrder).toHaveBeenCalledWith(expect.objectContaining({ notes: "" }))
  })

  it("limits the note to 500 characters and shows a live counter", () => {
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} />)
    const box = screen.getByLabelText(NOTE_LABEL) as HTMLTextAreaElement
    expect(box.maxLength).toBe(500)
    expect(box.placeholder).toBe("e.g. no onions, ring the bell")
    fireEvent.change(box, { target: { value: "abc" } })
    expect(screen.getByText("3/500")).toBeTruthy()
  })
})

describe("Order note (checkout attempt fingerprint)", () => {
  const base = {
    tableNumber: "web-storefront",
    tableToken: "",
    customerName: "Ali",
    customerPhone: "0300",
    paymentMethod: "cod",
    items: [{ menu_item_id: "p1", quantity: 1, expected_unit_price: 500 }],
  }

  it("editing the note starts a new idempotency attempt", () => {
    const first = ensureCheckoutAttemptKey({ fingerprint: null, idempotencyKey: null }, { ...base, notes: "no onions" })
    const same = ensureCheckoutAttemptKey(first, { ...base, notes: "no onions" })
    expect(same.idempotencyKey).toBe(first.idempotencyKey)
    const edited = ensureCheckoutAttemptKey(first, { ...base, notes: "no onions, extra spicy" })
    expect(edited.idempotencyKey).not.toBe(first.idempotencyKey)
  })

  it("an absent note does not change the fingerprint of existing orders", () => {
    expect(checkoutAttemptFingerprint({ ...base, notes: undefined })).toBe(checkoutAttemptFingerprint(base))
  })
})

describe("Order note (sent to the API)", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    window.localStorage.clear()
    window.sessionStorage.clear()
  })
  afterEach(cleanup)

  async function placeOrder(note?: string) {
    let body: Record<string, unknown> | null = null
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input, init) => {
      const url = String(input)
      const json = (data: unknown, status = 200) =>
        new Response(JSON.stringify({ data }), { status, headers: { "Content-Type": "application/json" } })
      if (url.includes("/resolve")) return json({ slug: "burger-joint" })
      if (url.includes("/delivery-quote")) return json({ fee: 100, area: "Area", minimumOrder: null })
      if (url.includes("/web-orders")) {
        body = JSON.parse(String(init?.body))
        return json({ id: "o1", orderNumber: "OP-1", status: "new", trackingToken: "tok" }, 201)
      }
      if (url.includes("/menu")) {
        return json({
          restaurant: {
            id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true,
            deliveryFee: 150, deliveryEnabled: true, takeawayEnabled: true, address: "x", phone: "0300", rating: 4.5,
            imageUrl: null, heroImageUrl: null,
          },
          categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
          products: [{ id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "d", price: 500, imageUrl: null }],
          deals: [],
        })
      }
      return json({})
    })
    window.history.pushState({}, "", "/")
    render(<App />)
    const add = await screen.findByLabelText("Add Classic Burger to cart")
    fireEvent.click(add)
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.change(await screen.findByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
    fireEvent.change(screen.getByPlaceholderText("Street, Sector, Apartment/House No."), { target: { value: "House 1, Street 2" } })
    if (note !== undefined) fireEvent.change(screen.getByLabelText(NOTE_LABEL), { target: { value: note } })
    await waitFor(() => expect((screen.getByRole("button", { name: /Place Order/i }) as HTMLButtonElement).disabled).toBe(false))
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))
    await waitFor(() => expect(body).not.toBeNull())
    return body as unknown as Record<string, unknown>
  }

  it("sends notes when the customer wrote one", async () => {
    const body = await placeOrder("no onions, ring the bell")
    expect(body.notes).toBe("no onions, ring the bell")
  })

  it("omits notes when empty", async () => {
    const body = await placeOrder()
    expect("notes" in body).toBe(false)
  })
})
