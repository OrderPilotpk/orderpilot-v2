import { useId, useMemo, useState } from "react"

import { Button } from "@/components/ui/button"
import { ChoiceGroup } from "@/components/ui/choice-group"
import { DialogDescription, DialogTitle } from "@/components/ui/dialog"
import { DishImage } from "@/components/dish-image"
import { CHOICE_CARD_CLASSES, ItemDialogFrame, NOTE_BOX_CLASSES, PINNED_BUTTON_CLASSES } from "@/features/storefront/item-dialog-frame"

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

  const suggestions = deal.frequentlyBoughtTogether ?? []
  const addLabel = typeof deal.price === "number" ? "Add deal to order" : "Add deal"

  return (
    <ItemDialogFrame
      className={className}
      closeLabel="Close deal details"
      footer={
        <>
          <Button
            aria-disabled={orderingClosed || undefined}
            className={PINNED_BUTTON_CLASSES}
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
            <span className="truncate text-lg">{addLabel}</span>
            {typeof deal.price === "number" ? (
              <>
                <span aria-hidden="true">&bull;</span>
                <span className="shrink-0 text-lg tabular-nums">{formatMoney(deal.price, currencyLabel)}</span>
              </>
            ) : null}
          </Button>
          {orderingClosed ? <p className="text-center text-sm text-ink-muted">{closedTitle}</p> : null}
        </>
      }
      onOpenChange={onOpenChange}
      open={open}
      photoAlt={deal.title}
      photoUrl={deal.imageUrl}
    >
      {deal.badge ? <p className="mb-2 text-sm font-semibold text-accent">{deal.badge}</p> : null}
      <DialogTitle className="text-3xl font-bold leading-tight text-ink sm:text-4xl">{deal.title}</DialogTitle>
      {typeof deal.price === "number" ? (
        <p className="mt-1 flex items-baseline gap-2 tabular-nums">
          <span className="text-xl font-semibold text-ink-muted">{formatMoney(deal.price, currencyLabel)}</span>
          {typeof deal.originalPrice === "number" ? (
            <span className="text-sm text-ink-subtle line-through">{formatMoney(deal.originalPrice, currencyLabel)}</span>
          ) : null}
        </p>
      ) : null}
      <DialogDescription className="mt-3 text-base leading-relaxed text-ink">{deal.description}</DialogDescription>

      <div className="mt-8 flex flex-col gap-8">
        <section aria-labelledby={`${instructionsId}-included`}>
          <h3 className="mb-3 text-xl font-bold text-ink" id={`${instructionsId}-included`}>
            What is included
          </h3>
          <ul className="divide-y divide-line rounded-surface bg-counter">
            {(deal.products ?? []).map((product) => (
              <li className="flex items-start gap-3 p-4" key={product.id}>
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
            optionClassName={CHOICE_CARD_CLASSES}
            options={suggestions.map((suggestion) => ({ value: suggestion.id, label: suggestion.name, price: `+ ${formatMoney(suggestion.price, currencyLabel)}` }))}
            type="checkbox"
            value={selectedSuggestionIds}
          />
        ) : null}

        <div>
          <label className="text-xl font-bold text-ink" htmlFor={instructionsId}>
            Special Instructions
          </label>
          <textarea
            className={NOTE_BOX_CLASSES}
            id={instructionsId}
            maxLength={200}
            onChange={(event) => setSpecialInstructions(event.target.value)}
            placeholder="Add a note"
            value={specialInstructions}
          />
          <p className="mt-2 text-right text-sm tabular-nums text-ink-muted">{specialInstructions.length}/200</p>
        </div>
      </div>
    </ItemDialogFrame>
  )
}

export type { CustomerDealDialogProps, DealDetails, DealProduct, DealSuggestion }
