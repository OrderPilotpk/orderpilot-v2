import { useEffect, useState } from "react"
import { CheckIcon, CopyIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import { cn } from "@/lib/utils"

export type PaymentAccount = {
  bankName?: string | null
  accountTitle?: string | null
  accountNumber?: string | null
  iban?: string | null
}

type Field = "accountTitle" | "accountNumber" | "iban"

const COPY_LABELS: Record<Field, string> = {
  accountTitle: "Copy account title",
  accountNumber: "Copy account number",
  iban: "Copy IBAN",
}

/**
 * Where to send the money: bank name, account title, account number and IBAN, each with a copy button where copying helps.
 * Used on the checkout page (before the order) and on the tracking page (when the screenshot is due).
 */
export function PaymentAccountDetails({ account, instructions, className }: { account: PaymentAccount; instructions?: string | null; className?: string }) {
  const [copied, setCopied] = useState<Field | null>(null)

  useEffect(() => {
    if (!copied) return
    const timer = window.setTimeout(() => setCopied(null), 1600)
    return () => window.clearTimeout(timer)
  }, [copied])

  async function copy(field: Field, value: string) {
    try {
      await navigator.clipboard.writeText(value)
      setCopied(field)
    } catch {
      setCopied(null)
    }
  }

  const rows: Array<{ label: string; value?: string | null; field?: Field }> = [
    { label: "Bank", value: account.bankName },
    { label: "Account title", value: account.accountTitle, field: "accountTitle" },
    { label: "Account number", value: account.accountNumber, field: "accountNumber" },
    { label: "IBAN", value: account.iban, field: "iban" },
  ]
  const shown = rows.filter((row) => row.value?.trim())
  const note = instructions?.trim()

  return (
    <div className={cn("space-y-3", className)}>
      {shown.length ? (
        <div className="divide-y divide-line">
          {shown.map((row) => (
            <div className="flex min-h-14 items-center justify-between gap-3 py-1" key={row.label}>
              {/* Each row is its own one-item definition list: a list may hold only terms and values, never the copy button. */}
              <dl className="min-w-0">
                <div>
                  <dt className="text-sm text-ink-muted">{row.label}</dt>
                  <dd className="break-all text-base font-semibold text-ink">{row.value}</dd>
                </div>
              </dl>
              {row.field ? (
                <Button aria-label={COPY_LABELS[row.field]} onClick={() => void copy(row.field!, row.value!)} size="icon" type="button" variant="ghost">
                  {copied === row.field ? <CheckIcon aria-hidden="true" className="size-4" /> : <CopyIcon aria-hidden="true" className="size-4" />}
                </Button>
              ) : null}
            </div>
          ))}
        </div>
      ) : null}
      {note ? <p className="whitespace-pre-line text-sm text-ink-muted">{note}</p> : null}
    </div>
  )
}
