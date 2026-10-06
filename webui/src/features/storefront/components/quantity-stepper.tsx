import { MinusIcon, PlusIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import { cn } from "@/lib/utils"

type QuantityStepperProps = {
  value: number
  onChange: (value: number) => void
  minimum?: number
  maximum: number
  label: string
  disabled?: boolean
  className?: string
}

export function QuantityStepper({
  value,
  onChange,
  minimum = 1,
  maximum,
  label,
  disabled = false,
  className,
}: QuantityStepperProps) {
  const canDecrease = !disabled && value > minimum
  const canIncrease = !disabled && value < maximum

  return (
    <div className={cn("inline-flex h-10 items-center rounded-full border border-emerald-100 bg-emerald-50 p-0.5", className)}>
      <Button
        aria-label={`Decrease ${label} quantity`}
        className="size-9 rounded-full text-emerald-800"
        disabled={!canDecrease}
        onClick={() => onChange(value - 1)}
        size="icon"
        type="button"
        variant="ghost"
      >
        <MinusIcon className="size-4" />
      </Button>
      <span aria-live="polite" className="min-w-8 text-center text-sm font-semibold text-slate-900">
        {value}
      </span>
      <Button
        aria-label={`Increase ${label} quantity`}
        className="size-9 rounded-full text-emerald-800"
        disabled={!canIncrease}
        onClick={() => onChange(value + 1)}
        size="icon"
        type="button"
        variant="ghost"
      >
        <PlusIcon className="size-4" />
      </Button>
    </div>
  )
}
