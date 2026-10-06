import { useState } from "react"
import { AlertTriangle, Clock, CheckCircle2, XCircle } from "lucide-react"
import type {
  TableSessionHubResponse,
  TableSessionServiceRequest,
  TableOrderRequest,
} from "@/lib/api"
import { TableBillCard } from "@/features/storefront/table-hub/table-bill-card"
import { TableVisitHeader } from "@/features/storefront/table-hub/table-visit-header"
import { VisitStatusCard } from "@/features/storefront/table-hub/visit-status-card"

const statusCopy: Record<string, [string, string?]> = {
  new: ["Order received", "Waiting for restaurant confirmation"],
  confirmed: ["Confirmed"],
  preparing: ["Preparing"],
  ready: ["Ready to serve"],
  completed: ["Completed"],
  cancelled: ["Cancelled"],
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
  const itemCount = data.orders.reduce(
    (total, order) => total + order.items.reduce((count, item) => count + item.quantity, 0),
    0,
  )
  const allOrdersCompleted = data.orders.length > 0 && data.orders.every((order) => order.status === "completed")
  const fullyPaid = Boolean(data.bill && data.bill.amountDue <= 0)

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

  return (
    <main className="min-h-svh bg-[var(--store-page)] px-4 py-6 text-slate-900 sm:px-6 lg:px-8 lg:py-10">
      <div className="mx-auto grid max-w-[1440px] gap-6 lg:grid-cols-[minmax(0,1fr)_380px] lg:items-start lg:gap-8 xl:grid-cols-[minmax(0,1fr)_420px]">
        <TableVisitHeader bill={bill} fullyPaid={fullyPaid} itemCount={itemCount} onAddMore={onAddMore} onCallWaiter={() => setServiceDialog("waiter")} onRequestBill={() => setServiceDialog("bill")} orderCount={data.orders.length} tableNumber={data.session.tableNumber} waiter={waiter} />
        {/* Table Visit Header */}
        <header hidden className="rounded-2xl border border-[#d9e4d6] bg-white p-5 shadow-sm">
          <p className="text-xs font-bold tracking-widest text-[#16A34A]">
            DINE-IN • TABLE {data.session.tableNumber}
          </p>
          <h1 className="mt-1 text-2xl font-bold">Your Table</h1>
          <p className="mt-1 text-sm text-[#59635a]">Active visit</p>

          <button
            type="button"
            onClick={onAddMore}
            className="mt-4 w-full rounded-xl bg-[#196E19] px-4 py-3 font-semibold text-white hover:bg-[#145c14] transition-colors"
          >
            Add More Items
          </button>

          <div className="mt-3 grid grid-cols-2 gap-3">
            <button
              type="button"
              disabled={Boolean(waiter)}
              onClick={() => setServiceDialog("waiter")}
              className="rounded-xl border border-[#bfcab8] px-3 py-2.5 text-sm font-semibold disabled:opacity-60 hover:bg-slate-50 transition-colors"
            >
              {waiter ? "Waiter Requested" : "Call Waiter"}
            </button>
            <button
              type="button"
              disabled={Boolean(bill)}
              onClick={() => setServiceDialog("bill")}
              className="rounded-xl border border-[#bfcab8] px-3 py-2.5 text-sm font-semibold disabled:opacity-60 hover:bg-slate-50 transition-colors"
            >
              {bill ? "Bill Requested" : "Request Bill"}
            </button>
          </div>

          {waiter && (
            <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-950 flex items-center gap-1.5">
              <Clock className="w-4 h-4 text-amber-700 shrink-0" />
              <span>
                {waiter.status === "acknowledged"
                  ? "Staff is on the way"
                  : "Waiter requested — We've notified the restaurant."}
              </span>
            </p>
          )}

          {bill && (
            <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-950 flex items-center gap-1.5">
              <Clock className="w-4 h-4 text-amber-700 shrink-0" />
              <span>
                {bill.status === "acknowledged"
                  ? "Bill request acknowledged"
                  : "Bill requested — Restaurant staff has been notified."}
              </span>
            </p>
          )}
        </header>

        {data.bill && (
          <section hidden className="rounded-2xl border border-[#d9e4d6] bg-white p-5 shadow-sm">
            <h2 className="font-bold text-slate-900">Current Table Total</h2>
            <div className="mt-2 flex items-end justify-between">
              <span className="text-sm text-[#59635a]">Pay at Table</span>
              <strong className="text-xl">Rs. {Math.round(data.bill.tableTotal).toLocaleString("en-PK")}</strong>
            </div>
            <p className="mt-1 text-xs text-[#59635a]">Paid: Rs. {Math.round(data.bill.amountPaid).toLocaleString("en-PK")} · Due: Rs. {Math.round(data.bill.amountDue).toLocaleString("en-PK")}</p>
          </section>
        )}

        {/* Orders List */}
        <aside className="space-y-4 lg:sticky lg:top-6 lg:col-start-2 lg:row-start-1">
          {data.bill ? <TableBillCard bill={data.bill} /> : null}
          <VisitStatusCard allOrdersCompleted={allOrdersCompleted} fullyPaid={fullyPaid} itemCount={itemCount} orderCount={data.orders.length} sessionStatus={data.session.status} />
        </aside>
        <div className="flex items-center justify-between lg:col-start-1"><h2 className="text-xl font-bold sm:text-2xl">Orders in this Visit</h2><span className="text-sm text-slate-500">Latest first</span></div>
        {data.orders.map((order) => {
          const [label, detail] = statusCopy[order.status] ?? [order.status]
          const payment =
            order.paymentStatus === "paid" ? "Pay at Table • Paid" : "Pay at Table • Payment Pending"
          const orderRequest = getOrderRequest(order.id)
          const hasActiveOrderRequest =
            orderRequest && (orderRequest.status === "requested" || orderRequest.status === "acknowledged")
          const isEligibleForRequest =
            ["new", "confirmed", "preparing", "ready"].includes(order.status)

          return (
            <article key={order.id} className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:col-start-1">
              <div className="flex items-start justify-between gap-4">
                <div>
                  <p className="font-bold text-base">Order {order.orderNumber}</p>
                  <p className="mt-0.5 text-sm font-semibold text-[#16A34A]">{label}</p>
                  {detail && <p className="text-xs text-[#59635a] mt-0.5">{detail}</p>}
                </div>
                <p className="font-bold text-base">
                  Rs. {Math.round(order.total).toLocaleString("en-PK")}
                </p>
              </div>

              {/* Items */}
              <div className="space-y-3 border-t border-[#edf1eb] pt-3">
                {order.items.map((item, index) => (
                  <div key={`${item.name}-${index}`} className="text-sm">
                    <p className="font-semibold text-slate-900">
                      {item.quantity} × {item.name}
                    </p>
                    {item.variant && <p className="text-xs text-[#59635a]">{item.variant}</p>}
                    {item.addOns.map((addOn, i) => (
                      <p key={i} className="text-xs text-[#59635a]">
                        + {addOn.name}
                      </p>
                    ))}
                    {item.specialInstructions && (
                      <div className="mt-1.5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-950">
                        <div className="flex items-center gap-1 font-bold text-amber-800 text-[10px] uppercase tracking-wide">
                          <AlertTriangle className="w-3 h-3 shrink-0" />
                          <span>Special instruction</span>
                        </div>
                        <p className="mt-0.5 font-medium">{item.specialInstructions}</p>
                      </div>
                    )}
                  </div>
                ))}
              </div>

              <div className="flex items-center justify-between border-t border-[#edf1eb] pt-3 text-xs font-semibold text-[#59635a]">
                <span>{payment}</span>
              </div>

              {/* Order Request Status Banner if present */}
              {orderRequest && (
                <div
                  className={`rounded-xl p-3 text-xs border ${
                    orderRequest.status === "rejected"
                      ? "bg-rose-50 border-rose-200 text-rose-950"
                      : orderRequest.status === "resolved"
                      ? "bg-emerald-50 border-emerald-200 text-emerald-950"
                      : "bg-amber-50 border-amber-200 text-amber-950"
                  }`}
                >
                  {orderRequest.type === "change_order" ? (
                    <div>
                      {orderRequest.status === "requested" && (
                        <div>
                          <div className="flex items-center gap-1.5 font-bold text-amber-900">
                            <Clock className="w-3.5 h-3.5" />
                            <span>Change request sent</span>
                          </div>
                          <p className="mt-0.5 text-amber-800">Waiting for restaurant staff.</p>
                          {orderRequest.customerNote && (
                            <p className="mt-1 italic text-slate-700 bg-white/70 rounded p-1.5 border border-amber-200/50">
                              &ldquo;{orderRequest.customerNote}&rdquo;
                            </p>
                          )}
                        </div>
                      )}
                      {orderRequest.status === "acknowledged" && (
                        <div>
                          <div className="flex items-center gap-1.5 font-bold text-amber-900">
                            <Clock className="w-3.5 h-3.5 animate-pulse" />
                            <span>Staff is reviewing your request.</span>
                          </div>
                          {orderRequest.customerNote && (
                            <p className="mt-1 italic text-slate-700 bg-white/70 rounded p-1.5 border border-amber-200/50">
                              &ldquo;{orderRequest.customerNote}&rdquo;
                            </p>
                          )}
                        </div>
                      )}
                      {orderRequest.status === "rejected" && (
                        <div>
                          <div className="flex items-center gap-1.5 font-bold text-rose-900">
                            <XCircle className="w-3.5 h-3.5 text-rose-600" />
                            <span>Request couldn&apos;t be applied.</span>
                          </div>
                          {orderRequest.rejectionReason ? (
                            <p className="mt-0.5 text-rose-800">{orderRequest.rejectionReason}</p>
                          ) : (
                            <p className="mt-0.5 text-rose-800">Please speak with staff at your table.</p>
                          )}
                        </div>
                      )}
                      {orderRequest.status === "resolved" && (
                        <div className="flex items-center gap-1.5 font-bold text-emerald-900">
                          <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" />
                          <span>Change request handled.</span>
                        </div>
                      )}
                    </div>
                  ) : (
                    // cancel_order
                    <div>
                      {orderRequest.status === "requested" && (
                        <div>
                          <div className="flex items-center gap-1.5 font-bold text-amber-900">
                            <Clock className="w-3.5 h-3.5" />
                            <span>Cancellation requested</span>
                          </div>
                          <p className="mt-0.5 text-amber-800">Waiting for restaurant staff.</p>
                        </div>
                      )}
                      {orderRequest.status === "acknowledged" && (
                        <div className="flex items-center gap-1.5 font-bold text-amber-900">
                          <Clock className="w-3.5 h-3.5 animate-pulse" />
                          <span>Staff is reviewing your cancellation request.</span>
                        </div>
                      )}
                      {orderRequest.status === "rejected" && (
                        <div>
                          <div className="flex items-center gap-1.5 font-bold text-rose-900">
                            <XCircle className="w-3.5 h-3.5 text-rose-600" />
                            <span>Cancellation request couldn&apos;t be accepted.</span>
                          </div>
                          {orderRequest.rejectionReason && (
                            <p className="mt-0.5 text-rose-800">{orderRequest.rejectionReason}</p>
                          )}
                        </div>
                      )}
                      {orderRequest.status === "resolved" && (
                        <div className="flex items-center gap-1.5 font-bold text-emerald-900">
                          <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" />
                          <span>Cancellation request handled.</span>
                        </div>
                      )}
                    </div>
                  )}
                </div>
              )}

              {/* Action Button: Request Change / Cancel if eligible */}
              {isEligibleForRequest && (
                <div className="border-t border-[#edf1eb] pt-3">
                  {hasActiveOrderRequest ? (
                    <button
                      type="button"
                      disabled
                      className="w-full rounded-xl border border-amber-200 bg-amber-50/70 py-2 text-xs font-semibold text-amber-800 opacity-80 cursor-not-allowed"
                    >
                      Request Pending
                    </button>
                  ) : (
                    <button
                      type="button"
                      onClick={() => handleOpenOrderModal(order)}
                      className="w-full rounded-xl border border-slate-300 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 transition-colors"
                    >
                      Request Change / Cancel
                    </button>
                  )}
                </div>
              )}
            </article>
          )
        })}
      </div>

      {/* Service Request Dialog (Waiter / Bill) */}
      {serviceDialog && (
        <div className="fixed inset-0 z-50 flex items-end bg-black/40 p-4 sm:items-center sm:justify-center">
          <section className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl">
            <h2 className="text-xl font-bold">
              {serviceDialog === "waiter" ? "Call Waiter" : "Request the bill?"}
            </h2>
            {serviceDialog === "waiter" ? (
              <>
                <p className="mt-2 text-sm text-[#59635a]">What can staff help with?</p>
                <select
                  aria-label="Waiter request reason"
                  className="mt-4 w-full rounded-lg border border-slate-300 p-3 text-sm focus:outline-none focus:ring-2 focus:ring-[#16A34A]"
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
              <p className="mt-2 text-sm text-[#59635a]">
                Restaurant staff will be notified that Table {data.session.tableNumber} is ready for the bill.
              </p>
            )}
            <div className="mt-5 flex justify-end gap-3">
              <button
                type="button"
                onClick={() => setServiceDialog(null)}
                className="rounded-lg px-4 py-2 font-semibold text-slate-700 hover:bg-slate-100"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={isSubmittingService}
                onClick={() => void submitServiceRequest(serviceDialog === "waiter" ? "call_waiter" : "request_bill")}
                className="rounded-lg bg-[#196E19] px-4 py-2 font-semibold text-white hover:bg-[#145c14] disabled:opacity-50"
              >
                {serviceDialog === "waiter" ? "Call Waiter" : "Request Bill"}
              </button>
            </div>
          </section>
        </div>
      )}

      {/* Customer Order Change / Cancel Modal */}
      {orderModalOrder && (
        <div className="fixed inset-0 z-50 flex items-end bg-black/40 p-4 sm:items-center sm:justify-center">
          <section className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
            <div>
              <h2 className="text-xl font-bold text-slate-900">
                Order {orderModalOrder.orderNumber}
              </h2>
              <p className="text-xs text-[#59635a] mt-0.5">
                Send a request to restaurant staff regarding this order.
              </p>
            </div>

            {/* Request Type Selector */}
            <div className="grid grid-cols-2 gap-2 p-1 bg-slate-100 rounded-xl">
              <button
                type="button"
                onClick={() => {
                  setOrderRequestType("change_order")
                  setOrderRequestError(null)
                }}
                className={`py-2 text-xs font-semibold rounded-lg transition-all ${
                  orderRequestType === "change_order"
                    ? "bg-white text-slate-900 shadow-sm"
                    : "text-slate-600 hover:text-slate-900"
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
                className={`py-2 text-xs font-semibold rounded-lg transition-all ${
                  orderRequestType === "cancel_order"
                    ? "bg-white text-slate-900 shadow-sm"
                    : "text-slate-600 hover:text-slate-900"
                }`}
              >
                Cancel this order
              </button>
            </div>

            <form onSubmit={handleSubmitOrderRequest} className="space-y-3.5">
              {orderRequestType === "change_order" ? (
                <div className="space-y-2">
                  <label htmlFor="change-note-input" className="block text-xs font-bold uppercase tracking-wider text-slate-600">
                    What would you like to change? <span className="text-rose-500">*</span>
                  </label>
                  <textarea
                    id="change-note-input"
                    rows={3}
                    value={changeNote}
                    onChange={(e) => setChangeNote(e.target.value)}
                    maxLength={300}
                    placeholder="Example: Please make the burger without onion."
                    className="w-full rounded-xl border border-slate-300 p-3 text-xs focus:outline-none focus:ring-2 focus:ring-[#16A34A] resize-none"
                  />
                  <p className="text-[11px] text-[#59635a]">
                    The restaurant will review your request. Changes may not be possible once preparation has started.
                  </p>
                </div>
              ) : (
                <div className="space-y-3">
                  <div className="space-y-1.5">
                    <label htmlFor="cancel-reason-select" className="block text-xs font-bold uppercase tracking-wider text-slate-600">
                      Reason for cancellation <span className="text-rose-500">*</span>
                    </label>
                    <select
                      id="cancel-reason-select"
                      value={cancelReasonCode}
                      onChange={(e) => setCancelReasonCode(e.target.value)}
                      className="w-full rounded-xl border border-slate-300 p-2.5 text-xs focus:outline-none focus:ring-2 focus:ring-[#16A34A]"
                    >
                      <option value="ordered_by_mistake">Ordered by mistake</option>
                      <option value="no_longer_needed">No longer needed</option>
                      <option value="duplicate_order">Duplicate order</option>
                      <option value="other">Other</option>
                    </select>
                  </div>
                  <div className="space-y-1">
                    <label htmlFor="cancel-note-input" className="block text-[11px] font-medium text-slate-500">
                      Additional note (optional)
                    </label>
                    <input
                      id="cancel-note-input"
                      type="text"
                      maxLength={300}
                      value={cancelNote}
                      onChange={(e) => setCancelNote(e.target.value)}
                      placeholder="Optional details for staff..."
                      className="w-full rounded-xl border border-slate-300 p-2 text-xs focus:outline-none focus:ring-2 focus:ring-[#16A34A]"
                    />
                  </div>
                  <p className="text-[11px] text-amber-800 bg-amber-50 rounded-lg p-2 border border-amber-200">
                    Sending this request does not cancel the order immediately. Restaurant staff must review it.
                  </p>
                </div>
              )}

              {orderRequestError && (
                <div className="rounded-lg bg-rose-50 p-2.5 text-xs text-rose-700 border border-rose-200">
                  {orderRequestError}
                </div>
              )}

              <div className="flex justify-end gap-2.5 pt-2 border-t border-slate-100">
                <button
                  type="button"
                  disabled={isSubmittingOrderRequest}
                  onClick={() => setOrderModalOrder(null)}
                  className="rounded-xl px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSubmittingOrderRequest}
                  className="rounded-xl bg-[#196E19] px-4 py-2 text-xs font-semibold text-white hover:bg-[#145c14] disabled:opacity-50"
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
    </main>
  )
}
