import { forwardRef, type HTMLAttributes } from "react"

import { cn } from "@/lib/utils"

/** A flat bordered surface. No shadow: elevation is reserved for things that float above the page (dialogs, menus). */
export const Card = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
  ({ className, ...props }, ref) => (
    <div className={cn("rounded-surface border border-line bg-paper", className)} ref={ref} {...props} />
  ),
)

Card.displayName = "Card"

export const CardHeader = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
  ({ className, ...props }, ref) => (
    <div className={cn("flex flex-col gap-1.5 p-5", className)} ref={ref} {...props} />
  ),
)

CardHeader.displayName = "CardHeader"

export const CardTitle = forwardRef<HTMLHeadingElement, HTMLAttributes<HTMLHeadingElement>>(
  ({ className, ...props }, ref) => (
    <h2 className={cn("text-lg font-semibold text-ink", className)} ref={ref} {...props} />
  ),
)

CardTitle.displayName = "CardTitle"

export const CardDescription = forwardRef<HTMLParagraphElement, HTMLAttributes<HTMLParagraphElement>>(
  ({ className, ...props }, ref) => (
    <p className={cn("text-sm text-ink-muted", className)} ref={ref} {...props} />
  ),
)

CardDescription.displayName = "CardDescription"

export const CardContent = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
  ({ className, ...props }, ref) => (
    <div className={cn("p-5 pt-0", className)} ref={ref} {...props} />
  ),
)

CardContent.displayName = "CardContent"
