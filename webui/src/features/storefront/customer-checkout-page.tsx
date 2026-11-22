import { useId, useEffect, useMemo, useRef, useState, type DragEvent, type FormEvent, type ReactNode } from "react"
import { ArrowLeftIcon, CheckIcon, CopyIcon, LoaderCircleIcon, LocateFixedIcon, ReceiptTextIcon, UploadCloudIcon, XIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import { ChoiceGroup } from "@/components/ui/choice-group"
import { Field, Input } from "@/components/ui/input"
import { Notice } from "@/components/ui/notice"
import { cn } from "@/lib/utils"

type CheckoutPaymentMethod = "cash_on_delivery" | "bank_transfer"
type CheckoutMobileTab = "menu" | "deals" | "cart"

type CheckoutCustomerDetails = {
  fullName: string
  phone: string
  deliveryAddress: string
}

type CheckoutOrderItem = {
  id: string
  name: string
  details?: string
  imageUrl?: string | null
  quantity: number
  unitPrice: number
}

type CheckoutBankDetails = {
  bankName: string
  accountTitle: string
  accountNumber: string
  iban: string
}

type PlaceCustomerOrderPayload = {
  customer: CheckoutCustomerDetails
  paymentMethod: CheckoutPaymentMethod
  paymentReceipt: File | null
  /** Optional note for the whole order (empty string when not given). */
  notes: string
  items: CheckoutOrderItem[]
  subtotal: number
  deliveryFee: number
  tax: number
  total: number
}

type CustomerCheckoutPageProps = {
  initialCustomerDetails?: Partial<CheckoutCustomerDetails>
  items?: CheckoutOrderItem[]
  bankDetails?: CheckoutBankDetails | null
  deliveryFee?: number
  onDeliveryQuote?: (address: string) => Promise<{ fee: number; minimumOrder?: number | null }>
  tax?: number
  currencyLabel?: string
  initialPaymentMethod?: CheckoutPaymentMethod
  isLocating?: boolean
  isSubmitting?: boolean
  isWebOrderingDisabled?: boolean
  isRestaurantClosed?: boolean
  /** Phase 8: the server paused new orders of this channel; its customer-safe message, or null. Applies to dine-in too. */
  orderingPausedMessage?: string | null
  isDineIn?: boolean
  fulfillmentMode?: "delivery" | "pickup" | "dine_in"
  isSupplementalOrder?: boolean
  tableNumber?: string
  termsOfServiceHref?: string
  privacyPolicyHref?: string
  activeMobileTab?: CheckoutMobileTab
  onLocateMe?: () => string | void | Promise<string | void>
  onPlaceOrder?: (payload: PlaceCustomerOrderPayload) => void
  onMobileTabChange?: (tab: CheckoutMobileTab) => void
  className?: string
}

type CheckoutErrors = Partial<Record<keyof CheckoutCustomerDetails | "paymentReceipt", string>>

const DEFAULT_ITEMS: CheckoutOrderItem[] = []
const MAX_ORDER_NOTE_LENGTH = 500

const ACCEPTED_RECEIPT_TYPES = ["image/jpeg", "image/png", "image/webp", "application/pdf"]
const MAX_RECEIPT_SIZE_BYTES = 5 * 1024 * 1024

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

/** A numbered-free section: a heading, an optional plain sentence, and its fields. Sections are separated by a rule, not boxed. */
function Section({ title, children, intro }: { title: string; intro?: string; children: ReactNode }) {
  return (
    <section className="border-t border-line pt-5 first:border-t-0 first:pt-0">
      <h2 className="text-lg font-semibold text-ink">{title}</h2>
      {intro ? <p className="mt-0.5 text-sm text-ink-muted">{intro}</p> : null}
      <div className="mt-3 space-y-4">{children}</div>
    </section>
  )
}

export function CustomerCheckoutPage({
  initialCustomerDetails,
  items = DEFAULT_ITEMS,
  bankDetails,
  tax = 0,
  currencyLabel = "Rs.",
  initialPaymentMethod = "cash_on_delivery",
  isLocating = false,
  isSubmitting = false,
  isWebOrderingDisabled = false,
  isRestaurantClosed = false,
  orderingPausedMessage = null,
  isDineIn = false,
  fulfillmentMode = "delivery",
  isSupplementalOrder = false,
  tableNumber,
  termsOfServiceHref = "https://www.orderpilot.pk/terms",
  privacyPolicyHref = "https://www.orderpilot.pk/privacy",
  onLocateMe,
  onDeliveryQuote,
  onPlaceOrder,
  onMobileTabChange,
  className,
}: CustomerCheckoutPageProps) {
  const formId = useId()
  const formRef = useRef<HTMLFormElement>(null)
  const receiptInputRef = useRef<HTMLInputElement>(null)
  const [customer, setCustomer] = useState<CheckoutCustomerDetails>({
    fullName: initialCustomerDetails?.fullName ?? "",
    phone: initialCustomerDetails?.phone ?? "",
    deliveryAddress: isDineIn ? `Table ${tableNumber || ""}` : (initialCustomerDetails?.deliveryAddress ?? ""),
  })
  const [paymentMethod, setPaymentMethod] = useState<CheckoutPaymentMethod>(initialPaymentMethod)
  const [receipt, setReceipt] = useState<File | null>(null)
  const [orderNote, setOrderNote] = useState("")
  const [errors, setErrors] = useState<CheckoutErrors>({})
  const [submitAttempt, setSubmitAttempt] = useState(0)
  const [copiedField, setCopiedField] = useState<"accountNumber" | "iban" | null>(null)
  const [isDraggingReceipt, setIsDraggingReceipt] = useState(false)
  const [quote, setQuote] = useState<{ address: string; fee: number; minimumOrder?: number | null } | null>(null)
  const [quoteState, setQuoteState] = useState<"idle" | "loading" | "valid" | "error">("idle")

  const subtotal = useMemo(() => items.reduce((total, item) => total + item.unitPrice * item.quantity, 0), [items])
  const isPickup = fulfillmentMode === "pickup"
  const quotedFee = quoteState === "valid" && quote?.address === customer.deliveryAddress.trim() ? quote.fee : 0
  const total = subtotal + (isPickup ? 0 : isDineIn ? 0 : quotedFee) + tax
  const grandTotal = isDineIn ? subtotal + tax : total
  const belowMinimum = quote?.minimumOrder !== null && quote?.minimumOrder !== undefined && subtotal < quote.minimumOrder

  useEffect(() => {
    const address = customer.deliveryAddress.trim()
    if (isDineIn || isPickup || !address || !onDeliveryQuote) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setQuote(null)
      setQuoteState("idle")
      return
    }
    setQuote(null)
    setQuoteState("loading")
    let active = true
    const timer = window.setTimeout(() => {
      onDeliveryQuote(address)
        .then((next) => {
          if (!active) return
          setQuote({ address, fee: next.fee, minimumOrder: next.minimumOrder })
          setQuoteState("valid")
        })
        .catch(() => {
          if (active) setQuoteState("error")
        })
    }, 350)
    return () => {
      active = false
      window.clearTimeout(timer)
    }
  }, [customer.deliveryAddress, isDineIn, isPickup, onDeliveryQuote])

  // After a failed submit, take the person to the first field that needs attention.
  useEffect(() => {
    if (submitAttempt === 0) return
    formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }, [submitAttempt])

  function updateCustomerField(field: keyof CheckoutCustomerDetails, value: string) {
    setCustomer((current) => ({ ...current, [field]: value }))
    setErrors((current) => ({ ...current, [field]: undefined }))
  }

  function validateReceiptFile(file: File) {
    if (!ACCEPTED_RECEIPT_TYPES.includes(file.type)) {
      setErrors((current) => ({ ...current, paymentReceipt: "Upload a JPG, PNG, WebP, or PDF receipt." }))
      return false
    }

    if (file.size > MAX_RECEIPT_SIZE_BYTES) {
      setErrors((current) => ({ ...current, paymentReceipt: "Receipt must be 5 MB or smaller." }))
      return false
    }

    setErrors((current) => ({ ...current, paymentReceipt: undefined }))
    return true
  }

  function selectReceipt(file?: File) {
    if (!file || !validateReceiptFile(file)) return
    setReceipt(file)
  }

  function handleReceiptDrop(event: DragEvent<HTMLDivElement>) {
    event.preventDefault()
    setIsDraggingReceipt(false)
    selectReceipt(event.dataTransfer.files[0])
  }

  async function copyBankValue(field: "accountNumber" | "iban", value: string) {
    try {
      await navigator.clipboard.writeText(value)
      setCopiedField(field)
      window.setTimeout(() => setCopiedField(null), 1600)
    } catch {
      setCopiedField(null)
    }
  }

  async function handleLocateMe() {
    const locatedAddress = await onLocateMe?.()
    if (typeof locatedAddress === "string" && locatedAddress.trim()) {
      updateCustomerField("deliveryAddress", locatedAddress)
    }
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()

    const nextErrors: CheckoutErrors = {}
    if (!isSupplementalOrder && !customer.fullName.trim()) nextErrors.fullName = isDineIn ? "Enter your name." : "Add your full name."
    if (!isSupplementalOrder && !customer.phone.trim()) nextErrors.phone = isDineIn ? "Enter a valid WhatsApp number." : "Add your phone number."
    if (!isDineIn && !isPickup) {
      if (!customer.deliveryAddress.trim()) {
        nextErrors.deliveryAddress = "Add your delivery address."
      } else if (quoteState !== "valid" || quote?.address !== customer.deliveryAddress.trim()) {
        nextErrors.deliveryAddress = quoteState === "error" ? "Delivery is unavailable for this address." : "Waiting for delivery quote."
      } else if (belowMinimum && quote?.minimumOrder != null) {
        nextErrors.deliveryAddress = `Minimum order is ${currencyLabel} ${Math.round(quote.minimumOrder).toLocaleString("en-PK")}.`
      }
      if (paymentMethod === "bank_transfer" && !receipt) {
        nextErrors.paymentReceipt = "Upload your transfer receipt."
      }
    }

    setErrors(nextErrors)
    setSubmitAttempt((current) => current + 1)
    if (Object.keys(nextErrors).length) return

    onPlaceOrder?.({
      customer: {
        fullName: customer.fullName.trim(),
        phone: customer.phone.trim(),
        deliveryAddress: isDineIn ? `Table ${tableNumber || ""}` : isPickup ? "" : customer.deliveryAddress.trim(),
      },
      paymentMethod: isDineIn ? "cash_on_delivery" : paymentMethod,
      paymentReceipt: !isDineIn && paymentMethod === "bank_transfer" ? receipt : null,
      notes: orderNote.trim(),
      items,
      subtotal,
      deliveryFee: isDineIn || isPickup ? 0 : quotedFee,
      tax,
      total: isDineIn ? subtotal : total,
    })
  }

  const ordersBlocked = Boolean(orderingPausedMessage) || (isRestaurantClosed && !isDineIn) || (isWebOrderingDisabled && !isDineIn)
  const deliveryBlocked = !isDineIn && !isPickup && (quoteState === "loading" || quoteState === "error" || (quoteState === "valid" && belowMinimum))
  const buttonDisabled = !items.length || isSubmitting || ordersBlocked || deliveryBlocked

  // The button is never disabled without saying why, right next to it.
  let blockReason: string | null = null
  if (!items.length) blockReason = "Your cart is empty. Add a dish from the menu to place an order."
  else if (ordersBlocked) blockReason = orderingPausedMessage || "We are not taking online orders right now."
  else if (quoteState === "loading" && !isDineIn && !isPickup) blockReason = "Working out the delivery fee for this address…"
  else if (quoteState === "error" && !isDineIn && !isPickup) blockReason = "We cannot deliver to this address. Change the address to continue."
  else if (deliveryBlocked && belowMinimum && quote?.minimumOrder != null) blockReason = `The minimum order for this address is ${formatMoney(quote.minimumOrder, currencyLabel)}. Add ${formatMoney(quote.minimumOrder - subtotal, currencyLabel)} more.`

  const fieldNames: Record<keyof CheckoutErrors, string> = {
    fullName: isDineIn ? "Name" : "Full name",
    phone: isDineIn ? "WhatsApp number" : "Phone number",
    deliveryAddress: "Delivery address",
    paymentReceipt: "Transfer receipt",
  }
  const problemFields = (Object.keys(errors) as Array<keyof CheckoutErrors>).filter((key) => Boolean(errors[key])).map((key) => fieldNames[key])
  const showProblemSummary = submitAttempt > 0 && problemFields.length > 0
  const fulfilmentWord = isPickup ? "Pick-up" : "Delivery"

  return (
    <div className={cn("min-h-svh bg-counter pb-6 text-ink", className)}>
      <main className="mx-auto w-full max-w-5xl px-4 py-5 lg:py-8">
        {onMobileTabChange ? (
          <Button className="-ml-4 mb-2" onClick={() => onMobileTabChange("menu")} type="button" variant="link">
            <ArrowLeftIcon aria-hidden="true" className="size-4" />
            Back to menu
          </Button>
        ) : null}

        {isDineIn ? (
          <div className="mb-5">
            <h1 className="text-2xl font-bold tracking-tight">{isSupplementalOrder ? `Add to Table ${tableNumber || ""}` : "Dine-In Order"}</h1>
            <p className="mt-0.5 text-base font-semibold text-accent">Table {tableNumber || ""}</p>
          </div>
        ) : (
          <h1 className="mb-5 text-2xl font-bold tracking-tight">Checkout</h1>
        )}

        <div className="mb-5 space-y-3 empty:hidden">
          {orderingPausedMessage ? (
            <div data-testid="online-ordering-paused">
              <Notice tone="warning">{orderingPausedMessage}</Notice>
            </div>
          ) : null}

          {isRestaurantClosed && !isDineIn && !orderingPausedMessage ? (
            <Notice tone="warning">We are closed right now. You can look at the menu, but online orders are paused until we open.</Notice>
          ) : null}

          {isWebOrderingDisabled && !isDineIn ? (
            <Notice title="Web Delivery & Pickup Unavailable" tone="warning">
              Online delivery and pickup ordering is currently disabled for this restaurant. Please place your order via WhatsApp or scan the table QR code for dine-in service.
            </Notice>
          ) : null}
        </div>

        <form className="grid grid-cols-1 items-start gap-6 lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-8" noValidate onSubmit={handleSubmit} ref={formRef}>
          <div className="min-w-0 space-y-5 rounded-surface border border-line bg-paper p-4 sm:p-5">
            {!isSupplementalOrder ? (
              <>
                {isDineIn ? (
                  <Section title={`Table ${tableNumber || ""} Details`}>
                    <Notice tone="info">
                      Dine-In service for <strong>Table {tableNumber || ""}</strong>. Your food will be served directly to your table.
                    </Notice>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                      <Field error={errors.fullName} label="Name" required>
                        {(control) => (
                          <Input {...control} autoComplete="name" onChange={(event) => updateCustomerField("fullName", event.target.value)} placeholder="Enter your name" value={customer.fullName} />
                        )}
                      </Field>
                      <Field error={errors.phone} help="Used for your order updates and customer record." label="WhatsApp Number" required>
                        {(control) => (
                          <Input {...control} autoComplete="tel" inputMode="tel" onChange={(event) => updateCustomerField("phone", event.target.value)} placeholder="+92 300 1234567" type="tel" value={customer.phone} />
                        )}
                      </Field>
                    </div>
                  </Section>
                ) : (
                  <>
                    <Section title={fulfilmentWord}>
                      {isPickup ? (
                        <Notice tone="info">Pickup at the restaurant counter. No delivery fee applies.</Notice>
                      ) : (
                        <Field error={errors.deliveryAddress} label="Delivery Address">
                          {(control) => (
                            <>
                              <textarea
                                {...control}
                                autoComplete="street-address"
                                className="min-h-24 w-full resize-y rounded-control border border-line-strong bg-paper px-3.5 py-2.5 text-base text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-2 focus:outline-accent/30 aria-invalid:border-danger"
                                onChange={(event) => updateCustomerField("deliveryAddress", event.target.value)}
                                placeholder="Street, Sector, Apartment/House No."
                                rows={3}
                                value={customer.deliveryAddress}
                              />
                              {onLocateMe ? (
                                <Button className="mt-1 -ml-4 self-start" disabled={isLocating} onClick={() => void handleLocateMe()} type="button" variant="link">
                                  {isLocating ? <LoaderCircleIcon aria-hidden="true" className="size-4 animate-spin" /> : <LocateFixedIcon aria-hidden="true" className="size-4" />}
                                  {isLocating ? "Locating..." : "Locate me"}
                                </Button>
                              ) : null}
                            </>
                          )}
                        </Field>
                      )}
                      {quoteState === "error" && !errors.deliveryAddress && !isPickup ? (
                        <p className="text-sm font-medium text-danger" role="alert">
                          Unable to get a delivery quote. Check the address and try again.
                        </p>
                      ) : null}
                    </Section>

                    <Section title="Your details">
                      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Field error={errors.fullName} label="Full Name">
                          {(control) => (
                            <Input {...control} autoComplete="name" onChange={(event) => updateCustomerField("fullName", event.target.value)} placeholder="John Doe" value={customer.fullName} />
                          )}
                        </Field>
                        <Field error={errors.phone} help="We only call if there is a problem with your order." label="Phone Number">
                          {(control) => (
                            <Input {...control} autoComplete="tel" inputMode="tel" onChange={(event) => updateCustomerField("phone", event.target.value)} placeholder="+92 300 1234567" type="tel" value={customer.phone} />
                          )}
                        </Field>
                      </div>
                    </Section>
                  </>
                )}
              </>
            ) : null}

            <Section title="Payment">
              {isSupplementalOrder ? (
                <Notice tone="info" title="Pay at Table">
                  Payment stays with your active table visit.
                </Notice>
              ) : (
                <ChoiceGroup
                  legend="How will you pay?"
                  name={`${formId}-payment`}
                  onChange={(next) => {
                    setPaymentMethod((next[0] as CheckoutPaymentMethod) ?? "cash_on_delivery")
                    setErrors((current) => ({ ...current, paymentReceipt: undefined }))
                  }}
                  options={[
                    isDineIn
                      ? { value: "cash_on_delivery", label: "Pay at Table", description: "Pay the restaurant at your table or counter." }
                      : {
                          value: "cash_on_delivery",
                          label: isPickup ? "Pay at Pickup" : "Cash on Delivery",
                          description: isPickup ? "Pay at the restaurant counter." : "Pay when your order arrives.",
                        },
                  ]}
                  type="radio"
                  value={[paymentMethod]}
                />
              )}

              {paymentMethod === "bank_transfer" ? (
                <div className="space-y-4 rounded-control border border-line bg-counter p-4">
                  {bankDetails ? (
                    <div className="space-y-2">
                      <h3 className="text-base font-semibold">Bank Details</h3>
                      <dl className="space-y-2 text-sm">
                        {bankDetails.bankName ? (
                          <div className="flex justify-between gap-4">
                            <dt className="text-ink-muted">Bank Name:</dt>
                            <dd className="text-right font-semibold">{bankDetails.bankName}</dd>
                          </div>
                        ) : null}
                        {bankDetails.accountTitle ? (
                          <div className="flex justify-between gap-4">
                            <dt className="text-ink-muted">Account Title:</dt>
                            <dd className="text-right font-semibold">{bankDetails.accountTitle}</dd>
                          </div>
                        ) : null}
                        {bankDetails.accountNumber ? (
                          <div className="flex items-center justify-between gap-3">
                            <dt className="text-ink-muted">Account Number:</dt>
                            <dd className="flex min-w-0 items-center gap-1 font-semibold">
                              <span className="break-all text-right">{bankDetails.accountNumber}</span>
                              <Button aria-label="Copy account number" onClick={() => copyBankValue("accountNumber", bankDetails.accountNumber)} size="icon" type="button" variant="ghost">
                                {copiedField === "accountNumber" ? <CheckIcon className="size-4" /> : <CopyIcon className="size-4" />}
                              </Button>
                            </dd>
                          </div>
                        ) : null}
                        {bankDetails.iban ? (
                          <div className="flex items-center justify-between gap-3">
                            <dt className="text-ink-muted">IBAN:</dt>
                            <dd className="flex min-w-0 items-center gap-1 font-semibold">
                              <span className="break-all text-right">{bankDetails.iban}</span>
                              <Button aria-label="Copy IBAN" onClick={() => copyBankValue("iban", bankDetails.iban)} size="icon" type="button" variant="ghost">
                                {copiedField === "iban" ? <CheckIcon className="size-4" /> : <CopyIcon className="size-4" />}
                              </Button>
                            </dd>
                          </div>
                        ) : null}
                      </dl>
                    </div>
                  ) : (
                    <p className="text-sm text-warning">Bank transfer details are not configured for this restaurant.</p>
                  )}

                  <div className="border-t border-line pt-4">
                    <h3 className="mb-2 text-base font-semibold">Upload Receipt</h3>
                    <div
                      className={cn(
                        "flex min-h-32 flex-col items-center justify-center gap-2 rounded-control border-2 border-dashed bg-paper p-4 text-center transition-colors",
                        isDraggingReceipt ? "border-accent bg-accent-soft" : "border-line-strong",
                        errors.paymentReceipt && "border-danger",
                      )}
                      onDragEnter={(event) => {
                        event.preventDefault()
                        setIsDraggingReceipt(true)
                      }}
                      onDragLeave={() => setIsDraggingReceipt(false)}
                      onDragOver={(event) => event.preventDefault()}
                      onDrop={handleReceiptDrop}
                    >
                      {receipt ? (
                        <>
                          <ReceiptTextIcon aria-hidden="true" className="size-8 text-accent" />
                          <p className="max-w-full truncate text-sm font-semibold">{receipt.name}</p>
                          <p className="text-sm text-ink-muted tabular-nums">{(receipt.size / 1024 / 1024).toFixed(2)} MB</p>
                          <Button onClick={() => setReceipt(null)} type="button" variant="destructive">
                            <XIcon aria-hidden="true" className="size-4" />
                            Remove
                          </Button>
                        </>
                      ) : (
                        <>
                          <UploadCloudIcon aria-hidden="true" className="size-8 text-accent" />
                          <p className="text-sm text-ink-muted">Drag and drop or click to upload transfer receipt</p>
                          <p className="text-sm text-ink-muted">JPG, PNG, WebP, or PDF up to 5 MB</p>
                          <Button onClick={() => receiptInputRef.current?.click()} type="button" variant="secondary">
                            Browse Files
                          </Button>
                        </>
                      )}
                      <input
                        accept="image/jpeg,image/png,image/webp,application/pdf"
                        aria-label="Transfer receipt file"
                        className="sr-only"
                        onChange={(event) => {
                          selectReceipt(event.target.files?.[0])
                          event.target.value = ""
                        }}
                        ref={receiptInputRef}
                        tabIndex={-1}
                        type="file"
                      />
                    </div>
                    {errors.paymentReceipt ? (
                      <p className="mt-2 text-sm font-medium text-danger" id={`${formId}-payment-receipt-error`} role="alert">
                        {errors.paymentReceipt}
                      </p>
                    ) : null}
                  </div>
                </div>
              ) : null}
            </Section>

            <Section title="Order note">
              <div>
                <label className="text-sm font-semibold text-ink" htmlFor={`${formId}-order-note`}>
                  Note for the restaurant (optional)
                </label>
                <textarea
                  className="mt-1.5 min-h-20 w-full resize-y rounded-control border border-line-strong bg-paper px-3.5 py-2.5 text-base text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-2 focus:outline-accent/30"
                  id={`${formId}-order-note`}
                  maxLength={MAX_ORDER_NOTE_LENGTH}
                  onChange={(event) => setOrderNote(event.target.value)}
                  placeholder="e.g. no onions, ring the bell"
                  rows={2}
                  value={orderNote}
                />
                <p className="mt-1 text-right text-sm tabular-nums text-ink-muted">
                  {orderNote.length}/{MAX_ORDER_NOTE_LENGTH}
                </p>
              </div>
            </Section>
          </div>

          <aside className="min-w-0 lg:sticky lg:top-6">
            <section aria-label="Order summary" className="rounded-surface border border-line bg-paper">
              <h2 className="border-b border-line px-4 py-3 text-lg font-semibold">Order Summary</h2>
              <ul className="divide-y divide-line px-4">
                {items.map((item) => (
                  <li className="flex items-start justify-between gap-3 py-3" key={item.id}>
                    <div className="min-w-0">
                      <p className="text-base font-semibold">
                        <span className="tabular-nums">{item.quantity}</span>
                        <span aria-hidden="true"> × </span>
                        <span>{item.name}</span>
                      </p>
                      {item.details ? <p className="line-clamp-2 text-sm text-ink-muted">{item.details}</p> : null}
                    </div>
                    <span className="shrink-0 text-base font-semibold tabular-nums">{formatMoney(item.unitPrice * item.quantity, currencyLabel)}</span>
                  </li>
                ))}
              </ul>

              <dl className="space-y-2 border-t border-line px-4 py-3 text-base">
                <div className="flex justify-between gap-4">
                  <dt className="text-ink-muted">Subtotal</dt>
                  <dd className="tabular-nums">{formatMoney(subtotal, currencyLabel)}</dd>
                </div>
                {isDineIn ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Dine-In</dt>
                    <dd className="font-medium text-success">Included</dd>
                  </div>
                ) : isPickup ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Pickup</dt>
                    <dd className="font-medium text-success">Included</dd>
                  </div>
                ) : (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Delivery Fee</dt>
                    <dd className="text-right tabular-nums">
                      {quoteState === "valid" && quote?.address === customer.deliveryAddress.trim()
                        ? formatMoney(quotedFee, currencyLabel)
                        : quoteState === "loading"
                          ? "Calculating…"
                          : "Enter delivery address"}
                    </dd>
                  </div>
                )}
                {tax > 0 ? (
                  <div className="flex justify-between gap-4">
                    <dt className="text-ink-muted">Tax</dt>
                    <dd className="tabular-nums">{formatMoney(tax, currencyLabel)}</dd>
                  </div>
                ) : null}
                <div className="flex items-baseline justify-between gap-4 border-t border-line pt-3 text-xl font-bold">
                  <dt>Total</dt>
                  <dd className="tabular-nums">{formatMoney(grandTotal, currencyLabel)}</dd>
                </div>
              </dl>

              <div className="space-y-3 border-t border-line bg-paper p-4 max-lg:sticky max-lg:bottom-0 max-lg:rounded-b-surface">
                {showProblemSummary ? (
                  <Notice tone="danger" title="Fix these to place your order">
                    Check: {problemFields.join(", ")}. Each one is marked above.
                  </Notice>
                ) : null}
                {blockReason ? (
                  <p className="text-sm font-medium text-warning" data-testid="place-order-reason" role="status">
                    {blockReason}
                  </p>
                ) : null}
                <Button className="w-full text-lg" disabled={buttonDisabled} type="submit">
                  {isSubmitting ? <LoaderCircleIcon aria-hidden="true" className="size-5 animate-spin" /> : null}
                  {isSubmitting
                    ? "Placing Order..."
                    : orderingPausedMessage || ((isWebOrderingDisabled || isRestaurantClosed) && !isDineIn)
                      ? "Ordering Unavailable"
                      : `${isSupplementalOrder ? "Place Additional Order" : "Place Order"} • ${formatMoney(grandTotal, currencyLabel)}`}
                </Button>
                <p className="text-center text-sm text-ink-muted">
                  By placing this order, you agree to our{" "}
                  <a className="font-semibold text-accent underline underline-offset-2" href={termsOfServiceHref} rel="noopener noreferrer" target="_blank">
                    Terms of Service
                  </a>{" "}
                  and{" "}
                  <a className="font-semibold text-accent underline underline-offset-2" href={privacyPolicyHref} rel="noopener noreferrer" target="_blank">
                    Privacy Policy
                  </a>
                  .
                </p>
              </div>
            </section>
          </aside>
        </form>
      </main>
    </div>
  )
}

export type {
  CheckoutBankDetails,
  CheckoutCustomerDetails,
  CheckoutMobileTab,
  CheckoutOrderItem,
  CheckoutPaymentMethod,
  CustomerCheckoutPageProps,
  PlaceCustomerOrderPayload,
}
