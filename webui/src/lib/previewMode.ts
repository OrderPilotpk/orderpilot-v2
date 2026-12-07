/**
 * Preview mode: the dashboard's Website tab shows this very storefront in a frame and sends it the owner's unsaved choices.
 *
 * Safety rules (see docs/superpowers/specs/2026-12-07-website-tab-design.md):
 *  - it is only on inside an iframe with ?preview=1;
 *  - a message counts only when its origin is on the allow-list AND it was sent by the window that frames us;
 *  - we only ever post to listed origins, never "*".
 * The page itself blocks placing orders and following WhatsApp / phone links while it is in preview mode (see App.tsx).
 */
import { parseTheme, type Theme } from "@/lib/theme"

export const PREVIEW_MESSAGE = "orderpilot:website-preview"
export const PREVIEW_READY = "orderpilot:preview-ready"

const MAX_BANNERS = 5
const MAX_ANNOUNCEMENT = 120
const DEV_ORIGINS = ["http://localhost:5173", "http://127.0.0.1:5173"]

/** What the dashboard may change. A key that is missing from the message is left as it is. */
export type PreviewDraft = {
  theme?: Theme
  banners?: string[]
  announcement?: { text: string } | null
}

const PREVIEW_FLAG_KEY = "op:preview-frame"

/**
 * True only inside an iframe opened with ?preview=1. The flag is remembered for this frame (sessionStorage is per tab and per
 * frame partition), so in-app navigation or a reload that drops the query does not turn the preview into a live storefront
 * that can place real orders. Outside an iframe it is never on.
 */
export function isPreviewMode(): boolean {
  if (typeof window === "undefined") return false
  let framed: boolean
  try {
    framed = window.parent !== window
  } catch {
    framed = true
  }

  if (!framed) return false
  try {
    if (new URLSearchParams(window.location.search).get("preview") === "1") {
      window.sessionStorage.setItem(PREVIEW_FLAG_KEY, "1")
      return true
    }
    return window.sessionStorage.getItem(PREVIEW_FLAG_KEY) === "1"
  } catch {
    return new URLSearchParams(window.location.search).get("preview") === "1"
  }
}

/** The dashboard origins (exact, comma-separated in VITE_PREVIEW_ALLOWED_ORIGINS). Nothing is allowed when it is not set outside dev. */
export function allowedPreviewOrigins(): string[] {
  const configured = String(import.meta.env.VITE_PREVIEW_ALLOWED_ORIGINS ?? "")
    .split(",")
    .map((origin) => origin.trim().replace(/\/+$/, ""))
    .filter(Boolean)

  return configured.length ? configured : import.meta.env.DEV ? DEV_ORIGINS : []
}

function safeBanner(value: unknown): value is string {
  return typeof value === "string" && /^(https?:\/\/|blob:|data:image\/)/i.test(value.trim())
}

/** Reads a message's data defensively. Null when it is not a preview message. */
export function parsePreviewDraft(data: unknown): PreviewDraft | null {
  if (data === null || typeof data !== "object") return null
  const record = data as Record<string, unknown>
  if (record.type !== PREVIEW_MESSAGE) return null

  const draft: PreviewDraft = {}
  if ("theme" in record) draft.theme = parseTheme(record.theme)
  if ("banners" in record) draft.banners = Array.isArray(record.banners) ? record.banners.filter(safeBanner).map((url) => url.trim()).slice(0, MAX_BANNERS) : []
  if ("announcement" in record) {
    const raw = record.announcement
    const text = raw !== null && typeof raw === "object" && typeof (raw as { text?: unknown }).text === "string" ? (raw as { text: string }).text : ""
    draft.announcement = text.trim() ? { text: text.trim().slice(0, MAX_ANNOUNCEMENT) } : null
  }

  return draft
}

/** Listens for drafts from the dashboard and says "ready". Returns the function that stops listening. */
export function subscribePreview(onDraft: (draft: PreviewDraft) => void, origins: string[] = allowedPreviewOrigins()): () => void {
  const listener = (event: MessageEvent) => {
    if (!origins.includes(event.origin)) return
    if (event.source === null || event.source !== window.parent) return
    const draft = parsePreviewDraft(event.data)
    if (draft) onDraft(draft)
  }
  window.addEventListener("message", listener)
  for (const origin of origins) window.parent.postMessage({ type: PREVIEW_READY }, origin)

  return () => window.removeEventListener("message", listener)
}
