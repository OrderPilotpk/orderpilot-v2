import { forwardRef, type ButtonHTMLAttributes } from "react"

import { cn } from "@/lib/utils"

type ButtonVariant = "default" | "outline" | "ghost" | "secondary" | "destructive" | "link"
type ButtonSize = "default" | "icon" | "icon-sm" | "icon-xs"

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & {
  variant?: ButtonVariant
  size?: ButtonSize
}

const variantClasses: Record<ButtonVariant, string> = {
  default:
    "bg-[#196E19] text-white hover:bg-[#145c14] focus-visible:ring-[#196E19]/35",
  outline:
    "border border-[#cbd8c7] bg-white text-[#141e17] hover:bg-[#f3faf4] focus-visible:ring-[#196E19]/20",
  ghost:
    "bg-transparent text-[#141e17] hover:bg-[#ebf7eb] focus-visible:ring-[#196E19]/20",
  secondary:
    "bg-[#ebf7eb] text-[#196E19] hover:bg-[#d9f1dc] focus-visible:ring-[#196E19]/20",
  destructive:
    "bg-[#c53131] text-white hover:bg-[#a82828] focus-visible:ring-red-500/25",
  link: "bg-transparent p-0 text-[#196E19] underline-offset-4 hover:underline focus-visible:ring-[#196E19]/20",
}

const sizeClasses: Record<ButtonSize, string> = {
  default: "h-10 px-4 py-2",
  icon: "size-10 p-0",
  "icon-sm": "size-8 p-0",
  "icon-xs": "size-7 p-0",
}

export const Button = forwardRef<HTMLButtonElement, ButtonProps>(
  ({ className, type = "button", variant = "default", size = "default", ...props }, ref) => (
    <button
      className={cn(
        "inline-flex items-center justify-center gap-2 rounded-lg text-sm font-medium transition duration-200 focus-visible:outline-none focus-visible:ring-4 disabled:pointer-events-none disabled:opacity-60",
        variantClasses[variant],
        sizeClasses[size],
        className,
      )}
      ref={ref}
      type={type}
      {...props}
    />
  ),
)

Button.displayName = "Button"
