import type { ReactNode } from "react"
import { UtensilsCrossedIcon } from "lucide-react"

import { cn } from "@/lib/utils"

type StorefrontShellProps = {
  children: ReactNode
  tableNumber?: string | null
  isDineIn?: boolean
  className?: string
  headerAction?: ReactNode
}

export function StorefrontShell({ children, tableNumber, isDineIn, className, headerAction }: StorefrontShellProps) {
  return (
    <div className={cn("min-h-svh bg-[var(--store-page)] text-[var(--store-ink)]", className)}>
      <header className="border-b border-slate-200/80 bg-white/90 backdrop-blur">
        <div className="mx-auto flex w-full max-w-[1440px] items-center justify-between gap-4 px-4 py-3 sm:px-6 lg:px-8">
          <span className="text-lg font-extrabold tracking-tight text-slate-950 sm:text-xl">OrderPilot</span>
          <div className="flex items-center gap-3">
            {isDineIn ? (
              <span className="inline-flex min-h-10 items-center gap-2 rounded-full bg-emerald-50 px-3 text-sm font-semibold text-emerald-800">
                <UtensilsCrossedIcon aria-hidden="true" className="size-4" />
                Dine-In <span aria-hidden="true">•</span> Table {tableNumber}
              </span>
            ) : null}
            {headerAction}
          </div>
        </div>
      </header>
      {children}
    </div>
  )
}
