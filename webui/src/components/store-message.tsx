import { MapPinIcon, PhoneIcon } from "lucide-react"
import type { ReactNode } from "react"

import { RestaurantLogo } from "@/components/dish-image"
import { buttonClasses } from "@/components/ui/button-classes"
import { cn } from "@/lib/utils"

type StoreContact = {
  name?: string | null
  phone?: string | null
  address?: string | null
}

/** Digits (and a leading +) only, for a tel: link. */
const dialable = (phone: string) => phone.replace(/[^\d+]/g, "")

/**
 * What a customer sees while the menu loads. It says what is happening in plain words and never shows technical text
 * (no hostnames, no "tenant", no "route contract").
 */
export function StorefrontLoading({ restaurantName, logoUrl }: { restaurantName?: string | null; logoUrl?: string | null }) {
  const name = restaurantName?.trim()
  return (
    <div className="flex min-h-svh flex-col items-center justify-center gap-5 bg-counter px-4 text-center" role="status">
      {/* The restaurant's own logo in the middle, with a ring turning around it. */}
      <div aria-hidden="true" className="relative grid size-28 place-items-center">
        <span className="animate-spin-slow absolute inset-0 rounded-full border-[3px] border-line-strong border-t-accent" />
        {name || logoUrl ? <RestaurantLogo className="size-20 rounded-full object-cover shadow-raised" name={name || "R"} src={logoUrl} /> : null}
      </div>
      <p className="text-base font-semibold text-ink">{name ? `Opening ${name}` : "Opening the menu"}</p>
      <p className="text-sm text-ink-muted">This takes a moment.</p>
    </div>
  )
}

type StoreMessageProps = {
  /** What happened, as a statement the customer understands ("Ordering is paused right now"). */
  title: string
  /** What it means for them and what they can do. */
  children?: ReactNode
  /** The restaurant, when known: its name is shown above the title and its phone becomes a Call button. */
  restaurant?: StoreContact | null
  /** Opening hours or the next opening time, when the server provided them. */
  hoursText?: string | null
  /** Extra actions (a retry button). The call button is added automatically when a phone number is known. */
  actions?: ReactNode
  tone?: "neutral" | "warning"
  testId?: string
}

/**
 * Full-page message for a store that cannot take orders: not found, paused, closed, could not load. A dead end is never
 * acceptable, so whatever is known about the restaurant (name, hours, address, phone) is shown with a way to reach it.
 */
export function StoreMessage({ title, children, restaurant, hoursText, actions, tone = "neutral", testId }: StoreMessageProps) {
  const name = restaurant?.name?.trim()
  const phone = restaurant?.phone?.trim()
  const address = restaurant?.address?.trim()
  const hours = hoursText?.trim()
  const hasDetails = Boolean(address || hours)

  return (
    <div className="flex min-h-svh items-center justify-center bg-counter px-4 py-10" data-testid={testId}>
      <main className={cn("w-full max-w-md rounded-surface border bg-paper p-6", tone === "warning" ? "border-warning/40" : "border-line")}>
        {name ? <p className="text-sm font-semibold text-ink-muted">{name}</p> : null}
        <h1 className="mt-1 text-2xl font-semibold text-ink">{title}</h1>
        {children ? <div className="mt-3 space-y-2 text-base text-ink-muted">{children}</div> : null}
        {hasDetails ? (
          <dl className="mt-5 space-y-3 border-t border-line pt-4 text-sm">
            {hours ? (
              <div>
                <dt className="font-semibold text-ink">Opening hours</dt>
                <dd className="text-ink-muted">{hours}</dd>
              </div>
            ) : null}
            {address ? (
              <div className="flex gap-2">
                <MapPinIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-ink-subtle" />
                <div>
                  <dt className="sr-only">Address</dt>
                  <dd className="text-ink-muted">{address}</dd>
                </div>
              </div>
            ) : null}
          </dl>
        ) : null}
        {phone || actions ? (
          <div className="mt-5 flex flex-wrap gap-3">
            {actions}
            {phone ? (
              <a className={buttonClasses(actions ? "secondary" : "default")} href={`tel:${dialable(phone)}`}>
                <PhoneIcon aria-hidden="true" className="size-4" />
                {name ? `Call ${name}` : "Call the restaurant"}
              </a>
            ) : null}
          </div>
        ) : null}
      </main>
    </div>
  )
}
