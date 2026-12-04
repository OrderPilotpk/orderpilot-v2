import { afterEach, describe, expect, it } from "vitest"
import { cleanup, render, screen, within } from "@testing-library/react"

import { CustomerMenuPage } from "../features/storefront/customer-menu-page"

afterEach(cleanup)

const restaurant = { name: "Halal Meat", imageUrl: "", address: "Latifabad", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
const categories = [
  { id: "bbq", name: "BBQ & Karahi", itemCount: 1 },
  { id: "sides", name: "Sides & Fries", itemCount: 1 },
  { id: "breads", name: "Breads", itemCount: 1 },
  { id: "drinks", name: "Beverages", itemCount: 1 },
]
const product = (id: string, categoryId: string, name: string) => ({ id, categoryId, name, description: "", price: 300, imageUrl: "" })
const products = [product("karahi", "bbq", "Chicken Karahi"), product("fries", "sides", "Masala Fries"), product("naan", "breads", "Plain Naan"), product("cola", "drinks", "Cola")]
const line = (productId: string, name: string) => ({ id: `line-${productId}`, productId, name, price: 300, quantity: 1 })

function openCart(cartItems: ReturnType<typeof line>[]) {
  render(<CustomerMenuPage activeMobileTab="cart" cartItems={cartItems} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
}

describe("cart: Complete your meal offers what the cart is missing", () => {
  it("a karahi cart is offered bread first, then a side and a drink", () => {
    openCart([line("karahi", "Chicken Karahi")])
    const section = screen.getByTestId("complete-your-meal")

    const names = within(section).getAllByRole("listitem").map((li) => li.textContent ?? "")
    expect(names).toHaveLength(3)
    expect(names[0]).toContain("Plain Naan")
    expect(names[1]).toContain("Masala Fries")
    expect(names[2]).toContain("Cola")
  })

  it("shows nothing once the meal has bread, a side and a drink", () => {
    openCart([line("karahi", "Chicken Karahi"), line("naan", "Plain Naan"), line("fries", "Masala Fries"), line("cola", "Cola")])

    expect(screen.queryByTestId("complete-your-meal")).toBeNull()
  })
})
