import { act, fireEvent, render, screen } from "@testing-library/react"
import { describe, expect, it, vi } from "vitest"
import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerOrderTrackingPage } from "../features/storefront/customer-order-tracking-page"

const items = [{ id: "platter", name: "Family Platter", imageUrl: "", quantity: 1, unitPrice: 1760 }]

describe("web delivery quote pricing", () => {
  it("replaces the catalog default with the latest Latifabad quote and invalidates stale quotes", async () => {
    vi.useFakeTimers()
    const quote = vi.fn((address: string) => Promise.resolve({ fee: address.includes("latifabad") ? 100 : 200 }))
    render(<CustomerCheckoutPage items={items} currencyLabel="Rs." deliveryFee={200} onDeliveryQuote={quote} />)
    const address = screen.getByLabelText(/delivery address/i)
    fireEvent.change(address, { target: { value: "House 456/c unit 5 latifabad hyderabad" } })
    await act(async () => { await vi.advanceTimersByTimeAsync(350) })
    expect(screen.getByText("Rs. 100")).toBeTruthy()
    expect(screen.getByText("Rs. 1,860")).toBeTruthy()

    fireEvent.change(address, { target: { value: "Unmatched neighbourhood" } })
    expect(screen.queryByText("Rs. 100")).toBeNull()
    await act(async () => { await vi.advanceTimersByTimeAsync(350) })
    expect(screen.getByText("Rs. 200")).toBeTruthy()
    expect(screen.getByText("Rs. 1,960")).toBeTruthy()
    vi.useRealTimers()
  })

  it("renders persisted delivery and pickup tracking values without false confirmation or ETA", () => {
    const { rerender } = render(<CustomerOrderTrackingPage orderId="#WEB-1" status="pending_confirmation" fulfillmentMode="delivery" items={items} currencyLabel="Rs." deliveryFee={100} totalAmount={1860} />)
    expect(screen.getByText("Order Received")).toBeTruthy()
    expect(screen.getByText("Order Tracking")).toBeTruthy()
    expect(screen.queryByText(/Live Tracking/i)).toBeNull()
    expect(screen.queryByText(/Estimated arrival/i)).toBeNull()
    expect(screen.getByText("Rs. 1,860")).toBeTruthy()
    rerender(<CustomerOrderTrackingPage orderId="#WEB-2" status="ready" fulfillmentMode="pickup" items={items} currencyLabel="Rs." deliveryFee={0} totalAmount={1760} trackingSteps={[{ id: "ready", label: "Ready for Pickup" }]} />)
    expect(screen.getByText("Ready for Pickup")).toBeTruthy()
    expect(screen.queryByText("Delivery Fee")).toBeNull()
  })

  it("keeps the newest quote when an earlier request resolves late", async () => {
    vi.useFakeTimers()
    let resolveA!: (value: { fee: number }) => void
    let resolveB!: (value: { fee: number }) => void
    const quote = vi.fn((address: string) => new Promise<{ fee: number }>((resolve) => {
      if (address.includes("latifabad")) resolveA = resolve
      else resolveB = resolve
    }))
    render(<CustomerCheckoutPage items={items} currencyLabel="Rs." onDeliveryQuote={quote} />)
    const address = screen.getByLabelText(/delivery address/i)
    fireEvent.change(address, { target: { value: "latifabad" } })
    await act(async () => { await vi.advanceTimersByTimeAsync(350) })
    fireEvent.change(address, { target: { value: "unmatched" } })
    await act(async () => { await vi.advanceTimersByTimeAsync(350) })
    await act(async () => { resolveB({ fee: 200 }); await Promise.resolve() })
    await act(async () => { resolveA({ fee: 100 }); await Promise.resolve() })
    expect(screen.getByText("Rs. 200")).toBeTruthy()
    expect(screen.queryByText("Rs. 100")).toBeNull()
    expect(screen.getByRole("button", { name: /Place Order/i })).not.toHaveProperty("disabled", true)
    vi.useRealTimers()
  })

  it("invalidates a previous quote and disables ordering when the next quote fails", async () => {
    vi.useFakeTimers()
    const quote = vi.fn((address: string) => address === "latifabad" ? Promise.resolve({ fee: 100 }) : Promise.reject(new Error("network")))
    render(<CustomerCheckoutPage items={items} currencyLabel="Rs." onDeliveryQuote={quote} />)
    const address = screen.getByLabelText(/delivery address/i)
    fireEvent.change(address, { target: { value: "latifabad" } })
    await act(async () => { await vi.advanceTimersByTimeAsync(350) })
    expect(screen.getByText("Rs. 100")).toBeTruthy()
    fireEvent.change(address, { target: { value: "broken address" } })
    expect(screen.queryByText("Rs. 100")).toBeNull()
    expect(screen.getByRole("button", { name: /Place Order/i })).toHaveProperty("disabled", true)
    await act(async () => { await vi.advanceTimersByTimeAsync(350) })
    expect(screen.getByRole("alert").textContent).toMatch(/Unable to get a delivery quote/i)
    expect(screen.queryByText("Rs. 200")).toBeNull()
    vi.useRealTimers()
  })
})
