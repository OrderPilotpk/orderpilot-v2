import { afterEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react"
import { CustomerOrderTrackingPage, type OrderTrackingStatus } from "../features/storefront/customer-order-tracking-page"

const items = [
  { id: "a", name: "Classic Burger", quantity: 2, unitPrice: 500 },
  { id: "b", name: "Masala Fries", quantity: 1, unitPrice: 250 },
]

function filled(status: OrderTrackingStatus) {
  cleanup()
  render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" status={status} />)
  return Number(screen.getByRole("progressbar", { name: "Order progress" }).getAttribute("aria-valuenow"))
}

describe("order tracking page layout", () => {
  afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
  })

  it("the progress line follows the status", () => {
    expect(filled("pending_confirmation")).toBe(1)
    expect(filled("confirmed")).toBe(2)
    expect(filled("preparing")).toBe(3)
    expect(filled("ready")).toBe(4)
    expect(filled("completed")).toBe(4)
    expect(filled("unknown")).toBe(0)
    expect(filled("cancelled")).toBe(4)
    expect(document.querySelectorAll('[data-filled="true"]').length).toBe(4)
  })

  it("the Copy button copies the order reference", async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } })
    render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" status="confirmed" />)
    expect(screen.getByTestId("order-reference").textContent).toBe("#OP-9")
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Copy order reference" }))
    })
    expect(writeText).toHaveBeenCalledWith("#OP-9")
    expect(screen.getByRole("button", { name: "Order reference copied" })).toBeTruthy()
  })

  it("a pick-up order says Take Away and a dine-in order says Table Order with its table", () => {
    render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" status="confirmed" />)
    const details = screen.getByRole("region", { name: "Order details" })
    expect(within(details).getByText("Take Away")).toBeTruthy()
    cleanup()
    render(<CustomerOrderTrackingPage isDineIn items={items} orderId="#OP-9" status="confirmed" tableNumber="12" />)
    const dineDetails = screen.getByRole("region", { name: "Order details" })
    expect(within(dineDetails).getByText("Table Order")).toBeTruthy()
    expect(within(dineDetails).getByText("Table 12")).toBeTruthy()
  })

  it("lists the order lines, the item count and the totals", () => {
    render(<CustomerOrderTrackingPage currencyLabel="Rs." deliveryFee={150} fulfillmentMode="delivery" items={items} orderId="#OP-9" status="preparing" totalAmount={1400} />)
    const summary = screen.getByRole("region", { name: "Order Summary" })
    expect(within(summary).getByText("3 items")).toBeTruthy()
    expect(within(summary).getByText("Classic Burger")).toBeTruthy()
    expect(within(summary).getByText("Rs. 1,000")).toBeTruthy()
    expect(within(summary).getByText("Masala Fries")).toBeTruthy()
    const total = screen.getByRole("region", { name: "Order total" })
    expect(within(total).getByText("Rs. 1,250")).toBeTruthy()
    expect(within(total).getByText("Rs. 150")).toBeTruthy()
    expect(within(total).getByText("Rs. 1,400")).toBeTruthy()
  })

  it("Need help links call and WhatsApp the restaurant, and only when the numbers exist", () => {
    render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" restaurantName="Burger Barn" restaurantPhone="+92 300 1234567" restaurantWhatsapp="+92 300 7654321" status="ready" />)
    const help = screen.getByRole("region", { name: "Need help?" })
    expect(within(help).getByRole("link", { name: /Call Burger Barn/ }).getAttribute("href")).toBe("tel:+923001234567")
    expect(within(help).getByRole("link", { name: /WhatsApp/ }).getAttribute("href")).toBe("https://wa.me/923007654321")
    cleanup()
    render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" status="ready" />)
    expect(screen.queryByRole("region", { name: "Need help?" })).toBeNull()
  })

  it("the Payment card shows the method, the status and the amount", () => {
    render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" paymentMethod="cod" paymentStatus="pending" status="confirmed" totalAmount={1250} />)
    const payment = screen.getByRole("region", { name: "Payment" })
    expect(within(payment).getByText("Pay at pickup")).toBeTruthy()
    expect(within(payment).getByText("Rs. 1,250")).toBeTruthy()
    expect(payment.textContent).toContain("Pending")
  })
})
