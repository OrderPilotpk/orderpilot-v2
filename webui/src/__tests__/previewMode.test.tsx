import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react"

import App from "../App"
import { isPreviewMode, parsePreviewDraft, subscribePreview, PREVIEW_MESSAGE, PREVIEW_READY } from "../lib/previewMode"

const DASHBOARD = "https://app.example.com"

/** Two real (empty) windows: one plays the dashboard that frames us, the other a stranger. */
function makeWindows() {
  const dashboardFrame = document.createElement("iframe")
  const strangerFrame = document.createElement("iframe")
  document.body.append(dashboardFrame, strangerFrame)
  return { dashboard: dashboardFrame.contentWindow as Window, stranger: strangerFrame.contentWindow as Window, remove: () => { dashboardFrame.remove(); strangerFrame.remove() } }
}

function frameAs(parent: Window) {
  Object.defineProperty(window, "parent", { configurable: true, value: parent })
}
function unframe() {
  Object.defineProperty(window, "parent", { configurable: true, value: window })
}

function send(origin: string, source: Window | null, data: unknown) {
  window.dispatchEvent(new MessageEvent("message", { data, origin, source }))
}

const draft = { type: PREVIEW_MESSAGE, theme: { accent: "#6b21a8", headingFont: "lora", bodyFont: "inter" }, banners: ["https://b/1.webp"], announcement: { text: "Hello" } }

afterEach(() => {
  cleanup()
  unframe()
  window.sessionStorage.clear()
  window.history.pushState({}, "", "/")
})

describe("isPreviewMode", () => {
  it("is false outside an iframe, even with ?preview=1", () => {
    window.history.pushState({}, "", "/?preview=1")
    expect(isPreviewMode()).toBe(false)
  })

  it("is false inside an iframe without ?preview=1", () => {
    const w = makeWindows()
    frameAs(w.dashboard)
    expect(isPreviewMode()).toBe(false)
    w.remove()
  })

  it("stays on in the same frame after in-app navigation or a reload dropped ?preview=1", () => {
    const w = makeWindows()
    frameAs(w.dashboard)
    window.history.pushState({}, "", "/?preview=1")
    expect(isPreviewMode()).toBe(true)
    window.history.pushState({}, "", "/checkout")
    expect(isPreviewMode()).toBe(true)
    w.remove()
  })

  it("is never on outside an iframe, even when the flag was remembered", () => {
    const w = makeWindows()
    frameAs(w.dashboard)
    window.history.pushState({}, "", "/?preview=1")
    isPreviewMode()
    unframe()
    window.history.pushState({}, "", "/")
    expect(isPreviewMode()).toBe(false)
    w.remove()
  })

  it("is true inside an iframe with ?preview=1", () => {
    const w = makeWindows()
    frameAs(w.dashboard)
    window.history.pushState({}, "", "/?preview=1")
    expect(isPreviewMode()).toBe(true)
    w.remove()
  })
})

describe("parsePreviewDraft", () => {
  it("keeps valid fields only", () => {
    const parsed = parsePreviewDraft({
      type: PREVIEW_MESSAGE,
      theme: { accent: "nope", headingFont: "comic", bodyFont: "inter" },
      banners: ["https://b/1.webp", "javascript:alert(1)", 5, "blob:abc", "data:image/png;base64,AAA", "https://b/2", "https://b/3", "https://b/4", "https://b/5"],
      announcement: { text: "x".repeat(300) },
    })
    expect(parsed?.theme?.accent).toBe("#15803d")
    expect(parsed?.theme?.bodyFont).toBe("inter")
    expect(parsed?.banners).toEqual(["https://b/1.webp", "blob:abc", "data:image/png;base64,AAA", "https://b/2", "https://b/3"])
    expect(parsed?.announcement?.text).toHaveLength(120)
  })

  it("rejects anything that is not a preview message", () => {
    expect(parsePreviewDraft({ type: "other" })).toBeNull()
    expect(parsePreviewDraft(null)).toBeNull()
    expect(parsePreviewDraft("x")).toBeNull()
  })
})

describe("subscribePreview", () => {
  it("applies a message from an allowed origin sent by the parent window", () => {
    const w = makeWindows()
    frameAs(w.dashboard)
    const onDraft = vi.fn()
    const stop = subscribePreview(onDraft, [DASHBOARD])
    send(DASHBOARD, w.dashboard, draft)
    expect(onDraft).toHaveBeenCalledTimes(1)
    expect(onDraft.mock.calls[0][0].banners).toEqual(["https://b/1.webp"])
    stop()
    w.remove()
  })

  it("ignores a message from a wrong origin", () => {
    const w = makeWindows()
    frameAs(w.dashboard)
    const onDraft = vi.fn()
    const stop = subscribePreview(onDraft, [DASHBOARD])
    send("https://evil.example.com", w.dashboard, draft)
    expect(onDraft).not.toHaveBeenCalled()
    stop()
    w.remove()
  })

  it("ignores a message from the right origin that did not come from the parent window", () => {
    const w = makeWindows()
    frameAs(w.dashboard)
    const onDraft = vi.fn()
    const stop = subscribePreview(onDraft, [DASHBOARD])
    send(DASHBOARD, w.stranger, draft)
    send(DASHBOARD, null, draft)
    expect(onDraft).not.toHaveBeenCalled()
    stop()
    w.remove()
  })

  it("tells each allowed origin that it is ready, never '*'", () => {
    const w = makeWindows()
    const post = vi.spyOn(w.dashboard, "postMessage").mockImplementation(() => undefined)
    frameAs(w.dashboard)
    const stop = subscribePreview(() => undefined, [DASHBOARD])
    expect(post).toHaveBeenCalledWith({ type: PREVIEW_READY }, DASHBOARD)
    expect(post.mock.calls.every((call) => (call[1] as unknown) !== "*")).toBe(true)
    stop()
    w.remove()
  })
})

describe("the storefront in preview mode never places an order or opens WhatsApp", () => {
  const menu = {
    restaurant: {
      id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true,
      deliveryFee: 150, deliveryEnabled: true, takeawayEnabled: true, address: "x", phone: "0300", rating: 4.5,
      imageUrl: null, heroImageUrl: null, paymentMethods: [{ code: "cod", name: "Cash on Delivery" }],
    },
    categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
    products: [{ id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "d", price: 500, imageUrl: null }],
    deals: [],
  }
  const json = (data: unknown) => new Response(JSON.stringify({ data }), { status: 200, headers: { "Content-Type": "application/json" } })

  beforeEach(() => {
    vi.restoreAllMocks()
    window.localStorage.clear()
    window.sessionStorage.clear()
  })

  it("does not call the order API, and says so", async () => {
    const w = makeWindows()
    const fetchSpy = vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      if (url.includes("/resolve")) return json({ slug: "burger-joint" })
      if (url.includes("/delivery-quote")) return json({ fee: 100, area: "Area", minimumOrder: null })
      if (url.includes("/menu")) return json(menu)
      return json({})
    })
    frameAs(w.dashboard)
    window.history.pushState({}, "", "/?preview=1")
    render(<App />)
    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.click(await screen.findByRole("button", { name: "Pick-up" }))
    fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "0300 1234567" } })
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))

    expect((await screen.findByTestId("order-error")).textContent).toContain("preview")
    expect(fetchSpy.mock.calls.some(([url]) => String(url).includes("/web-orders") || String(url).includes("/orders"))).toBe(false)
    w.remove()
  })

  it("applies a draft from the dashboard to the page", async () => {
    const w = makeWindows()
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => (String(input).includes("/menu") ? json(menu) : String(input).includes("/resolve") ? json({ slug: "burger-joint" }) : json({})))
    vi.stubEnv("VITE_PREVIEW_ALLOWED_ORIGINS", DASHBOARD)
    frameAs(w.dashboard)
    window.history.pushState({}, "", "/?preview=1")
    render(<App />)
    await screen.findByLabelText("Add Classic Burger to cart")

    act(() => send(DASHBOARD, w.dashboard, draft))

    await waitFor(() => expect(screen.getByTestId("announcement-bar").textContent).toContain("Hello"))
    expect(document.documentElement.style.getPropertyValue("--accent")).toBe("#6b21a8")
    vi.unstubAllEnvs()
    w.remove()
  })

  it("does not follow a WhatsApp or phone link", async () => {
    const w = makeWindows()
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => (String(input).includes("/menu") ? json(menu) : String(input).includes("/resolve") ? json({ slug: "burger-joint" }) : json({})))
    frameAs(w.dashboard)
    window.history.pushState({}, "", "/?preview=1")
    render(<App />)
    await screen.findByLabelText("Add Classic Burger to cart")
    const link = document.createElement("a")
    link.href = "https://wa.me/923001234567"
    document.body.append(link)
    const event = new MouseEvent("click", { bubbles: true, cancelable: true })
    link.dispatchEvent(event)
    expect(event.defaultPrevented).toBe(true)
    link.remove()
    w.remove()
  })
})
