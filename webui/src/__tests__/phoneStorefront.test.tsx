import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen } from "@testing-library/react"

import { CustomerMenuPage } from "../features/storefront/customer-menu-page"

const restaurant = { name: "Burger Barn", imageUrl: "", address: "Shop 4", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
const categories = [
  { id: "c1", name: "Burgers", itemCount: 1 },
  { id: "c2", name: "Drinks", itemCount: 1 },
]
const products = [
  { id: "p1", categoryId: "c1", name: "Classic Burger", description: "Beef.", price: 650, imageUrl: "" },
  { id: "p2", categoryId: "c2", name: "Cold Cola", description: "Fizzy.", price: 100, imageUrl: "" },
]

function screenIs(wide: boolean) {
  window.matchMedia = ((query: string) => ({
    matches: wide && query.includes("min-width: 1024px"),
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
  })) as unknown as typeof window.matchMedia
}

const renderMenu = (props: Record<string, unknown> = {}) =>
  render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} {...props} />)

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

describe("the storefront on a phone", () => {
  beforeEach(() => screenIs(false))

  it("has no search field on the page, only an icon that opens a search screen listing every dish", () => {
    renderMenu()
    expect(screen.queryByLabelText("Search menu")).toBeNull()
    expect(screen.getAllByLabelText("Search the menu")).toHaveLength(1)

    fireEvent.click(screen.getByLabelText("Search the menu"))
    const searchScreen = screen.getByTestId("search-screen")
    expect(searchScreen.textContent).toContain("Classic Burger")
    expect(searchScreen.textContent).toContain("Cold Cola")

    fireEvent.change(screen.getByLabelText("Search dishes"), { target: { value: "cola" } })
    expect(screen.getByTestId("search-screen").textContent).not.toContain("Classic Burger")
    expect(screen.getByTestId("search-screen").textContent).toContain("Cold Cola")

    fireEvent.click(screen.getByLabelText("Close search"))
    expect(screen.queryByTestId("search-screen")).toBeNull()
  })

  it("asks pick-up or delivery before the first dish is added, then adds it", () => {
    const onAdd = vi.fn()
    renderMenu({ onAddProduct: onAdd })
    fireEvent.click(screen.getByLabelText("Add Classic Burger to cart"))
    expect(onAdd).not.toHaveBeenCalled()
    expect(screen.getByRole("dialog", { name: /order details/i })).toBeTruthy()

    fireEvent.click(screen.getByRole("button", { name: "Done" }))
    expect(onAdd).toHaveBeenCalledTimes(1)

    fireEvent.click(screen.getByLabelText("Add Cold Cola to cart"))
    expect(onAdd).toHaveBeenCalledTimes(2)
  })

  it("does not add the dish when the customer closes the window without choosing", () => {
    const onAdd = vi.fn()
    renderMenu({ onAddProduct: onAdd })
    fireEvent.click(screen.getByLabelText("Add Classic Burger to cart"))
    fireEvent.click(screen.getByLabelText("Close order details"))
    expect(onAdd).not.toHaveBeenCalled()
  })
})

describe("the storefront on a wide screen", () => {
  beforeEach(() => screenIs(true))

  it("has the search field and the order type pill in the header, beside the name and switch", () => {
    renderMenu()
    expect(screen.getByLabelText("Search menu")).toBeTruthy()
    expect(screen.getByTestId("menu-header").querySelector('[data-testid="order-details-pill"]')).toBeTruthy()
    expect(screen.getByTestId("menu-header").contains(screen.getByLabelText("Search menu"))).toBe(true)
    expect(screen.getByTestId("order-details-pill").textContent).toContain("Delivery from Shop 4")
  })
})
