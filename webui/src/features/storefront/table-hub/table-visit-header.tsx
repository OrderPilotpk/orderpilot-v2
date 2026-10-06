import { BellRingIcon, CheckCircle2Icon, PlusIcon, ReceiptTextIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import type { TableSessionServiceRequest } from "@/lib/api"

type TableVisitHeaderProps = {
  tableNumber: string
  orderCount: number
  itemCount: number
  fullyPaid: boolean
  waiter?: TableSessionServiceRequest
  bill?: TableSessionServiceRequest
  onAddMore: () => void
  onCallWaiter: () => void
  onRequestBill: () => void
}

export function TableVisitHeader({ tableNumber, orderCount, itemCount, fullyPaid, waiter, bill, onAddMore, onCallWaiter, onRequestBill }: TableVisitHeaderProps) {
  return (
    <header>
      <p className="text-sm font-bold tracking-wide text-emerald-700">DINE-IN • TABLE {tableNumber}</p>
      <h1 className="mt-1 text-3xl font-bold tracking-tight text-slate-950 sm:text-4xl">Your Table</h1>
      <p className="mt-2 text-sm text-slate-500">Active visit <span aria-hidden="true">•</span> {orderCount} {orderCount === 1 ? "order" : "orders"} <span aria-hidden="true">•</span> {itemCount} {itemCount === 1 ? "item" : "items"}</p>
      {fullyPaid ? <div className="mt-5 flex gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-950"><CheckCircle2Icon aria-hidden="true" className="mt-0.5 size-6 shrink-0 text-emerald-700" /><p><strong className="block">Everything is paid. Your table visit stays open until restaurant staff closes it.</strong><span className="mt-1 block text-sm">All orders completed and payment received.</span></p></div> : null}
      <Button className="mt-5 h-14 w-full rounded-xl text-base font-bold" onClick={onAddMore} type="button"><PlusIcon aria-hidden="true" className="size-5" />Add More Items</Button>
      <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Button className="h-12 rounded-xl" disabled={Boolean(waiter)} onClick={onCallWaiter} type="button" variant="outline"><BellRingIcon aria-hidden="true" className="size-5" />{waiter ? (waiter.status === "acknowledged" ? "Staff is on the way" : "Waiter Requested") : "Call Waiter"}</Button>
        <Button className="h-12 rounded-xl" disabled={Boolean(bill)} onClick={onRequestBill} type="button" variant="outline"><ReceiptTextIcon aria-hidden="true" className="size-5" />{bill ? (bill.status === "acknowledged" ? "Bill request acknowledged" : "Bill Requested") : "Request Bill"}</Button>
      </div>
    </header>
  )
}
