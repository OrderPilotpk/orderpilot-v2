import { useState } from "react"
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react"
import { afterEach, describe, expect, it, vi } from "vitest"

import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerProductCustomizationDialog } from "../features/storefront/customer-product-customization-dialog"
import { DishImage } from "../components/dish-image"
import { PaymentAccountDetails } from "../features/storefront/payment-account-details"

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
const deal = { id: "d1", title: "Burger Deal", description: "Two burgers", price: 1000 }
const cartItems = [{ id: "ci1", productId: "p1", name: "Classic Burger", quantity: 2, price: 650, imageUrl: "" }]

/** Every control inside `root` must carry the explicit focus ring classes. */
function expectRings(root: HTMLElement) {
  const controls = Array.from(root.querySelectorAll<HTMLElement>("button, a[href], input, select, textarea"))
  expect(controls.length).toBeGreaterThan(0)
  const missing = controls
    .filter((el) => !/focus-visible:ring-2/.test(el.className) || !/focus-visible:ring-accent/.test(el.className))
    .map((el) => `${el.tagName.toLowerCase()} "${el.getAttribute("aria-label") ?? el.textContent?.trim().slice(0, 30) ?? ""}"`)
  expect(missing).toEqual([])
}

describe("menu search and the category pills", () => {
  it("while a search is active only categories with a match remain, and a pill scrolls to its section", () => {
    const scrollIntoView = vi.fn()
    window.HTMLElement.prototype.scrollIntoView = scrollIntoView
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[deal]} products={products} restaurant={restaurant} />)

    fireEvent.change(screen.getByLabelText("Search menu"), { target: { value: "cola" } })
    expect(screen.queryByRole("button", { name: "Burgers" })).toBeNull()
    fireEvent.click(screen.getByRole("button", { name: "Drinks" }))
    expect(scrollIntoView).toHaveBeenCalled()
    expect(document.getElementById("menu-category-c2")).not.toBeNull()
  })
})

describe("deal arrows stop at the ends of the row", () => {
  const originals: Array<[string, PropertyDescriptor | undefined]> = []
  function mockSizes(scrollWidth: number, clientWidth: number) {
    for (const [name, value] of [["scrollWidth", scrollWidth], ["clientWidth", clientWidth]] as const) {
      originals.push([name, Object.getOwnPropertyDescriptor(HTMLElement.prototype, name)])
      Object.defineProperty(HTMLElement.prototype, name, { configurable: true, get: () => value })
    }
  }
  afterEach(() => {
    for (const [name, desc] of originals.splice(0)) {
      if (desc) Object.defineProperty(HTMLElement.prototype, name, desc)
      else delete (HTMLElement.prototype as unknown as Record<string, unknown>)[name]
    }
  })

  it("disables Previous at the start and Next at the end", async () => {
    mockSizes(1200, 300)
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[deal, { ...deal, id: "d2", title: "Lunch Box" }, { ...deal, id: "d3", title: "Dream Deal" }]} products={products} restaurant={restaurant} />)

    const previous = await screen.findByLabelText("Previous deals")
    const next = screen.getByLabelText("Next deals") as HTMLButtonElement
    expect((previous as HTMLButtonElement).disabled).toBe(true)
    expect(previous.getAttribute("aria-disabled")).toBe("true")
    expect(next.disabled).toBe(false)

    // Scroll the row to its far end.
    const row = document.querySelector<HTMLElement>("#exclusive-deals .snap-x")!
    row.scrollLeft = 900
    await act(async () => {
      row.dispatchEvent(new Event("scroll"))
    })
    expect((screen.getByLabelText("Previous deals") as HTMLButtonElement).disabled).toBe(false)
    expect((screen.getByLabelText("Next deals") as HTMLButtonElement).disabled).toBe(true)
    expect(screen.getByLabelText("Next deals").getAttribute("aria-disabled")).toBe("true")
  })
})

describe("focus goes back to the opener", () => {
  it("returns to the dish row button after the dish dialog is closed with Escape", async () => {
    function Harness() {
      const [open, setOpen] = useState(false)
      return (
        <div>
          <button onClick={() => setOpen(true)} type="button">Open dish</button>
          <CustomerProductCustomizationDialog basePrice={250} onOpenChange={setOpen} open={open} product={{ id: "p5", name: "Masala Fries", description: "", imageUrl: "" }} />
        </div>
      )
    }
    render(<Harness />)
    const opener = screen.getByRole("button", { name: "Open dish" })
    opener.focus()
    fireEvent.click(opener)
    await screen.findByRole("dialog", { name: "Masala Fries" })

    fireEvent.keyDown(screen.getByRole("dialog"), { key: "Escape" })
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull())
    await waitFor(() => expect(document.activeElement).toBe(opener))
  })

  it("returns to the Order details pill after the order details window is closed with Escape", async () => {
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    const pill = screen.getByTestId("order-details-pill")
    pill.focus()
    fireEvent.click(pill)
    await screen.findByTestId("order-details-dialog")

    fireEvent.keyDown(window, { key: "Escape" })
    await waitFor(() => expect(screen.queryByTestId("order-details-dialog")).toBeNull())
    expect(document.activeElement).toBe(pill)
  })

  it("returns to the cart button after the cart is closed with Escape", async () => {
    render(<CustomerMenuPage cartItems={cartItems} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    const opener = screen.getByTestId("top-cart-button")
    opener.focus()
    fireEvent.click(opener)
    await screen.findByRole("dialog", { name: "Cart" })

    fireEvent.keyDown(window, { key: "Escape" })
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Cart" })).toBeNull())
    expect(document.activeElement).toBe(opener)
  })
})

describe("visible keyboard focus rings", () => {
  it("every control in the cart drawer has the ring", () => {
    render(<CustomerMenuPage activeMobileTab="cart" cartItems={cartItems} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    expectRings(screen.getByRole("dialog", { name: "Cart" }))
  })

  it("every control in the order details window has the ring", async () => {
    render(
      <CustomerMenuPage
        cartItems={[]}
        categories={categories}
        deals={[]}
        deliveryZones={[{ name: "Latifabad", fee: 150, minOrder: 500 }]}
        fulfillmentMode="delivery"
        products={products}
        restaurant={{ ...restaurant, deliveryEnabled: true, takeawayEnabled: true }}
      />,
    )
    fireEvent.click(screen.getByTestId("order-details-pill"))
    expectRings(await screen.findByTestId("order-details-dialog"))
  })

  it("every control in the dish dialog has the ring", () => {
    render(
      <CustomerProductCustomizationDialog
        extras={[{ id: "e1", name: "Extra cheese", price: 60 }]}
        product={{ id: "p2", name: "Zinger Burger", description: "Crispy.", imageUrl: "" }}
        sizeOptions={[{ id: "s1", name: "Single", price: 520 }, { id: "s2", name: "Double", price: 780 }]}
      />,
    )
    expectRings(screen.getByRole("dialog", { name: "Zinger Burger" }))
  })

  it("every control on the checkout page has the ring", () => {
    const { container } = render(
      <CustomerCheckoutPage
        fulfillmentMode="delivery"
        items={[{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 2, unitPrice: 500 }]}
        onPlaceOrder={vi.fn()}
      />,
    )
    expectRings(container)
  })
})

describe("checkout field limits match the server", () => {
  it("stops typing at 180 characters for the name, 32 for the phone and 500 for the address and the note", () => {
    render(
      <CustomerCheckoutPage
        fulfillmentMode="delivery"
        items={[{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]}
        onPlaceOrder={vi.fn()}
      />,
    )
    expect((screen.getByLabelText("Full Name") as HTMLInputElement).maxLength).toBe(180)
    expect((screen.getByLabelText("Phone Number") as HTMLInputElement).maxLength).toBe(32)
    expect((screen.getByLabelText("Delivery Address") as HTMLTextAreaElement).maxLength).toBe(500)
    expect((screen.getByLabelText(/Note for the restaurant/) as HTMLTextAreaElement).maxLength).toBe(500)
  })
})

describe("payment choices are big enough to hit", () => {
  it("the whole option row is at least 44px tall and the radio itself is a 44px target", () => {
    render(
      <CustomerCheckoutPage
        fulfillmentMode="pickup"
        items={[{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]}
        onPlaceOrder={vi.fn()}
      />,
    )
    const radios = screen.getAllByRole("radio")
    expect(radios.length).toBeGreaterThan(0)
    for (const radio of radios) {
      expect(radio.className).toMatch(/\bsize-11\b|\bmin-h-11\b/)
      expect(radio.closest("label")!.className).toMatch(/min-h-1[1-9]/)
    }
  })
})

describe("images", () => {
  it("a picture with no alt text is hidden from assistive technology, never an unnamed image", () => {
    const { container } = render(<DishImage alt="" src="" className="size-16" />)
    expect(container.querySelector('[role="img"]')).toBeNull()
    expect(container.firstElementChild?.getAttribute("aria-hidden")).toBe("true")
  })

  it("a named placeholder is still an image with its name", () => {
    render(<DishImage alt="Classic Burger" src="" />)
    expect(screen.getByRole("img", { name: "Classic Burger" })).toBeTruthy()
  })

  it("the cart drawer has no unnamed image", () => {
    render(<CustomerMenuPage activeMobileTab="cart" cartItems={cartItems} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
    const drawer = screen.getByRole("dialog", { name: "Cart" })
    for (const image of Array.from(drawer.querySelectorAll('[role="img"]'))) {
      expect(image.getAttribute("aria-label")).toBeTruthy()
    }
    expect(within(drawer).queryAllByRole("img", { name: "" })).toHaveLength(0)
  })
})

describe("Pay with box: a valid definition list", () => {
  it("keeps the copy buttons outside the lists and puts only a term and its value in each", () => {
    const { container } = render(<PaymentAccountDetails account={{ bankName: "Meezan", accountTitle: "Burger Barn", accountNumber: "0123456789", iban: "PK00MEZN0000000123456789" } as never} />)
    const lists = Array.from(container.querySelectorAll("dl"))
    expect(lists.length).toBe(4)
    for (const dl of lists) {
      expect(dl.querySelector("button")).toBeNull()
      for (const child of Array.from(dl.children)) {
        expect(child.tagName).toBe("DIV")
        for (const inner of Array.from(child.children)) expect(["DT", "DD"]).toContain(inner.tagName)
      }
    }
    expect(screen.getByRole("button", { name: /Copy account number/i })).toBeTruthy()
  })
})
