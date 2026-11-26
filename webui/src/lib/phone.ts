/**
 * A client-side copy of the server's phone rule (backend App\Support\PhoneNormalizer), used only to catch obvious junk such as
 * "abc" before an order is sent. It follows the server rule step by step so it never refuses a number the server would accept;
 * the server stays the one that decides, and its message is still shown if it refuses anyway.
 */
export function isAcceptablePhone(phone: string | null | undefined): boolean {
  const trimmed = (phone ?? "").trim()
  if (trimmed === "") return false

  // The server lets internal test numbers through.
  if (trimmed.startsWith("TEST-") || trimmed.startsWith("table-")) return true

  let digits = trimmed.replace(/\D/g, "")
  if (digits === "" || digits.length < 9) return false

  // +92 0300... and 920300...: drop the extra zero.
  if (digits.startsWith("9203") && digits.length === 13) digits = `92${digits.slice(3)}`

  if (digits.startsWith("923") && digits.length === 12) return true
  if (digits.startsWith("03") && digits.length === 11) return true
  if (digits.startsWith("3") && digits.length === 10) return true
  // Other Pakistani codes written with 92 in front.
  if (digits.startsWith("92") && digits.length >= 11 && digits.length <= 12) return true

  return false
}
