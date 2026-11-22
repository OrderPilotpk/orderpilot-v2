import { useId, useMemo, useRef, useState } from "react"
import { ShoppingBasketIcon, XIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import { MAX_QUANTITY_PER_LINE } from "@/lib/storefrontLimits"
import { ChoiceGroup } from "@/components/ui/choice-group"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from "@/components/ui/dialog"
import { Stepper } from "@/components/ui/stepper"
import { DishImage } from "@/components/dish-image"
import { cn } from "@/lib/utils"

type CustomizableProduct = {
  id: string
  name: string
  description: string
  imageUrl?: string | null
}

type ProductPriceOption = {
  id: string
  name: string
  price: number
}

type ProductAddOnOption = {
  id: string
  name: string
  price: number
  imageUrl?: string | null
}

type AddConfiguredProductPayload = {
  productId: string
  sizeId: string
  frequentlyBoughtTogetherIds: string[]
  extraIds: string[]
  specialInstructions: string
  quantity: number
  unitPrice: number
  totalPrice: number
}

type CustomerProductCustomizationDialogProps = {
  open?: boolean
  product?: CustomizableProduct
  basePrice?: number
  sizeOptions?: ProductPriceOption[]
  frequentlyBoughtTogether?: ProductAddOnOption[]
  extras?: ProductAddOnOption[]
  maxExtras?: number
  currencyLabel?: string
  initialSizeId?: string
  initialFrequentlyBoughtTogetherIds?: string[]
  initialExtraIds?: string[]
  initialSpecialInstructions?: string
  initialQuantity?: number
  isAdding?: boolean
  /** True when the restaurant is closed for online orders: browsing stays, adding is disabled. */
  orderingClosed?: boolean
  /** Why ordering is blocked (closed hours by default, or the server's pause message). */
  closedTitle?: string
  onOpenChange?: (open: boolean) => void
  onAddToCart?: (payload: AddConfiguredProductPayload) => void
  className?: string
}

const EMPTY_PRODUCT: CustomizableProduct = {
  id: "",
  name: "",
  description: "",
  imageUrl: "",
}

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

/**
 * The options of one dish, as a bottom sheet on phones. The options scroll; the quantity, the live total and the Add button are
 * pinned at the bottom, so the person never has to hunt for them, and when a required choice is missing the sheet says which.
 */
export function CustomerProductCustomizationDialog({
  open = true,
  product = EMPTY_PRODUCT,
  basePrice = 0,
  sizeOptions = [],
  frequentlyBoughtTogether = [],
  extras = [],
  maxExtras = 3,
  currencyLabel = "Rs.",
  initialSizeId,
  initialFrequentlyBoughtTogetherIds = [],
  initialExtraIds = [],
  initialSpecialInstructions = "",
  initialQuantity = 1,
  isAdding = false,
  orderingClosed = false,
  closedTitle = "We are closed right now. Online orders are paused until we open.",
  onOpenChange,
  onAddToCart,
  className,
}: CustomerProductCustomizationDialogProps) {
  const id = useId()
  const sizeRef = useRef<HTMLDivElement>(null)
  const [selectedSizeId, setSelectedSizeId] = useState(initialSizeId ?? "")
  const [selectedFrequentlyBoughtTogetherIds, setSelectedFrequentlyBoughtTogetherIds] = useState(initialFrequentlyBoughtTogetherIds)
  const [selectedExtraIds, setSelectedExtraIds] = useState(initialExtraIds)
  const [specialInstructions, setSpecialInstructions] = useState(initialSpecialInstructions)
  const [quantity, setQuantity] = useState(Math.max(1, initialQuantity))
  const [showAllSuggestions, setShowAllSuggestions] = useState(false)
  const [triedToAdd, setTriedToAdd] = useState(false)

  const selectedSize = sizeOptions.find((option) => option.id === selectedSizeId)
  const startingPrice = sizeOptions.length ? Math.min(...sizeOptions.map((option) => option.price)) : basePrice
  const sizeMissing = sizeOptions.length > 0 && !selectedSize

  const selectedSuggestionsTotal = useMemo(
    () =>
      frequentlyBoughtTogether
        .filter((option) => selectedFrequentlyBoughtTogetherIds.includes(option.id))
        .reduce((total, option) => total + option.price, 0),
    [frequentlyBoughtTogether, selectedFrequentlyBoughtTogetherIds],
  )

  const selectedExtrasTotal = useMemo(
    () => extras.filter((option) => selectedExtraIds.includes(option.id)).reduce((total, option) => total + option.price, 0),
    [extras, selectedExtraIds],
  )

  const unitPrice = (selectedSize?.price ?? basePrice) + selectedSuggestionsTotal + selectedExtrasTotal
  const totalPrice = unitPrice * quantity
  const visibleSuggestions = showAllSuggestions
    ? frequentlyBoughtTogether
    : frequentlyBoughtTogether.filter((option, index) => index < 3 || selectedFrequentlyBoughtTogetherIds.includes(option.id))
  const hiddenSuggestionCount = Math.max(frequentlyBoughtTogether.length - visibleSuggestions.length, 0)

  function handleAddToCart() {
    if (sizeMissing) {
      setTriedToAdd(true)
      sizeRef.current?.scrollIntoView?.({ behavior: "smooth", block: "center" })
      return
    }

    onAddToCart?.({
      productId: product.id,
      sizeId: selectedSize?.id ?? "",
      frequentlyBoughtTogetherIds: selectedFrequentlyBoughtTogetherIds,
      extraIds: selectedExtraIds,
      specialInstructions: specialInstructions.trim(),
      quantity,
      unitPrice,
      totalPrice,
    })
  }

  const hasPhoto = typeof product.imageUrl === "string" && product.imageUrl.trim() !== ""

  return (
    <Dialog onOpenChange={onOpenChange} open={open}>
      <DialogContent className={cn("gap-0 p-0", className)} showCloseButton={false} size="lg">
        <Button
          aria-label="Close product options"
          className="absolute right-1 top-1 z-20"
          onClick={() => onOpenChange?.(false)}
          size="icon"
          type="button"
          variant="ghost"
        >
          <XIcon className="size-5" />
        </Button>

        <div className="min-h-0 flex-1 overflow-y-auto">
          {hasPhoto ? (
            <DishImage alt={product.name} className="h-40 w-full object-cover" src={product.imageUrl} />
          ) : null}

          <div className="border-b border-line px-4 py-4 pr-14 sm:px-6">
            <DialogTitle className="text-2xl font-bold leading-8 text-ink">{product.name}</DialogTitle>
            {product.description ? (
              <DialogDescription className="mt-1 text-base text-ink-muted">{product.description}</DialogDescription>
            ) : (
              <DialogDescription className="sr-only">Choose the options for {product.name}.</DialogDescription>
            )}
            <p className="mt-2 text-base font-bold tabular-nums text-ink">
              {sizeOptions.length ? `From ${formatMoney(startingPrice, currencyLabel)}` : formatMoney(basePrice, currencyLabel)}
            </p>
          </div>

          <div className="space-y-6 px-4 py-5 sm:px-6">
            {sizeOptions.length ? (
              <div ref={sizeRef}>
                <ChoiceGroup
                  error={triedToAdd && sizeMissing ? "Choose a size to add this to your cart." : null}
                  hint="Pick one"
                  legend="Choose your size"
                  name={`${id}-size`}
                  onChange={(next) => setSelectedSizeId(next[0] ?? "")}
                  options={sizeOptions.map((option) => ({ value: option.id, label: option.name, price: formatMoney(option.price, currencyLabel) }))}
                  required
                  type="radio"
                  value={selectedSizeId ? [selectedSizeId] : []}
                />
              </div>
            ) : null}

            {frequentlyBoughtTogether.length ? (
              <div>
                <ChoiceGroup
                  hint="Optional"
                  legend="Frequently bought together"
                  name={`${id}-together`}
                  onChange={setSelectedFrequentlyBoughtTogetherIds}
                  options={visibleSuggestions.map((option) => ({ value: option.id, label: option.name, price: `+ ${formatMoney(option.price, currencyLabel)}` }))}
                  type="checkbox"
                  value={selectedFrequentlyBoughtTogetherIds}
                />
                {frequentlyBoughtTogether.length > 3 ? (
                  <Button className="mt-1 -ml-4" onClick={() => setShowAllSuggestions((current) => !current)} type="button" variant="link">
                    {showAllSuggestions ? "Show fewer" : `Show ${hiddenSuggestionCount} more`}
                  </Button>
                ) : null}
              </div>
            ) : null}

            {extras.length ? (
              <ChoiceGroup
                hint={`Optional. Pick up to ${maxExtras} (${selectedExtraIds.length} chosen)`}
                legend="Add extras"
                maxSelected={maxExtras}
                name={`${id}-extras`}
                onChange={setSelectedExtraIds}
                options={extras.map((option) => ({ value: option.id, label: option.name, price: `+ ${formatMoney(option.price, currencyLabel)}` }))}
                type="checkbox"
                value={selectedExtraIds}
              />
            ) : null}

            <div>
              <label className="text-base font-semibold text-ink" htmlFor={`${id}-instructions`}>
                Special instructions
              </label>
              <textarea
                aria-describedby={`${id}-instructions-help`}
                className="mt-2 min-h-24 w-full resize-y rounded-control border border-line-strong bg-paper p-3.5 text-base text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-2 focus:outline-accent/30"
                id={`${id}-instructions`}
                maxLength={200}
                onChange={(event) => setSpecialInstructions(event.target.value)}
                placeholder="For example, make it less spicy or no onions"
                value={specialInstructions}
              />
              <div className="mt-1 flex items-start justify-between gap-4 text-sm text-ink-muted" id={`${id}-instructions-help`}>
                <p>The restaurant may not be able to fulfil every request.</p>
                <span className={cn("shrink-0 tabular-nums", specialInstructions.length >= 200 && "font-semibold text-danger")}>
                  {specialInstructions.length}/200
                </span>
              </div>
            </div>
          </div>
        </div>

        <DialogFooter className="flex-col items-stretch gap-2">
          {sizeMissing && !triedToAdd ? (
            <p className="text-sm font-medium text-warning" role="status">
              Choose a size to add this to your cart.
            </p>
          ) : null}
          <div className="flex items-center gap-3">
            <Stepper label={product.name || "item"} max={isAdding ? quantity : MAX_QUANTITY_PER_LINE} min={isAdding ? quantity : 1} onChange={setQuantity} value={quantity} />
            <Button
              aria-disabled={orderingClosed || undefined}
              className="min-w-0 flex-1 text-base"
              disabled={isAdding || orderingClosed}
              onClick={handleAddToCart}
              title={orderingClosed ? closedTitle : undefined}
              type="button"
            >
              <ShoppingBasketIcon aria-hidden="true" className="size-5 shrink-0" />
              <span className="truncate">{isAdding ? "Adding..." : "Add to Cart"}</span>
              <span className="shrink-0 font-bold tabular-nums">{formatMoney(totalPrice, currencyLabel)}</span>
            </Button>
          </div>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export type {
  AddConfiguredProductPayload,
  CustomizableProduct,
  CustomerProductCustomizationDialogProps,
  ProductAddOnOption,
  ProductPriceOption,
}
