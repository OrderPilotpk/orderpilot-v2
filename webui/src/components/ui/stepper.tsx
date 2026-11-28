import { MinusIcon, PlusIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import { cn } from "@/lib/utils"

type StepperProps = {
  value: number
  onChange: (next: number) => void
  /** What is being counted, used in the buttons' names: "Decrease Chicken Karahi". */
  label: string
  min?: number
  max?: number
  className?: string
}

/** Quantity control: two 44px buttons around a live value. The buttons name the item, so a list of steppers is not a list of "-" and "+". */
export function Stepper({ value, onChange, label, min = 0, max = 99, className }: StepperProps) {
  return (
    <div
      aria-label={`Quantity of ${label}`}
      className={cn("inline-flex items-center rounded-control border border-line-strong bg-paper", className)}
      role="group"
    >
      <Button aria-label={`Decrease ${label}`} disabled={value <= min} onClick={() => onChange(Math.max(min, value - 1))} size="icon" variant="ghost">
        <MinusIcon className="size-4" />
      </Button>
      <output aria-live="polite" className="min-w-8 text-center text-base font-bold tabular-nums text-ink">
        {value}
      </output>
      <Button aria-label={`Increase ${label}`} disabled={value >= max} onClick={() => onChange(Math.min(max, value + 1))} size="icon" variant="ghost">
        <PlusIcon className="size-4" />
      </Button>
    </div>
  )
}
