import { forwardRef, type ButtonHTMLAttributes } from "react"

import { buttonClasses, type ButtonSize, type ButtonVariant } from "@/components/ui/button-classes"

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & {
  variant?: ButtonVariant
  size?: ButtonSize
}

export const Button = forwardRef<HTMLButtonElement, ButtonProps>(
  ({ className, type = "button", variant = "default", size = "default", ...props }, ref) => (
    <button className={buttonClasses(variant, size, className)} ref={ref} type={type} {...props} />
  ),
)

Button.displayName = "Button"
