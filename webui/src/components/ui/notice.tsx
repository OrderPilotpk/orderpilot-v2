import { CircleAlertIcon, CircleCheckIcon, InfoIcon, TriangleAlertIcon } from "lucide-react"
import type { ReactNode } from "react"

import { cn } from "@/lib/utils"

export type NoticeTone = "info" | "success" | "warning" | "danger"

const toneClasses: Record<NoticeTone, { box: string; icon: string; Icon: typeof InfoIcon }> = {
  info: { box: "border-line-strong bg-paper", icon: "text-ink-muted", Icon: InfoIcon },
  success: { box: "border-success/30 bg-success-soft", icon: "text-success", Icon: CircleCheckIcon },
  warning: { box: "border-warning/30 bg-warning-soft", icon: "text-warning", Icon: TriangleAlertIcon },
  danger: { box: "border-danger/30 bg-danger-soft", icon: "text-danger", Icon: CircleAlertIcon },
}

type NoticeProps = {
  tone?: NoticeTone
  /** What happened, in a few words. The body says what to do about it. */
  title?: string
  children?: ReactNode
  /** The one thing the person can do ("Try again"). */
  action?: ReactNode
  className?: string
}

/**
 * A message inside the page flow (not a floating panel): it is part of the content, so it never covers an action.
 * Warnings and errors are announced immediately; the rest politely.
 */
export function Notice({ tone = "info", title, children, action, className }: NoticeProps) {
  const { box, icon, Icon } = toneClasses[tone]
  return (
    <div className={cn("flex gap-3 rounded-control border p-3.5", box, className)} role={tone === "danger" || tone === "warning" ? "alert" : "status"}>
      <Icon aria-hidden="true" className={cn("mt-0.5 size-5 shrink-0", icon)} />
      <div className="min-w-0 flex-1 text-sm text-ink">
        {title ? <p className="font-semibold">{title}</p> : null}
        {children ? <div className={cn(title && "mt-0.5", "text-ink-muted")}>{children}</div> : null}
        {action ? <div className="mt-2">{action}</div> : null}
      </div>
    </div>
  )
}

type EmptyStateProps = {
  title: string
  description?: string
  /** Empty means "here is how to fill it": give the action. */
  action?: ReactNode
  className?: string
}

/** An empty list or an empty search: what is missing and what to do next. */
export function EmptyState({ title, description, action, className }: EmptyStateProps) {
  return (
    <div className={cn("rounded-surface border border-dashed border-line-strong bg-paper px-5 py-8 text-center", className)}>
      <p className="text-base font-semibold text-ink">{title}</p>
      {description ? <p className="mx-auto mt-1 max-w-sm text-sm text-ink-muted">{description}</p> : null}
      {action ? <div className="mt-4 flex justify-center">{action}</div> : null}
    </div>
  )
}
