import { CheckCircle2Icon, ReceiptTextIcon } from "lucide-react"

import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"

type TableBillCardProps = {
  bill: { tableTotal: number; amountPaid: number; amountDue: number }
  currencyLabel?: string
}

function money(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

export function TableBillCard({ bill, currencyLabel = "Rs." }: TableBillCardProps) {
  const fullyPaid = bill.amountDue <= 0

  return (
    <Card className="gap-0 rounded-2xl border-slate-200 py-0 shadow-sm">
      <CardHeader className="flex flex-row items-center gap-3 px-5 py-5">
        <span className="grid size-10 place-items-center rounded-xl bg-emerald-50 text-emerald-700">
          <ReceiptTextIcon aria-hidden="true" className="size-5" />
        </span>
        <CardTitle>Current Table Total</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4 px-5 pb-5">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <strong className="text-3xl tracking-tight text-slate-950 sm:text-4xl">{money(bill.tableTotal, currencyLabel)}</strong>
          {fullyPaid ? (
            <span className="inline-flex items-center gap-2 rounded-full bg-emerald-50 px-3 py-2 text-sm font-bold text-emerald-700">
              <CheckCircle2Icon aria-hidden="true" className="size-4" />
              Fully paid
            </span>
          ) : (
            <span className="rounded-full bg-amber-50 px-3 py-2 text-sm font-bold text-amber-800">Pay at Table</span>
          )}
        </div>
        <dl className="divide-y divide-slate-100 border-y border-slate-100 text-sm">
          <div className="flex justify-between gap-4 py-3"><dt className="text-slate-500">Paid</dt><dd className="font-semibold">{money(bill.amountPaid, currencyLabel)}</dd></div>
          <div className="flex justify-between gap-4 py-3"><dt className="text-slate-500">Due</dt><dd className="font-semibold">{money(bill.amountDue, currencyLabel)}</dd></div>
        </dl>
        {fullyPaid ? <p className="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-3 text-sm text-emerald-950">Everything is paid. Your table visit stays open until restaurant staff closes it.</p> : null}
      </CardContent>
    </Card>
  )
}
