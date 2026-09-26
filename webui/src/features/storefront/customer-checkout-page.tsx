import {
  useId,
  useMemo,
  useRef,
  useState,
  type DragEvent,
  type FormEvent,
} from "react"
import {
  BanknoteIcon,
  CheckCircle2Icon,
  CheckIcon,
  CircleUserRoundIcon,
  CopyIcon,
  LoaderCircleIcon,
  LocateFixedIcon,
  MenuIcon,
  PackageCheckIcon,
  ReceiptTextIcon,
  ShoppingBasketIcon,
  ShoppingCartIcon,
  TagIcon,
  TruckIcon,
  UploadCloudIcon,
  XIcon,
} from "lucide-react"

import { Button } from "@/components/ui/button"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { Input } from "@/components/ui/input"
import { cn } from "@/lib/utils"

type CheckoutPaymentMethod = "cash_on_delivery" | "bank_transfer"
type CheckoutMobileTab = "menu" | "deals" | "cart" | "account"

type CheckoutCustomerDetails = {
  fullName: string
  phone: string
  deliveryAddress: string
}

type CheckoutOrderItem = {
  id: string
  name: string
  details?: string
  imageUrl: string
  quantity: number
  unitPrice: number
}

type CheckoutCoupon = {
  code: string
  description: string
  discountAmount: number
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
  couponCode: string | null
  items: CheckoutOrderItem[]
  subtotal: number
  discountAmount: number
  deliveryFee: number
  tax: number
  total: number
}

type CustomerCheckoutPageProps = {
  initialCustomerDetails?: Partial<CheckoutCustomerDetails>
  items?: CheckoutOrderItem[]
  coupon?: CheckoutCoupon | null
  bankDetails?: CheckoutBankDetails | null
  deliveryFee?: number
  tax?: number
  currencyLabel?: string
  initialPaymentMethod?: CheckoutPaymentMethod
  isLocating?: boolean
  isApplyingCoupon?: boolean
  isSubmitting?: boolean
  isWebOrderingDisabled?: boolean
  isDineIn?: boolean
  tableNumber?: string
  termsOfServiceHref?: string
  activeMobileTab?: CheckoutMobileTab
  onLocateMe?: () => string | void | Promise<string | void>
  onApplyCoupon?: (couponCode: string) => void
  onPlaceOrder?: (payload: PlaceCustomerOrderPayload) => void
  onMobileTabChange?: (tab: CheckoutMobileTab) => void
  className?: string
}

type CheckoutErrors = Partial<
  Record<
    keyof CheckoutCustomerDetails | "paymentReceipt" | "couponCode",
    string
  >
>

const DEFAULT_ITEMS: CheckoutOrderItem[] = []

const DEFAULT_COUPON: CheckoutCoupon | null = null

const ACCEPTED_RECEIPT_TYPES = [
  "image/jpeg",
  "image/png",
  "image/webp",
  "application/pdf",
]
const MAX_RECEIPT_SIZE_BYTES = 5 * 1024 * 1024

function formatMoney(amount: number, currencyLabel: string) {
  return `${currencyLabel} ${Math.round(amount).toLocaleString("en-PK")}`
}

function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null

  return (
    <p className="text-xs font-medium text-red-600" id={id} role="alert">
      {message}
    </p>
  )
}

export function CustomerCheckoutPage({
  initialCustomerDetails,
  items = DEFAULT_ITEMS,
  coupon = DEFAULT_COUPON,
  bankDetails,
  deliveryFee = 150,
  tax = 0,
  currencyLabel = "Rs.",
  initialPaymentMethod = "cash_on_delivery",
  isLocating = false,
  isApplyingCoupon = false,
  isSubmitting = false,
  isWebOrderingDisabled = false,
  isDineIn = false,
  tableNumber,
  termsOfServiceHref = "/terms-of-service",
  activeMobileTab = "cart",
  onLocateMe,
  onApplyCoupon,
  onPlaceOrder,
  onMobileTabChange,
  className,
}: CustomerCheckoutPageProps) {
  const formId = useId()
  const receiptInputRef = useRef<HTMLInputElement>(null)
  const [customer, setCustomer] = useState<CheckoutCustomerDetails>({
    fullName: initialCustomerDetails?.fullName ?? "",
    phone: initialCustomerDetails?.phone ?? "",
    deliveryAddress: isDineIn ? `Table ${tableNumber || ''}` : (initialCustomerDetails?.deliveryAddress ?? ""),
  })
  const [paymentMethod, setPaymentMethod] =
    useState<CheckoutPaymentMethod>(initialPaymentMethod)
  const [receipt, setReceipt] = useState<File | null>(null)
  const [couponCode, setCouponCode] = useState(coupon?.code ?? "")
  const [errors, setErrors] = useState<CheckoutErrors>({})
  const [copiedField, setCopiedField] = useState<
    "accountNumber" | "iban" | null
  >(null)
  const [isDraggingReceipt, setIsDraggingReceipt] = useState(false)

  const subtotal = useMemo(
    () =>
      items.reduce((total, item) => total + item.unitPrice * item.quantity, 0),
    [items],
  )
  const discountAmount = Math.min(coupon?.discountAmount ?? 0, subtotal)
  const total = Math.max(subtotal - discountAmount + deliveryFee + tax, 0)

  function updateCustomerField(
    field: keyof CheckoutCustomerDetails,
    value: string,
  ) {
    setCustomer((current) => ({ ...current, [field]: value }))
    setErrors((current) => ({ ...current, [field]: undefined }))
  }

  function validateReceiptFile(file: File) {
    if (!ACCEPTED_RECEIPT_TYPES.includes(file.type)) {
      setErrors((current) => ({
        ...current,
        paymentReceipt: "Upload a JPG, PNG, WebP, or PDF receipt.",
      }))
      return false
    }

    if (file.size > MAX_RECEIPT_SIZE_BYTES) {
      setErrors((current) => ({
        ...current,
        paymentReceipt: "Receipt must be 5 MB or smaller.",
      }))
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

  function handleApplyCoupon() {
    const normalizedCode = couponCode.trim().toUpperCase()
    if (!normalizedCode) {
      setErrors((current) => ({
        ...current,
        couponCode: "Enter a promo code first.",
      }))
      return
    }

    setCouponCode(normalizedCode)
    setErrors((current) => ({ ...current, couponCode: undefined }))
    onApplyCoupon?.(normalizedCode)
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
    if (!isDineIn) {
      if (!customer.fullName.trim())
        nextErrors.fullName = "Full name is required."
      if (!customer.phone.trim()) nextErrors.phone = "Phone number is required."
      if (!customer.deliveryAddress.trim()) {
        nextErrors.deliveryAddress = "Delivery address is required."
      }
      if (paymentMethod === "bank_transfer" && !receipt) {
        nextErrors.paymentReceipt = "Upload your transfer receipt."
      }
    }

    setErrors(nextErrors)
    if (Object.keys(nextErrors).length) return

    onPlaceOrder?.({
      customer: {
        fullName: customer.fullName.trim(),
        phone: customer.phone.trim(),
        deliveryAddress: isDineIn ? `Table ${tableNumber || ''}` : customer.deliveryAddress.trim(),
      },
      paymentMethod: isDineIn ? "cash_on_delivery" : paymentMethod,
      paymentReceipt: (!isDineIn && paymentMethod === "bank_transfer") ? receipt : null,
      couponCode: coupon?.code ?? null,
      items,
      subtotal,
      discountAmount,
      deliveryFee: isDineIn ? 0 : deliveryFee,
      tax,
      total: isDineIn ? subtotal : total,
    })
  }

  return (
    <div
      className={cn(
        "min-h-svh bg-[#f1fcf1] pb-20 font-sans text-[#141e17] md:pb-0",
        className,
      )}
    >
      <main className="mx-auto w-full max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
        <h1 className="mb-8 text-2xl font-semibold tracking-tight sm:text-[30px] sm:leading-[38px]">
          {isDineIn ? `Dine-In Checkout — Table ${tableNumber || ''}` : "Checkout"}
        </h1>

        {isWebOrderingDisabled && !isDineIn && (
          <div className="mb-8 rounded-xl border border-amber-300 bg-amber-50 p-5 text-amber-900 shadow-sm">
            <h2 className="text-base font-bold mb-1">Web Delivery & Pickup Unavailable</h2>
            <p className="text-sm">
              Online delivery and pickup ordering is currently disabled for this restaurant. Please place your order via WhatsApp or scan the table QR code for dine-in service.
            </p>
          </div>
        )}

        <form
          className="grid grid-cols-1 items-start gap-8 lg:grid-cols-12"
          noValidate
          onSubmit={handleSubmit}
        >
          <div className="space-y-6 lg:col-span-7">
            <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-white py-0 shadow-none">
              <CardHeader className="flex flex-row items-center gap-2 px-5 py-5 sm:px-6">
                <TruckIcon className="size-5 text-[#196E19]" />
                <CardTitle className="text-xl font-semibold">
                  {isDineIn ? `Table ${tableNumber || ''} Details` : "Delivery Details"}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4 px-5 pb-6 sm:px-6">
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                  <div className="space-y-1.5">
                    <label
                      className="text-sm font-semibold text-[#40493c]"
                      htmlFor={`${formId}-full-name`}
                    >
                      {isDineIn ? "Your Name (Optional)" : "Full Name"}
                    </label>
                    <Input
                      aria-describedby={
                        errors.fullName
                          ? `${formId}-full-name-error`
                          : undefined
                      }
                      aria-invalid={Boolean(errors.fullName)}
                      autoComplete="name"
                      id={`${formId}-full-name`}
                      onChange={(event) =>
                        updateCustomerField("fullName", event.target.value)
                      }
                      placeholder={isDineIn ? "Guest" : "John Doe"}
                      value={customer.fullName}
                    />
                    <FieldError
                      id={`${formId}-full-name-error`}
                      message={errors.fullName}
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label
                      className="text-sm font-semibold text-[#40493c]"
                      htmlFor={`${formId}-phone`}
                    >
                      {isDineIn ? "Phone Number (Optional)" : "Phone Number"}
                    </label>
                    <Input
                      aria-describedby={
                        errors.phone ? `${formId}-phone-error` : undefined
                      }
                      aria-invalid={Boolean(errors.phone)}
                      autoComplete="tel"
                      id={`${formId}-phone`}
                      inputMode="tel"
                      onChange={(event) =>
                        updateCustomerField("phone", event.target.value)
                      }
                      placeholder="+92 300 1234567"
                      type="tel"
                      value={customer.phone}
                    />
                    <FieldError
                      id={`${formId}-phone-error`}
                      message={errors.phone}
                    />
                  </div>
                </div>

                {!isDineIn ? (
                  <div className="space-y-1.5">
                    <div className="flex items-center justify-between gap-3">
                      <label
                        className="text-sm font-semibold text-[#40493c]"
                        htmlFor={`${formId}-delivery-address`}
                      >
                        Delivery Address
                      </label>
                      {onLocateMe ? (
                        <Button
                          className="h-8 px-1"
                          disabled={isLocating}
                          onClick={() => void handleLocateMe()}
                          type="button"
                          variant="link"
                        >
                          {isLocating ? (
                            <LoaderCircleIcon className="size-4 animate-spin" />
                          ) : (
                            <LocateFixedIcon className="size-4" />
                          )}
                          {isLocating ? "Locating..." : "Locate me"}
                        </Button>
                      ) : null}
                    </div>
                    <textarea
                      aria-describedby={
                        errors.deliveryAddress
                          ? `${formId}-delivery-address-error`
                          : undefined
                      }
                      aria-invalid={Boolean(errors.deliveryAddress)}
                      autoComplete="street-address"
                      className="min-h-24 w-full resize-y rounded-[10px] border border-[#cbd8c7] bg-white px-4 py-3 text-base text-slate-950 outline-none transition placeholder:text-slate-500 focus:border-[#196E19] focus:ring-[3px] focus:ring-[#196E19]/20 aria-invalid:border-red-500 aria-invalid:ring-[3px] aria-invalid:ring-red-500/15 md:text-sm"
                      id={`${formId}-delivery-address`}
                      onChange={(event) =>
                        updateCustomerField("deliveryAddress", event.target.value)
                      }
                      placeholder="Street, Sector, Apartment/House No."
                      rows={3}
                      value={customer.deliveryAddress}
                    />
                    <FieldError
                      id={`${formId}-delivery-address-error`}
                      message={errors.deliveryAddress}
                    />
                  </div>
                ) : (
                  <div className="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200/80 text-xs text-emerald-900 flex items-center gap-2">
                    <CheckCircle2Icon className="size-4 text-[#16A34A] shrink-0" />
                    <span>Dine-In service for <strong>Table {tableNumber || ''}</strong>. Your food will be served directly to your table.</span>
                  </div>
                )}
              </CardContent>
            </Card>

            <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-white py-0 shadow-none">
              <CardHeader className="flex flex-row items-center gap-2 px-5 py-5 sm:px-6">
                <BanknoteIcon className="size-5 text-[#196E19]" />
                <CardTitle className="text-xl font-semibold">
                  Payment Method
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-3 px-5 pb-6 sm:px-6">
                {(
                  isDineIn
                    ? [
                        {
                          id: "cash_on_delivery",
                          title: "Cash / Pay at Table",
                          description: "Pay with cash at your table or counter when your food arrives.",
                        },
                      ] as const
                    : [
                        {
                          id: "cash_on_delivery",
                          title: "Cash on Delivery",
                          description: "Pay when your order arrives.",
                        },
                        {
                          id: "bank_transfer",
                          title: "Manual Bank Transfer",
                          description:
                            "Transfer to our account and upload the receipt.",
                        },
                      ] as const
                ).map((method) => {
                  const selected = paymentMethod === method.id

                  return (
                    <label
                      className={cn(
                        "flex cursor-pointer items-center gap-4 rounded-xl border p-4 transition-colors",
                        selected
                          ? "border-2 border-[#196E19] bg-[#196E19]/5"
                          : "border-[#bfcab8] hover:bg-[#ebf7eb]",
                      )}
                      key={method.id}
                    >
                      <input
                        checked={selected}
                        className="size-5 shrink-0 accent-[#196E19]"
                        name="payment-method"
                        onChange={() => {
                          setPaymentMethod(method.id)
                          setErrors((current) => ({
                            ...current,
                            paymentReceipt: undefined,
                          }))
                        }}
                        type="radio"
                        value={method.id}
                      />
                      <span>
                        <span className="block text-base font-semibold">
                          {method.title}
                        </span>
                        <span className="block text-sm text-[#40493c]">
                          {method.description}
                        </span>
                      </span>
                    </label>
                  )
                })}

                {paymentMethod === "bank_transfer" ? (
                  <div className="ml-0 space-y-5 rounded-xl border border-[#bfcab8] bg-[#ebf7eb] p-4 sm:ml-8 sm:p-5">
                    {bankDetails ? (
                      <div className="space-y-2">
                        <h3 className="text-sm font-semibold">Bank Details</h3>
                        <dl className="space-y-2 text-sm">
                          {bankDetails.bankName && (
                            <div className="flex justify-between gap-4">
                              <dt className="text-[#40493c]">Bank Name:</dt>
                              <dd className="text-right font-semibold">
                                {bankDetails.bankName}
                              </dd>
                            </div>
                          )}
                          {bankDetails.accountTitle && (
                            <div className="flex justify-between gap-4">
                              <dt className="text-[#40493c]">Account Title:</dt>
                              <dd className="text-right font-semibold">
                                {bankDetails.accountTitle}
                              </dd>
                            </div>
                          )}
                          {bankDetails.accountNumber && (
                            <div className="flex items-center justify-between gap-3">
                              <dt className="text-[#40493c]">Account Number:</dt>
                              <dd className="flex min-w-0 items-center gap-1 font-semibold">
                                <span className="break-all text-right">
                                  {bankDetails.accountNumber}
                                </span>
                                <Button
                                  aria-label="Copy account number"
                                  className="size-7 shrink-0 rounded-md"
                                  onClick={() =>
                                    copyBankValue(
                                      "accountNumber",
                                      bankDetails.accountNumber,
                                    )
                                  }
                                  size="icon-xs"
                                  type="button"
                                  variant="ghost"
                                >
                                  {copiedField === "accountNumber" ? (
                                    <CheckIcon className="size-3.5" />
                                  ) : (
                                    <CopyIcon className="size-3.5" />
                                  )}
                                </Button>
                              </dd>
                            </div>
                          )}
                          {bankDetails.iban && (
                            <div className="flex items-center justify-between gap-3">
                              <dt className="text-[#40493c]">IBAN:</dt>
                              <dd className="flex min-w-0 items-center gap-1 font-semibold">
                                <span className="break-all text-right">
                                  {bankDetails.iban}
                                </span>
                                <Button
                                  aria-label="Copy IBAN"
                                  className="size-7 shrink-0 rounded-md"
                                  onClick={() =>
                                    copyBankValue("iban", bankDetails.iban)
                                  }
                                  size="icon-xs"
                                  type="button"
                                  variant="ghost"
                                >
                                  {copiedField === "iban" ? (
                                    <CheckIcon className="size-3.5" />
                                  ) : (
                                    <CopyIcon className="size-3.5" />
                                  )}
                                </Button>
                              </dd>
                            </div>
                          )}
                        </dl>
                      </div>
                    ) : (
                      <p className="text-sm text-amber-800">
                        Bank transfer details are not configured for this restaurant.
                      </p>
                    )}

                    <div className="border-t border-[#bfcab8] pt-4">
                      <h3 className="mb-2 text-sm font-semibold">
                        Upload Receipt
                      </h3>
                      <div
                        className={cn(
                          "flex min-h-36 flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed bg-white p-5 text-center transition-colors",
                          isDraggingReceipt
                            ? "border-[#196E19] bg-[#196E19]/5"
                            : "border-[#bfcab8]",
                          errors.paymentReceipt && "border-red-500",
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
                            <ReceiptTextIcon className="size-8 text-[#196E19]" />
                            <p className="max-w-full truncate text-sm font-semibold">
                              {receipt.name}
                            </p>
                            <p className="text-xs text-[#40493c]">
                              {(receipt.size / 1024 / 1024).toFixed(2)} MB
                            </p>
                            <Button
                              className="mt-1 h-8"
                              onClick={() => setReceipt(null)}
                              type="button"
                              variant="destructive"
                            >
                              <XIcon className="size-3.5" />
                              Remove
                            </Button>
                          </>
                        ) : (
                          <>
                            <UploadCloudIcon className="size-8 text-[#196E19]" />
                            <p className="text-sm text-[#40493c]">
                              Drag and drop or click to upload transfer receipt
                            </p>
                            <p className="text-xs text-[#707a6b]">
                              JPG, PNG, WebP, or PDF up to 5 MB
                            </p>
                            <Button
                              className="mt-1"
                              onClick={() => receiptInputRef.current?.click()}
                              type="button"
                              variant="secondary"
                            >
                              Browse Files
                            </Button>
                          </>
                        )}
                        <input
                          accept="image/jpeg,image/png,image/webp,application/pdf"
                          className="sr-only"
                          onChange={(event) => {
                            selectReceipt(event.target.files?.[0])
                            event.target.value = ""
                          }}
                          ref={receiptInputRef}
                          type="file"
                        />
                      </div>
                      <FieldError
                        id={`${formId}-payment-receipt-error`}
                        message={errors.paymentReceipt}
                      />
                    </div>
                  </div>
                ) : null}
              </CardContent>
            </Card>

            <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-white py-0 shadow-none">
              <CardHeader className="flex flex-row items-center gap-2 px-5 py-5 sm:px-6">
                <TagIcon className="size-5 text-[#196E19]" />
                <CardTitle className="text-xl font-semibold">
                  Promo Code
                </CardTitle>
              </CardHeader>
              <CardContent className="px-5 pb-6 sm:px-6">
                <div className="flex flex-col gap-3 sm:flex-row">
                  <Input
                    aria-describedby={
                      errors.couponCode ? `${formId}-coupon-error` : undefined
                    }
                    aria-invalid={Boolean(errors.couponCode)}
                    className="flex-1 uppercase"
                    id={`${formId}-coupon`}
                    onChange={(event) => {
                      setCouponCode(event.target.value)
                      setErrors((current) => ({
                        ...current,
                        couponCode: undefined,
                      }))
                    }}
                    placeholder="Enter coupon code"
                    value={couponCode}
                  />
                  <Button
                    className="h-11 sm:px-6"
                    disabled={isApplyingCoupon}
                    onClick={handleApplyCoupon}
                    type="button"
                    variant="secondary"
                  >
                    {isApplyingCoupon ? (
                      <LoaderCircleIcon className="size-4 animate-spin" />
                    ) : null}
                    {isApplyingCoupon ? "Applying..." : "Apply"}
                  </Button>
                </div>
                <FieldError
                  id={`${formId}-coupon-error`}
                  message={errors.couponCode}
                />
                {coupon ? (
                  <p className="mt-2 flex items-center gap-1.5 text-xs font-medium text-[#196E19]">
                    <CheckCircle2Icon className="size-4" />
                    {coupon.description}
                  </p>
                ) : null}
              </CardContent>
            </Card>
          </div>

          <aside className="lg:sticky lg:top-6 lg:col-span-5">
            <Card className="gap-0 rounded-xl border border-[#bfcab8] bg-white py-0 shadow-lg">
              <CardHeader className="px-5 py-5 sm:px-6">
                <CardTitle className="text-xl font-semibold">
                  Order Summary
                </CardTitle>
              </CardHeader>
              <CardContent className="px-5 pb-6 sm:px-6">
                <div className="mb-7 space-y-4">
                  {items.map((item) => (
                    <div
                      className="flex items-center justify-between gap-3 border-b border-[#dae6da] pb-4"
                      key={item.id}
                    >
                      <div className="flex min-w-0 items-center gap-4">
                        <img
                          alt={item.name}
                          className="size-16 shrink-0 rounded-lg object-cover"
                          src={item.imageUrl}
                        />
                        <div className="min-w-0">
                          <p className="truncate text-sm font-semibold sm:text-base">
                            {item.name}
                          </p>
                          {item.details ? (
                            <p className="truncate text-xs text-[#40493c]">
                              {item.details}
                            </p>
                          ) : null}
                          <p className="text-sm text-[#40493c]">
                            x {item.quantity}
                          </p>
                        </div>
                      </div>
                      <span className="shrink-0 text-sm font-semibold sm:text-base">
                        {formatMoney(
                          item.unitPrice * item.quantity,
                          currencyLabel,
                        )}
                      </span>
                    </div>
                  ))}
                </div>

                <div className="mb-7 space-y-2.5 text-base">
                  <div className="flex justify-between gap-4">
                    <span className="text-[#40493c]">Subtotal</span>
                    <span>{formatMoney(subtotal, currencyLabel)}</span>
                  </div>
                  {discountAmount > 0 ? (
                    <div className="flex justify-between gap-4 text-[#196E19]">
                      <span>Discount</span>
                      <span>
                        - {formatMoney(discountAmount, currencyLabel)}
                      </span>
                    </div>
                  ) : null}
                  <div className="flex justify-between gap-4">
                    <span className="text-[#40493c]">Delivery Fee</span>
                    <span>{formatMoney(deliveryFee, currencyLabel)}</span>
                  </div>
                  {tax > 0 ? (
                    <div className="flex justify-between gap-4">
                      <span className="text-[#40493c]">Tax</span>
                      <span>{formatMoney(tax, currencyLabel)}</span>
                    </div>
                  ) : null}
                  <div className="flex justify-between gap-4 border-t border-[#bfcab8] pt-4 text-xl font-semibold">
                    <span>Total</span>
                    <span className="text-[#196E19]">
                      {formatMoney(total, currencyLabel)}
                    </span>
                  </div>
                </div>

                <Button
                  className="h-14 w-full rounded-xl text-lg font-semibold shadow-md"
                  disabled={!items.length || isSubmitting || isWebOrderingDisabled}
                  type="submit"
                >
                  {isSubmitting ? (
                    <LoaderCircleIcon className="size-5 animate-spin" />
                  ) : (
                    <ShoppingCartIcon className="size-5" />
                  )}
                  {isSubmitting
                    ? "Placing Order..."
                    : isWebOrderingDisabled
                    ? "Ordering Unavailable"
                    : "Place Order"}
                </Button>
                <p className="mt-4 text-center text-xs leading-5 text-[#40493c]">
                  By placing this order, you agree to our{" "}
                  <a
                    className="font-semibold text-[#196E19] hover:underline"
                    href={termsOfServiceHref}
                  >
                    Terms of Service
                  </a>
                  .
                </p>
              </CardContent>
            </Card>

            <div className="mt-4 hidden items-center gap-3 rounded-xl bg-[#e5f1e5] p-4 text-sm text-[#40493c] lg:flex">
              <PackageCheckIcon className="size-5 shrink-0 text-[#196E19]" />
              Your order details are reviewed before confirmation.
            </div>
          </aside>
        </form>
      </main>

      <nav
        aria-label="Customer checkout navigation"
        className="fixed inset-x-0 bottom-0 z-50 grid grid-cols-4 rounded-t-2xl border-t border-[#bfcab8] bg-white px-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] pt-2 shadow-[0_-8px_28px_rgba(15,23,42,0.10)] md:hidden"
      >
        {(
          [
            { id: "menu", label: "Menu", icon: MenuIcon },
            { id: "deals", label: "Deals", icon: TagIcon },
            { id: "cart", label: "Cart", icon: ShoppingBasketIcon },
            { id: "account", label: "Account", icon: CircleUserRoundIcon },
          ] as const
        ).map((tab) => {
          const Icon = tab.icon
          const isActive = activeMobileTab === tab.id

          return (
            <Button
              className={cn(
                "h-auto min-h-12 flex-col gap-0.5 rounded-xl px-2 py-1 text-[11px] shadow-none",
                isActive
                  ? "bg-[#bfeec6] text-[#24552f] hover:bg-[#bfeec6]"
                  : "bg-transparent text-[#59635a] hover:bg-[#ebf7eb]",
              )}
              key={tab.id}
              onClick={() => onMobileTabChange?.(tab.id)}
              type="button"
              variant="ghost"
            >
              <Icon className="size-5" />
              {tab.label}
            </Button>
          )
        })}
      </nav>
    </div>
  )
}

export type {
  CheckoutBankDetails,
  CheckoutCoupon,
  CheckoutCustomerDetails,
  CheckoutMobileTab,
  CheckoutOrderItem,
  CheckoutPaymentMethod,
  CustomerCheckoutPageProps,
  PlaceCustomerOrderPayload,
}
