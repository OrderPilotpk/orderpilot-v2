import { describe, expect, it, vi, afterEach } from "vitest"
import { render, screen, cleanup, fireEvent, within } from "@testing-library/react"
import { TableVisitMessage } from "../components/table-visit-message"
import { CustomerTableHubPage } from "../features/storefront/customer-table-hub-page"

afterEach(cleanup)

describe("table visit message", () => {
  it("shows the title, the restaurant name and the action", () => {
    const retry = vi.fn()
    render(
      <TableVisitMessage actions={<button onClick={retry} type="button">Try Again</button>} restaurantName="Burger Barn" title="Table 5 is in use">
        <p>Someone is already ordering at this table.</p>
      </TableVisitMessage>,
    )
    expect(screen.getByRole("heading", { level: 1, name: "Table 5 is in use" })).toBeTruthy()
    expect(screen.getByText("Burger Barn")).toBeTruthy()
    fireEvent.click(screen.getByRole("button", { name: "Try Again" }))
    expect(retry).toHaveBeenCalledOnce()
  })

  it("works without a restaurant", () => {
    render(<TableVisitMessage title="Table visit ended"><p>Thanks for dining with us.</p></TableVisitMessage>)
    expect(screen.getByText("Thanks for dining with us.")).toBeTruthy()
  })
})

const order = (id: string, status: string) => ({
  id,
  orderNumber: `OP-${id}`,
  status,
  paymentStatus: "pending",
  paymentMethod: "cod",
  total: 500,
  placedAt: "2026-10-05T12:30:00Z",
  items: [{ name: "Burger", quantity: 1, addOns: [] }],
  cancellationReason: null as string | null,
})
const session = { id: "s1", tableNumber: "05", status: "active" }
const renderHub = (orders: ReturnType<typeof order>[], bill?: { tableTotal: number; amountPaid: number; amountDue: number }) =>
  render(<CustomerTableHubPage data={{ session, orders, bill }} onAddMore={vi.fn()} onCreateRequest={vi.fn()} />)

function card(number: string) {
  return screen.getByText(`Order ${number}`).closest("article") as HTMLElement
}
function currentStep(article: HTMLElement) {
  return article.querySelector('[aria-current="step"]')?.textContent?.replace(" (current step)", "")
}

describe("table hub order progress", () => {
  it("each order shows the four steps up to its own status", () => {
    renderHub([order("1", "new"), order("2", "confirmed"), order("3", "preparing"), order("4", "ready"), order("5", "completed")])
    expect(currentStep(card("OP-1"))).toBe("Received")
    expect(currentStep(card("OP-2"))).toBe("In the kitchen")
    expect(currentStep(card("OP-3"))).toBe("In the kitchen")
    expect(currentStep(card("OP-4"))).toBe("Ready to serve")
    expect(currentStep(card("OP-5"))).toBe("Served")
    expect(card("OP-3").querySelectorAll("li")).toHaveLength(4)
  })

  it("a served order says Served and Enjoy your meal, not Completed, and never shows Unpaid", () => {
    renderHub([order("5", "completed")])
    const served = card("OP-5")
    expect(served.textContent).toContain("Enjoy your meal")
    expect(served.textContent).not.toMatch(/Completed|Unpaid|Delivered|Ready for delivery/)
  })

  it("a rejected order says why, or that the restaurant could not accept it", () => {
    renderHub([{ ...order("7", "cancelled"), cancellationReason: "Item not available" }, order("8", "cancelled"), order("9", "preparing")])
    expect(within(card("OP-7")).getByTestId("order-cancellation-reason").textContent).toBe("Reason: Item not available")
    expect(within(card("OP-8")).getByTestId("order-cancellation-reason").textContent).toBe("The restaurant could not accept this order.")
    expect(within(card("OP-9")).queryByTestId("order-cancellation-reason")).toBeNull()
  })

  it("a cancelled order has no progress", () => {
    renderHub([order("6", "cancelled")])
    expect(card("OP-6").querySelector("ol")).toBeNull()
    expect(card("OP-6").textContent).toContain("Cancelled")
  })

  it("when everything is served and the bill is settled, a calm card says so", () => {
    renderHub([order("1", "completed"), order("2", "cancelled")], { tableTotal: 500, amountPaid: 500, amountDue: 0 })
    expect(screen.getByTestId("table-all-settled").textContent).toContain("All your orders are served and the bill is settled.")
    expect(screen.queryByTestId("table-all-served")).toBeNull()
  })

  it("when everything is served but an amount is due, it asks for the bill with a Request Bill button", () => {
    renderHub([order("1", "completed")], { tableTotal: 500, amountPaid: 0, amountDue: 500 })
    const notice = screen.getByTestId("table-all-served")
    expect(notice.textContent).toContain("Your food has been served. Ask for the bill when you are ready")
    fireEvent.click(notice.querySelector("button")!)
    expect(screen.getByText("Request the bill?")).toBeTruthy()
    expect(screen.queryByTestId("table-all-settled")).toBeNull()
  })

  it("shows neither card while some order is still in progress", () => {
    renderHub([order("1", "completed"), order("2", "preparing")], { tableTotal: 1000, amountPaid: 0, amountDue: 1000 })
    expect(screen.queryByTestId("table-all-served")).toBeNull()
    expect(screen.queryByTestId("table-all-settled")).toBeNull()
  })
})
