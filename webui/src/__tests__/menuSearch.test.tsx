import { afterEach, describe, expect, it } from "vitest"
import { cleanup, fireEvent, render, screen } from "@testing-library/react"

import { CustomerMenuPage } from "../features/storefront/customer-menu-page"

afterEach(() => {
  cleanup()
  window.localStorage.clear()
})

const restaurant = { name: "Burger Barn", imageUrl: "", address: "Shop 4", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
const categories = [
  { id: "c1", name: "Burgers", itemCount: 1 },
  { id: "c2", name: "Drinks", itemCount: 1 },
]
const products = [
  { id: "p1", categoryId: "c1", name: "Classic Burger", description: "Beef.", price: 650, imageUrl: "" },
  { id: "p2", categoryId: "c2", name: "Cold Cola", description: "Fizzy.", price: 100, imageUrl: "" },
]
const deals = [{ id: "d1", title: "Burger Deal", description: "Two burgers", price: 1000 }]

const renderMenu = () => render(<CustomerMenuPage cartItems={[]} categories={categories} deals={deals} products={products} restaurant={restaurant} />)

describe("menu search", () => {
  it("hides Exclusive Deals and categories with no match while searching, and brings them back when cleared", () => {
    renderMenu()
    expect(screen.getByText("Exclusive Deals")).toBeTruthy()
    expect(screen.getByRole("button", { name: "Drinks" })).toBeTruthy()

    fireEvent.change(screen.getByLabelText("Search menu"), { target: { value: "burg" } })
    expect(screen.queryByText("Exclusive Deals")).toBeNull()
    expect(screen.queryByRole("button", { name: "Drinks" })).toBeNull()
    expect(screen.getByRole("button", { name: "Burgers" })).toBeTruthy()

    fireEvent.click(screen.getByLabelText("Clear menu search"))
    expect(screen.getByText("Exclusive Deals")).toBeTruthy()
    expect(screen.getByRole("button", { name: "Drinks" })).toBeTruthy()
  })

  it("shows one clear button: the browser's own is switched off", () => {
    renderMenu()
    const input = screen.getByLabelText("Search menu")
    expect(input.className).toContain("[&::-webkit-search-cancel-button]:appearance-none")
    fireEvent.change(input, { target: { value: "cola" } })
    expect(screen.getAllByLabelText("Clear menu search")).toHaveLength(1)
  })
})
