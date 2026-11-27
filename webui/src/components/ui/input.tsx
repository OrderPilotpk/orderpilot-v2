import { forwardRef, useId, type InputHTMLAttributes, type ReactNode } from "react"

import { cn } from "@/lib/utils"

export const Input = forwardRef<HTMLInputElement, InputHTMLAttributes<HTMLInputElement>>(
  ({ className, ...props }, ref) => (
    <input
      className={cn(
        "flex min-h-11 w-full rounded-control border border-line-strong bg-paper px-3.5 py-2.5 text-base text-ink transition-colors placeholder:text-ink-subtle hover:border-ink-subtle focus:border-accent focus:outline-2 focus:outline-offset-0 focus:outline-accent/30 focus-visible:ring-2 focus-visible:ring-accent aria-invalid:border-danger aria-invalid:focus:outline-danger/30 disabled:bg-counter disabled:text-ink-subtle",
        className,
      )}
      ref={ref}
      {...props}
    />
  ),
)

Input.displayName = "Input"

export type FieldControlProps = {
  id: string
  "aria-describedby"?: string
  "aria-invalid"?: true
  required?: boolean
}

type FieldProps = {
  label: string
  /** What to type, in plain words ("Used only to call you about this order"). */
  help?: string
  /** Why the value is not accepted and how to fix it. Shown in red and announced to screen readers. */
  error?: string | null
  required?: boolean
  className?: string
  children: (control: FieldControlProps) => ReactNode
}

/**
 * A labelled form field. The label, the help text and the error are wired to the control with `for`, `aria-describedby` and
 * `aria-invalid`, so a screen reader hears all three and the error is never only a colour.
 *
 *   <Field label="Phone" help="We call only if there is a problem." error={errors.phone} required>
 *     {(control) => <Input {...control} inputMode="tel" />}
 *   </Field>
 */
export function Field({ label, help, error, required, className, children }: FieldProps) {
  const id = useId()
  const helpId = help ? `${id}-help` : undefined
  const errorId = error ? `${id}-error` : undefined
  const describedBy = [helpId, errorId].filter(Boolean).join(" ") || undefined

  return (
    <div className={cn("flex flex-col", className)}>
      <label className="mb-1.5 text-sm font-semibold text-ink" htmlFor={id}>
        {label}
        {required ? (
          <span aria-hidden="true" className="text-danger">
            {" "}
            *
          </span>
        ) : null}
      </label>
      {children({ id, "aria-describedby": describedBy, "aria-invalid": error ? true : undefined, required })}
      {help ? (
        <p className="mt-1.5 text-sm text-ink-muted" id={helpId}>
          {help}
        </p>
      ) : null}
      {error ? (
        <p className="mt-1.5 text-sm font-medium text-danger" id={errorId} role="alert">
          {error}
        </p>
      ) : null}
    </div>
  )
}
