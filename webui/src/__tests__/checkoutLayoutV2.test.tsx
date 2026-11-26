import { useState } from "react"
import { afterEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react"

import { CustomerCheckoutPage, type CustomerCheckoutPageProps, type PlaceCustomerOrderPayload } from "../features/storefront/customer-checkout-page"

const items = [
  { id: "i1", name: "Classic Burger", imageUrl: "", quantity: 2, unitPrice: 500 },
  { id: "i2", name: "Masala Fries", imageUrl: "", quantity: 1, unitPrice: 250 },
]

afterEach(cleanup)

/** Like the app: the first order marks the page as submitting, which disables the button. */
function SubmittingHarness({ onOrder, ...props }: CustomerCheckoutPageProps & { onOrder: (payload: PlaceCustomerOrderPayload) => void }) {
  const [submitting, setSubmitting] = useState(false)
  return (
    <CustomerCheckoutPage
      {...props}
      isSubmitting={submitting}
      onPlaceOrder={(payload) => {
        setSubmitting(true)
        onOrder(payload)
      }}
    />
  )
}

describe("Checkout layout: one Place Order action", () => {
  it("has a single Place Order button that shows the total, and a double click places exactly one order", () => {
    const onOrder = vi.fn()
    render(<SubmittingHarness fulfillmentMode="pickup" initialCustomerDetails={{ fullName: "Sana", phone: "0300 1234567" }} items={items} onOrder={onOrder} />)
    const buttons = screen.getAllByRole("button", { name: /Place Order/ })
    expect(buttons).toHaveLength(1)
    expect(buttons[0].textContent).toContain("Rs. 1,250")
    fireEvent.click(buttons[0])
    fireEvent.click(buttons[0])
    expect(onOrder).toHaveBeenCalledTimes(1)
    expect(onOrder.mock.calls[0][0]).toMatchObject({ total: 1250, customer: { fullName: "Sana", phone: "0300 1234567" } })
  })
})

describe("Checkout layout: contact", () => {
  it("opens the name and phone form for a first-time customer and keeps it open while typing", () => {
    const onPlaceOrder = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} onPlaceOrder={onPlaceOrder} />)
    expect(screen.queryByRole("button", { name: /Edit contact/ })).toBeNull()
    const name = screen.getByLabelText("Full Name")
    const phone = screen.getByLabelText("Phone Number")
    fireEvent.change(name, { target: { value: "Sana" } })
    fireEvent.change(phone, { target: { value: "0300 1112223" } })
    // Both are filled, yet the inputs are still there (the form did not collapse under the typing hand).
    expect(screen.getByLabelText("Full Name")).toBeTruthy()
    fireEvent.click(screen.getByRole("button", { name: /Place Order/ }))
    expect(onPlaceOrder).toHaveBeenCalledTimes(1)
    expect(onPlaceOrder.mock.calls[0][0].customer).toMatchObject({ fullName: "Sana", phone: "0300 1112223" })
  })

  it("shows saved details as a row with an Edit action that opens the form, and Done closes it", () => {
    render(<CustomerCheckoutPage fulfillmentMode="pickup" initialCustomerDetails={{ fullName: "Sana", phone: "0300 1112223" }} items={items} />)
    expect(screen.queryByLabelText("Full Name")).toBeNull()
    expect(screen.getByText("Sana · 0300 1112223")).toBeTruthy()
    fireEvent.click(screen.getByRole("button", { name: "Edit contact details" }))
    expect((screen.getByLabelText("Full Name") as HTMLInputElement).value).toBe("Sana")
    expect((screen.getByLabelText("Phone Number") as HTMLInputElement).value).toBe("0300 1112223")
    fireEvent.click(screen.getByRole("button", { name: "Done" }))
    expect(screen.queryByLabelText("Full Name")).toBeNull()
  })

  it("sends the edited contact when the customer changes the saved details", () => {
    const onPlaceOrder = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="pickup" initialCustomerDetails={{ fullName: "Sana", phone: "0300 1234567" }} items={items} onPlaceOrder={onPlaceOrder} />)
    fireEvent.click(screen.getByRole("button", { name: "Edit contact details" }))
    fireEvent.change(screen.getByLabelText("Phone Number"), { target: { value: "0345 9998887" } })
    fireEvent.click(screen.getByRole("button", { name: /Place Order/ }))
    expect(onPlaceOrder.mock.calls[0][0].customer.phone).toBe("0345 9998887")
  })

  it("re-opens the form with the error when saved details are cleared and the order is tried", () => {
    const onPlaceOrder = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="pickup" initialCustomerDetails={{ fullName: "Sana", phone: "0300 1234567" }} items={items} onPlaceOrder={onPlaceOrder} />)
    fireEvent.click(screen.getByRole("button", { name: "Edit contact details" }))
    fireEvent.change(screen.getByLabelText("Phone Number"), { target: { value: "" } })
    fireEvent.click(screen.getByRole("button", { name: /Place Order/ }))
    expect(onPlaceOrder).not.toHaveBeenCalled()
    expect(screen.getByText("Add your phone number.")).toBeTruthy()
    expect((document.activeElement as HTMLElement).getAttribute("aria-invalid")).toBe("true")
  })
})

describe("Checkout layout: cart summary and total", () => {
  it("shows the item count in a collapsible cart summary and always shows the order total", () => {
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} />)
    const toggle = screen.getByRole("button", { name: /Cart summary \(3 items\)/ })
    expect(toggle.getAttribute("aria-expanded")).toBe("false")
    const list = document.getElementById(toggle.getAttribute("aria-controls") as string) as HTMLElement
    expect(list.hidden).toBe(true)
    fireEvent.click(toggle)
    expect(toggle.getAttribute("aria-expanded")).toBe("true")
    expect(list.hidden).toBe(false)
    expect(within(list).getByText("Classic Burger")).toBeTruthy()
    fireEvent.click(toggle)
    expect(list.hidden).toBe(true)

    const total = screen.getByRole("heading", { name: "Order total" }).parentElement as HTMLElement
    expect(within(total).getByText("Subtotal").nextElementSibling?.textContent).toBe("Rs. 1,250")
    expect(within(total).getByText("Total").nextElementSibling?.textContent).toBe("Rs. 1,250")
  })

  it("says item (not items) for one item", () => {
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={[{ id: "i1", name: "Tea", quantity: 1, unitPrice: 100 }]} />)
    expect(screen.getByRole("button", { name: /Cart summary \(1 item\)/ })).toBeTruthy()
  })
})

describe("Checkout layout: mode switch and store row", () => {
  it("shows no switch unless the app can change the mode", () => {
    render(<CustomerCheckoutPage items={items} />)
    expect(screen.queryByRole("group", { name: "How you want your order" })).toBeNull()
  })

  it("switches between the delivery fields and the pick-up note, reporting the chosen mode", () => {
    const onMode = vi.fn()
    function Harness() {
      const [mode, setMode] = useState<"delivery" | "pickup">("delivery")
      return (
        <CustomerCheckoutPage
          fulfillmentMode={mode}
          items={items}
          onFulfillmentModeChange={(next) => {
            onMode(next)
            setMode(next)
          }}
        />
      )
    }
    render(<Harness />)
    const group = screen.getByRole("group", { name: "How you want your order" })
    expect(screen.getByRole("heading", { name: "Delivery Details" })).toBeTruthy()
    expect(screen.getByLabelText(/delivery address/i)).toBeTruthy()
    expect(within(group).getByRole("button", { name: "Delivery" }).getAttribute("aria-pressed")).toBe("true")

    fireEvent.click(within(group).getByRole("button", { name: "Pick-up" }))
    expect(onMode).toHaveBeenCalledWith("pickup")
    expect(screen.getByRole("heading", { name: "Pickup Details" })).toBeTruthy()
    expect(screen.queryByLabelText(/delivery address/i)).toBeNull()
    expect(screen.queryByText("Delivery Fee")).toBeNull()
    expect(within(group).getByRole("button", { name: "Pick-up" }).getAttribute("aria-pressed")).toBe("true")

    fireEvent.click(within(group).getByRole("button", { name: "Delivery" }))
    expect(screen.getByLabelText(/delivery address/i)).toBeTruthy()
  })

  it("a table guest sees the table and no delivery fields or switch even if a mode handler is passed", () => {
    render(<CustomerCheckoutPage isDineIn items={items} onFulfillmentModeChange={vi.fn()} tableNumber="07" />)
    expect(screen.getByText("Table 07 Details")).toBeTruthy()
    expect(screen.queryByRole("group", { name: "How you want your order" })).toBeNull()
    expect(screen.queryByLabelText(/delivery address/i)).toBeNull()
    expect(screen.getByLabelText(/WhatsApp Number/)).toBeTruthy()
  })

  it("shows the store name and address when given, and leaves the row out otherwise", () => {
    const { rerender } = render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} />)
    expect(screen.queryByText("Burger Barn")).toBeNull()
    rerender(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} restaurantAddress="Latifabad, Hyderabad" restaurantName="Burger Barn" />)
    expect(screen.getAllByText("Burger Barn").length).toBeGreaterThan(0)
    expect(screen.getAllByText("Latifabad, Hyderabad").length).toBeGreaterThan(0)
  })
})
