import { BanknoteIcon, LandmarkIcon, SmartphoneIcon, type LucideIcon } from "lucide-react"

/**
 * The one place that knows the payment method codes the web menu can offer, how each is named and described, and
 * which ones need a payment screenshot after the order is placed.
 */
export const CASH_METHOD = "cod"
export const ONLINE_METHODS = ["jazzcash", "easypaisa", "bank_transfer"] as const
export const KNOWN_METHODS = [CASH_METHOD, ...ONLINE_METHODS] as const

export type FulfillmentModeLike = "delivery" | "pickup" | "dine_in" | undefined

export function isKnownMethod(code: string | null | undefined): boolean {
  return (KNOWN_METHODS as readonly string[]).includes(code ?? "")
}

export function isOnlineMethod(code: string | null | undefined): boolean {
  return (ONLINE_METHODS as readonly string[]).includes(code ?? "")
}

const ONLINE_NAMES: Record<string, string> = {
  jazzcash: "JazzCash",
  easypaisa: "EasyPaisa",
  bank_transfer: "Bank Transfer",
}

/** The name a customer sees on a card or a button ("Cash on Delivery", "JazzCash"). */
export function methodName(code: string, mode: FulfillmentModeLike, apiName?: string): string {
  if (code === CASH_METHOD) return mode === "dine_in" ? "Pay at Table" : mode === "pickup" ? "Pay at Pickup" : "Cash on Delivery"
  return ONLINE_NAMES[code] ?? (apiName?.trim() || code)
}

export function methodDescription(code: string, mode: FulfillmentModeLike): string {
  if (code === CASH_METHOD) {
    if (mode === "dine_in") return "Pay the restaurant at your table or counter."
    return mode === "pickup" ? "Pay at the restaurant counter." : "Pay when your order arrives."
  }
  if (code === "bank_transfer") return "Transfer from your bank app, then send us a screenshot"
  return `Pay from your ${ONLINE_NAMES[code] ?? "payment"} app, then send us a screenshot`
}

export function methodIcon(code: string): LucideIcon {
  if (code === CASH_METHOD) return BanknoteIcon
  if (code === "bank_transfer") return LandmarkIcon
  return SmartphoneIcon
}

/** The payment line on the tracking page and the order summary ("Pay with JazzCash"). Empty for an unknown method. */
export function methodPaymentLine(code: string | null | undefined, mode: FulfillmentModeLike): string {
  if (!code) return ""
  if (code === CASH_METHOD) return mode === "dine_in" ? "Pay at Table" : mode === "pickup" ? "Pay at pickup" : "Cash on delivery"
  if (isOnlineMethod(code)) return `Pay with ${ONLINE_NAMES[code]}`
  return ""
}

export const ACCEPTED_RECEIPT_TYPES = ["image/jpeg", "image/png", "image/webp", "application/pdf"]
export const MAX_RECEIPT_SIZE_BYTES = 5 * 1024 * 1024

/** A plain sentence when the file cannot be used, or null when it can. */
export function receiptFileError(file: { type: string; size: number }): string | null {
  if (!ACCEPTED_RECEIPT_TYPES.includes(file.type)) return "Choose a JPG, PNG, WebP or PDF file."
  if (file.size > MAX_RECEIPT_SIZE_BYTES) return "That file is bigger than 5 MB. Choose a smaller screenshot."
  return null
}

export function formatFileSize(bytes: number): string {
  return bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`
}
