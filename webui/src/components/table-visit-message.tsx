import type { ReactNode } from "react"

import { RestaurantLogo } from "@/components/dish-image"

type TableVisitMessageProps = {
  title: string
  /** The restaurant, when known: its logo and name sit above the title. */
  restaurantName?: string | null
  logoUrl?: string | null
  /** A button such as Try Again. */
  actions?: ReactNode
  children: ReactNode
  testId?: string
}

/** The full-page card a guest sees when their table visit cannot continue (the table is in use, or the visit has ended). */
export function TableVisitMessage({ title, restaurantName, logoUrl, actions, children, testId }: TableVisitMessageProps) {
  const name = restaurantName?.trim()
  return (
    <div className="flex min-h-svh animate-page-in items-center justify-center bg-counter px-4 py-10" data-testid={testId}>
      <main className="w-full max-w-md rounded-surface border border-line bg-paper p-6 text-center sm:p-8">
        {name || logoUrl ? (
          <div className="mb-5 flex flex-col items-center gap-2">
            <RestaurantLogo className="size-16 rounded-full object-cover" name={name || "R"} src={logoUrl} />
            {name ? <p className="text-sm font-semibold text-ink-muted">{name}</p> : null}
          </div>
        ) : null}
        <h1 className="text-2xl font-bold tracking-tight text-ink">{title}</h1>
        <div className="mt-3 space-y-2 text-base text-ink-muted">{children}</div>
        {actions ? <div className="mt-6 flex justify-center">{actions}</div> : null}
      </main>
    </div>
  )
}
