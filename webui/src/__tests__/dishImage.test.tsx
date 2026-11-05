import { afterEach, describe, expect, it } from "vitest"
import { cleanup, fireEvent, render, screen } from "@testing-library/react"

import { DishImage, RestaurantLogo } from "../components/dish-image"

afterEach(cleanup)

describe("DishImage", () => {
  it("shows the placeholder (no <img>) when src is null", () => {
    const { container } = render(<DishImage alt="Biryani" className="size-16" src={null} />)
    expect(container.querySelector("img")).toBeNull()
    const placeholder = screen.getByRole("img", { name: "Biryani" })
    expect(placeholder.className).toContain("size-16")
  })

  it("shows the placeholder when src is empty", () => {
    const { container } = render(<DishImage alt="Karahi" src="" />)
    expect(container.querySelector("img")).toBeNull()
    expect(screen.getByRole("img", { name: "Karahi" })).toBeTruthy()
  })

  it("swaps to the placeholder when the image fails to load", () => {
    const { container } = render(<DishImage alt="Pizza" src="https://example.com/broken.jpg" />)
    const img = container.querySelector("img")
    expect(img).not.toBeNull()
    fireEvent.error(img!)
    expect(container.querySelector("img")).toBeNull()
    expect(screen.getByRole("img", { name: "Pizza" })).toBeTruthy()
  })

  it("renders the image with the given src when valid", () => {
    const { container } = render(<DishImage alt="Zinger" src="https://example.com/z.jpg" />)
    const img = container.querySelector("img")
    expect(img?.getAttribute("src")).toBe("https://example.com/z.jpg")
    expect(img?.getAttribute("loading")).toBe("lazy")
  })
})

describe("RestaurantLogo", () => {
  it("shows the first letter when there is no logo", () => {
    const { container } = render(<RestaurantLogo name="karachi bbq" src={null} />)
    expect(container.querySelector("img")).toBeNull()
    expect(screen.getByRole("img", { name: "karachi bbq" }).textContent).toBe("K")
  })

  it("renders the logo when a url is given", () => {
    const { container } = render(<RestaurantLogo name="Cafe" src="https://example.com/l.png" />)
    expect(container.querySelector("img")?.getAttribute("src")).toBe("https://example.com/l.png")
  })
})
