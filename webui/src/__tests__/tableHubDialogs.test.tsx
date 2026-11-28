import { afterEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react"

import { CustomerTableHubPage } from "../features/storefront/customer-table-hub-page"

afterEach(cleanup)

const served = {
  session: { id: "s1", tableNumber: "07", status: "active" },
  orders: [{ id: "o1", orderNumber: "OP-1001", status: "completed", paymentStatus: "pending", paymentMethod: "cod", total: 1250, items: [{ name: "Classic Burger", quantity: 2, addOns: [] }] }],
  bill: { tableTotal: 1250, amountPaid: 0, amountDue: 1250 },
}
const cooking = { ...served, orders: [{ ...served.orders[0], status: "preparing" }] }

describe("one Request Bill button once everything is served", () => {
  it("shows only the prominent button in the served card, not a second one in the service card", () => {
    render(<CustomerTableHubPage data={served} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)
    expect(screen.getAllByRole("button", { name: "Request Bill" })).toHaveLength(1)
    const card = screen.getByTestId("table-all-served")
    expect(within(card).getByRole("button", { name: "Request Bill" })).toBeTruthy()
    expect(within(screen.getByRole("region", { name: "Table service" })).queryByRole("button", { name: "Request Bill" })).toBeNull()
    expect(within(screen.getByRole("region", { name: "Table service" })).getByRole("button", { name: "Call Waiter" })).toBeTruthy()
  })

  it("keeps the service-card button while food is still being made, and shows Bill Requested after asking", () => {
    render(<CustomerTableHubPage data={cooking} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)
    expect(within(screen.getByRole("region", { name: "Table service" })).getByRole("button", { name: "Request Bill" })).toBeTruthy()
    cleanup()
    const requested = { ...served, requests: [{ id: "r", type: "request_bill" as const, status: "requested" as const }] }
    render(<CustomerTableHubPage data={requested} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)
    expect(screen.getByRole("button", { name: "Bill Requested" })).toBeTruthy()
    expect(screen.queryByRole("button", { name: "Request Bill" })).toBeNull()
  })
})

describe("the Call Waiter and Request Bill panels are real dialogs", () => {
  it("names the dialog, moves focus in, closes on Escape and gives focus back to the opener", async () => {
    render(<CustomerTableHubPage data={cooking} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)
    const opener = screen.getByRole("button", { name: "Call Waiter" })
    opener.focus()
    fireEvent.click(opener)

    const dialog = screen.getByRole("dialog", { name: "Call Waiter" })
    expect(dialog.getAttribute("aria-modal")).toBe("true")
    await waitFor(() => expect(document.activeElement).toBe(dialog))

    fireEvent.keyDown(document, { key: "Escape" })
    expect(screen.queryByRole("dialog")).toBeNull()
    expect(document.activeElement).toBe(opener)
  })

  it("the bill panel is a dialog too, closes with Cancel, and Tab stays inside it", () => {
    render(<CustomerTableHubPage data={cooking} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)
    const opener = within(screen.getByRole("region", { name: "Table service" })).getByRole("button", { name: "Request Bill" })
    opener.focus()
    fireEvent.click(opener)
    const dialog = screen.getByRole("dialog", { name: "Request the bill?" })

    const confirm = within(dialog).getByRole("button", { name: "Request Bill" })
    confirm.focus()
    fireEvent.keyDown(document, { key: "Tab" })
    expect(document.activeElement).toBe(within(dialog).getByRole("button", { name: "Cancel" }))

    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }))
    expect(screen.queryByRole("dialog")).toBeNull()
    expect(document.activeElement).toBe(opener)
  })
})
