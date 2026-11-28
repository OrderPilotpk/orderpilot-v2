import { describe, it, expect, vi, afterEach } from "vitest"
import { render, screen, fireEvent, waitFor, cleanup, within } from "@testing-library/react"
import { CustomerTableHubPage } from "../features/storefront/customer-table-hub-page"

afterEach(cleanup)

const hub = {
  session: { id: "s1", tableNumber: "07", status: "active" },
  orders: [
    { id: "o1", orderNumber: "OP-1001", status: "preparing", paymentStatus: "pending", paymentMethod: "cod", total: 1250, items: [{ name: "Classic Burger", quantity: 2, addOns: [] }] },
    { id: "o2", orderNumber: "OP-1002", status: "new", paymentStatus: "pending", paymentMethod: "cod", total: 400, items: [{ name: "Fries", quantity: 1, addOns: [] }] },
  ],
  bill: { tableTotal: 1650, amountPaid: 400, amountDue: 1250 },
  orderRequests: [
    { id: "r1", orderId: "o1", type: "change_order" as const, status: "requested" as const, customerNote: "No onion", createdAt: "2026-10-05T00:00:00Z" },
  ],
}

describe("Table hub redesign guarantees", () => {
  it("shows the table heading and the bill amounts", () => {
    render(<CustomerTableHubPage data={hub} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)
    expect(screen.getByRole("heading", { level: 1, name: "Table 07" })).toBeTruthy()
    const bill = screen.getByRole("region", { name: "Table bill" })
    expect(within(bill).getByText("Rs. 1,650")).toBeTruthy()
    expect(within(bill).getByText("Rs. 400")).toBeTruthy()
    expect(within(bill).getByText("Amount due")).toBeTruthy()
    expect(within(bill).getByText("Rs. 1,250")).toBeTruthy()
  })

  it("Add More Items calls onAddMore exactly once", () => {
    const onAddMore = vi.fn()
    render(<CustomerTableHubPage data={hub} onAddMore={onAddMore} onCreateRequest={vi.fn()} />)
    fireEvent.click(screen.getByRole("button", { name: "Add More Items" }))
    expect(onAddMore).toHaveBeenCalledOnce()
  })

  it("service buttons live in the service section and fire the same requests", async () => {
    const createRequest = vi.fn().mockResolvedValue(undefined)
    render(<CustomerTableHubPage data={hub} onAddMore={vi.fn()} onCreateRequest={createRequest} />)
    const service = screen.getByRole("region", { name: "Table service" })
    fireEvent.click(within(service).getByRole("button", { name: "Request Bill" }))
    fireEvent.click(screen.getAllByRole("button", { name: "Request Bill" })[1])
    await waitFor(() => expect(createRequest).toHaveBeenCalledWith("request_bill", undefined))
  })

  it("an order with a pending change request shows its state while the other order stays actionable", () => {
    render(<CustomerTableHubPage data={hub} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)
    const pending = screen.getByText("Order OP-1001").closest("article") as HTMLElement
    expect(within(pending).getByText("Change request sent")).toBeTruthy()
    expect((within(pending).getByRole("button", { name: "Request Pending" }) as HTMLButtonElement).disabled).toBe(true)
    const other = screen.getByText("Order OP-1002").closest("article") as HTMLElement
    expect((within(other).getByRole("button", { name: "Request Change / Cancel" }) as HTMLButtonElement).disabled).toBe(false)
  })

  it("shows an empty state with no orders and no bill, and still offers Add More Items", () => {
    render(<CustomerTableHubPage data={{ session: hub.session, orders: [] }} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)
    expect(screen.getByText("No orders yet")).toBeTruthy()
    expect(screen.queryByRole("region", { name: "Table bill" })).toBeNull()
    expect(screen.getByRole("button", { name: "Add More Items" })).toBeTruthy()
  })
})
