import { afterEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react"

import { CustomerMenuPage, type CustomerCartItem } from "../features/storefront/customer-menu-page"
import defaultBanner from "../assets/default-banner.svg"

afterEach(cleanup)

const restaurant = { name: "Burger Barn", imageUrl: "", address: "Shop 4, Latifabad", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
const categories = [{ id: "c1", name: "Burgers", itemCount: 2 }]
const products = [
  { id: "p1", categoryId: "c1", name: "Classic Burger", description: "Beef.", price: 650, imageUrl: "" },
  { id: "p2", categoryId: "c1", name: "Veggie Burger", description: "Veg.", price: 450, imageUrl: "" },
]
const line = (productId: string, quantity: number, price = 650): CustomerCartItem => ({ id: `l-${productId}`, productId, name: productId, price, quantity })

describe("Menu header: how the customer wants the order, chosen once at the top", () => {
  it("shows one Pick-up / Delivery switch, pressed on the current choice, and tells the app when it changes", () => {
    const onChange = vi.fn()
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} fulfillmentMode="pickup" onFulfillmentModeChange={onChange} products={products} restaurant={restaurant} />)
    const group = screen.getByRole("group", { name: "How you want your order" })
    expect(within(group).getByRole("button", { name: "Pick-up" }).getAttribute("aria-pressed")).toBe("true")
    expect(within(group).getByRole("button", { name: "Delivery" }).getAttribute("aria-pressed")).toBe("false")

    fireEvent.click(within(group).getByRole("button", { name: "Delivery" }))
    expect(onChange).toHaveBeenCalledWith("delivery")
    expect(screen.getAllByRole("group", { name: "How you want your order" })).toHaveLength(1)
  })

  it("lists Pick-up first, with the one that is switched off disabled and named as such", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} fulfillmentMode="pickup" products={products} restaurant={{ ...restaurant, deliveryEnabled: false }} />)
    const labels = within(screen.getByRole("group", { name: "How you want your order" })).getAllByRole("button").map((b) => b.textContent)
    expect(labels).toEqual(["Pick-up", "Delivery Disabled"])
  })

  it("shows a table guest where they sit instead of a switch", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} fulfillmentMode="dine_in" isDineIn products={products} restaurant={restaurant} tableNumber="7" />)
    expect(screen.getByTestId("order-type-dine-in").textContent).toContain("Dine-in · Table 7")
    expect(screen.queryByRole("group", { name: "How you want your order" })).toBeNull()
  })

  it("drops a cover photo that fails to load instead of showing the browser's broken-image icon, falling back to the default banner and then to the tinted band", () => {
    const { container } = render(
      <CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products.map((p, i) => ({ ...p, imageUrl: `https://img.example/${i}.jpg` }))} restaurant={{ ...restaurant, heroImageUrl: "https://img.example/cover.jpg" }} />,
    )
    const imgs = () => [...container.querySelectorAll('[data-testid="menu-cover"] img')]
    // The restaurant's own cover only: the dishes' photos are never slides.
    expect(imgs().map((img) => img.getAttribute("src"))).toEqual(["https://img.example/cover.jpg"])

    fireEvent.error(imgs()[0])
    expect(imgs().map((img) => img.getAttribute("src"))).toEqual([defaultBanner])

    imgs().forEach((img) => fireEvent.error(img))
    expect(imgs()).toHaveLength(0)
    expect(screen.getByTestId("menu-cover").className).toContain("bg-accent-soft")
  })

  it("has a cover band at the top: the restaurant's own photo when it has one, else the default banner", () => {
    const { rerender, container } = render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    expect(screen.getByTestId("menu-cover")).toBeTruthy()
    expect(container.querySelector('[data-testid="menu-cover"] img')?.getAttribute("src")).toBe(defaultBanner)
    rerender(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={{ ...restaurant, heroImageUrl: "https://img.example/cover.jpg" }} />)
    expect(container.querySelector('[data-testid="menu-cover"] img')?.getAttribute("src")).toBe("https://img.example/cover.jpg")
    // The API sends the logo as the cover when there is no banner: that is not shown as a cover.
    rerender(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={{ ...restaurant, imageUrl: "https://img.example/logo.png", heroImageUrl: "https://img.example/logo.png" }} />)
    expect(container.querySelector('[data-testid="menu-cover"] img')?.getAttribute("src")).toBe(defaultBanner)
  })
})

describe("Dish rows: the add button shows how many are in the cart", () => {
  it("shows a count in place of the plus for a dish that is in the cart, and keeps the named button and a screen-reader line", () => {
    render(<CustomerMenuPage cartItems={[line("p1", 2)]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    const rows = screen.getAllByTestId("product-row")
    const inCart = within(rows[0]).getByLabelText("Add Classic Burger to cart")
    expect(within(inCart).getByTestId("in-cart-count").textContent).toBe("2")
    expect(within(rows[0]).getByText("2 in your cart")).toBeTruthy()
    expect(within(rows[1]).queryByTestId("in-cart-count")).toBeNull()
    expect(within(rows[1]).getByLabelText("Add Veggie Burger to cart")).toBeTruthy()
  })

  it("adds up the same dish across several cart lines (for example two sizes)", () => {
    render(<CustomerMenuPage cartItems={[line("p1", 1), { ...line("p1", 2), id: "l-p1-b" }]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    expect(screen.getByTestId("in-cart-count").textContent).toBe("3")
  })
})

describe("The View cart bar and the cart sheet", () => {
  it("is not there for an empty cart, and shows the count and the subtotal once something is in it", () => {
    const { rerender } = render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    expect(screen.queryByTestId("view-cart-bar")).toBeNull()
    rerender(<CustomerMenuPage cartItems={[line("p1", 1), line("p2", 2, 450)]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    const bar = screen.getByRole("button", { name: /^View cart \(3\)/ })
    expect(bar.textContent).toContain("1,550")
  })

  it("opens as a sheet, closes with the X and with Escape, and gives the page its scrolling back", () => {
    render(<CustomerMenuPage cartItems={[line("p1", 1)]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    expect(screen.queryByRole("dialog")).toBeNull()

    fireEvent.click(screen.getByRole("button", { name: /^View cart/ }))
    expect(screen.getByRole("dialog", { name: "Cart" })).toBeTruthy()
    expect(screen.queryByTestId("view-cart-bar")).toBeNull()

    fireEvent.keyDown(window, { key: "Escape" })
    expect(screen.queryByRole("dialog")).toBeNull()
    expect(document.body.style.overflow).not.toBe("hidden")

    fireEvent.click(screen.getByRole("button", { name: /^View cart/ }))
    fireEvent.click(screen.getByRole("button", { name: "Back to the menu" }))
    expect(screen.queryByRole("dialog")).toBeNull()
  })

  it("names the order type in the cart without a second switch", () => {
    render(<CustomerMenuPage cartItems={[line("p1", 1)]} categories={categories} deals={[]} fulfillmentMode="pickup" products={products} restaurant={restaurant} />)
    expect(screen.getByTestId("cart-order-type").textContent).toBe("Pick-up from Shop 4, Latifabad")
    expect(screen.getAllByRole("button", { name: "Pick-up" })).toHaveLength(1)
  })
})
