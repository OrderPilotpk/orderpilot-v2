import { describe, expect, it } from "vitest"
import { render, screen, cleanup } from "@testing-library/react"
import { afterEach } from "vitest"
import { nextStepLine, paymentWaitCopy, trackingHeading, trackingMessage, trackingStepsFor } from "../features/storefront/trackingCopy"
import { CustomerOrderTrackingPage } from "../features/storefront/customer-order-tracking-page"

const modes = ["delivery", "pickup", "dine_in"] as const

describe("tracking wording by order type", () => {
  it("every order type has the same five stages in the same order", () => {
    for (const mode of modes) {
      expect(trackingStepsFor(mode).map((s) => s.id)).toEqual(["pending_confirmation", "confirmed", "preparing", "ready", "completed"])
    }
  })

  it("the last two stages say what that kind of order actually is", () => {
    const labels = (mode: (typeof modes)[number]) => trackingStepsFor(mode).slice(3).map((s) => s.label)
    expect(labels("delivery")).toEqual(["Ready for delivery", "Delivered"])
    expect(labels("pickup")).toEqual(["Ready to collect", "Collected"])
    expect(labels("dine_in")).toEqual(["Ready to serve", "Served"])
  })

  it("never says a pickup order is on its way, or a delivery order is waiting at the counter", () => {
    expect(nextStepLine("ready", "pickup")).toMatch(/Collect it at the counter/)
    expect(nextStepLine("ready", "pickup")).not.toMatch(/on its way/)
    expect(nextStepLine("ready", "delivery")).toMatch(/on its way/)
    expect(nextStepLine("ready", "delivery")).not.toMatch(/counter/)
    expect(nextStepLine("ready", "dine_in")).toMatch(/your table/)
  })

  it("headings and final messages follow the order type, and cancellation is the same for all", () => {
    expect(trackingHeading("completed", "delivery", "x")).toBe("Order delivered")
    expect(trackingHeading("completed", "pickup", "x")).toBe("Order collected")
    expect(trackingHeading("completed", "dine_in", "x")).toBe("Order served")
    expect(trackingHeading("cancelled", "pickup", "x")).toBe("Order cancelled")
    expect(trackingHeading("pending_confirmation", "pickup", "Order Received")).toBe("Order Received")
    expect(trackingMessage("completed", "pickup", "x")).toBe("You have collected this order.")
    expect(trackingMessage("preparing", "delivery", "Your order has been placed successfully.")).toBe("Your order has been placed successfully.")
  })

  it("an unknown order type is treated as delivery, as before", () => {
    expect(trackingStepsFor(undefined)[4].label).toBe("Delivered")
    expect(nextStepLine("completed", null)).toMatch(/delivered/)
  })

  it("has a line for every status the page can show, and none for an unknown one", () => {
    for (const status of ["pending_confirmation", "confirmed", "preparing", "ready", "completed", "cancelled"]) {
      expect(nextStepLine(status, "delivery")).toBeTruthy()
    }
    expect(nextStepLine("unknown", "delivery")).toBeNull()
  })
})

describe("tracking page uses the wording for its order type", () => {
  afterEach(() => cleanup())

  it("a finished pickup order reads Collected, not a generic Completed", () => {
    render(<CustomerOrderTrackingPage fulfillmentMode="pickup" orderId="#P-1" status="completed" items={[]} />)
    expect(screen.getByRole("heading", { name: "Order collected" })).toBeTruthy()
    expect(screen.getByText("Collected")).toBeTruthy()
    expect(screen.queryByText("Delivered")).toBeNull()
  })

  it("a delivery order that is ready says it is ready for delivery", () => {
    render(<CustomerOrderTrackingPage fulfillmentMode="delivery" orderId="#D-1" status="ready" items={[]} />)
    expect(screen.getByRole("heading", { name: "Ready for delivery" })).toBeTruthy()
    expect(screen.getByTestId("next-step").textContent).toMatch(/on its way/)
  })
})

describe("a web order that is waiting on its payment", () => {
  afterEach(() => cleanup())

  const render1 = (paymentStatus: string, extra: Record<string, unknown> = {}) =>
    render(
      <CustomerOrderTrackingPage
        fulfillmentMode="delivery" orderId="#W-1" status="pending_confirmation" items={[]}
        paymentMethod="jazzcash" paymentStatus={paymentStatus}
        successTitle="Order Received" successMessage="Your order has been placed successfully." {...extra}
      />,
    )

  it("does not say the order was received or placed successfully", () => {
    const wording: Array<[string, string]> = [
      ["awaiting_receipt", "Waiting for your payment"],
      ["verification_pending", "We are checking your payment"],
      ["rejected", "Payment needs to be sent again"],
    ]
    for (const [paymentStatus, title] of wording) {
      cleanup()
      render1(paymentStatus)
      expect(screen.getByRole("heading", { level: 1 }).textContent).toBe(title)
      expect(document.body.textContent).not.toMatch(/Order Received|Order placed|placed successfully|You will see it confirmed here/)
      expect(screen.queryByTestId("next-step")).toBeNull()
      expect(screen.getByRole("list", { name: "Order status" }).querySelector('[aria-current="step"]')).toBeNull()
    }
  })

  it("keeps the normal wording for cash, a verified payment and every other status", () => {
    render1("paid")
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Order Received")
    cleanup()
    render(<CustomerOrderTrackingPage fulfillmentMode="delivery" orderId="#W-2" status="pending_confirmation" items={[]} paymentMethod="cod" paymentStatus="pending" successTitle="Order Received" />)
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Order Received")
    expect(paymentWaitCopy("preparing", "awaiting_receipt")).toBeNull()
    expect(paymentWaitCopy("cancelled", "rejected")).toBeNull()
  })

  it("a cancelled order says it was cancelled once, then only what to do", () => {
    render(<CustomerOrderTrackingPage fulfillmentMode="delivery" orderId="#W-3" status="cancelled" items={[]} />)
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Order cancelled")
    expect(screen.getByTestId("next-step").textContent).toBe("Please call the restaurant if you have any questions.")
    const header = screen.getByRole("heading", { level: 1 }).closest("header")!
    expect((header.textContent ?? "").match(/cancelled/gi)).toHaveLength(2) // the heading and "cancelled by the restaurant"
  })
})
