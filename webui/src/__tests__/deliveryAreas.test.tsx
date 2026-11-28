import { useState } from "react"
import { afterEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react"

import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerMenuPage, type CustomerCartItem } from "../features/storefront/customer-menu-page"

afterEach(() => {
  cleanup()
  vi.useRealTimers()
})

const zones = [
  { name: "Latifabad", fee: 150, minOrder: null },
  { name: "Qasimabad", fee: 250, minOrder: 800 },
  { name: "Hirabad", fee: 0, minOrder: null },
]
const restaurant = { name: "Burger Barn", imageUrl: "", address: "Shop 4", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
const categories = [{ id: "c1", name: "Burgers", itemCount: 1 }]
const products = [{ id: "p1", categoryId: "c1", name: "Classic Burger", description: "Beef.", price: 650, imageUrl: "" }]
const line = (quantity: number): CustomerCartItem => ({ id: "l1", productId: "p1", name: "Classic Burger", price: 650, quantity })

/** The app keeps the chosen area and passes it back down. */
function MenuHarness({ onMode }: { onMode?: (mode: string) => void }) {
  const [area, setArea] = useState("")
  return (
    <CustomerMenuPage
      cartItems={[line(1)]}
      categories={categories}
      deals={[]}
      deliveryArea={area}
      deliveryZones={zones}
      fulfillmentMode="delivery"
      onDeliveryAreaChange={setArea}
      onFulfillmentModeChange={onMode}
      products={products}
      restaurant={restaurant}
    />
  )
}

describe("Menu: choosing the delivery area", () => {
  it("asks for the area when Delivery is chosen, and still tells the app the mode changed", () => {
    const onMode = vi.fn()
    render(
      <CustomerMenuPage cartItems={[]} categories={categories} deals={[]} deliveryZones={zones} fulfillmentMode="pickup" onFulfillmentModeChange={onMode} products={products} restaurant={restaurant} />,
    )
    expect(screen.queryByTestId("delivery-area-picker")).toBeNull()
    fireEvent.click(within(screen.getByRole("group", { name: "How you want your order" })).getByRole("button", { name: "Delivery" }))
    expect(onMode).toHaveBeenCalledWith("delivery")
    expect(screen.getByRole("dialog", { name: "Order details" })).toBeTruthy()
  })

  it("does not interrupt a restaurant without delivery areas", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} fulfillmentMode="pickup" onFulfillmentModeChange={() => {}} products={products} restaurant={restaurant} />)
    fireEvent.click(screen.getByRole("button", { name: "Delivery" }))
    expect(screen.queryByRole("dialog")).toBeNull()
  })

  it("lists the areas with their fees and minimum orders, and shows the chosen one in the pill and the cart", () => {
    render(<MenuHarness />)
    expect(screen.getByTestId("order-details-pill").textContent).toContain("Choose delivery area")
    fireEvent.click(screen.getByTestId("order-details-pill"))

    const picker = screen.getByTestId("delivery-area-picker")
    const options = within(picker).getAllByRole("radio")
    expect(options.map((option) => option.textContent)).toEqual(["LatifabadRs. 150", "QasimabadMinimum order Rs. 800Rs. 250", "HirabadFree"])
    expect(options.every((option) => option.getAttribute("aria-checked") === "false")).toBe(true)

    fireEvent.click(options[1])
    expect(within(screen.getByTestId("delivery-area-picker")).getAllByRole("radio")[1].getAttribute("aria-checked")).toBe("true")
    fireEvent.click(screen.getByRole("button", { name: "Done" }))
    expect(screen.getByTestId("order-details-pill").textContent).toContain("Delivery to Qasimabad")

    fireEvent.click(screen.getByRole("button", { name: /^View cart/ }))
    const cart = screen.getByRole("dialog", { name: "Cart" })
    expect(cart.textContent).toContain("Rs. 250")
    expect(cart.textContent).toContain("Rs. 900")
  })

  it("shows no area picker for pick-up", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} deliveryZones={zones} fulfillmentMode="pickup" products={products} restaurant={restaurant} />)
    fireEvent.click(screen.getByTestId("order-details-pill"))
    expect(screen.queryByTestId("delivery-area-picker")).toBeNull()
  })
})

const items = [{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 2, unitPrice: 500 }]

function CheckoutHarness({ quote, onOrder }: { quote: (address: string) => Promise<{ fee: number; minimumOrder?: number | null }>; onOrder: (payload: unknown) => void }) {
  const [area, setArea] = useState("")
  return (
    <CustomerCheckoutPage
      deliveryArea={area}
      deliveryZones={zones}
      fulfillmentMode="delivery"
      initialCustomerDetails={{ fullName: "Sana", phone: "0300 1112223" }}
      items={items}
      onDeliveryAreaChange={setArea}
      onDeliveryQuote={quote}
      onPlaceOrder={onOrder}
    />
  )
}

describe("Checkout: delivery area", () => {
  it("asks for the area first, quotes 'street, area', and sends the same address", async () => {
    vi.useFakeTimers()
    const quote = vi.fn().mockResolvedValue({ fee: 150, minimumOrder: null })
    const onOrder = vi.fn()
    render(<CheckoutHarness onOrder={onOrder} quote={quote} />)

    // Typing the street alone asks nothing of the server: the fee depends on the area.
    fireEvent.change(screen.getByLabelText("Delivery Address"), { target: { value: "House 4, Street 10" } })
    await act(async () => {
      await vi.advanceTimersByTimeAsync(600)
    })
    expect(quote).not.toHaveBeenCalled()

    fireEvent.change(screen.getByLabelText(/Delivery area/), { target: { value: "Latifabad" } })
    await act(async () => {
      await vi.advanceTimersByTimeAsync(600)
    })
    expect(quote).toHaveBeenCalledWith("House 4, Street 10, Latifabad", "Latifabad")

    fireEvent.click(screen.getByRole("button", { name: /Place Order/ }))
    expect(onOrder).toHaveBeenCalledTimes(1)
    expect(onOrder.mock.calls[0][0]).toMatchObject({ customer: { deliveryAddress: "House 4, Street 10, Latifabad" }, area: "Latifabad", deliveryFee: 150 })
  })

  it("quotes with the chosen area for a street that names another area, and quotes again when the area changes", async () => {
    vi.useFakeTimers()
    const quote = vi.fn().mockResolvedValue({ fee: 150, minimumOrder: null })
    render(<CheckoutHarness onOrder={vi.fn()} quote={quote} />)
    fireEvent.change(screen.getByLabelText("Delivery Address"), { target: { value: "Qasimabad Road" } })
    fireEvent.change(screen.getByLabelText(/Delivery area/), { target: { value: "Latifabad" } })
    await act(async () => {
      await vi.advanceTimersByTimeAsync(600)
    })
    expect(quote).toHaveBeenLastCalledWith("Qasimabad Road, Latifabad", "Latifabad")

    fireEvent.change(screen.getByLabelText(/Delivery area/), { target: { value: "Hirabad" } })
    await act(async () => {
      await vi.advanceTimersByTimeAsync(600)
    })
    expect(quote).toHaveBeenLastCalledWith("Qasimabad Road, Hirabad", "Hirabad")
  })

  it("will not place the order without an area, and says so next to the field", async () => {
    const onOrder = vi.fn()
    render(<CheckoutHarness onOrder={onOrder} quote={vi.fn()} />)
    fireEvent.change(screen.getByLabelText("Delivery Address"), { target: { value: "House 4" } })
    fireEvent.click(screen.getByRole("button", { name: /Place Order/ }))
    expect(onOrder).not.toHaveBeenCalled()
    await waitFor(() => expect(screen.getByText("Choose your delivery area.")).toBeTruthy())
    expect(screen.getByLabelText(/Delivery area/).getAttribute("aria-invalid")).toBe("true")
  })

  it("keeps the plain address box when the restaurant has no delivery areas", () => {
    render(<CustomerCheckoutPage fulfillmentMode="delivery" items={items} />)
    expect(screen.queryByLabelText(/Delivery area/)).toBeNull()
    expect(screen.getByLabelText("Delivery Address")).toBeTruthy()
  })
})
