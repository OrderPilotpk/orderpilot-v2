import { afterEach, describe, expect, it } from "vitest"
import { cleanup, render, screen } from "@testing-library/react"

import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"

afterEach(cleanup)

const items = [{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]

describe("checkout: Terms of Service and Privacy Policy links", () => {
  it("point to the real OrderPilot pages and open in a new tab", () => {
    render(<CustomerCheckoutPage items={items} />)

    const terms = screen.getByRole("link", { name: "Terms of Service" }) as HTMLAnchorElement
    const privacy = screen.getByRole("link", { name: "Privacy Policy" }) as HTMLAnchorElement
    expect(terms.href).toBe("https://www.orderpilot.pk/terms")
    expect(privacy.href).toBe("https://www.orderpilot.pk/privacy")
    for (const link of [terms, privacy]) {
      expect(link.target).toBe("_blank")
      expect(link.rel).toContain("noopener")
    }
  })

  it("can still be pointed elsewhere by the page that uses it", () => {
    render(<CustomerCheckoutPage items={items} termsOfServiceHref="/my-terms" privacyPolicyHref="/my-privacy" />)

    expect((screen.getByRole("link", { name: "Terms of Service" }) as HTMLAnchorElement).getAttribute("href")).toBe("/my-terms")
    expect((screen.getByRole("link", { name: "Privacy Policy" }) as HTMLAnchorElement).getAttribute("href")).toBe("/my-privacy")
  })
})
