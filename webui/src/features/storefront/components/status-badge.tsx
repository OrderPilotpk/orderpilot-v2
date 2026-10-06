import { CheckCircle2Icon, CircleIcon, Clock3Icon, CookingPotIcon, XCircleIcon } from "lucide-react"

import { cn } from "@/lib/utils"

const statusStyles: Record<string, { label: string; className: string; icon: typeof CircleIcon }> = {
  new: { label: "Order received", className: "bg-slate-100 text-slate-700", icon: CircleIcon },
  confirmed: { label: "Confirmed", className: "bg-blue-50 text-blue-700", icon: CheckCircle2Icon },
  preparing: { label: "Preparing", className: "bg-amber-50 text-amber-800", icon: CookingPotIcon },
  ready: { label: "Ready to serve", className: "bg-emerald-50 text-emerald-800", icon: CheckCircle2Icon },
  completed: { label: "Completed", className: "bg-green-50 text-green-800", icon: CheckCircle2Icon },
  cancelled: { label: "Cancelled", className: "bg-rose-50 text-rose-700", icon: XCircleIcon },
}

export function StatusBadge({ status, className }: { status: string; className?: string }) {
  const config = statusStyles[status] ?? { label: status, className: "bg-slate-100 text-slate-700", icon: Clock3Icon }
  const Icon = config.icon

  return (
    <span className={cn("inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold", config.className, className)}>
      <Icon aria-hidden="true" className="size-3.5" />
      {config.label}
    </span>
  )
}
