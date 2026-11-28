import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, render, screen, waitFor } from "@testing-library/react"

import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import App from "../App"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

function mockStore(imageUrl: string | null) {
  vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
    const url = String(input)
    const json = (data: unknown) =>
      new Response(JSON.stringify({ data }), { status: 200, headers: { "Content-Type": "application/json" } })
    if (url.includes("/resolve")) return json({ slug: "burger-joint" })
    if (url.includes("/menu")) {
      return json({
        restaurant: {
          id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true, deliveryFee: 150,
          deliveryEnabled: true, takeawayEnabled: true, address: "x", phone: "0300", rating: 4.5, imageUrl, heroImageUrl: null,
        },
        categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
        products: [{ id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "d", price: 500, imageUrl: null }],
        deals: [],
      })
    }
    return json({})
  })
}

const icon = () => document.querySelector<HTMLLinkElement>('link[rel~="icon"]')

describe("browser tab icon", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    document.head.querySelectorAll('link[rel~="icon"]').forEach((node) => node.remove())
    // what index.html ships: an empty icon, so there is no default one
    const link = document.createElement("link")
    link.setAttribute("rel", "icon")
    link.setAttribute("href", "data:,")
    document.head.appendChild(link)
    window.history.pushState({}, "", "/")
  })
  afterEach(cleanup)

  it("is the restaurant's own logo once the menu has loaded", async () => {
    mockStore("https://api.example/api/v1/media/logo.png?v=1")
    render(<App />)
    await waitFor(() => expect(icon()?.getAttribute("href")).toBe("https://api.example/api/v1/media/logo.png?v=1"))
  })

  it("stays empty (no icon) for a restaurant without a logo", async () => {
    mockStore(null)
    render(<App />)
    await waitFor(() => expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0))
    expect(icon()?.getAttribute("href")).toBe("data:,")
  })

  it("is put back to empty when the page goes away", async () => {
    mockStore("https://api.example/logo.png")
    const { unmount } = render(<App />)
    await waitFor(() => expect(icon()?.getAttribute("href")).toBe("https://api.example/logo.png"))
    unmount()
    expect(icon()?.getAttribute("href")).toBe("data:,")
  })
})

describe("no Google / Facebook sign-in, no customer login", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    window.history.pushState({}, "", "/login")
  })
  afterEach(cleanup)

  it("an old /login link opens the menu instead", async () => {
    mockStore(null)
    render(<App />)
    await waitFor(() => expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0))
    expect(screen.queryByText(/Continue with Google/i)).toBeNull()
    expect(screen.queryByText(/Continue with Facebook/i)).toBeNull()
    expect(screen.queryByText(/Continue as Guest/i)).toBeNull()
    expect(window.location.pathname).toBe("/")
  })

  it("the menu has no Account tab, no sign-in control and no bottom navigation", () => {
    const restaurant = { name: "Burger Joint", imageUrl: "", address: "x", phone: "0300", rating: 4.5, isOpen: true }
    render(
      <CustomerMenuPage
        cartItems={[]}
        categories={[]}
        deals={[]}
        onMobileTabChange={vi.fn()}
        products={[]}
        restaurant={restaurant}
      />,
    )
    expect(screen.queryByRole("button", { name: "Account" })).toBeNull()
    expect(screen.queryByRole("button", { name: /sign in|log in|login/i })).toBeNull()
    expect(screen.queryByRole("navigation", { name: "Customer menu navigation" })).toBeNull()
    // An empty cart has no "View cart" bar.
    expect(screen.queryByRole("button", { name: /View cart/ })).toBeNull()
  })

  it("the checkout navigation has no Account tab either", () => {
    render(<CustomerCheckoutPage items={[]} onMobileTabChange={vi.fn()} />)
    expect(screen.queryByRole("button", { name: "Account" })).toBeNull()
  })

  it("no social-login code is left in the web menu source", () => {
    const sources = import.meta.glob(["../**/*.{ts,tsx}", "!../__tests__/**"], {
      eager: true,
      query: "?raw",
      import: "default",
    }) as Record<string, string>
    expect(Object.keys(sources).length).toBeGreaterThan(10)
    for (const [file, source] of Object.entries(sources)) {
      expect(source, file).not.toMatch(/Continue with (Google|Facebook)/i)
      expect(source, file).not.toMatch(/onGoogleLogin|onFacebookLogin|GoogleIcon|FacebookIcon/)
    }
  })
})
