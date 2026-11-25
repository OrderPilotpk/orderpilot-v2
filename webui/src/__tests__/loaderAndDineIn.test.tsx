import { afterEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen } from "@testing-library/react"

import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import { PlacingOrderOverlay } from "../components/brand-loader"

afterEach(cleanup)

const restaurant = { name: "Turkish Hub", imageUrl: "", address: "Lahore, Pakistan", phone: "+92 300 1234567", rating: null, isOpen: true }
const categories = [{ id: "c1", name: "Starters", itemCount: 1 }]
const products = [{ id: "p1", categoryId: "c1", name: "Chicken Malai Boti", description: "Juicy.", price: 650, imageUrl: "" }]

describe("Placing-order loader", () => {
  it("tells the customer the order is being sent, with the restaurant's logo", () => {
    const { container } = render(<PlacingOrderOverlay logoUrl="https://img.example/logo.png" restaurantName="Turkish Hub" />)
    const status = screen.getByRole("status")
    expect(status.textContent).toContain("Placing your order")
    expect(status.textContent).toContain("Sending your order to the restaurant.")
    expect(container.querySelector('img[src="https://img.example/logo.png"]')).toBeTruthy()
  })
})

describe("Menu for a guest at a table", () => {
  it("names the table in the top pill and shows no delivery or pick-up wording", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} fulfillmentMode="dine_in" isDineIn products={products} restaurant={restaurant} tableNumber="1" />)
    expect(screen.getByTestId("order-details-pill").textContent).toContain("Table 1")
    expect(screen.getByTestId("order-details-pill").textContent).not.toMatch(/Delivery|Pick-up/)
  })

  it("shows the orders still in progress with a View all button that opens the table page", () => {
    const onView = vi.fn()
    render(
      <CustomerMenuPage
        cartItems={[]}
        categories={categories}
        deals={[]}
        fulfillmentMode="dine_in"
        isDineIn
        onViewOrders={onView}
        ordersInProgress={{ count: 4, summary: "#2, #1, #2 and 1 more" }}
        products={products}
        restaurant={restaurant}
        tableNumber="1"
      />,
    )
    const card = screen.getByTestId("orders-in-progress")
    expect(card.textContent).toContain("4 orders in progress")
    expect(card.textContent).toContain("#2, #1, #2 and 1 more")
    fireEvent.click(screen.getByRole("button", { name: "View my table's orders" }))
    expect(onView).toHaveBeenCalledTimes(1)
  })

  it("says '1 order in progress' for one, and shows nothing when there are none", () => {
    const { rerender } = render(
      <CustomerMenuPage cartItems={[]} categories={categories} deals={[]} isDineIn onViewOrders={() => {}} ordersInProgress={{ count: 1, summary: "#7" }} products={products} restaurant={restaurant} tableNumber="1" />,
    )
    expect(screen.getByTestId("orders-in-progress").textContent).toContain("1 order in progress")
    rerender(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} isDineIn onViewOrders={() => {}} ordersInProgress={{ count: 0, summary: "" }} products={products} restaurant={restaurant} tableNumber="1" />)
    expect(screen.queryByTestId("orders-in-progress")).toBeNull()
  })
})
