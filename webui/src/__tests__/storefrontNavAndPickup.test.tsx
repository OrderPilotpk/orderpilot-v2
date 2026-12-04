import { afterEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react"

import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import { SCROLL_SPY_TOLERANCE, barScrollLeftFor, pickActiveCategory } from "../features/storefront/categoryScrollSpy"

afterEach(cleanup)

const items = [{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]

describe("menu: the category being read is the active one", () => {
  // Offset 160: the space the sticky header takes, the same margin a clicked category is scrolled to.
  const sections = [
    { id: "bbq", top: -900 },
    { id: "biryani", top: -400 },
    { id: "burgers", top: 120 },
    { id: "pizza", top: 700 },
  ]

  it("is the last category whose top has reached the header", () => {
    expect(pickActiveCategory(sections, 160, false)).toBe("burgers")
    expect(pickActiveCategory(sections.map((s) => ({ ...s, top: s.top - 600 })), 160, false)).toBe("pizza")
  })

  it("is the first category before any has reached the header", () => {
    expect(pickActiveCategory([{ id: "bbq", top: 300 }, { id: "biryani", top: 900 }], 160, false)).toBe("bbq")
  })

  it("counts a category that landed a few pixels short of the header (the end of a smooth scroll)", () => {
    expect(pickActiveCategory([{ id: "bbq", top: -600 }, { id: "burgers", top: 160 + SCROLL_SPY_TOLERANCE }, { id: "pizza", top: 900 }], 160, false)).toBe("burgers")
    expect(pickActiveCategory([{ id: "bbq", top: -600 }, { id: "burgers", top: 160 + SCROLL_SPY_TOLERANCE + 1 }, { id: "pizza", top: 900 }], 160, false)).toBe("bbq")
  })

  it("is the last category at the bottom of the page, even if it is too short for its top to reach the header", () => {
    expect(pickActiveCategory([{ id: "burgers", top: -300 }, { id: "beverages", top: 420 }], 160, true)).toBe("beverages")
  })

  it("has nothing to pick without categories", () => {
    expect(pickActiveCategory([], 160, false)).toBeNull()
  })

  it("keeps the active button of a sideways bar in view (phones) and leaves a bar that fits alone", () => {
    const bar = { scrollLeft: 0, clientWidth: 300, scrollWidth: 900 }
    expect(barScrollLeftFor({ offsetLeft: 20, offsetWidth: 80 }, bar)).toBeNull()                   // already visible
    expect(barScrollLeftFor({ offsetLeft: 600, offsetWidth: 100 }, bar)).toBe(500)                  // centred
    expect(barScrollLeftFor({ offsetLeft: 850, offsetWidth: 50 }, bar)).toBe(600)                   // never past the end
    expect(barScrollLeftFor({ offsetLeft: 100, offsetWidth: 80 }, { scrollLeft: 400, clientWidth: 300, scrollWidth: 900 })).toBe(0)
    expect(barScrollLeftFor({ offsetLeft: 600, offsetWidth: 100 }, { scrollLeft: 0, clientWidth: 300, scrollWidth: 300 })).toBeNull()   // a side list that does not scroll
  })
})

describe("checkout: a switched-off Delivery / Pick-up choice says so", () => {
  it("shows Pick-up as disabled and explains when it is tapped, without changing the choice", () => {
    const onChange = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="delivery" items={items} onFulfillmentModeChange={onChange} pickupEnabled={false} restaurantName="Halal Meat" />)
    const group = screen.getByRole("group", { name: "How you want your order" })

    const pickup = within(group).getByRole("button", { name: "Pick-up Disabled" })
    expect(pickup.getAttribute("aria-disabled")).toBe("true")
    expect(pickup.getAttribute("aria-pressed")).toBe("false")
    expect(within(group).getByRole("button", { name: "Delivery" }).getAttribute("aria-pressed")).toBe("true")

    fireEvent.click(pickup)
    const popup = screen.getByRole("dialog")
    expect(within(popup).getByText("Pick-up is not available")).toBeTruthy()
    expect(popup.textContent).toContain("Halal Meat is not taking pick-up orders right now")
    expect(popup.textContent).toContain("Please choose delivery instead")
    expect(onChange).not.toHaveBeenCalled()

    fireEvent.click(within(popup).getByRole("button", { name: "Okay" }))
    expect(screen.queryByRole("dialog")).toBeNull()
  })

  it("does the same for a switched-off Delivery", () => {
    const onChange = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="pickup" deliveryEnabled={false} items={items} onFulfillmentModeChange={onChange} />)

    fireEvent.click(screen.getByRole("button", { name: "Delivery Disabled" }))

    const popup = screen.getByRole("dialog")
    expect(within(popup).getByText("Delivery is not available")).toBeTruthy()
    expect(popup.textContent).toContain("This restaurant is not taking delivery orders right now")
    expect(popup.textContent).toContain("Please choose pick-up instead")
    expect(onChange).not.toHaveBeenCalled()
  })

  it("does not suggest the other choice when that one is off too", () => {
    render(<CustomerCheckoutPage deliveryEnabled={false} fulfillmentMode="delivery" items={items} onFulfillmentModeChange={vi.fn()} pickupEnabled={false} />)

    fireEvent.click(screen.getByRole("button", { name: "Pick-up Disabled" }))

    expect(screen.getByRole("dialog").textContent).not.toContain("instead")
  })

  it("leaves an available choice alone: tapping it switches as before and no popup opens", () => {
    const onChange = vi.fn()
    render(<CustomerCheckoutPage fulfillmentMode="delivery" items={items} onFulfillmentModeChange={onChange} />)

    fireEvent.click(screen.getByRole("button", { name: "Pick-up" }))

    expect(onChange).toHaveBeenCalledWith("pickup")
    expect(screen.queryByRole("dialog")).toBeNull()
  })
})

describe("menu page: the category bar follows the scroll", () => {
  const restaurant = { name: "Halal Meat", imageUrl: "", address: "Latifabad", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
  const categories = [
    { id: "c1", name: "BBQ & Karahi", itemCount: 1 },
    { id: "c2", name: "Burgers", itemCount: 1 },
    { id: "c3", name: "Pizza", itemCount: 1 },
  ]
  const products = [
    { id: "p1", categoryId: "c1", name: "Chicken Tikka", description: "", price: 480, imageUrl: "" },
    { id: "p2", categoryId: "c2", name: "Zinger", description: "", price: 690, imageUrl: "" },
    { id: "p3", categoryId: "c3", name: "Margherita", description: "", price: 1150, imageUrl: "" },
  ]
  const tops: Record<string, number> = {}

  afterEach(() => vi.restoreAllMocks())

  function scrollTo(positions: Record<string, number>) {
    Object.assign(tops, positions)
    act(() => {
      window.dispatchEvent(new Event("scroll"))
    })
  }

  function setup() {
    Object.assign(tops, { "menu-category-c1": 300, "menu-category-c2": 1200, "menu-category-c3": 2100 })
    // jsdom has no layout: a page 5000 px tall, 800 px window, scrolled somewhere in the middle (not the bottom).
    Object.defineProperty(document.documentElement, "scrollHeight", { configurable: true, value: 5000 })
    Object.defineProperty(window, "innerHeight", { configurable: true, value: 800 })
    Object.defineProperty(window, "scrollY", { configurable: true, value: 600 })
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const top = tops[this.id] ?? 0
      return { top, bottom: top + 800, left: 0, right: 0, width: 0, height: 800, x: 0, y: top, toJSON: () => ({}) } as DOMRect
    })
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)
  }

  const pressed = () => screen.getAllByRole("button").filter((b) => b.getAttribute("aria-pressed") === "true" && categories.some((c) => c.name === b.textContent)).map((b) => b.textContent)

  it("moves the active category as the customer scrolls down and back up", async () => {
    setup()
    await waitFor(() => expect(pressed()).toEqual(["BBQ & Karahi"]))

    scrollTo({ "menu-category-c1": -700, "menu-category-c2": 150, "menu-category-c3": 1050 })
    await waitFor(() => expect(pressed()).toEqual(["Burgers"]))

    scrollTo({ "menu-category-c1": -1700, "menu-category-c2": -850, "menu-category-c3": 100 })
    await waitFor(() => expect(pressed()).toEqual(["Pizza"]))

    scrollTo({ "menu-category-c1": 100, "menu-category-c2": 1000, "menu-category-c3": 1900 })
    await waitFor(() => expect(pressed()).toEqual(["BBQ & Karahi"]))
  })

  it("does not flip through the categories on the way after a click: the clicked one stays active until the page arrives", async () => {
    Element.prototype.scrollIntoView = vi.fn()
    setup()
    await new Promise((resolve) => setTimeout(resolve, 60))   // the first look at the page has happened
    fireEvent.click(screen.getByRole("button", { name: "Pizza" }))
    expect(pressed()).toEqual(["Pizza"])

    scrollTo({ "menu-category-c1": -500, "menu-category-c2": 400, "menu-category-c3": 1300 })   // passing Burgers on the way
    await new Promise((resolve) => setTimeout(resolve, 60))
    expect(pressed()).toEqual(["Pizza"])

    scrollTo({ "menu-category-c1": -1700, "menu-category-c2": -850, "menu-category-c3": 160 })   // arrived
    await waitFor(() => expect(pressed()).toEqual(["Pizza"]))
  })

  it("lets the customer take the scroll back after a click: wheel or touch ends the wait", async () => {
    Element.prototype.scrollIntoView = vi.fn()
    setup()
    await new Promise((resolve) => setTimeout(resolve, 60))   // the first look at the page has happened
    fireEvent.click(screen.getByRole("button", { name: "Pizza" }))
    fireEvent.wheel(window)

    scrollTo({ "menu-category-c1": -700, "menu-category-c2": 150, "menu-category-c3": 1050 })
    await waitFor(() => expect(pressed()).toEqual(["Burgers"]))
  })
})
