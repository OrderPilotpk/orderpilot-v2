import { useId, type ReactNode } from "react"

import { cn } from "@/lib/utils"

export type ChoiceOption = {
  value: string
  label: string
  /** A second line under the label ("Serves 2"). */
  description?: string
  /** Already formatted ("+Rs. 150"); shown at the right edge in tabular figures. */
  price?: string
  /** A small decorative icon shown before the label. */
  icon?: ReactNode
  disabled?: boolean
}

type ChoiceGroupProps = {
  /** The question this group answers ("Choose a size"). Required: it is the group's accessible name. */
  legend: string
  /** One short line under the legend ("Pick up to 3"). */
  hint?: string
  name: string
  type: "radio" | "checkbox"
  options: ChoiceOption[]
  /** Selected values (a radio group holds zero or one). */
  value: string[]
  onChange: (next: string[]) => void
  /** Checkbox groups: once this many are chosen, the others are disabled (and say so through `hint`). */
  maxSelected?: number
  required?: boolean
  error?: string | null
  className?: string
  /** Extra classes for every option row (a page may restyle the rows without forking the group). */
  optionClassName?: string
}

/**
 * A group of radio buttons or checkboxes built on native inputs. The fieldset's legend names the group and every option is a
 * label with a 44px row, so assistive technology hears "Choose a size, Large, 2 of 3" and a thumb can hit any row.
 */
export function ChoiceGroup({ legend, hint, name, type, options, value, onChange, maxSelected, required, error, className, optionClassName }: ChoiceGroupProps) {
  const id = useId()
  const hintId = hint ? `${id}-hint` : undefined
  const errorId = error ? `${id}-error` : undefined
  const reachedMax = type === "checkbox" && maxSelected !== undefined && value.length >= maxSelected

  const toggle = (optionValue: string, checked: boolean) => {
    if (type === "radio") return onChange([optionValue])
    onChange(checked ? [...value, optionValue] : value.filter((current) => current !== optionValue))
  }

  return (
    <fieldset aria-describedby={[hintId, errorId].filter(Boolean).join(" ") || undefined} aria-invalid={error ? true : undefined} className={cn("m-0 min-w-0 border-0 p-0", className)}>
      <legend className="mb-1 p-0 text-base font-semibold text-ink">
        {legend}
        {required ? (
          <span aria-hidden="true" className="text-danger">
            {" "}
            *
          </span>
        ) : null}
      </legend>
      {hint ? (
        <p className="mb-2 text-sm text-ink-muted" id={hintId}>
          {hint}
        </p>
      ) : null}
      <div className="flex flex-col gap-2">
        {options.map((option) => {
          const checked = value.includes(option.value)
          const disabled = option.disabled || (reachedMax && !checked)
          return (
            <label
              className={cn(
                "flex min-h-11 cursor-pointer items-center gap-3 rounded-control border border-line-strong bg-paper px-3.5 py-2.5 transition-colors hover:bg-counter has-[:checked]:border-accent has-[:checked]:bg-accent-soft",
                disabled && "cursor-not-allowed opacity-50 hover:bg-paper",
                optionClassName,
              )}
              key={option.value}
            >
              <input
                checked={checked}
                className="size-5 shrink-0 accent-accent"
                disabled={disabled}
                name={name}
                onChange={(event) => toggle(option.value, event.target.checked)}
                type={type}
                value={option.value}
              />
              {option.icon ? (
                <span aria-hidden="true" className="flex size-9 shrink-0 items-center justify-center rounded-full bg-counter text-ink-muted">
                  {option.icon}
                </span>
              ) : null}
              <span className="min-w-0 flex-1">
                <span className="block text-base text-ink">{option.label}</span>
                {option.description ? <span className="block text-sm text-ink-muted">{option.description}</span> : null}
              </span>
              {option.price ? <span className="shrink-0 text-sm font-semibold tabular-nums text-ink">{option.price}</span> : null}
            </label>
          )
        })}
      </div>
      {error ? (
        <p className="mt-2 text-sm font-medium text-danger" id={errorId} role="alert">
          {error}
        </p>
      ) : null}
    </fieldset>
  )
}
