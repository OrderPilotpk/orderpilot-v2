import { useId, useMemo, useState } from "react"
import {
  ChevronDownIcon,
  ChevronUpIcon,
  MinusIcon,
  PlusIcon,
  ShoppingBasketIcon,
  XIcon,
} from "lucide-react"

import { Button } from "@/components/ui/button"
import { MAX_QUANTITY_PER_LINE } from "@/lib/storefrontLimits"
import { Checkbox } from "@/components/ui/checkbox"
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogTitle,
} from "@/components/ui/dialog"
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

function updateSelectedIds(
  currentIds: string[],
  id: string,
  selected: boolean,
) {
  if (selected) {
    return currentIds.includes(id) ? currentIds : [...currentIds, id]
  }

  return currentIds.filter((currentId) => currentId !== id)
}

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
  const radioGroupName = useId()
  const [selectedSizeId, setSelectedSizeId] = useState(initialSizeId ?? "")
  const [
    selectedFrequentlyBoughtTogetherIds,
    setSelectedFrequentlyBoughtTogetherIds,
  ] = useState(initialFrequentlyBoughtTogetherIds)
  const [selectedExtraIds, setSelectedExtraIds] = useState(initialExtraIds)
  const [specialInstructions, setSpecialInstructions] = useState(
    initialSpecialInstructions,
  )
  const [quantity, setQuantity] = useState(Math.max(1, initialQuantity))
  const [showAllSuggestions, setShowAllSuggestions] = useState(false)

  const selectedSize = sizeOptions.find(
    (option) => option.id === selectedSizeId,
  )
  const startingPrice = sizeOptions.length
    ? Math.min(...sizeOptions.map((option) => option.price))
    : basePrice

  const selectedSuggestionsTotal = useMemo(
    () =>
      frequentlyBoughtTogether
        .filter((option) =>
          selectedFrequentlyBoughtTogetherIds.includes(option.id),
        )
        .reduce((total, option) => total + option.price, 0),
    [frequentlyBoughtTogether, selectedFrequentlyBoughtTogetherIds],
  )

  const selectedExtrasTotal = useMemo(
    () =>
      extras
        .filter((option) => selectedExtraIds.includes(option.id))
        .reduce((total, option) => total + option.price, 0),
    [extras, selectedExtraIds],
  )

  const unitPrice =
    (selectedSize?.price ?? basePrice) + selectedSuggestionsTotal + selectedExtrasTotal
  const totalPrice = unitPrice * quantity
  const visibleSuggestions = showAllSuggestions
    ? frequentlyBoughtTogether
    : frequentlyBoughtTogether.slice(0, 3)
  const hiddenSuggestionCount = Math.max(
    frequentlyBoughtTogether.length - visibleSuggestions.length,
    0,
  )

  function toggleExtra(id: string, selected: boolean) {
    setSelectedExtraIds((currentIds) => {
      if (selected && currentIds.length >= maxExtras) return currentIds
      return updateSelectedIds(currentIds, id, selected)
    })
  }

  function handleAddToCart() {
    if (sizeOptions.length > 0 && !selectedSize) return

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

  return (
    <Dialog onOpenChange={onOpenChange} open={open}>
      <DialogContent
        className={cn(
          "flex max-h-[92svh] w-[calc(100%-1.5rem)] max-w-[620px] flex-col gap-0 overflow-hidden rounded-xl border-0 bg-white p-0 shadow-2xl sm:w-[calc(100%-2rem)]",
          className,
        )}
        showCloseButton={false}
      >
        <Button
          aria-label="Close product options"
          className="absolute right-4 top-4 z-20 size-10 bg-white/90 text-[#40493c] shadow-md backdrop-blur-md hover:bg-white hover:text-[#196E19]"
          onClick={() => onOpenChange?.(false)}
          size="icon"
          type="button"
          variant="ghost"
        >
          <XIcon className="size-5" />
        </Button>

        <div className="min-h-0 flex-1 overflow-y-auto [scrollbar-color:#bfcab8_transparent] [scrollbar-width:thin]">
          <div className="aspect-[1.79] w-full overflow-hidden bg-[#e5f1e5]">
            <DishImage
              alt={product.name}
              className="size-full object-cover"
              src={product.imageUrl}
            />
          </div>

          <div className="border-b border-[#bfcab8] px-4 py-5 sm:px-6">
            <DialogTitle className="text-2xl font-semibold leading-8 tracking-tight text-[#141e17] sm:text-[30px] sm:leading-[38px]">
              {product.name}
            </DialogTitle>
            <DialogDescription className="mt-1 text-base leading-6 text-[#40493c]">
              {product.description}
            </DialogDescription>
            <p className="mt-2 text-sm font-semibold text-[#196E19]">
              {sizeOptions.length
                ? `Starting from ${formatMoney(startingPrice, currencyLabel)}`
                : formatMoney(basePrice, currencyLabel)}
            </p>
          </div>

          {sizeOptions.length ? <fieldset className="border-b border-[#bfcab8] px-4 py-5 sm:px-6">
            <div className="mb-4 flex items-center justify-between gap-3">
              <legend className="text-sm font-semibold uppercase tracking-wider text-[#40493c]">
                Choose your size
              </legend>
              <span className="rounded-full bg-[#196E19]/10 px-2 py-0.5 text-xs font-medium text-[#196E19]">
                Required
              </span>
            </div>

            <div className="space-y-2">
              {sizeOptions.map((option) => {
                const selected = selectedSizeId === option.id

                return (
                  <label
                    className={cn(
                      "flex cursor-pointer items-center justify-between gap-4 rounded-lg border p-4 transition-all active:scale-[0.99]",
                      selected
                        ? "border-2 border-[#196E19] bg-[#196E19]/5"
                        : "border-[#bfcab8] hover:bg-[#ebf7eb]",
                    )}
                    key={option.id}
                  >
                    <span className="flex min-w-0 items-center gap-4">
                      <input
                        checked={selected}
                        className="size-5 shrink-0 accent-[#196E19]"
                        name={radioGroupName}
                        onChange={() => setSelectedSizeId(option.id)}
                        type="radio"
                        value={option.id}
                      />
                      <span
                        className={cn(
                          "text-base text-[#141e17]",
                          selected && "font-semibold",
                        )}
                      >
                        {option.name}
                      </span>
                    </span>
                    <span
                      className={cn(
                        "shrink-0 text-sm text-[#141e17]",
                        selected && "font-semibold",
                      )}
                    >
                      {formatMoney(option.price, currencyLabel)}
                    </span>
                  </label>
                )
              })}
            </div>
          </fieldset> : null}

          {frequentlyBoughtTogether.length ? (
            <section className="border-b border-[#bfcab8] px-4 py-5 sm:px-6">
              <div className="mb-4">
                <div className="flex flex-wrap items-center gap-2">
                  <h3 className="text-xl font-semibold text-[#141e17]">
                    Frequently bought together
                  </h3>
                  <span className="rounded bg-[#dae6da] px-2 py-0.5 text-xs font-medium text-[#40493c]">
                    Optional
                  </span>
                </div>
                <p className="mt-0.5 text-sm text-[#40493c]/70">
                  Others around you liked this
                </p>
              </div>

              <div className="space-y-2">
                {visibleSuggestions.map((option) => {
                  const selected = selectedFrequentlyBoughtTogetherIds.includes(
                    option.id,
                  )

                  return (
                    <label
                      className={cn(
                        "flex cursor-pointer items-center justify-between gap-3 rounded-lg border p-4 transition-colors",
                        selected
                          ? "border-[#196E19] bg-[#196E19]/5"
                          : "border-[#bfcab8] hover:bg-[#ebf7eb]",
                      )}
                      key={option.id}
                    >
                      <span className="flex min-w-0 items-center gap-4">
                        {option.imageUrl ? (
                          <DishImage
                            alt=""
                            className="size-12 shrink-0 rounded-md object-cover"
                            src={option.imageUrl}
                          />
                        ) : null}
                        <span className="text-base text-[#141e17]">
                          {option.name}
                        </span>
                      </span>
                      <span className="flex shrink-0 items-center gap-4">
                        <span className="text-sm font-medium text-[#40493c]">
                          + {formatMoney(option.price, currencyLabel)}
                        </span>
                        <Checkbox
                          checked={selected}
                          onCheckedChange={(checked) =>
                            setSelectedFrequentlyBoughtTogetherIds(
                              (currentIds) =>
                                updateSelectedIds(
                                  currentIds,
                                  option.id,
                                  checked === true,
                                ),
                            )
                          }
                        />
                      </span>
                    </label>
                  )
                })}
              </div>

              {frequentlyBoughtTogether.length > 3 ? (
                <Button
                  className="mt-3 h-8 px-0"
                  onClick={() => setShowAllSuggestions((current) => !current)}
                  type="button"
                  variant="link"
                >
                  {showAllSuggestions ? (
                    <ChevronUpIcon className="size-4" />
                  ) : (
                    <ChevronDownIcon className="size-4" />
                  )}
                  {showAllSuggestions
                    ? "Show less"
                    : `View ${hiddenSuggestionCount} more`}
                </Button>
              ) : null}
            </section>
          ) : null}

          {extras.length ? (
            <section className="border-b border-[#bfcab8] px-4 py-5 sm:px-6">
              <div className="mb-4 flex items-start justify-between gap-3">
                <div>
                  <h3 className="text-sm font-semibold uppercase tracking-wider text-[#40493c]">
                    Add extras
                  </h3>
                  <p className="mt-0.5 text-xs font-medium text-[#3d6748]">
                    Optional - Select up to {maxExtras}
                  </p>
                </div>
                <span className="shrink-0 rounded-full bg-[#196E19] px-3 py-1 text-xs font-semibold text-[#a0f791]">
                  {selectedExtraIds.length} of {maxExtras} selected
                </span>
              </div>

              <div className="space-y-2">
                {extras.map((option) => {
                  const selected = selectedExtraIds.includes(option.id)
                  const disabled =
                    !selected && selectedExtraIds.length >= maxExtras

                  return (
                    <label
                      className={cn(
                        "flex items-center justify-between gap-4 rounded-lg border p-4 transition-colors",
                        selected
                          ? "cursor-pointer border-[#196E19] bg-[#196E19]/5"
                          : "border-[#bfcab8] hover:bg-[#ebf7eb]",
                        disabled &&
                          "cursor-not-allowed bg-slate-50 opacity-55 hover:bg-slate-50",
                      )}
                      key={option.id}
                    >
                      <span className="flex items-center gap-4">
                        <Checkbox
                          checked={selected}
                          disabled={disabled}
                          onCheckedChange={(checked) =>
                            toggleExtra(option.id, checked === true)
                          }
                        />
                        <span className="text-base text-[#141e17]">
                          {option.name}
                        </span>
                      </span>
                      <span
                        className={cn(
                          "shrink-0 text-sm font-medium",
                          selected ? "text-[#196E19]" : "text-[#141e17]",
                        )}
                      >
                        +{formatMoney(option.price, currencyLabel)}
                      </span>
                    </label>
                  )
                })}
              </div>
            </section>
          ) : null}

          <section className="px-4 py-5 sm:px-6">
            <label
              className="text-sm font-semibold uppercase tracking-wider text-[#40493c]"
              htmlFor={`${radioGroupName}-instructions`}
            >
              Special instructions
            </label>
            <textarea
              className="mt-4 min-h-24 w-full resize-y rounded-lg border border-[#bfcab8] bg-[#f1fcf1] p-4 text-base text-[#141e17] outline-none transition placeholder:text-[#40493c]/45 focus:border-[#196E19] focus:ring-[3px] focus:ring-[#196E19]/20"
              id={`${radioGroupName}-instructions`}
              maxLength={200}
              onChange={(event) => setSpecialInstructions(event.target.value)}
              placeholder="For example, make it less spicy or do not add onions"
              value={specialInstructions}
            />
            <div className="mt-1 flex items-start justify-between gap-4 px-1 text-xs text-[#40493c]/70">
              <p>The restaurant may not be able to fulfil every request.</p>
              <span
                className={cn(
                  "shrink-0",
                  specialInstructions.length >= 200 &&
                    "font-semibold text-red-600",
                )}
              >
                {specialInstructions.length}/200
              </span>
            </div>
          </section>
        </div>

        <footer className="flex flex-col gap-3 border-t border-[#bfcab8] bg-white px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
          <div className="flex items-center justify-between gap-4 sm:justify-start">
            <div className="flex items-center rounded-full border border-[#bfcab8] bg-[#e5f1e5] p-1">
              <Button
                aria-label="Decrease quantity"
                className="size-10 bg-transparent text-[#141e17] shadow-none hover:bg-white"
                disabled={quantity <= 1 || isAdding}
                onClick={() =>
                  setQuantity((current) => Math.max(1, current - 1))
                }
                size="icon"
                type="button"
                variant="ghost"
              >
                <MinusIcon className="size-4" />
              </Button>
              <span
                aria-live="polite"
                className="w-10 text-center text-sm font-semibold text-[#141e17]"
              >
                {quantity}
              </span>
              <Button
                aria-label="Increase quantity"
                className="size-10 bg-transparent text-[#141e17] shadow-none hover:bg-white"
                disabled={quantity >= MAX_QUANTITY_PER_LINE || isAdding}
                onClick={() =>
                    setQuantity((current) => Math.min(MAX_QUANTITY_PER_LINE, current + 1))
                }
                size="icon"
                type="button"
                variant="ghost"
              >
                <PlusIcon className="size-4" />
              </Button>
            </div>

            <div className="text-right sm:hidden">
              <span className="block text-xs text-[#40493c]">Total Price</span>
              <span className="block text-lg font-bold text-[#196E19]">
                {formatMoney(totalPrice, currencyLabel)}
              </span>
            </div>
          </div>

          <div className="flex min-w-0 flex-1 items-center justify-end gap-4">
            <div className="hidden text-right sm:block">
              <span className="block text-xs text-[#40493c]">Total Price</span>
              <span className="block text-xl font-bold text-[#196E19]">
                {formatMoney(totalPrice, currencyLabel)}
              </span>
            </div>
            <Button
              aria-disabled={orderingClosed || undefined}
              className="h-12 flex-1 rounded-full text-sm font-semibold sm:max-w-[220px]"
              disabled={(sizeOptions.length > 0 && !selectedSize) || isAdding || orderingClosed}
              title={orderingClosed ? closedTitle : undefined}
              onClick={handleAddToCart}
              type="button"
            >
              <ShoppingBasketIcon className="size-5" />
              {isAdding ? "Adding..." : "Add to Cart"}
            </Button>
          </div>
        </footer>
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
