import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import App from "../App"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

const CLOSED_BANNER =
  "We are closed right now. You can look at the menu, but online orders are paused until we open."

const product = {
  id: "prod-1",
  categoryId: "cat-1",
  name: "Classic Burger",
  description: "Juicy beef burger",
  price: 500,
  imageUrl: null,
}

function menuData(isOpen: boolean | null) {
  return {
    restaurant: {
      id: "r1",
      name: "Burger Joint",
      slug: "burger-joint",
      currencyLabel: "Rs.",
      isOpen,
      deliveryFee: 150,
      deliveryEnabled: true,
      takeawayEnabled: true,
      address: "123 Main St",
      phone: "+923001112233",
      rating: 4.5,
      imageUrl: null,
      heroImageUrl: null,
    },
    categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
    products: [product],
    deals: [],
  }
}

function mockFetch(isOpen: boolean | null) {
  vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
    const url = String(input)
    const json = (data: unknown) =>
      new Response(JSON.stringify({ data }), { status: 200, headers: { "Content-Type": "application/json" } })
    if (url.includes("/resolve")) return json({ slug: "burger-joint" })
    if (url.includes("/table/validate")) return json({ valid: true, table: "07" })
    if (url.includes("/menu")) return json(menuData(isOpen))
    return json({})
  })
}

const baseMenuProps = {
  categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
  products: [product],
  deals: [],
  cartItems: [
    { id: "c1", productId: "prod-1", name: "Classic Burger", imageUrl: "", price: 500, quantity: 1 },
  ],
}

function restaurant(isOpen: boolean | null) {
  return {
    name: "Burger Joint",
    imageUrl: "",
    address: "123 Main St",
    phone: "+923001112233",
    rating: 4.5,
    isOpen,
  }
}

describe("Closed restaurant (online ordering)", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    window.localStorage.clear()
    window.sessionStorage.clear()
  })
  afterEach(cleanup)

  describe("CustomerMenuPage", () => {
    it("closed delivery store: banner shown, add and checkout disabled, menu still visible", () => {
      render(<CustomerMenuPage {...baseMenuProps} restaurant={restaurant(false)} />)
      expect(screen.getByText(CLOSED_BANNER)).toBeTruthy()
      expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0)
      expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(true)
      expect(
        (screen.getByRole("button", { name: /Proceed to Checkout/i }) as HTMLButtonElement).disabled,
      ).toBe(true)
    })

    it("open store is unchanged", () => {
      render(<CustomerMenuPage {...baseMenuProps} restaurant={restaurant(true)} />)
      expect(screen.queryByText(CLOSED_BANNER)).toBeNull()
      expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(false)
      expect(
        (screen.getByRole("button", { name: /Proceed to Checkout/i }) as HTMLButtonElement).disabled,
      ).toBe(false)
    })

    it("isOpen null (hours not configured) is not treated as closed", () => {
      render(<CustomerMenuPage {...baseMenuProps} restaurant={restaurant(null)} />)
      expect(screen.queryByText(CLOSED_BANNER)).toBeNull()
      expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(false)
    })

    it("dine-in guests are never blocked even if the restaurant is closed", () => {
      render(
        <CustomerMenuPage {...baseMenuProps} fulfillmentMode="dine_in" isDineIn restaurant={restaurant(false)} tableNumber="07" />,
      )
      expect(screen.queryByText(CLOSED_BANNER)).toBeNull()
      expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(false)
    })
  })

  describe("CustomerCheckoutPage", () => {
    const items = [{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]

    it("closed: shows the message and disables placing the order", () => {
      render(<CustomerCheckoutPage fulfillmentMode="pickup" isRestaurantClosed items={items} />)
      expect(screen.getByText(CLOSED_BANNER)).toBeTruthy()
      expect(
        (screen.getByRole("button", { name: /Ordering Unavailable/i }) as HTMLButtonElement).disabled,
      ).toBe(true)
    })

    it("dine-in checkout ignores the closed flag", () => {
      render(<CustomerCheckoutPage isDineIn isRestaurantClosed items={items} tableNumber="07" />)
      expect(screen.queryByText(CLOSED_BANNER)).toBeNull()
    })
  })

  describe("App", () => {
    it("closed store still renders the menu with the banner (not the Store unavailable page)", async () => {
      mockFetch(false)
      window.history.pushState({}, "", "/")
      render(<App />)
      await waitFor(() => expect(screen.getByText(CLOSED_BANNER)).toBeTruthy())
      expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0)
      expect(screen.queryByText("Store unavailable")).toBeNull()
      expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(true)
    })

    it("closed store with a table session is not blocked", async () => {
      mockFetch(false)
      window.history.pushState({}, "", "/?table=07&table_token=valid_token")
      render(<App />)
      await waitFor(() => expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0))
      expect(screen.queryByText(CLOSED_BANNER)).toBeNull()
      expect(screen.queryByText("Store unavailable")).toBeNull()
      expect((screen.getByLabelText("Add Classic Burger to cart") as HTMLButtonElement).disabled).toBe(false)
    })

    it("isOpen null shows no banner", async () => {
      mockFetch(null)
      window.history.pushState({}, "", "/")
      render(<App />)
      await waitFor(() => expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0))
      expect(screen.queryByText(CLOSED_BANNER)).toBeNull()
    })
  })
})

describe("Restaurant rating and logo", () => {
  afterEach(cleanup)
  const props = {
    categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
    products: [product],
    deals: [],
    cartItems: [],
  }

  it("shows no stars when the restaurant has no rating", () => {
    const { container } = render(
      <CustomerMenuPage {...props} restaurant={{ ...restaurant(true), rating: null }} />,
    )
    expect(container.querySelector("svg.lucide-star")).toBeNull()
    expect(screen.queryByText(/\(\d\.\d\)/)).toBeNull()
  })

  it("shows the rating when there is one", () => {
    render(<CustomerMenuPage {...props} restaurant={{ ...restaurant(true), rating: 4.5 }} />)
    expect(screen.getByText("(4.5)")).toBeTruthy()
  })

  it("uses the first-letter avatar when the restaurant has no logo", () => {
    render(<CustomerMenuPage {...props} restaurant={{ ...restaurant(true), imageUrl: null }} />)
    expect(screen.getByRole("img", { name: "Burger Joint" }).textContent).toBe("B")
  })
})

describe("Page title", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    document.title = "Order online"
  })
  afterEach(cleanup)

  it("is set from the loaded restaurant name", async () => {
    mockFetch(true)
    window.history.pushState({}, "", "/")
    render(<App />)
    await waitFor(() => expect(document.title).toBe("Burger Joint | Menu"))
  })

  it("shows the table number in table mode and is restored on unmount", async () => {
    mockFetch(true)
    window.history.pushState({}, "", "/?table=07&table_token=valid_token")
    const { unmount } = render(<App />)
    await waitFor(() => expect(document.title).toBe("Table 07 | Burger Joint"))
    unmount()
    expect(document.title).toBe("Order online")
  })
})

describe("Checkout back button", () => {
  afterEach(cleanup)

  it("goes back to the menu", () => {
    const onMobileTabChange = vi.fn()
    render(
      <CustomerCheckoutPage
        items={[{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]}
        onMobileTabChange={onMobileTabChange}
      />,
    )
    fireEvent.click(screen.getByRole("button", { name: /Back to menu/i }))
    expect(onMobileTabChange).toHaveBeenCalledWith("menu")
  })
})
