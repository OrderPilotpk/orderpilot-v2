import { useId, useMemo, useState } from "react"
import { ShoppingBasketIcon, TagIcon, XIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import { Card, CardContent } from "@/components/ui/card"
import { Checkbox } from "@/components/ui/checkbox"
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog"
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
    () =>
      (deal?.frequentlyBoughtTogether ?? []).filter((suggestion) =>
        selectedSuggestionIds.includes(suggestion.id),
      ),
    [deal, selectedSuggestionIds],
  )

  if (!deal) return null

  function toggleSuggestion(id: string, checked: boolean) {
    setSelectedSuggestionIds((current) =>
      checked ? (current.includes(id) ? current : [...current, id]) : current.filter((item) => item !== id),
    )
  }

  return (
    <Dialog onOpenChange={onOpenChange} open={open}>
      <DialogContent
        className={cn(
          "flex max-h-[92svh] !w-[min(calc(100%-1rem),960px)] !max-w-[960px] flex-col gap-0 overflow-hidden rounded-2xl border-0 bg-white p-0 shadow-2xl",
          className,
        )}
        showCloseButton={false}
      >
        <Button
          aria-label="Close deal details"
          className="absolute right-4 top-4 z-20 size-10 bg-white/90 text-[#40493c] shadow-md backdrop-blur-md hover:bg-white hover:text-[#196E19]"
          onClick={() => onOpenChange?.(false)}
          size="icon"
          type="button"
          variant="ghost"
        >
          <XIcon className="size-5" />
        </Button>

        <div className="min-h-0 flex-1 overflow-y-auto [scrollbar-color:#bfcab8_transparent] [scrollbar-width:thin]">
          <div className="relative aspect-[1.8] w-full overflow-hidden bg-[#e5f1e5]">
            <DishImage alt={deal.title} className="size-full object-cover" src={deal.imageUrl} />
            <div className="absolute inset-0 bg-gradient-to-t from-black/45 via-black/10 to-transparent" />
            <div className="absolute bottom-5 left-5 right-5">
              {deal.badge ? (
                <span className="mb-3 inline-flex rounded-full bg-white/90 px-3 py-1 text-xs font-semibold text-[#196E19]">
                  {deal.badge}
                </span>
              ) : null}
              <DialogTitle className="text-3xl font-semibold tracking-tight text-white sm:text-[34px]">
                {deal.title}
              </DialogTitle>
              <DialogDescription className="mt-2 max-w-2xl text-sm leading-6 text-white/90 sm:text-base">
                {deal.description}
              </DialogDescription>
            </div>
          </div>

          <div className="border-b border-[#d9e4d6] bg-[#f7fbf7] px-5 py-4 sm:px-6">
            <div className="flex flex-wrap items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <div className="flex size-11 items-center justify-center rounded-full bg-[#196E19]/10 text-[#196E19]">
                  <TagIcon className="size-5" />
                </div>
                <div>
                  <p className="text-xs font-semibold uppercase tracking-[0.16em] text-[#59635a]">
                    Deal Price
                  </p>
                  <div className="flex items-center gap-2">
                    {typeof deal.price === "number" ? (
                      <span className="text-2xl font-bold text-[#196E19]">
                        {formatMoney(deal.price, currencyLabel)}
                      </span>
                    ) : null}
                    {typeof deal.originalPrice === "number" ? (
                      <span className="text-sm text-[#7a8678] line-through">
                        {formatMoney(deal.originalPrice, currencyLabel)}
                      </span>
                    ) : null}
                  </div>
                </div>
              </div>
              <Button
                aria-disabled={orderingClosed || undefined}
                className="h-11 rounded-full px-6 text-sm font-semibold"
                disabled={orderingClosed}
                title={orderingClosed ? closedTitle : undefined}
                onClick={() =>
                  onAddDealToCart?.({
                    ...deal,
                    terms: [
                      ...(deal.terms ?? []),
                      ...(selectedSuggestions.length
                        ? [
                          `FBT: ${selectedSuggestions
                            .map((suggestion) => suggestion.name)
                            .join(", ")}`,
                        ]
                        : []),
                      ...(specialInstructions.trim()
                        ? [`Instructions: ${specialInstructions.trim()}`]
                        : []),
                    ],
                  })
                }
                type="button"
              >
                <ShoppingBasketIcon className="size-4" />
                Add Deal to Cart
              </Button>
            </div>
          </div>

          <div className="grid gap-6 px-5 py-6 sm:px-6 lg:grid-cols-[1.3fr_0.9fr]">
            <section>
              <h3 className="text-lg font-semibold text-[#141e17]">Included Items</h3>
              <div className="mt-4 space-y-3">
                {(deal.products ?? []).map((product) => (
                  <Card
                    className="rounded-xl border border-[#d9e4d6] bg-white py-0 shadow-none"
                    key={product.id}
                  >
                    <CardContent className="flex items-start justify-between gap-4 p-4">
                      <div className="flex min-w-0 items-start gap-4">
                        <DishImage
                          alt={product.name}
                          className="size-16 shrink-0 rounded-lg object-cover"
                          src={product.imageUrl ?? deal.imageUrl}
                        />
                        <div className="min-w-0">
                          <h4 className="text-base font-semibold text-[#141e17]">
                            {product.quantity ? `${product.quantity}x ` : ""}
                            {product.name}
                          </h4>
                          {product.description ? (
                            <p className="mt-1 text-sm leading-5 text-[#59635a]">
                              {product.description}
                            </p>
                          ) : null}
                        </div>
                      </div>
                      <span className="rounded-full bg-[#ebf7eb] px-2.5 py-1 text-xs font-medium text-[#196E19]">
                        Included
                      </span>
                    </CardContent>
                  </Card>
                ))}
              </div>
            </section>

            <section>


              {(deal.frequentlyBoughtTogether ?? []).length ? (
                <div className="mt-6">
                  <h3 className="text-lg font-semibold text-[#141e17]">
                    Frequently Bought Together
                  </h3>
                  <div className="mt-4 space-y-3">
                    {(deal.frequentlyBoughtTogether ?? []).map((suggestion) => {
                      const checked = selectedSuggestionIds.includes(suggestion.id)

                      return (
                        <label
                          className={cn(
                            "flex cursor-pointer items-center justify-between gap-3 rounded-xl border border-[#d9e4d6] bg-white p-3 transition-colors",
                            checked && "border-[#196E19] bg-[#f4fbf4]",
                          )}
                          key={suggestion.id}
                        >
                          <span className="flex min-w-0 items-center gap-3">
                            <DishImage
                              alt={suggestion.name}
                              className="size-12 shrink-0 rounded-md object-cover"
                              src={suggestion.imageUrl ?? deal.imageUrl}
                            />
                            <span className="min-w-0">
                              <span className="block truncate text-sm font-semibold text-[#141e17]">
                                {suggestion.name}
                              </span>
                              <span className="block text-xs text-[#59635a]">
                                + {formatMoney(suggestion.price, currencyLabel)}
                              </span>
                            </span>
                          </span>
                          <Checkbox
                            checked={checked}
                            onCheckedChange={(value) =>
                              toggleSuggestion(suggestion.id, value === true)
                            }
                          />
                        </label>
                      )
                    })}
                  </div>
                </div>
              ) : null}

              <div className="mt-6">
                <label
                  className="text-lg font-semibold text-[#141e17]"
                  htmlFor={instructionsId}
                >
                  Special Instructions
                </label>
                <textarea
                  className="mt-4 min-h-28 w-full resize-y rounded-xl border border-[#d9e4d6] bg-white p-4 text-sm text-[#141e17] outline-none transition placeholder:text-[#59635a]/70 focus:border-[#196E19] focus:ring-[3px] focus:ring-[#196E19]/15"
                  id={instructionsId}
                  maxLength={200}
                  onChange={(event) => setSpecialInstructions(event.target.value)}
                  placeholder="For example, less spicy, no onions, or pack sauces separately"
                  value={specialInstructions}
                />
                <div className="mt-2 text-right text-xs text-[#59635a]">
                  {specialInstructions.length}/200
                </div>
              </div>
            </section>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  )
}

export type { CustomerDealDialogProps, DealDetails, DealProduct, DealSuggestion }
