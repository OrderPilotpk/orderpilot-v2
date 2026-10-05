import { useState } from "react"
import type { TableSessionHubResponse, TableSessionServiceRequest } from "@/lib/api"

const statusCopy: Record<string, [string, string?]> = {
  new: ["Order received", "Waiting for restaurant confirmation"],
  confirmed: ["Confirmed"], preparing: ["Preparing"], ready: ["Ready to serve"],
  completed: ["Completed"], cancelled: ["Cancelled"],
}

export function CustomerTableHubPage({ data, onAddMore, onCreateRequest }: { data: TableSessionHubResponse; onAddMore: () => void; onCreateRequest: (type: TableSessionServiceRequest["type"], reason?: string) => Promise<void> }) {
  const [dialog, setDialog] = useState<"waiter" | "bill" | null>(null)
  const [reason, setReason] = useState("general_assistance")
  const [submitting, setSubmitting] = useState(false)
  const active = (type: TableSessionServiceRequest["type"]) => data.requests?.find((request) => request.type === type && request.status !== "resolved")
  const submit = async (type: TableSessionServiceRequest["type"]) => { setSubmitting(true); try { await onCreateRequest(type, type === "call_waiter" ? reason : undefined); setDialog(null) } finally { setSubmitting(false) } }
  const waiter = active("call_waiter"), bill = active("request_bill")
  return <main className="min-h-svh bg-[#f7faf6] px-4 py-6 text-[#141e17]">
    <div className="mx-auto max-w-xl space-y-4">
      <header className="rounded-2xl border border-[#d9e4d6] bg-white p-5 shadow-sm">
        <p className="text-xs font-bold tracking-widest text-[#16A34A]">DINE-IN • TABLE {data.session.tableNumber}</p>
        <h1 className="mt-1 text-2xl font-bold">Your Table</h1>
        <p className="mt-1 text-sm text-[#59635a]">Active visit</p>
        <button type="button" onClick={onAddMore} className="mt-4 w-full rounded-xl bg-[#196E19] px-4 py-3 font-semibold text-white hover:bg-[#145c14]">Add More Items</button>
        <div className="mt-3 grid grid-cols-2 gap-3"><button type="button" disabled={Boolean(waiter)} onClick={() => setDialog("waiter")} className="rounded-xl border border-[#bfcab8] px-3 py-2.5 text-sm font-semibold disabled:opacity-60">{waiter ? "Waiter Requested" : "Call Waiter"}</button><button type="button" disabled={Boolean(bill)} onClick={() => setDialog("bill")} className="rounded-xl border border-[#bfcab8] px-3 py-2.5 text-sm font-semibold disabled:opacity-60">{bill ? "Bill Requested" : "Request Bill"}</button></div>
        {waiter && <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-950">{waiter.status === "acknowledged" ? "Staff is on the way" : "Waiter requested — We've notified the restaurant."}</p>}
        {bill && <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-950">{bill.status === "acknowledged" ? "Bill request acknowledged" : "Bill requested — Restaurant staff has been notified."}</p>}
      </header>
      {data.orders.map(order => {
        const [label, detail] = statusCopy[order.status] ?? [order.status]
        const payment = order.paymentStatus === "paid" ? "Pay at Table • Paid" : "Pay at Table • Payment Pending"
        return <article key={order.id} className="rounded-2xl border border-[#d9e4d6] bg-white p-5 shadow-sm">
          <div className="flex items-start justify-between gap-4"><div><p className="font-bold">Order {order.orderNumber}</p><p className="mt-1 text-sm font-semibold text-[#16A34A]">{label}</p>{detail && <p className="text-sm text-[#59635a]">{detail}</p>}</div><p className="font-bold">Rs. {Math.round(order.total).toLocaleString("en-PK")}</p></div>
          <div className="mt-4 space-y-3 border-t border-[#edf1eb] pt-4">{order.items.map((item, index) => <div key={`${item.name}-${index}`}><p className="font-semibold">{item.quantity} × {item.name}</p>{item.variant && <p className="text-sm text-[#59635a]">{item.variant}</p>}{item.addOns.map((addOn, i) => <p key={i} className="text-sm text-[#59635a]">+ {addOn.name}</p>)}{item.specialInstructions && <div className="mt-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-950"><strong className="block text-xs uppercase tracking-wide text-amber-800">⚠ Special instruction</strong>{item.specialInstructions}</div>}</div>)}</div>
          <p className="mt-4 text-sm font-semibold text-[#59635a]">{payment}</p>
        </article>
      })}</div>
    {dialog && <div className="fixed inset-0 z-50 flex items-end bg-black/40 p-4 sm:items-center sm:justify-center"><section className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl"><h2 className="text-xl font-bold">{dialog === "waiter" ? "Call Waiter" : "Request the bill?"}</h2>{dialog === "waiter" ? <><p className="mt-2 text-sm text-[#59635a]">What can staff help with?</p><select aria-label="Waiter request reason" className="mt-4 w-full rounded-lg border p-3" value={reason} onChange={(event) => setReason(event.target.value)}><option value="general_assistance">General assistance</option><option value="water_cutlery">Water / Cutlery</option><option value="payment_help">Payment help</option><option value="other">Other</option></select></> : <p className="mt-2 text-sm text-[#59635a]">Restaurant staff will be notified that Table {data.session.tableNumber} is ready for the bill.</p>}<div className="mt-5 flex justify-end gap-3"><button type="button" onClick={() => setDialog(null)} className="rounded-lg px-4 py-2 font-semibold">Cancel</button><button type="button" disabled={submitting} onClick={() => void submit(dialog === "waiter" ? "call_waiter" : "request_bill")} className="rounded-lg bg-[#196E19] px-4 py-2 font-semibold text-white">{dialog === "waiter" ? "Call Waiter" : "Request Bill"}</button></div></section></div>}
  </main>
}
