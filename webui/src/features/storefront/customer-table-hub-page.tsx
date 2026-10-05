import type { TableSessionHubResponse } from "@/lib/api"

const statusCopy: Record<string, [string, string?]> = {
  new: ["Order received", "Waiting for restaurant confirmation"],
  confirmed: ["Confirmed"], preparing: ["Preparing"], ready: ["Ready to serve"],
  completed: ["Completed"], cancelled: ["Cancelled"],
}

export function CustomerTableHubPage({ data, onAddMore }: { data: TableSessionHubResponse; onAddMore: () => void }) {
  return <main className="min-h-svh bg-[#f7faf6] px-4 py-6 text-[#141e17]">
    <div className="mx-auto max-w-xl space-y-4">
      <header className="rounded-2xl border border-[#d9e4d6] bg-white p-5 shadow-sm">
        <p className="text-xs font-bold tracking-widest text-[#16A34A]">DINE-IN • TABLE {data.session.tableNumber}</p>
        <h1 className="mt-1 text-2xl font-bold">Your Table</h1>
        <p className="mt-1 text-sm text-[#59635a]">Active visit</p>
        <button type="button" onClick={onAddMore} className="mt-4 w-full rounded-xl bg-[#196E19] px-4 py-3 font-semibold text-white hover:bg-[#145c14]">Add More Items</button>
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
  </main>
}
