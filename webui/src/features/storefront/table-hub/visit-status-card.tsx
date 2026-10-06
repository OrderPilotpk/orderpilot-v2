import { CheckCircle2Icon, CircleIcon, Clock3Icon } from "lucide-react"

import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"

type VisitStatusCardProps = {
  allOrdersCompleted: boolean
  fullyPaid: boolean
  sessionStatus: string
  orderCount: number
  itemCount: number
}

type StepProps = { complete: boolean; title: string; detail: string }

function Step({ complete, title, detail }: StepProps) {
  const Icon = complete ? CheckCircle2Icon : CircleIcon
  return (
    <li className="flex gap-3">
      <Icon aria-hidden="true" className={complete ? "mt-0.5 size-5 shrink-0 text-emerald-600" : "mt-0.5 size-5 shrink-0 text-slate-300"} />
      <span><span className="block text-sm font-semibold text-slate-900">{title}</span><span className="block text-sm text-slate-500">{detail}</span></span>
    </li>
  )
}

export function VisitStatusCard({ allOrdersCompleted, fullyPaid, sessionStatus, orderCount, itemCount }: VisitStatusCardProps) {
  const active = sessionStatus === "active"
  return (
    <Card className="gap-0 rounded-2xl border-slate-200 py-0 shadow-sm">
      <CardHeader className="flex flex-row items-center gap-3 px-5 py-5">
        <span className="grid size-10 place-items-center rounded-xl bg-slate-100 text-slate-700"><Clock3Icon aria-hidden="true" className="size-5" /></span>
        <CardTitle>Visit Status</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4 px-5 pb-5">
        <ul className="space-y-4">
          <Step complete={allOrdersCompleted} detail={`${orderCount} ${orderCount === 1 ? "order" : "orders"} • ${itemCount} ${itemCount === 1 ? "item" : "items"}`} title="All orders completed" />
          <Step complete={fullyPaid} detail={fullyPaid ? "Payment received" : "Payment is due at your table"} title="Payment" />
          <Step complete={false} detail={active ? "Your table visit is still open." : "Visit status is being updated."} title="Waiting for staff to close table" />
        </ul>
      </CardContent>
    </Card>
  )
}
