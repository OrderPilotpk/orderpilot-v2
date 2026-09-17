import { forwardRef, type InputHTMLAttributes } from "react"

import { cn } from "@/lib/utils"

export const Input = forwardRef<HTMLInputElement, InputHTMLAttributes<HTMLInputElement>>(
  ({ className, ...props }, ref) => (
    <input
      className={cn(
        "flex h-11 w-full rounded-[10px] border border-[#cbd8c7] bg-white px-4 py-3 text-sm text-[#141e17] outline-none transition placeholder:text-[#707a6b] focus:border-[#196E19] focus:ring-4 focus:ring-[#196E19]/15 aria-invalid:border-red-500 aria-invalid:ring-red-500/15",
        className,
      )}
      ref={ref}
      {...props}
    />
  ),
)

Input.displayName = "Input"
