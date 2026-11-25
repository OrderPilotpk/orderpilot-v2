import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import App from "../App"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

const restaurant = { name: "Burger Joint", imageUrl: "", address: "x", phone: "0300", rating: 4.5, isOpen: true }
const product = (id: string, categoryId: string, name: string) => ({
  id, categoryId, name, description: "d", price: 500, imageUrl: "",
})
const deal = { id: "d1", title: "Family Combo", description: "d", price: 900, imageUrl: "" }

afterEach(cleanup)

describe("Exclusive Deals section", () => {
  const base = {
    restaurant,
    categories: [{ id: "c1", name: "Burgers", itemCount: 1 }],
    products: [product("p1", "c1", "Classic Burger")],
    cartItems: [],
  }

  it("is not shown when the restaurant has no deals", () => {
    render(<CustomerMenuPage {...base} deals={[]} />)
    expect(screen.queryByText("Exclusive Deals")).toBeNull()
    expect(screen.queryByLabelText("Next deals")).toBeNull()
    expect(screen.queryByRole("button", { name: "Deals" })).toBeNull()
  })

  it("is shown when there is at least one deal", () => {
    render(<CustomerMenuPage {...base} deals={[deal]} />)
    expect(screen.getByText("Exclusive Deals")).toBeTruthy()
    expect(screen.getByText("Family Combo")).toBeTruthy()
    // Deals are a section at the top of the menu, not a tab: there is no bottom navigation any more.
    expect(screen.queryByRole("button", { name: "Deals" })).toBeNull()
  })
})

describe("Categories", () => {
  const props = {
    restaurant,
    deals: [],
    cartItems: [],
    categories: [
      { id: "c1", name: "Burgers", itemCount: 1 },
      { id: "c2", name: "Desserts", itemCount: 0 },
      { id: "c3", name: "Drinks", itemCount: 5 }, // server count is wrong: no dishes arrive for it
    ],
    products: [product("p1", "c1", "Classic Burger")],
  }

  it("hides categories that have no dishes, and shows plain category names (no counts)", () => {
    render(<CustomerMenuPage {...props} />)
    expect(screen.getByRole("button", { name: "Burgers" }).textContent).toBe("Burgers")
    expect(screen.queryByText(/Desserts/)).toBeNull()
    expect(screen.queryByText(/Drinks/)).toBeNull()
  })
})

describe("Category arrows", () => {
  const originals: Array<[string, PropertyDescriptor | undefined]> = []
  function mockOverflow() {
    for (const [name, value] of [["scrollWidth", 1000], ["clientWidth", 300]] as const) {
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

  const categories = Array.from({ length: 8 }, (_, i) => ({ id: `c${i}`, name: `Category ${i}`, itemCount: 1 }))
  const products = categories.map((c, i) => product(`p${i}`, c.id, `Dish ${i}`))

  it("shows a next arrow at the start, and a previous arrow once scrolled", async () => {
    mockOverflow()
    const scrollBy = vi.fn()
    HTMLElement.prototype.scrollBy = scrollBy as unknown as typeof HTMLElement.prototype.scrollBy
    render(<CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} />)

    await waitFor(() => expect(screen.getByLabelText("View next categories")).toBeTruthy())
    expect(screen.queryByLabelText("View previous categories")).toBeNull()

    const row = screen.getByRole("button", { name: "Category 0" }).parentElement as HTMLElement
    await act(async () => {
      row.scrollLeft = 200
      row.dispatchEvent(new Event("scroll"))
    })
    const previous = await screen.findByLabelText("View previous categories")
    fireEvent.click(previous)
    expect(scrollBy).toHaveBeenCalledWith(expect.objectContaining({ left: expect.any(Number) }))
    expect((scrollBy.mock.calls[0][0] as { left: number }).left).toBeLessThan(0)
  })
})

describe("Invalid table QR message", () => {
  beforeEach(() => vi.restoreAllMocks())

  function mockValidate(status: number, code: string, message: string) {
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      const json = (body: unknown, st = 200) =>
        new Response(JSON.stringify(body), { status: st, headers: { "Content-Type": "application/json" } })
      if (url.includes("/resolve")) return json({ data: { slug: "burger-joint" } })
      if (url.includes("/table/validate")) return json({ error: { code, message } }, status)
      return json({ data: {} })
    })
  }

  it("says dine-in is switched off when the server says so", async () => {
    mockValidate(403, "DINE_IN_DISABLED", "Dine-in ordering is currently disabled for this restaurant.")
    window.history.pushState({}, "", "/?table=1&table_token=" + "a".repeat(64))
    render(<App />)
    await screen.findByText(/Table ordering is switched off for this restaurant right now/)
  })

  it("keeps the generic message for a QR that is simply not valid", async () => {
    mockValidate(422, "INVALID_TABLE_QR", "This table QR is not valid.")
    window.history.pushState({}, "", "/?table=1&table_token=" + "b".repeat(64))
    render(<App />)
    await screen.findByText(/This table QR is no longer active/)
  })
})

describe("Deal arrows", () => {
  const originals: Array<[string, PropertyDescriptor | undefined]> = []
  function mockWidths(scrollWidth: number, clientWidth: number) {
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

  const props = {
    restaurant,
    categories: [{ id: "c1", name: "Burgers", itemCount: 1 }],
    products: [product("p1", "c1", "Classic Burger")],
    cartItems: [],
  }

  it("are hidden when the deals fit (for example a single deal)", async () => {
    mockWidths(300, 300)
    render(<CustomerMenuPage {...props} deals={[deal]} />)
    expect(screen.getByText("Family Combo")).toBeTruthy()
    await act(async () => {})
    expect(screen.queryByLabelText("Previous deals")).toBeNull()
    expect(screen.queryByLabelText("Next deals")).toBeNull()
  })

  it("are shown when the deals do not fit in the row", async () => {
    mockWidths(1200, 300)
    render(<CustomerMenuPage {...props} deals={[deal, { ...deal, id: "d2", title: "Lunch Box" }, { ...deal, id: "d3", title: "Dream Deal" }]} />)
    await waitFor(() => expect(screen.getByLabelText("Next deals")).toBeTruthy())
    expect(screen.getByLabelText("Previous deals")).toBeTruthy()
  })
})

describe("Deal pictures", () => {
  it("shows the uploaded picture of a deal, and the placeholder when there is none", () => {
    const base = {
      restaurant,
      categories: [{ id: "c1", name: "Burgers", itemCount: 1 }],
      products: [product("p1", "c1", "Classic Burger")],
      cartItems: [],
    }
    const { container, rerender } = render(
      <CustomerMenuPage {...base} deals={[{ ...deal, imageUrl: "https://api.example/api/v1/media/menu-deals/d1?v=abc" }]} />,
    )
    expect(container.querySelector('img[src="https://api.example/api/v1/media/menu-deals/d1?v=abc"]')).not.toBeNull()

    rerender(<CustomerMenuPage {...base} deals={[{ ...deal, imageUrl: null }]} />)
    expect(screen.getByRole("img", { name: "Family Combo" })).toBeTruthy()
  })
})
