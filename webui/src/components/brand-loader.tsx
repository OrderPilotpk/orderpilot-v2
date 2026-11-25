import { RestaurantLogo } from "@/components/dish-image"
import { cn } from "@/lib/utils"

/** The restaurant's logo in the middle with a ring turning around it. Decorative: the text next to it says what is happening. */
export function BrandSpinner({ name, logoUrl, className }: { name?: string | null; logoUrl?: string | null; className?: string }) {
  const label = name?.trim()
  return (
    <div aria-hidden="true" className={cn("relative grid size-28 place-items-center", className)}>
      <span className="animate-spin-slow absolute inset-0 rounded-full border-[3px] border-line-strong border-t-ink" />
      {label || logoUrl ? <RestaurantLogo className="size-20 rounded-full object-cover" name={label || "R"} src={logoUrl} /> : null}
    </div>
  )
}

/**
 * Shown over the checkout while the order is being sent: the same loader as the opening screen, in a card, so the customer
 * sees that something is happening and does not tap again.
 */
export function PlacingOrderOverlay({ restaurantName, logoUrl }: { restaurantName?: string | null; logoUrl?: string | null }) {
  return (
    <div className="animate-overlay-in fixed inset-0 z-[60] flex items-center justify-center bg-ink/50 p-4" data-testid="placing-order-overlay">
      <div aria-live="polite" className="animate-sheet-in w-full max-w-md rounded-surface bg-paper px-6 py-12 text-center" role="status">
        <BrandSpinner className="mx-auto" logoUrl={logoUrl} name={restaurantName} />
        <h2 className="mt-8 text-2xl font-bold tracking-tight text-ink">Placing your order</h2>
        <p className="mt-2 text-base text-ink-muted">Sending your order to the restaurant.</p>
      </div>
    </div>
  )
}
