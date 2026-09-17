import * as CheckboxPrimitive from "@radix-ui/react-checkbox"
import { CheckIcon } from "lucide-react"

import { cn } from "@/lib/utils"

export function Checkbox({
  className,
  ...props
}: CheckboxPrimitive.CheckboxProps & { className?: string }) {
  return (
    <CheckboxPrimitive.Root
      className={cn(
        "flex size-5 shrink-0 items-center justify-center rounded border border-[#9eb59c] bg-white text-white outline-none transition focus-visible:ring-4 focus-visible:ring-[#196E19]/15 data-[state=checked]:border-[#196E19] data-[state=checked]:bg-[#196E19]",
        className,
      )}
      {...props}
    >
      <CheckboxPrimitive.Indicator>
        <CheckIcon className="size-3.5" />
      </CheckboxPrimitive.Indicator>
    </CheckboxPrimitive.Root>
  )
}
