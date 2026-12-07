import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import App from "../App"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

type Contact = { support_whatsapp?: string | null; support_email?: string | null }

const expiredBody = (contact: Contact) => ({
  error: {
    code: "TRIAL_EXPIRED",
    message: "Online ordering is paused because the free trial of this restaurant has ended.",
    details: { restaurant_name: "Turkish Hub", support_whatsapp: null, support_email: null, ...contact },
  },
})

const catalog = {
  restaurant: {
    id: "r1", name: "Turkish Hub", slug: "turkish-hub", currencyLabel: "Rs.", isOpen: true, deliveryFee: 150,
    deliveryEnabled: true, takeawayEnabled: true, address: "x", phone: "0300", rating: 4.5, imageUrl: null,
  },
  categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
  products: [{ id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "d", price: 500, imageUrl: null }],
  deals: [],
}

/** Which routes answer "trial expired" (everything else behaves like a normal restaurant). */
function mockServer(expiredRoutes: string[], contact: Contact = {}) {
  vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
    const url = String(input)
    const json = (body: unknown, status = 200) =>
      new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } })
    if (expiredRoutes.some((route) => url.includes(route))) return json(expiredBody(contact), 403)
    if (url.includes("/resolve")) return json({ data: { slug: "turkish-hub" } })
    if (url.includes("/delivery-quote")) return json({ data: { fee: 100, area: "Area", minimumOrder: null } })
    if (url.includes("/menu")) return json({ data: catalog })
    return json({ data: {} })
  })
}

beforeEach(() => {
  vi.restoreAllMocks()
  window.localStorage.clear()
  window.sessionStorage.clear()
})
afterEach(cleanup)

describe("restaurant whose free trial has ended", () => {
  it("the web menu is replaced by a clear message with a WhatsApp contact button", async () => {
    mockServer(["/menu"], { support_whatsapp: "923110139271" })
    window.history.pushState({}, "", "/")
    render(<App />)

    expect(await screen.findByText("Online ordering is paused")).toBeTruthy()
    expect(screen.getByText("Turkish Hub")).toBeTruthy()
    expect(screen.getByText(/web menu and\s+table QR ordering are switched off/)).toBeTruthy()

    const button = screen.getByRole("link", { name: "Contact us on WhatsApp" }) as HTMLAnchorElement
    expect(button.href).toContain("https://wa.me/923110139271?text=")
    expect(decodeURIComponent(button.href)).toContain("the free trial of Turkish Hub has ended")
    expect(button.target).toBe("_blank")
    expect(button.rel).toContain("noopener")
    expect(screen.queryByText("Classic Burger")).toBeNull()
  })

  it("scanning a table QR shows the same message, not 'Invalid table QR'", async () => {
    mockServer(["/menu", "/table/validate"], { support_whatsapp: "923110139271" })
    window.history.pushState({}, "", "/?table=1&table_token=" + "a".repeat(64))
    render(<App />)

    expect(await screen.findByText("Online ordering is paused")).toBeTruthy()
    expect(screen.getByRole("link", { name: "Contact us on WhatsApp" })).toBeTruthy()
    expect(screen.queryByText("Invalid table QR")).toBeNull()
  })

  it("without a WhatsApp number it offers the support email instead", async () => {
    mockServer(["/menu"], { support_email: "help@orderpilot.pk" })
    window.history.pushState({}, "", "/")
    render(<App />)

    const email = (await screen.findByRole("link", { name: "Email help@orderpilot.pk" })) as HTMLAnchorElement
    expect(email.href).toBe("mailto:help@orderpilot.pk")
    expect(screen.queryByRole("link", { name: "Contact us on WhatsApp" })).toBeNull()
  })

  it("without any contact it still explains, with no broken button", async () => {
    mockServer(["/menu"])
    window.history.pushState({}, "", "/")
    render(<App />)

    expect(await screen.findByText("Online ordering is paused")).toBeTruthy()
    expect(screen.queryByRole("link")).toBeNull()
  })

  it("a customer who is already on the menu when the trial ends gets the message when they place the order", async () => {
    mockServer(["/web-orders"], { support_whatsapp: "923110139271" })
    window.history.pushState({}, "", "/")
    render(<App />)

    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.change(await screen.findByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
    fireEvent.change(screen.getByPlaceholderText("Street, Sector, Apartment/House No."), { target: { value: "House 1, Street 2" } })
    await waitFor(() => expect((screen.getByRole("button", { name: /Place Order/i }) as HTMLButtonElement).disabled).toBe(false))
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))

    expect(await screen.findByText("Online ordering is paused")).toBeTruthy()
  })

  it("a restaurant that is not expired is unaffected", async () => {
    mockServer([])
    window.history.pushState({}, "", "/")
    render(<App />)

    await waitFor(() => expect(screen.getAllByText("Classic Burger").length).toBeGreaterThan(0))
    expect(screen.queryByText("Online ordering is paused")).toBeNull()
  })
})
