import { useId, useMemo, useState } from "react"
import { ShoppingBasketIcon, XIcon } from "lucide-react"

import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { ChoiceGroup } from "@/components/ui/choice-group"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from "@/components/ui/dialog"
import { DishImage } from "@/components/dish-image"
import { cn } from "@/lib/utils"

type DealProduct = {
  id: string
  name: string
  quantity?: number
  description?: string
  imageUrl?: string | null
}

type DealSuggestion = {
  id: string
  name: string
  price: number
  imageUrl?: string | null
}

type DealDetails = {
  id: string
  title: string
  description: string
  imageUrl?: string | null
  price?: number
  originalPrice?: number
  badge?: string
  products?: DealProduct[]
  terms?: string[]
  frequentlyBoughtTogether?: DealSuggestion[]
}

type CustomerDealDialogProps = {
  open?: boolean
  deal?: DealDetails | null
  currencyLabel?: string
  onOpenChange?: (open: boolean) => void
  onAddDealToCart?: (deal: DealDetails) => void
  /** True when the restaurant is closed for online orders: browsing stays, adding is disabled. */
  orderingClosed?: boolean
  /** Why ordering is blocked (closed hours by default, or the server's pause message). */
  closedTitle?: string
  className?: string
}

const CLOSED_TITLE = "We are closed right now. Online orders are paused until we open."

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

/** A deal: what is in it, optional extras, and one Add button pinned at the bottom with the deal price. */
export function CustomerDealDialog({
  open = false,
  deal = null,
  currencyLabel = "Rs.",
  onOpenChange,
  onAddDealToCart,
  orderingClosed = false,
  closedTitle = CLOSED_TITLE,
  className,
}: CustomerDealDialogProps) {
  const instructionsId = useId()
  const [selectedSuggestionIds, setSelectedSuggestionIds] = useState<string[]>([])
  const [specialInstructions, setSpecialInstructions] = useState("")

  const selectedSuggestions = useMemo(
    () => (deal?.frequentlyBoughtTogether ?? []).filter((suggestion) => selectedSuggestionIds.includes(suggestion.id)),
    [deal, selectedSuggestionIds],
  )

  if (!deal) return null

  const hasPhoto = typeof deal.imageUrl === "string" && deal.imageUrl.trim() !== ""
  const suggestions = deal.frequentlyBoughtTogether ?? []

  return (
    <Dialog onOpenChange={onOpenChange} open={open}>
      <DialogContent className={cn("gap-0 p-0", className)} showCloseButton={false} size="lg">
        <Button
          aria-label="Close deal details"
          className="absolute right-1 top-1 z-20"
          onClick={() => onOpenChange?.(false)}
          size="icon"
          type="button"
          variant="ghost"
        >
          <XIcon className="size-5" />
        </Button>

        <div className="min-h-0 flex-1 overflow-y-auto">
          {hasPhoto ? <DishImage alt={deal.title} className="h-40 w-full object-cover" src={deal.imageUrl} /> : null}

          <div className="border-b border-line px-4 py-4 pr-14 sm:px-6">
            {deal.badge ? <Badge className="mb-2" tone="accent">{deal.badge}</Badge> : null}
            <DialogTitle className="text-2xl font-bold leading-8 text-ink">{deal.title}</DialogTitle>
            <DialogDescription className="mt-1 text-base text-ink-muted">{deal.description}</DialogDescription>
            {typeof deal.price === "number" ? (
              <p className="mt-2 flex items-baseline gap-2 tabular-nums">
                <span className="text-xl font-bold text-ink">{formatMoney(deal.price, currencyLabel)}</span>
                {typeof deal.originalPrice === "number" ? (
                  <span className="text-sm text-ink-muted line-through">{formatMoney(deal.originalPrice, currencyLabel)}</span>
                ) : null}
              </p>
            ) : null}
          </div>

          <div className="space-y-6 px-4 py-5 sm:px-6">
            <section aria-labelledby={`${instructionsId}-included`}>
              <h3 className="mb-2 text-base font-semibold text-ink" id={`${instructionsId}-included`}>
                What is included
              </h3>
              <ul className="divide-y divide-line rounded-control border border-line">
                {(deal.products ?? []).map((product) => (
                  <li className="flex items-start gap-3 p-3" key={product.id}>
                    {typeof (product.imageUrl ?? deal.imageUrl) === "string" && (product.imageUrl ?? deal.imageUrl)?.trim() ? (
                      <DishImage alt={product.name} className="size-12 shrink-0 rounded-control object-cover" src={product.imageUrl ?? deal.imageUrl} />
                    ) : null}
                    <div className="min-w-0 flex-1">
                      <h4 className="text-base font-semibold text-ink">
                        {product.quantity ? `${product.quantity}x ` : ""}
                        {product.name}
                      </h4>
                      {product.description ? <p className="text-sm text-ink-muted">{product.description}</p> : null}
                    </div>
                  </li>
                ))}
              </ul>
            </section>

            {suggestions.length ? (
              <ChoiceGroup
                hint="Optional"
                legend="Frequently Bought Together"
                name={`${instructionsId}-together`}
                onChange={setSelectedSuggestionIds}
                options={suggestions.map((suggestion) => ({ value: suggestion.id, label: suggestion.name, price: `+ ${formatMoney(suggestion.price, currencyLabel)}` }))}
                type="checkbox"
                value={selectedSuggestionIds}
              />
            ) : null}

            <div>
              <label className="text-base font-semibold text-ink" htmlFor={instructionsId}>
                Special Instructions
              </label>
              <textarea
                className="mt-2 min-h-24 w-full resize-y rounded-control border border-line-strong bg-paper p-3.5 text-base text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-2 focus:outline-accent/30"
                id={instructionsId}
                maxLength={200}
                onChange={(event) => setSpecialInstructions(event.target.value)}
                placeholder="For example, less spicy, no onions, or pack sauces separately"
                value={specialInstructions}
              />
              <p className="mt-1 text-right text-sm tabular-nums text-ink-muted">{specialInstructions.length}/200</p>
            </div>
          </div>
        </div>

        <DialogFooter>
          <Button
            aria-disabled={orderingClosed || undefined}
            className="w-full text-base"
            disabled={orderingClosed}
            onClick={() =>
              onAddDealToCart?.({
                ...deal,
                terms: [
                  ...(deal.terms ?? []),
                  ...(selectedSuggestions.length ? [`FBT: ${selectedSuggestions.map((suggestion) => suggestion.name).join(", ")}`] : []),
                  ...(specialInstructions.trim() ? [`Instructions: ${specialInstructions.trim()}`] : []),
                ],
              })
            }
            title={orderingClosed ? closedTitle : undefined}
            type="button"
          >
            <ShoppingBasketIcon aria-hidden="true" className="size-5" />
            Add Deal to Cart
            {typeof deal.price === "number" ? <span className="font-bold tabular-nums">{formatMoney(deal.price, currencyLabel)}</span> : null}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export type { CustomerDealDialogProps, DealDetails, DealProduct, DealSuggestion }
