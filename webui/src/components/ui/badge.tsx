import type { HTMLAttributes } from "react"

import { cn } from "@/lib/utils"

export type BadgeTone = "neutral" | "accent" | "success" | "warning" | "danger"

const toneClasses: Record<BadgeTone, string> = {
  neutral: "bg-counter text-ink-muted",
  accent: "bg-accent-soft text-accent",
  success: "bg-success-soft text-success",
  warning: "bg-warning-soft text-warning",
  danger: "bg-danger-soft text-danger",
}

/** A short status word ("Sold out", "Popular"). Sentence case, never a number-only pill: say what the number counts. */
export function Badge({ tone = "neutral", className, ...props }: HTMLAttributes<HTMLSpanElement> & { tone?: BadgeTone }) {
  return (
    <span
      className={cn("inline-flex items-center rounded-control px-2 py-0.5 text-xs font-semibold", toneClasses[tone], className)}
      {...props}
    />
  )
}
