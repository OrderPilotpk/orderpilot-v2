import { afterEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react"

import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerMenuPage, type CustomerCartItem } from "../features/storefront/customer-menu-page"
import { CustomerOrderTrackingPage } from "../features/storefront/customer-order-tracking-page"
import { CustomerProductCustomizationDialog } from "../features/storefront/customer-product-customization-dialog"
import { applyTheme, deriveThemeVars } from "../lib/theme"

afterEach(cleanup)

const restaurant = { name: "Burger Barn", imageUrl: "", address: "Shop 4, Latifabad", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
const categories = [{ id: "c1", name: "Burgers", itemCount: 2 }]
const photo = "data:image/svg+xml;utf8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='4' height='4'/%3E"
const products = [
  { id: "p1", categoryId: "c1", name: "Classic Burger", description: "Beef, cheddar, pickles.", price: 650, imageUrl: photo },
  { id: "p2", categoryId: "c1", name: "Veggie Burger", description: "Crisp vegetable patty.", price: 450, imageUrl: "" },
]
const line: CustomerCartItem = { id: "l1", productId: "p1", name: "Classic Burger", price: 650, quantity: 2 }

describe("Menu: the phone cart is an editable cart, not the checkout form", () => {
  it("opens the cart view on the menu page, lets the person change it, and only then goes to checkout", () => {
    const onMobileTabChange = vi.fn()
    const onCheckout = vi.fn()
    const onCartItemQuantityChange = vi.fn()
    render(
      <CustomerMenuPage
        cartItems={[line]}
        categories={categories}
        deals={[]}
        onCartItemQuantityChange={onCartItemQuantityChange}
        onCheckout={onCheckout}
        onMobileTabChange={onMobileTabChange}
        products={products}
        restaurant={restaurant}
      />,
    )
    expect(screen.getByTestId("menu-view").className).not.toMatch(/\bhidden\b/)
    // The cart is closed until it is opened from the pinned "View cart" bar, which shows the count and the subtotal.
    expect(screen.getByTestId("cart-view").className).toMatch(/\bhidden\b/)
    const viewCart = screen.getByRole("button", { name: /^View cart \(2\)/ })
    expect(viewCart.textContent).toContain("1,300")

    fireEvent.click(viewCart)

    // Nothing navigated: the checkout form was not opened and the app was not told to leave the page.
    expect(onCheckout).not.toHaveBeenCalled()
    expect(onMobileTabChange).not.toHaveBeenCalledWith("cart")
    // The cart opens as a sheet over the menu, which stays where it was, and it can be edited.
    expect(screen.getByTestId("menu-view").className).not.toMatch(/\bhidden\b/)
    expect(screen.getByTestId("cart-view").className).not.toMatch(/\bhidden\b/)
    expect(screen.getByRole("dialog", { name: "Cart" })).toBeTruthy()
    expect(screen.queryByTestId("view-cart-bar")).toBeNull()
    fireEvent.click(screen.getByRole("button", { name: "Increase Classic Burger" }))
    expect(onCartItemQuantityChange).toHaveBeenCalledWith(line, 3)
    expect(screen.getByLabelText("Remove Classic Burger from cart")).toBeTruthy()

    // Checkout is a separate, explicit step.
    fireEvent.click(screen.getByRole("button", { name: "Proceed to Checkout" }))
    expect(onCheckout).toHaveBeenCalledTimes(1)

    // And the way back to the menu works.
    fireEvent.click(screen.getByRole("button", { name: /Back to the menu/ }))
    expect(screen.getByTestId("cart-view").className).toMatch(/\bhidden\b/)
    expect(screen.getByTestId("view-cart-bar")).toBeTruthy()
    expect(onMobileTabChange).toHaveBeenCalledWith("menu")
  })
})

describe("Menu: dishes without a photo are short rows", () => {
  it("shows a picture only for a dish that has one, and keeps every dish addable with a named button", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    const rows = screen.getAllByTestId("product-row")
    expect(rows).toHaveLength(2)
    expect(within(rows[0]).getByRole("img", { name: "Classic Burger" })).toBeTruthy()
    expect(within(rows[1]).queryByRole("img")).toBeNull() // no empty picture block for the photoless dish
    expect(within(rows[1]).getByLabelText("Add Veggie Burger to cart")).toBeTruthy()
  })

  it("explains an empty search and offers the way back", () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    fireEvent.change(screen.getByLabelText("Search menu"), { target: { value: "zzzz" } })
    expect(screen.getByText("No items found")).toBeTruthy()
    fireEvent.click(screen.getByRole("button", { name: "Clear search" }))
    expect(screen.getAllByTestId("product-row")).toHaveLength(2)
  })
})

const items = [{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]

describe("Checkout", () => {
  it("pick-up has no delivery section, address field or Delivery Details heading", () => {
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} />)
    expect(screen.queryByText("Delivery Details")).toBeNull()
    expect(screen.queryByLabelText(/delivery address/i)).toBeNull()
    expect(screen.queryByPlaceholderText("Street, Sector, Apartment/House No.")).toBeNull()
    expect(screen.queryByText("Delivery Fee")).toBeNull()
    expect(screen.getByRole("heading", { name: "Pickup Details" })).toBeTruthy()
    expect(screen.getByText(/Pickup at the restaurant counter/)).toBeTruthy()
  })

  it("never blocks Place Order without saying what is missing: after a try, each field and a summary say it", () => {
    const onPlaceOrder = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} onPlaceOrder={onPlaceOrder} />)
    const button = screen.getByRole("button", { name: /Place Order/ }) as HTMLButtonElement
    expect(button.disabled).toBe(false) // it is not silently disabled for missing fields
    fireEvent.click(button)
    expect(onPlaceOrder).not.toHaveBeenCalled()
    expect(screen.getByText("Add your full name.")).toBeTruthy()
    expect(screen.getByText("Add your phone number.")).toBeTruthy()
    expect(screen.getByText("Fix these to place your order")).toBeTruthy()
    expect(screen.getByText(/Check: Full name, Phone number/)).toBeTruthy()
    // The first problem takes focus so the person lands on it.
    expect((document.activeElement as HTMLElement).getAttribute("aria-invalid")).toBe("true")
  })

  it("says why the button is disabled when it has to be (empty cart, closed, unavailable address)", async () => {
    const { rerender } = render(<CustomerCheckoutPage items={[]} />)
    expect((screen.getByRole("button", { name: /Place Order/ }) as HTMLButtonElement).disabled).toBe(true)
    expect(screen.getByTestId("place-order-reason").textContent).toMatch(/cart is empty/i)

    rerender(<CustomerCheckoutPage fulfillmentMode="pickup" isRestaurantClosed items={items} />)
    expect((screen.getByRole("button", { name: /Ordering Unavailable/ }) as HTMLButtonElement).disabled).toBe(true)
    expect(screen.getByTestId("place-order-reason").textContent).toMatch(/not taking online orders/i)

    rerender(<CustomerCheckoutPage items={items} onDeliveryQuote={() => Promise.reject(new Error("no"))} />)
    fireEvent.change(screen.getByLabelText(/delivery address/i), { target: { value: "Nowhere" } })
    await waitFor(() => expect(screen.getByTestId("place-order-reason").textContent).toMatch(/cannot deliver to this address/i), { timeout: 2000 })
    expect((screen.getByRole("button", { name: /Place Order/ }) as HTMLButtonElement).disabled).toBe(true)
  })
})

describe("Item sheet", () => {
  const props = {
    product: { id: "p2", name: "Zinger Burger", description: "Crispy chicken." },
    sizeOptions: [{ id: "s1", name: "Single", price: 520 }, { id: "s2", name: "Double", price: 780 }],
    extras: [{ id: "e1", name: "Extra cheese", price: 60 }, { id: "e2", name: "Fried egg", price: 80 }],
  }

  it("names every control: groups by their question, options by their label, and the actions", () => {
    render(<CustomerProductCustomizationDialog {...props} />)
    expect(screen.getByRole("group", { name: /Choose your size/ })).toBeTruthy()
    expect(screen.getByRole("radio", { name: /Single/ })).toBeTruthy()
    expect(screen.getByRole("radio", { name: /Double/ })).toBeTruthy()
    expect(screen.getByRole("group", { name: /Add extras/ })).toBeTruthy()
    expect(screen.getByRole("checkbox", { name: /Extra cheese/ })).toBeTruthy()
    expect(screen.getByRole("button", { name: "Close product options" })).toBeTruthy()
    expect(screen.getByRole("button", { name: "Decrease Zinger Burger" })).toBeTruthy()
    expect(screen.getByRole("button", { name: /Add [0-9]+ to order/ })).toBeTruthy()
  })

  it("explains a missing required size instead of adding, then adds with the chosen size and live total", () => {
    const onAddToCart = vi.fn()
    render(<CustomerProductCustomizationDialog {...props} onAddToCart={onAddToCart} />)
    expect(screen.getByText("Choose a size to add this to your cart.")).toBeTruthy()
    fireEvent.click(screen.getByRole("button", { name: /Add [0-9]+ to order/ }))
    expect(onAddToCart).not.toHaveBeenCalled()
    expect(screen.getByRole("alert").textContent).toMatch(/Choose a size/)

    fireEvent.click(screen.getByRole("radio", { name: /Double/ }))
    fireEvent.click(screen.getByRole("checkbox", { name: /Extra cheese/ }))
    expect(screen.getByRole("button", { name: /Add [0-9]+ to order/ }).textContent).toContain("Rs. 840")
    fireEvent.click(screen.getByRole("button", { name: /Add [0-9]+ to order/ }))
    expect(onAddToCart).toHaveBeenCalledWith(expect.objectContaining({ sizeId: "s2", extraIds: ["e1"], unitPrice: 840, totalPrice: 840 }))
  })
})

describe("Tracking", () => {
  it("says what is happening and what to do next, and keeps a way to reach the restaurant", () => {
    render(
      <CustomerOrderTrackingPage
        fulfillmentMode="pickup"
        items={[{ id: "a", name: "Classic Burger", quantity: 1, unitPrice: 500 }]}
        orderId="#OP-1"
        restaurantName="Burger Barn"
        restaurantPhone="+92 300 1234567"
        status="ready"
      />,
    )
    expect(screen.getByTestId("next-step").textContent).toMatch(/ready\. Collect it at the counter/i)
    expect(screen.getByRole("heading", { name: "Ready to collect" })).toBeTruthy()
    const call = screen.getByRole("link", { name: /Call Burger Barn/ }) as HTMLAnchorElement
    expect(call.getAttribute("href")).toBe("tel:+923001234567")
    expect(screen.getByRole("list", { name: "Order status" }).querySelector('[aria-current="step"]')).not.toBeNull()
  })
})

describe("Themes reach every page", () => {
  it("the pages and App use design tokens only: no hard-coded colour, radius or shadow that a restaurant theme could not change", () => {
    const sources = import.meta.glob(["../App.tsx", "../features/storefront/*.tsx", "../components/*.tsx"], { eager: true, query: "?raw", import: "default" }) as Record<string, string>
    expect(Object.keys(sources).length).toBeGreaterThan(6)
    for (const [file, source] of Object.entries(sources)) {
      expect(source.match(/#[0-9a-fA-F]{3,8}\b/g) ?? [], `${file}: hex colour`).toEqual([])
      expect(source.match(/(?:rounded|shadow)-\[[^\]]+\]/g) ?? [], `${file}: arbitrary radius or shadow`).toEqual([])
    }
  })

  it("a restaurant theme changes the variables the pages read (and a pale accent is darkened to stay readable)", () => {
    const root = document.createElement("div")
    applyTheme({ accent: "#fde047", headingFont: "poppins", bodyFont: "dm-sans", corners: "sharp" }, root)
    const vars = deriveThemeVars({ accent: "#fde047", headingFont: "poppins", bodyFont: "dm-sans", corners: "sharp" })
    expect(root.style.getPropertyValue("--accent")).toBe(vars["--accent"])
    expect(root.style.getPropertyValue("--accent")).not.toBe("#fde047")
    expect(root.style.getPropertyValue("--radius-control")).toBe("4px")
  })
})
