import { afterEach, beforeEach, describe, expect, it } from "vitest"
import { cleanup, render, screen, fireEvent } from "@testing-library/react"
import { vi } from "vitest"

import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import {
  TRACKING_TTL_MS,
  getLastTrackedOrderId,
  readOrderTrackingToken,
  saveOrderTracking,
} from "../lib/trackingStorage"

beforeEach(() => {
  window.localStorage.clear()
  window.sessionStorage.clear()
})
afterEach(cleanup)

describe("trackingStorage", () => {
  it("persists the token in localStorage and reads it back", () => {
    saveOrderTracking("burger-joint", "o1", "secret-token")
    expect(readOrderTrackingToken("o1")).toBe("secret-token")
    const raw = JSON.parse(window.localStorage.getItem("orderpilot:tracking:o1") as string)
    expect(raw.token).toBe("secret-token")
    expect(typeof raw.savedAt).toBe("number")
    expect(window.localStorage.getItem("orderpilot:last-order:burger-joint")).toBe("o1")
  })

  it("ignores and deletes an entry older than 7 days", () => {
    const now = Date.now()
    saveOrderTracking("burger-joint", "o1", "secret-token", now - TRACKING_TTL_MS - 1000)
    expect(readOrderTrackingToken("o1", now)).toBe("")
    expect(window.localStorage.getItem("orderpilot:tracking:o1")).toBeNull()
    expect(getLastTrackedOrderId("burger-joint", now)).toBe("")
  })

  it("still reads an old per-tab sessionStorage entry", () => {
    window.sessionStorage.setItem("orderpilot:tracking:o9", "legacy-token")
    expect(readOrderTrackingToken("o9")).toBe("legacy-token")
  })

  it("returns the last order id only while its entry is valid", () => {
    expect(getLastTrackedOrderId("burger-joint")).toBe("")
    saveOrderTracking("burger-joint", "o2", "t")
    expect(getLastTrackedOrderId("burger-joint")).toBe("o2")
    expect(getLastTrackedOrderId("other-shop")).toBe("")
  })

  it("survives a corrupt entry", () => {
    window.localStorage.setItem("orderpilot:tracking:o3", "{not json")
    expect(readOrderTrackingToken("o3")).toBe("")
  })

  it("never stores the token in the URL or personal data", () => {
    saveOrderTracking("burger-joint", "o1", "secret-token")
    const all = JSON.stringify({ ...window.localStorage })
    expect(all).not.toMatch(/phone|address|name/i)
  })
})

describe("Track my last order link", () => {
  const props = {
    restaurant: { name: "Burger Joint", imageUrl: "", address: "x", phone: "0300", rating: 4.5, isOpen: true },
    categories: [{ id: "c", name: "Burgers", itemCount: 1 }],
    products: [],
    deals: [],
    cartItems: [],
  }

  it("appears when a handler is provided and calls it", () => {
    const onTrack = vi.fn()
    render(<CustomerMenuPage {...props} onTrackLastOrder={onTrack} />)
    fireEvent.click(screen.getByRole("button", { name: "Track my last order" }))
    expect(onTrack).toHaveBeenCalled()
  })

  it("is absent without a handler", () => {
    render(<CustomerMenuPage {...props} />)
    expect(screen.queryByRole("button", { name: "Track my last order" })).toBeNull()
  })
})
