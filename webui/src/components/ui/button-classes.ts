import { cn } from "@/lib/utils"

/**
 * One primary action per screen (accent), a quiet secondary (paper with a strong line), a ghost for low-emphasis actions and a
 * destructive for irreversible ones. `outline` is kept as an alias of `secondary` for existing call sites.
 */
export type ButtonVariant = "default" | "secondary" | "outline" | "ghost" | "destructive" | "link"
/** Every size has a 44px minimum touch target. The three icon sizes are kept for existing call sites and are all 44px. */
export type ButtonSize = "default" | "icon" | "icon-sm" | "icon-xs"

const variantClasses: Record<ButtonVariant, string> = {
  default: "bg-accent text-on-accent hover:bg-accent-strong",
  secondary: "border border-line-strong bg-paper text-ink hover:bg-counter",
  outline: "border border-line-strong bg-paper text-ink hover:bg-counter",
  ghost: "bg-transparent text-ink hover:bg-counter",
  destructive: "bg-danger text-white hover:brightness-90",
  link: "bg-transparent px-0 text-accent underline underline-offset-4 hover:text-accent-strong",
}

const sizeClasses: Record<ButtonSize, string> = {
  default: "min-h-11 px-4 py-2",
  icon: "size-11 p-0",
  "icon-sm": "size-11 p-0",
  "icon-xs": "size-11 p-0",
}

const baseClasses =
  "inline-flex select-none items-center justify-center gap-2 rounded-control text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50"

/** The button's classes, for links (`<a>`) that must look like a button. */
export function buttonClasses(variant: ButtonVariant = "default", size: ButtonSize = "default", className?: string) {
  return cn(baseClasses, variantClasses[variant], sizeClasses[size], className)
}
