import { afterEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react"

import { CustomerMenuPage } from "../features/storefront/customer-menu-page"
import defaultBanner from "../assets/default-banner.svg"

afterEach(() => {
  cleanup()
  vi.useRealTimers()
})

const restaurant = { name: "Burger Barn", imageUrl: "", address: "Shop 4", phone: "+92 300 1234567", rating: 4.5, isOpen: true }
const categories = [{ id: "c1", name: "Burgers", itemCount: 1 }]
const products = [{ id: "p1", categoryId: "c1", name: "Classic Burger", description: "Beef.", price: 650, imageUrl: "https://img.example/dish.jpg" }]

function page(extra: Record<string, unknown> = {}) {
  return <CustomerMenuPage cartItems={[]} categories={categories} deals={[]} products={products} restaurant={restaurant} {...extra} />
}
const slides = (container: HTMLElement) => [...container.querySelectorAll('[data-testid="menu-cover"] img')].map((img) => img.getAttribute("src"))

describe("slider banners", () => {
  it("shows only the uploaded banners", () => {
    const { container } = render(page({ banners: ["https://b/1.webp", "https://b/2.webp"] }))
    expect(slides(container)).toEqual(["https://b/1.webp", "https://b/2.webp"])
  })

  it("shows the default banner when the restaurant has none", () => {
    const { container } = render(page({ banners: [] }))
    expect(slides(container)).toEqual([defaultBanner])
  })

  it("never puts dish photos in the slider", () => {
    const { container } = render(page({ banners: ["https://b/1.webp"] }))
    expect(slides(container)).not.toContain("https://img.example/dish.jpg")
  })

  it("shows at most five banners", () => {
    const { container } = render(page({ banners: ["1", "2", "3", "4", "5", "6", "7"].map((n) => `https://b/${n}.webp`) }))
    expect(slides(container)).toHaveLength(5)
  })

  it("falls back to the default banner when every banner fails to load, with no broken image left", () => {
    const { container } = render(page({ banners: ["https://b/1.webp", "https://b/2.webp"] }))
    for (const img of [...container.querySelectorAll('[data-testid="menu-cover"] img')]) fireEvent.error(img)
    expect(slides(container)).toEqual([defaultBanner])
  })

  it("moves to the next slide every 5 seconds", () => {
    vi.useFakeTimers()
    const { container } = render(page({ banners: ["https://b/1.webp", "https://b/2.webp"] }))
    const track = () => container.querySelector('[data-testid="menu-cover"] > div') as HTMLElement
    expect(track().style.transform).toBe("translateX(-0%)")
    act(() => { vi.advanceTimersByTime(4999) })
    expect(track().style.transform).toBe("translateX(-0%)")
    act(() => { vi.advanceTimersByTime(1) })
    expect(track().style.transform).toBe("translateX(-100%)")
  })
})

describe("announcement bar", () => {
  it("shows the text", () => {
    render(page({ announcement: { text: "Free delivery over Rs. 1,500" } }))
    expect(screen.getByRole("status").textContent).toBe("Free delivery over Rs. 1,500")
  })

  it("shows HTML as literal text, never as markup", () => {
    const { container } = render(page({ announcement: { text: "<script>alert(1)</script><b>hi</b>" } }))
    expect(screen.getByRole("status").textContent).toBe("<script>alert(1)</script><b>hi</b>")
    expect(container.querySelector("script")).toBeNull()
    expect(screen.getByRole("status").querySelector("b")).toBeNull()
  })

  it("is absent without an announcement or with empty text", () => {
    const { rerender } = render(page({ announcement: null }))
    expect(screen.queryByRole("status")).toBeNull()
    rerender(page({ announcement: { text: "   " } }))
    expect(screen.queryByRole("status")).toBeNull()
  })
})
