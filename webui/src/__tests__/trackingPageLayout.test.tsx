import { afterEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react"
import type { ComponentProps } from "react"
import { CustomerOrderTrackingPage, type OrderTrackingStatus } from "../features/storefront/customer-order-tracking-page"

const items = [
  { id: "a", name: "Classic Burger", quantity: 2, unitPrice: 500 },
  { id: "b", name: "Masala Fries", quantity: 1, unitPrice: 250 },
]

/** The step the page marks as the current one, and how many steps are ticked. */
function progress(status: OrderTrackingStatus, props: Partial<ComponentProps<typeof CustomerOrderTrackingPage>> = {}) {
  cleanup()
  render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" status={status} {...props} />)
  const list = screen.getByRole("list", { name: "Order status" })
  const current = list.querySelector('[aria-current="step"]')?.closest("li")?.querySelector("h3")?.textContent ?? null
  const done = list.querySelectorAll("svg").length
  return { current: current?.replace(" (current status)", "") ?? null, done, list }
}

describe("order tracking page layout", () => {
  afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
  })

  it("shows exactly one progress display (the Order Tracking list) and it follows the status", () => {
    for (const status of ["pending_confirmation", "confirmed", "preparing", "ready", "completed", "cancelled"] as const) {
      progress(status)
      expect(screen.queryByRole("progressbar")).toBeNull()
      expect(screen.getAllByRole("list", { name: /order status/i })).toHaveLength(1)
    }
    expect(progress("pending_confirmation").current).toBe("Order received")
    expect(progress("confirmed").current).toBe("Confirmed")
    expect(progress("preparing").current).toBe("Being prepared")
    expect(progress("ready").current).toBe("Ready to collect")
    expect(progress("completed").current).toBe("Collected")
    expect(progress("unknown").current).toBe("Order status unavailable")
    expect(progress("cancelled").list.textContent).toContain("Order cancelled")
  })

  it("a completed order ticks every step and says so explicitly, for every order type", () => {
    for (const mode of ["pickup", "delivery"] as const) {
      const { done } = progress("completed", { fulfillmentMode: mode })
      expect(done).toBe(5)
      expect(screen.getByTestId("next-step").textContent).toMatch(/Enjoy your meal/)
    }
    expect(progress("completed", { isDineIn: true, tableNumber: "4" }).done).toBe(5)
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Order served")
    expect(screen.getByText("Served. Enjoy your meal.")).toBeTruthy()
  })

  it("dine-in wording: received, confirmed, being prepared, ready to serve, served, and never delivery words", () => {
    for (const status of ["pending_confirmation", "preparing", "ready", "completed"] as const) {
      const { list } = progress(status, { isDineIn: true, tableNumber: "4" })
      const labels = Array.from(list.querySelectorAll("h3")).map((h) => h.textContent?.replace(" (current status)", ""))
      expect(labels).toEqual(["Order received", "Confirmed", "Being prepared", "Ready to serve", "Served"])
      expect(document.body.textContent).not.toMatch(/Ready for delivery|Delivered/)
    }
  })

  it("a completed dine-in order with payment pending says to pay at the table", () => {
    progress("completed", { isDineIn: true, tableNumber: "4", paymentMethod: "cod", paymentStatus: "pending" })
    expect(screen.getByRole("region", { name: "Payment" }).textContent).toContain("Pay at the table when you are ready")
    progress("completed", { isDineIn: true, tableNumber: "4", paymentMethod: "cod", paymentStatus: "paid" })
    expect(screen.getByRole("region", { name: "Payment" }).textContent).not.toContain("Pay at the table when you are ready")
  })

  it("keeps the status column first and the summary, total and payment together in the other column", () => {
    progress("preparing", { paymentMethod: "cod", paymentStatus: "pending" })
    const tracking = screen.getByRole("list", { name: "Order status" })
    const summary = screen.getByRole("region", { name: "Order Summary" })
    const right = summary.parentElement as HTMLElement
    const left = screen.getByRole("heading", { level: 1 }).closest("header")!.parentElement as HTMLElement
    expect(right).not.toBe(left)
    expect(left.contains(tracking)).toBe(true)
    expect(left.contains(summary)).toBe(false)
    expect(right.contains(screen.getByRole("region", { name: "Order total" }))).toBe(true)
    expect(right.contains(screen.getByRole("region", { name: "Payment" }))).toBe(true)
    expect(left.compareDocumentPosition(right) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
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

  it("a rejected order shows the restaurant's reason, or a clear line when none was given", () => {
    render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" status="cancelled" cancellationReason="Too busy right now" />)
    expect(screen.getByTestId("cancellation-reason").textContent).toBe("Reason: Too busy right now")
    cleanup()
    render(<CustomerOrderTrackingPage isDineIn items={items} orderId="#OP-9" status="cancelled" />)
    expect(screen.getByTestId("cancellation-reason").textContent).toBe("The restaurant could not accept this order.")
    cleanup()
    render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" status="preparing" />)
    expect(screen.queryByTestId("cancellation-reason")).toBeNull()
  })
})
