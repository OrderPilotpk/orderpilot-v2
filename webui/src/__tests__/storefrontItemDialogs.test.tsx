import { afterEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen } from "@testing-library/react"

import { CustomerDealDialog } from "../features/storefront/customer-deal-dialog"
import { CustomerProductCustomizationDialog } from "../features/storefront/customer-product-customization-dialog"

afterEach(cleanup)

const photo = "data:image/svg+xml;utf8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='4' height='4'/%3E"
const product = { id: "p2", name: "Zinger Burger", description: "Crispy chicken.", imageUrl: photo }
const sizeOptions = [{ id: "s1", name: "Single", price: 520 }, { id: "s2", name: "Double", price: 780 }]
const extras = [{ id: "e1", name: "Extra cheese", price: 60 }, { id: "e2", name: "Fried egg", price: 80 }]
const addButton = () => screen.getByRole("button", { name: /^Add [0-9]+ to order/ })

describe("Dish dialog (redesigned)", () => {
  it("the pinned button shows the live total as the size, add-on and quantity change", () => {
    const onAddToCart = vi.fn()
    render(<CustomerProductCustomizationDialog extras={extras} onAddToCart={onAddToCart} product={product} sizeOptions={sizeOptions} />)
    expect(addButton().textContent).toContain("Add 1 to order")
    expect(addButton().textContent).toContain("Rs. 0")

    fireEvent.click(screen.getByRole("radio", { name: /Single/ }))
    expect(addButton().textContent).toContain("Rs. 520")
    fireEvent.click(screen.getByRole("radio", { name: /Double/ }))
    expect(addButton().textContent).toContain("Rs. 780")
    fireEvent.click(screen.getByRole("checkbox", { name: /Fried egg/ }))
    expect(addButton().textContent).toContain("Rs. 860")
    fireEvent.click(screen.getByRole("button", { name: "Increase Zinger Burger" }))
    expect(addButton().textContent).toContain("Add 2 to order")
    expect(addButton().textContent).toContain("Rs. 1,720")

    fireEvent.click(addButton())
    expect(onAddToCart).toHaveBeenCalledWith(expect.objectContaining({ sizeId: "s2", extraIds: ["e2"], quantity: 2, unitPrice: 860, totalPrice: 1720 }))
  })

  it("has a note box that is capped at 200 characters and is sent trimmed", () => {
    const onAddToCart = vi.fn()
    render(<CustomerProductCustomizationDialog basePrice={650} onAddToCart={onAddToCart} product={{ ...product, name: "Biryani" }} />)
    const note = screen.getByLabelText("Special instructions") as HTMLTextAreaElement
    expect(note.maxLength).toBe(200)
    expect(note.placeholder).toBe("Add a note")
    fireEvent.change(note, { target: { value: "  no onions  " } })
    expect(document.getElementById(note.getAttribute("aria-describedby") ?? "")?.textContent).toContain("13/200")
    fireEvent.click(addButton())
    expect(onAddToCart).toHaveBeenCalledWith(expect.objectContaining({ specialInstructions: "no onions", totalPrice: 650 }))
  })

  it("works without a photo: same title, price, note and button", () => {
    render(<CustomerProductCustomizationDialog basePrice={250} product={{ id: "p5", name: "Masala Fries", description: "", imageUrl: "" }} />)
    expect(screen.getByRole("dialog", { name: "Masala Fries" })).toBeTruthy()
    expect(screen.getAllByText("Rs. 250")).toHaveLength(2)
    expect(document.querySelector("img")).toBeNull()
    expect(addButton().textContent).toContain("Rs. 250")
  })

  it("shows the closed message and cannot add when ordering is closed", () => {
    const onAddToCart = vi.fn()
    render(<CustomerProductCustomizationDialog basePrice={250} closedTitle="Ordering is paused." onAddToCart={onAddToCart} orderingClosed product={product} />)
    expect((addButton() as HTMLButtonElement).disabled).toBe(true)
    expect(screen.getByText("Ordering is paused.")).toBeTruthy()
    fireEvent.click(addButton())
    expect(onAddToCart).not.toHaveBeenCalled()
  })

  it("closes from the close button", () => {
    const onOpenChange = vi.fn()
    render(<CustomerProductCustomizationDialog basePrice={250} onOpenChange={onOpenChange} product={product} />)
    fireEvent.click(screen.getByRole("button", { name: "Close product options" }))
    expect(onOpenChange).toHaveBeenCalledWith(false)
  })
})

describe("Deal dialog (redesigned)", () => {
  const deal = {
    id: "d1",
    title: "Family Feast",
    description: "For the table.",
    price: 2499,
    products: [{ id: "x", name: "Zinger Burger", quantity: 4 }],
    frequentlyBoughtTogether: [{ id: "f1", name: "Fries", price: 250 }],
  }

  it("lists what is included and adds the deal with the note and chosen extra", () => {
    const onAddDealToCart = vi.fn()
    render(<CustomerDealDialog deal={deal} onAddDealToCart={onAddDealToCart} open />)
    expect(screen.getByText("4x Zinger Burger")).toBeTruthy()
    const button = screen.getByRole("button", { name: /Add deal to order/ })
    expect(button.textContent).toContain("Rs. 2,499")
    fireEvent.click(screen.getByRole("checkbox", { name: /Fries/ }))
    fireEvent.change(screen.getByLabelText("Special Instructions"), { target: { value: "no mayo" } })
    fireEvent.click(button)
    expect(onAddDealToCart).toHaveBeenCalledWith(expect.objectContaining({ terms: ["FBT: Fries", "Instructions: no mayo"] }))
  })

  it("disables adding when ordering is closed", () => {
    const onAddDealToCart = vi.fn()
    render(<CustomerDealDialog closedTitle="Paused." deal={deal} onAddDealToCart={onAddDealToCart} open orderingClosed />)
    const button = screen.getByRole("button", { name: /Add deal to order/ }) as HTMLButtonElement
    expect(button.disabled).toBe(true)
    expect(screen.getByText("Paused.")).toBeTruthy()
  })
})
