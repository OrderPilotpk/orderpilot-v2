import * as CheckboxPrimitive from "@radix-ui/react-checkbox"
import { CheckIcon } from "lucide-react"

import { cn } from "@/lib/utils"

/**
 * A 24px box with a 44px touch area. It needs an accessible name: wrap it in a <label> that contains the option's text, or
 * pass aria-label. For groups of options prefer <ChoiceGroup>, which does both.
 */
export function Checkbox({
  className,
  ...props
}: CheckboxPrimitive.CheckboxProps & { className?: string }) {
  return (
    <CheckboxPrimitive.Root
      className={cn(
        "relative flex size-6 shrink-0 items-center justify-center rounded-control border-2 border-line-strong bg-paper text-on-accent transition-colors after:absolute after:-inset-2.5 after:content-[''] disabled:opacity-50 data-[state=checked]:border-accent data-[state=checked]:bg-accent",
        className,
      )}
      {...props}
    >
      <CheckboxPrimitive.Indicator>
        <CheckIcon className="size-4" strokeWidth={3} />
      </CheckboxPrimitive.Indicator>
    </CheckboxPrimitive.Root>
  )
}
