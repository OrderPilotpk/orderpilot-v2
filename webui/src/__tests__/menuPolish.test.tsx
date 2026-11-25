import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react"

import { CustomerMenuPage, type CustomerCartItem } from "../features/storefront/customer-menu-page"
import { StorefrontLoading } from "../components/store-message"
import { readBrand, saveBrand } from "../lib/brand-cache"

afterEach(() => {
  cleanup()
  vi.useRealTimers()
  window.localStorage.clear()
})

const restaurant = { name: "Burger Barn", imageUrl: "", address: "Shop 4, Latifabad", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
const categories = [{ id: "c1", name: "Burgers", itemCount: 2 }]
const products = [
  { id: "p1", categoryId: "c1", name: "Classic Burger", description: "Beef.", price: 650, imageUrl: "" },
  { id: "p2", categoryId: "c1", name: "Veggie Burger", description: "Veg.", price: 450, imageUrl: "" },
]
const line = (productId: string, quantity: number, id = `l-${productId}`): CustomerCartItem => ({ id, productId, name: productId, price: 650, quantity })

describe("The dish pill: trash or minus, how many, plus", () => {
  it("has no minus for a dish that is not in the cart", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    expect(screen.queryByLabelText("Remove one Classic Burger")).toBeNull()
  })

  it("takes the last one out of the cart with the trash, and one off with the minus", () => {
    const onRemove = vi.fn()
    const onQuantity = vi.fn()
    const { rerender } = render(
      <CustomerMenuPage cartItems={[line("p1", 1)]} categories={categories} deals={[]} onCartItemQuantityChange={onQuantity} onCartItemRemove={onRemove} products={products} restaurant={restaurant} />,
    )
    fireEvent.click(screen.getByLabelText("Remove one Classic Burger"))
    expect(onRemove).toHaveBeenCalledWith(expect.objectContaining({ id: "l-p1" }))
    expect(onQuantity).not.toHaveBeenCalled()

    rerender(<CustomerMenuPage cartItems={[line("p1", 3)]} categories={categories} deals={[]} onCartItemQuantityChange={onQuantity} onCartItemRemove={onRemove} products={products} restaurant={restaurant} />)
    fireEvent.click(screen.getByLabelText("Remove one Classic Burger"))
    expect(onQuantity).toHaveBeenCalledWith(expect.objectContaining({ id: "l-p1" }), 2)
  })

  it("adds one more with the plus", () => {
    const onAdd = vi.fn()
    render(<CustomerMenuPage cartItems={[line("p1", 2)]} categories={categories} deals={[]} onAddProduct={onAdd} products={products} restaurant={restaurant} />)
    fireEvent.click(screen.getByLabelText("Add Classic Burger to cart"))
    expect(onAdd).toHaveBeenCalledWith(expect.objectContaining({ id: "p1" }))
  })

  it("opens the cart instead of guessing when the dish is in the cart as several lines", () => {
    const onRemove = vi.fn()
    render(<CustomerMenuPage cartItems={[line("p1", 1, "a"), line("p1", 1, "b")]} categories={categories} deals={[]} onCartItemRemove={onRemove} products={products} restaurant={restaurant} />)
    fireEvent.click(screen.getByLabelText("Remove one Classic Burger"))
    expect(onRemove).not.toHaveBeenCalled()
    expect(screen.getByRole("dialog", { name: "Cart" })).toBeTruthy()
  })
})

describe("The banner shows the dishes' photos one after another", () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  const withPhotos = products.map((product, position) => ({ ...product, imageUrl: `https://img.example/${position}.jpg` }))

  it("has the restaurant's cover first, then the dish photos, and moves on its own", () => {
    const { container } = render(
      <CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={withPhotos} restaurant={{ ...restaurant, heroImageUrl: "https://img.example/cover.jpg" }} />,
    )
    const urls = () => [...container.querySelectorAll('[data-testid="menu-cover"] img')].map((img) => img.getAttribute("src"))
    expect(urls()).toEqual(["https://img.example/cover.jpg", "https://img.example/0.jpg", "https://img.example/1.jpg"])

    const track = () => container.querySelector('[data-testid="menu-cover"] > div') as HTMLElement
    expect(track().style.transform).toBe("translateX(-0%)")
    act(() => {
      vi.advanceTimersByTime(4600)
    })
    expect(track().style.transform).toBe("translateX(-100%)")
  })

  it("stops while the pointer is on it, and has arrows to go back and forward", () => {
    const { container } = render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={withPhotos} restaurant={restaurant} />)
    const cover = screen.getByTestId("menu-cover")
    const track = () => container.querySelector('[data-testid="menu-cover"] > div') as HTMLElement

    fireEvent.pointerEnter(cover)
    act(() => {
      vi.advanceTimersByTime(10000)
    })
    expect(track().style.transform).toBe("translateX(-0%)")

    fireEvent.click(within(cover).getByRole("button", { name: "Next photo" }))
    expect(track().style.transform).toBe("translateX(-100%)")
    fireEvent.click(within(cover).getByRole("button", { name: "Previous photo" }))
    expect(track().style.transform).toBe("translateX(-0%)")
  })

  it("is a plain band without arrows when there is nothing to show", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    expect(screen.queryByRole("button", { name: "Next photo" })).toBeNull()
  })
})

describe("Loading screen with the restaurant's logo", () => {
  it("shows the logo in the middle when it is known", () => {
    const { container } = render(<StorefrontLoading logoUrl="https://img.example/logo.png" restaurantName="Burger Barn" />)
    expect(screen.getByRole("status").textContent).toContain("Opening Burger Barn")
    expect(container.querySelector('img[src="https://img.example/logo.png"]')).toBeTruthy()
  })

  it("remembers the brand on this device for the next visit, per restaurant", () => {
    saveBrand("burger-barn", { name: "Burger Barn", logoUrl: "https://img.example/logo.png" })
    expect(readBrand("burger-barn")).toEqual({ name: "Burger Barn", logoUrl: "https://img.example/logo.png" })
    expect(readBrand("other")).toBeNull()
    window.localStorage.setItem("op:brand:broken", "{nope")
    expect(readBrand("broken")).toBeNull()
  })
})
