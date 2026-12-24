import { useEffect, useRef, useState } from "react"
import { AlertTriangle, BellRing, CheckCircle2, Clock, Plus, Receipt, UtensilsCrossed, XCircle } from "lucide-react"
import type {
  TableSessionHubResponse,
  TableSessionServiceRequest,
  TableOrderRequest,
} from "@/lib/api"
import { normalizeTrackingStatus } from "@/lib/orderTracking"
import { cancellationReasonLine, TABLE_PROGRESS_STEPS, tableProgressReached } from "./trackingCopy"

const statusCopy: Record<string, [string, string?]> = {
  new: ["Order received", "Waiting for restaurant confirmation"],
  confirmed: ["Confirmed"],
  preparing: ["Preparing"],
  ready: ["Ready to serve"],
  completed: ["Served", "Enjoy your meal"],
  cancelled: ["Cancelled"],
}

/** The four-step progress of one order: received, in the kitchen, ready to serve, served. Driven by the order's own status. */
function OrderProgress({ status }: { status: string }) {
  const reached = tableProgressReached(normalizeTrackingStatus(status).status)
  if (reached === 0) return null
  return (
    <ol aria-label="Order progress" className="grid grid-cols-4 gap-2">
      {TABLE_PROGRESS_STEPS.map((step, index) => {
        const done = index < reached
        const current = index === reached - 1
        return (
          <li aria-current={current ? "step" : undefined} className="min-w-0" key={step.id}>
            <span aria-hidden="true" className={`block h-1.5 rounded-full ${done ? "bg-ink" : "bg-line"}`} />
            <span className={`mt-2 block text-xs leading-tight ${current ? "font-semibold text-ink" : done ? "text-ink-muted" : "text-ink-subtle"}`}>
              {step.label}
              {current ? <span className="sr-only"> (current step)</span> : null}
            </span>
          </li>
        )
      })}
    </ol>
  )
}

export interface CustomerTableHubPageProps {
  data: TableSessionHubResponse
  onAddMore: () => void
  onCreateRequest: (type: TableSessionServiceRequest["type"], reason?: string) => Promise<void>
  onCreateOrderRequest?: (payload: {
    orderId: string
    type: "change_order" | "cancel_order"
    customerNote?: string
    reasonCode?: string
  }) => Promise<void>
}

/**
 * Makes a modal panel behave like a dialog for keyboard and screen reader users: focus moves into it when it opens and returns to the
 * button that opened it when it closes, Escape closes it, and Tab stays inside it.
 */
function useDialogFocus(open: boolean, onClose: () => void) {
  const panelRef = useRef<HTMLElement>(null)
  const closeRef = useRef(onClose)
  useEffect(() => {
    closeRef.current = onClose
  })

  useEffect(() => {
    if (!open) return
    const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
    panelRef.current?.focus()

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        closeRef.current()
        return
      }
      if (event.key !== "Tab" || !panelRef.current) return
      const focusable = Array.from(panelRef.current.querySelectorAll<HTMLElement>("button:not([disabled]), select:not([disabled]), [href], input:not([disabled]), textarea:not([disabled])"))
      if (focusable.length === 0) {
        event.preventDefault()
        return
      }
      const first = focusable[0]
      const last = focusable[focusable.length - 1]
      const active = document.activeElement
      if (event.shiftKey && (active === first || active === panelRef.current)) {
        event.preventDefault()
        last.focus()
      } else if (!event.shiftKey && active === last) {
        event.preventDefault()
        first.focus()
      }
    }
    document.addEventListener("keydown", onKeyDown)

    return () => {
      document.removeEventListener("keydown", onKeyDown)
      if (opener && opener.isConnected) opener.focus()
    }
  }, [open])

  return panelRef
}

export function CustomerTableHubPage({
  data,
  onAddMore,
  onCreateRequest,
  onCreateOrderRequest,
}: CustomerTableHubPageProps) {
  const [serviceDialog, setServiceDialog] = useState<"waiter" | "bill" | null>(null)
  const [waiterReason, setWaiterReason] = useState("general_assistance")
  const [isSubmittingService, setIsSubmittingService] = useState(false)

  // Order Request (Change / Cancel) Dialog State
  const [orderModalOrder, setOrderModalOrder] = useState<TableSessionHubResponse["orders"][0] | null>(null)
  const [orderRequestType, setOrderRequestType] = useState<"change_order" | "cancel_order">("change_order")
  const [changeNote, setChangeNote] = useState("")
  const [cancelReasonCode, setCancelReasonCode] = useState("ordered_by_mistake")
  const [cancelNote, setCancelNote] = useState("")
  const [orderRequestError, setOrderRequestError] = useState<string | null>(null)
  const [isSubmittingOrderRequest, setIsSubmittingOrderRequest] = useState(false)

  const activeServiceRequest = (type: TableSessionServiceRequest["type"]) =>
    data.requests?.find((r) => r.type === type && r.status !== "resolved")

  const submitServiceRequest = async (type: TableSessionServiceRequest["type"]) => {
    setIsSubmittingService(true)
    try {
      await onCreateRequest(type, type === "call_waiter" ? waiterReason : undefined)
      setServiceDialog(null)
    } finally {
      setIsSubmittingService(false)
    }
  }

  const waiter = activeServiceRequest("call_waiter")
  const bill = activeServiceRequest("request_bill")
  const serviceDialogRef = useDialogFocus(serviceDialog !== null, () => setServiceDialog(null))

  const handleOpenOrderModal = (order: TableSessionHubResponse["orders"][0]) => {
    setOrderModalOrder(order)
    setOrderRequestType("change_order")
    setChangeNote("")
    setCancelReasonCode("ordered_by_mistake")
    setCancelNote("")
    setOrderRequestError(null)
  }

  const handleSubmitOrderRequest = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!orderModalOrder || !onCreateOrderRequest) return

    setOrderRequestError(null)

    if (orderRequestType === "change_order") {
      const trimmedNote = changeNote.trim()
      if (!trimmedNote || trimmedNote.length < 3) {
        setOrderRequestError("Please describe what you would like to change (minimum 3 characters).")
        return
      }
      if (trimmedNote.length > 300) {
        setOrderRequestError("Change request details cannot exceed 300 characters.")
        return
      }

      setIsSubmittingOrderRequest(true)
      try {
        await onCreateOrderRequest({
          orderId: orderModalOrder.id,
          type: "change_order",
          customerNote: trimmedNote,
        })
        setOrderModalOrder(null)
      } catch (err: unknown) {
        const errorObj = err as { message?: string }
        setOrderRequestError(errorObj.message || "Failed to submit change request. Please try again.")
      } finally {
        setIsSubmittingOrderRequest(false)
      }
    } else {
      // cancel_order
      setIsSubmittingOrderRequest(true)
      try {
        await onCreateOrderRequest({
          orderId: orderModalOrder.id,
          type: "cancel_order",
          reasonCode: cancelReasonCode,
          customerNote: cancelNote.trim() || undefined,
        })
        setOrderModalOrder(null)
      } catch (err: unknown) {
        const errorObj = err as { message?: string }
        setOrderRequestError(errorObj.message || "Failed to submit cancellation request. Please try again.")
      } finally {
        setIsSubmittingOrderRequest(false)
      }
    }
  }

  // Find active or latest order request for a given order
  const getOrderRequest = (orderId: string): TableOrderRequest | undefined => {
    const list = data.orderRequests?.filter((r) => r.orderId === orderId) ?? []
    if (!list.length) return undefined
    // Priority: active (requested / acknowledged) first, then latest
    const active = list.find((r) => r.status === "requested" || r.status === "acknowledged")
    return active || list[list.length - 1]
  }

  const liveOrders = data.orders.filter((order) => normalizeTrackingStatus(order.status).status !== "cancelled")
  const allServed = liveOrders.length > 0 && liveOrders.every((order) => normalizeTrackingStatus(order.status).status === "completed")
  const amountDue = data.bill?.amountDue
  const showSettled = allServed && data.bill !== undefined && (amountDue ?? 0) <= 0
  const showServedWithDue = allServed && data.bill !== undefined && (amountDue ?? 0) > 0

  const money = (value: number) => `Rs. ${Math.round(value).toLocaleString("en-PK")}`
  const formatTime = (iso?: string | null) => {
    if (!iso) return null
    const date = new Date(iso)
    return Number.isNaN(date.getTime()) ? null : date.toLocaleTimeString("en-PK", { hour: "numeric", minute: "2-digit" })
  }
  const pillButton =
    "inline-flex min-h-11 w-full items-center justify-center gap-2 whitespace-nowrap rounded-full border border-line-strong bg-paper px-3 text-base font-medium text-ink transition-colors hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent disabled:cursor-not-allowed disabled:opacity-60"
  const noticeRow = "flex items-start gap-2 rounded-control bg-counter px-3 py-2.5 text-sm text-ink"

  return (
    <div className="min-h-svh animate-page-in bg-counter text-ink">
      <main className="mx-auto w-full max-w-[1200px] px-4 pb-32 pt-6 lg:px-8 lg:pb-12 lg:pt-10">
        <div className="grid gap-6 lg:grid-cols-3 lg:gap-8">
          {/* Table heading */}
          <header className="lg:col-span-2 lg:col-start-1">
            <p className="inline-flex items-center gap-1.5 text-sm font-medium text-ink-muted">
              <UtensilsCrossed aria-hidden="true" className="size-4" />
              Dine-in
            </p>
            <h1 className="mt-1 text-3xl font-bold tracking-tight lg:text-4xl">Table {data.session.tableNumber}</h1>
            <p className="mt-1 text-base text-ink-muted">
              {data.session.status === "active" ? "Active visit" : "Visit " + data.session.status}
            </p>
          </header>

          {showSettled && (
            <section aria-label="Table status" className="rounded-surface border border-line bg-paper p-5 lg:col-span-2 lg:col-start-1" data-testid="table-all-settled">
              <p className="flex items-start gap-3 text-base font-medium text-ink">
                <CheckCircle2 aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-success" />
                <span>All your orders are served and the bill is settled. Add more items any time, or the staff will close the table.</span>
              </p>
            </section>
          )}
          {showServedWithDue && (
            <section aria-label="Table status" className="rounded-surface border border-line bg-paper p-5 lg:col-span-2 lg:col-start-1" data-testid="table-all-served">
              <p className="flex items-start gap-3 text-base font-medium text-ink">
                <CheckCircle2 aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-success" />
                <span>Your food has been served. Ask for the bill when you are ready</span>
              </p>
              {!bill && (
                <button
                  className="mt-4 inline-flex min-h-11 w-full select-none items-center justify-center gap-2 rounded-full bg-ink px-5 text-base font-semibold text-paper transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:w-auto"
                  onClick={() => setServiceDialog("bill")}
                  type="button"
                >
                  <Receipt aria-hidden="true" className="size-5 shrink-0" />
                  Request Bill
                </button>
              )}
            </section>
          )}

          {/* Bill + service buttons: right column on desktop, directly under the heading on a phone */}
          <aside className="space-y-4 lg:col-start-3 lg:row-span-3 lg:row-start-1 lg:self-start lg:sticky lg:top-6">
            {data.bill && (
              <section aria-label="Table bill" className="rounded-surface border border-line bg-paper p-5">
                <h2 className="text-xl font-bold">Current Table Total</h2>
                <div className="mt-3 flex items-end justify-between gap-3">
                  <span className="text-sm text-ink-muted">Pay at Table</span>
                  <strong className="text-2xl font-bold">{money(data.bill.tableTotal)}</strong>
                </div>
                <dl className="mt-4 space-y-2 border-t border-line pt-4 text-base">
                  <div className="flex items-center justify-between gap-3">
                    <dt className="text-ink-muted">Paid</dt>
                    <dd className="font-medium">{money(data.bill.amountPaid)}</dd>
                  </div>
                  <div className="flex items-center justify-between gap-3">
                    <dt className="font-medium">Amount due</dt>
                    <dd className="font-bold">{money(data.bill.amountDue)}</dd>
                  </div>
                </dl>
              </section>
            )}

            <section aria-label="Table service" className="rounded-surface border border-line bg-paper p-5">
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-1">
                <button type="button" disabled={Boolean(waiter)} onClick={() => setServiceDialog("waiter")} className={pillButton}>
                  <BellRing aria-hidden="true" className="size-5 shrink-0" />
                  {waiter ? "Waiter Requested" : "Call Waiter"}
                </button>
                {/* When the served card above already offers the bill, it is not offered a second time here. */}
                {!(showServedWithDue && !bill) && (
                  <button type="button" disabled={Boolean(bill)} onClick={() => setServiceDialog("bill")} className={pillButton}>
                    <Receipt aria-hidden="true" className="size-5 shrink-0" />
                    {bill ? "Bill Requested" : "Request Bill"}
                  </button>
                )}
              </div>

              {waiter && (
                <p className={`mt-3 ${noticeRow}`}>
                  <Clock aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-warning" />
                  <span>
                    {waiter.status === "acknowledged"
                      ? "Staff is on the way"
                      : "Waiter requested — We've notified the restaurant."}
                  </span>
                </p>
              )}

              {bill && (
                <p className={`mt-3 ${noticeRow}`}>
                  <Clock aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-warning" />
                  <span>
                    {bill.status === "acknowledged"
                      ? "Bill request acknowledged"
                      : "Bill requested — Restaurant staff has been notified."}
                  </span>
                </p>
              )}
            </section>

            {/* Primary action: pinned to the bottom on a phone, a normal button in the right column on desktop */}
            <div className="fixed inset-x-0 bottom-0 z-20 border-t border-line bg-paper px-4 pb-[max(1rem,env(safe-area-inset-bottom))] pt-3 lg:static lg:z-auto lg:border-0 lg:bg-transparent lg:p-0">
              <button
                type="button"
                onClick={onAddMore}
                className="inline-flex min-h-14 w-full select-none items-center justify-center gap-2 rounded-control bg-ink px-4 text-lg font-semibold text-paper transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2"
              >
                <Plus aria-hidden="true" className="size-5" />
                Add More Items
              </button>
            </div>
          </aside>

          {/* Orders */}
          <section aria-label="Orders at this table" className="space-y-4 lg:col-span-2 lg:col-start-1">
            {data.orders.length === 0 && (
              <div className="rounded-surface border border-line bg-paper p-6 text-center">
                <h2 className="text-xl font-bold">No orders yet</h2>
                <p className="mt-1 text-base text-ink-muted">Add items from the menu and they will show up here.</p>
              </div>
            )}
            {data.orders.map((order) => {
              const [label, detail] = statusCopy[order.status] ?? [order.status]
              const orderRequest = getOrderRequest(order.id)
              const hasActiveOrderRequest =
                orderRequest && (orderRequest.status === "requested" || orderRequest.status === "acknowledged")
              const isEligibleForRequest = ["new", "confirmed", "preparing", "ready"].includes(order.status)
              const placed = formatTime(order.placedAt)

              return (
                <article key={order.id} className="space-y-4 rounded-surface border border-line bg-paper p-5">
                  <div className="flex items-start justify-between gap-4">
                    <div className="min-w-0">
                      <p className="text-xl font-bold">Order {order.orderNumber}</p>
                      <p className="mt-0.5 text-base font-medium text-ink">
                        {label}
                        {placed ? <span className="font-normal text-ink-muted"> · {placed}</span> : null}
                      </p>
                      {detail && <p className="mt-0.5 text-sm text-ink-muted">{detail}</p>}
                      {order.status === "cancelled" && (
                        <p className="mt-0.5 text-sm text-ink-muted" data-testid="order-cancellation-reason">
                          {cancellationReasonLine(order.cancellationReason)}
                        </p>
                      )}
                    </div>
                    <p className="shrink-0 text-xl font-bold">{money(order.total)}</p>
                  </div>

                  <OrderProgress status={order.status} />

                  {/* Items */}
                  <div className="space-y-3 border-t border-line pt-4">
                    {order.items.map((item, index) => (
                      <div key={`${item.name}-${index}`}>
                        <p className="text-base font-medium text-ink">
                          {item.quantity} × {item.name}
                        </p>
                        {item.variant && <p className="text-sm text-ink-muted">{item.variant}</p>}
                        {item.addOns.map((addOn, i) => (
                          <p key={i} className="text-sm text-ink-muted">
                            + {addOn.name}
                          </p>
                        ))}
                        {item.specialInstructions && (
                          <div className="mt-2 rounded-control bg-warning-soft px-3 py-2 text-sm text-ink">
                            <div className="flex items-center gap-1.5 font-semibold">
                              <AlertTriangle aria-hidden="true" className="size-4 shrink-0 text-warning" />
                              <span>Special instruction</span>
                            </div>
                            <p className="mt-0.5">{item.specialInstructions}</p>
                          </div>
                        )}
                      </div>
                    ))}
                  </div>

                  {/* Order request status */}
                  {orderRequest && (
                    <div
                      className={`rounded-control border p-3 text-sm text-ink ${
                        orderRequest.status === "rejected"
                          ? "border-danger/30 bg-danger-soft"
                          : orderRequest.status === "resolved"
                            ? "border-line bg-counter"
                            : "border-warning/30 bg-warning-soft"
                      }`}
                    >
                      {orderRequest.type === "change_order" ? (
                        <div>
                          {orderRequest.status === "requested" && (
                            <div>
                              <div className="flex items-center gap-1.5 font-semibold text-ink">
                                <Clock aria-hidden="true" className="size-4" />
                                <span>Change request sent</span>
                              </div>
                              <p className="mt-0.5 text-warning">Waiting for restaurant staff.</p>
                              {orderRequest.customerNote && (
                                <p className="mt-2 rounded-control border border-line bg-paper p-2 italic text-ink">
                                  &ldquo;{orderRequest.customerNote}&rdquo;
                                </p>
                              )}
                            </div>
                          )}
                          {orderRequest.status === "acknowledged" && (
                            <div>
                              <div className="flex items-center gap-1.5 font-semibold text-ink">
                                <Clock aria-hidden="true" className="size-4 animate-pulse" />
                                <span>Staff is reviewing your request.</span>
                              </div>
                              {orderRequest.customerNote && (
                                <p className="mt-2 rounded-control border border-line bg-paper p-2 italic text-ink">
                                  &ldquo;{orderRequest.customerNote}&rdquo;
                                </p>
                              )}
                            </div>
                          )}
                          {orderRequest.status === "rejected" && (
                            <div>
                              <div className="flex items-center gap-1.5 font-semibold text-ink">
                                <XCircle aria-hidden="true" className="size-4 text-danger" />
                                <span>Request couldn&apos;t be applied.</span>
                              </div>
                              {orderRequest.rejectionReason ? (
                                <p className="mt-0.5 text-danger">{orderRequest.rejectionReason}</p>
                              ) : (
                                <p className="mt-0.5 text-danger">Please speak with staff at your table.</p>
                              )}
                            </div>
                          )}
                          {orderRequest.status === "resolved" && (
                            <div className="flex items-center gap-1.5 font-semibold text-ink">
                              <CheckCircle2 aria-hidden="true" className="size-4 text-success" />
                              <span>Change request handled.</span>
                            </div>
                          )}
                        </div>
                      ) : (
                        <div>
                          {orderRequest.status === "requested" && (
                            <div>
                              <div className="flex items-center gap-1.5 font-semibold text-ink">
                                <Clock aria-hidden="true" className="size-4" />
                                <span>Cancellation requested</span>
                              </div>
                              <p className="mt-0.5 text-warning">Waiting for restaurant staff.</p>
                            </div>
                          )}
                          {orderRequest.status === "acknowledged" && (
                            <div className="flex items-center gap-1.5 font-semibold text-ink">
                              <Clock aria-hidden="true" className="size-4 animate-pulse" />
                              <span>Staff is reviewing your cancellation request.</span>
                            </div>
                          )}
                          {orderRequest.status === "rejected" && (
                            <div>
                              <div className="flex items-center gap-1.5 font-semibold text-ink">
                                <XCircle aria-hidden="true" className="size-4 text-danger" />
                                <span>Cancellation request couldn&apos;t be accepted.</span>
                              </div>
                              {orderRequest.rejectionReason && (
                                <p className="mt-0.5 text-danger">{orderRequest.rejectionReason}</p>
                              )}
                            </div>
                          )}
                          {orderRequest.status === "resolved" && (
                            <div className="flex items-center gap-1.5 font-semibold text-ink">
                              <CheckCircle2 aria-hidden="true" className="size-4 text-success" />
                              <span>Cancellation request handled.</span>
                            </div>
                          )}
                        </div>
                      )}
                    </div>
                  )}

                  {isEligibleForRequest && (
                    <div className="border-t border-line pt-4">
                      {hasActiveOrderRequest ? (
                        <button type="button" disabled className={pillButton}>
                          Request Pending
                        </button>
                      ) : (
                        <button type="button" onClick={() => handleOpenOrderModal(order)} className={pillButton}>
                          Request Change / Cancel
                        </button>
                      )}
                    </div>
                  )}
                </article>
              )
            })}
          </section>
        </div>
      </main>

      {/* Service Request Dialog (Waiter / Bill) */}
      {serviceDialog && (
        <div className="fixed inset-0 z-50 flex items-end bg-ink/50 p-4 sm:items-center sm:justify-center">
          <section
            aria-labelledby="service-dialog-title"
            aria-modal="true"
            className="w-full max-w-md rounded-surface bg-paper p-5 shadow-raised focus:outline-none"
            ref={serviceDialogRef}
            role="dialog"
            tabIndex={-1}
          >
            <h2 className="text-xl font-bold" id="service-dialog-title">
              {serviceDialog === "waiter" ? "Call Waiter" : "Request the bill?"}
            </h2>
            {serviceDialog === "waiter" ? (
              <>
                <p className="mt-2 text-base text-ink-muted">What can staff help with?</p>
                <select
                  aria-label="Waiter request reason"
                  className="mt-4 min-h-11 w-full rounded-control border border-line-strong bg-paper px-3 text-base focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                  value={waiterReason}
                  onChange={(event) => setWaiterReason(event.target.value)}
                >
                  <option value="general_assistance">General assistance</option>
                  <option value="water_cutlery">Water / Cutlery</option>
                  <option value="payment_help">Payment help</option>
                  <option value="other">Other</option>
                </select>
              </>
            ) : (
              <p className="mt-2 text-base text-ink-muted">
                Restaurant staff will be notified that Table {data.session.tableNumber} is ready for the bill.
              </p>
            )}
            <div className="mt-5 flex justify-end gap-3">
              <button
                type="button"
                onClick={() => setServiceDialog(null)}
                className="min-h-11 rounded-full px-5 text-base font-medium text-ink hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={isSubmittingService}
                onClick={() => void submitServiceRequest(serviceDialog === "waiter" ? "call_waiter" : "request_bill")}
                className="min-h-11 rounded-full bg-ink px-5 text-base font-semibold text-paper hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 disabled:opacity-50"
              >
                {serviceDialog === "waiter" ? "Call Waiter" : "Request Bill"}
              </button>
            </div>
          </section>
        </div>
      )}

      {/* Customer Order Change / Cancel Modal */}
      {orderModalOrder && (
        <div className="fixed inset-0 z-50 flex items-end bg-ink/50 p-4 sm:items-center sm:justify-center">
          <section className="w-full max-w-md space-y-4 rounded-surface bg-paper p-5 shadow-raised">
            <div>
              <h2 className="text-xl font-bold text-ink">Order {orderModalOrder.orderNumber}</h2>
              <p className="mt-0.5 text-sm text-ink-muted">
                Send a request to restaurant staff regarding this order.
              </p>
            </div>

            {/* Request Type Selector */}
            <div className="grid grid-cols-2 gap-2 rounded-full bg-counter p-1">
              <button
                type="button"
                onClick={() => {
                  setOrderRequestType("change_order")
                  setOrderRequestError(null)
                }}
                className={`min-h-11 rounded-full text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent ${
                  orderRequestType === "change_order" ? "bg-paper text-ink" : "text-ink-muted hover:text-ink"
                }`}
              >
                Change this order
              </button>
              <button
                type="button"
                onClick={() => {
                  setOrderRequestType("cancel_order")
                  setOrderRequestError(null)
                }}
                className={`min-h-11 rounded-full text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent ${
                  orderRequestType === "cancel_order" ? "bg-paper text-ink" : "text-ink-muted hover:text-ink"
                }`}
              >
                Cancel this order
              </button>
            </div>

            <form onSubmit={handleSubmitOrderRequest} className="space-y-4">
              {orderRequestType === "change_order" ? (
                <div className="space-y-2">
                  <label htmlFor="change-note-input" className="block text-base font-medium text-ink">
                    What would you like to change? <span className="text-danger">*</span>
                  </label>
                  <textarea
                    id="change-note-input"
                    rows={3}
                    value={changeNote}
                    onChange={(e) => setChangeNote(e.target.value)}
                    maxLength={300}
                    placeholder="Example: Please make the burger without onion."
                    className="w-full resize-none rounded-control border border-line-strong p-3 text-base focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                  />
                  <p className="text-sm text-ink-muted">
                    The restaurant will review your request. Changes may not be possible once preparation has started.
                  </p>
                </div>
              ) : (
                <div className="space-y-4">
                  <div className="space-y-2">
                    <label htmlFor="cancel-reason-select" className="block text-base font-medium text-ink">
                      Reason for cancellation <span className="text-danger">*</span>
                    </label>
                    <select
                      id="cancel-reason-select"
                      value={cancelReasonCode}
                      onChange={(e) => setCancelReasonCode(e.target.value)}
                      className="min-h-11 w-full rounded-control border border-line-strong bg-paper px-3 text-base focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                    >
                      <option value="ordered_by_mistake">Ordered by mistake</option>
                      <option value="no_longer_needed">No longer needed</option>
                      <option value="duplicate_order">Duplicate order</option>
                      <option value="other">Other</option>
                    </select>
                  </div>
                  <div className="space-y-2">
                    <label htmlFor="cancel-note-input" className="block text-base font-medium text-ink">
                      Additional note (optional)
                    </label>
                    <input
                      id="cancel-note-input"
                      type="text"
                      maxLength={300}
                      value={cancelNote}
                      onChange={(e) => setCancelNote(e.target.value)}
                      placeholder="Optional details for staff..."
                      className="min-h-11 w-full rounded-control border border-line-strong px-3 text-base focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                    />
                  </div>
                  <p className="rounded-control border border-warning/30 bg-warning-soft p-3 text-sm text-ink">
                    Sending this request does not cancel the order immediately. Restaurant staff must review it.
                  </p>
                </div>
              )}

              {orderRequestError && (
                <div role="alert" className="rounded-control border border-danger/30 bg-danger-soft p-3 text-sm text-danger">
                  {orderRequestError}
                </div>
              )}

              <div className="flex justify-end gap-3 border-t border-line pt-4">
                <button
                  type="button"
                  disabled={isSubmittingOrderRequest}
                  onClick={() => setOrderModalOrder(null)}
                  className="min-h-11 rounded-full px-5 text-base font-medium text-ink hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSubmittingOrderRequest}
                  className="min-h-11 rounded-full bg-ink px-5 text-base font-semibold text-paper hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 disabled:opacity-50"
                >
                  {isSubmittingOrderRequest
                    ? "Sending..."
                    : orderRequestType === "change_order"
                      ? "Send Change Request"
                      : "Request Cancellation"}
                </button>
              </div>
            </form>
          </section>
        </div>
      )}
    </div>
  )
}
