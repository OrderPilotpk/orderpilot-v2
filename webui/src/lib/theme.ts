/**
 * Restaurant theme for the storefront.
 *
 * A restaurant may choose an accent colour, a heading font and a body font (from six), and a corner style. Everything else in the design
 * is fixed (see the tokens in src/index.css). The server will send `theme` with the storefront menu response (stored in
 * business.metadata.theme); until it does, every storefront simply uses DEFAULT_THEME.
 *
 * The one guarantee this module makes: whatever accent a restaurant picks, text and buttons in that accent are readable
 * (WCAG AA, 4.5:1 on white, and on the soft tint). A light accent such as yellow is darkened until it passes; it is never
 * shown as-is, and it is never rejected.
 */

export type ThemeFont = "poppins" | "dm-sans" | "inter" | "lora" | "playfair-display" | "montserrat"
export type ThemeCorners = "sharp" | "soft" | "round"

export type Theme = {
  /** `#rrggbb` */
  accent: string
  /** Headings: the restaurant name, section and dish titles. */
  headingFont: ThemeFont
  /** Everything else. May be the same font as the headings. */
  bodyFont: ThemeFont
  corners: ThemeCorners
}

export const THEME_FONTS: readonly ThemeFont[] = ["poppins", "dm-sans", "inter", "lora", "playfair-display", "montserrat"]
export const THEME_CORNERS: readonly ThemeCorners[] = ["sharp", "soft", "round"]

export const DEFAULT_THEME: Theme = { accent: "#15803d", headingFont: "poppins", bodyFont: "dm-sans", corners: "soft" }

const INK = "#12202b"
const WHITE = "#ffffff"
const MIN_CONTRAST = 4.5
const HEX_COLOR = /^#[0-9a-f]{6}$/i

const SANS_FALLBACK = 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif'
const SERIF_FALLBACK = 'ui-serif, Georgia, "Times New Roman", serif'

const FONT_STACKS: Record<ThemeFont, string> = {
  poppins: `"Poppins", ${SANS_FALLBACK}`,
  "dm-sans": `"DM Sans", ${SANS_FALLBACK}`,
  inter: `"Inter", ${SANS_FALLBACK}`,
  lora: `"Lora", ${SERIF_FALLBACK}`,
  "playfair-display": `"Playfair Display", ${SERIF_FALLBACK}`,
  montserrat: `"Montserrat", ${SANS_FALLBACK}`,
}

/** Fonts other than the two defaults are fetched when a restaurant picks them (the defaults ship in index.html). */
const FONT_HREF: Partial<Record<ThemeFont, string>> = {
  inter: "https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap",
  lora: "https://fonts.googleapis.com/css2?family=Lora:wght@400;500;600;700&display=swap",
  "playfair-display": "https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;500;600;700&display=swap",
  montserrat: "https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700&display=swap",
}

const CORNER_RADII: Record<ThemeCorners, { control: number; surface: number }> = {
  sharp: { control: 4, surface: 6 },
  soft: { control: 8, surface: 12 },
  round: { control: 12, surface: 20 },
}

// ---------------------------------------------------------------------------------------------------------------------
// Colour maths (pure)
// ---------------------------------------------------------------------------------------------------------------------

type Rgb = [number, number, number]

function hexToRgb(hex: string): Rgb {
  const value = hex.replace("#", "")
  return [parseInt(value.slice(0, 2), 16), parseInt(value.slice(2, 4), 16), parseInt(value.slice(4, 6), 16)]
}

function rgbToHex([r, g, b]: Rgb): string {
  return `#${[r, g, b].map((channel) => Math.max(0, Math.min(255, Math.round(channel))).toString(16).padStart(2, "0")).join("")}`
}

function rgbToHsl([r, g, b]: Rgb): [number, number, number] {
  const red = r / 255
  const green = g / 255
  const blue = b / 255
  const max = Math.max(red, green, blue)
  const min = Math.min(red, green, blue)
  const lightness = (max + min) / 2
  if (max === min) return [0, 0, lightness * 100]
  const delta = max - min
  const saturation = lightness > 0.5 ? delta / (2 - max - min) : delta / (max + min)
  let hue: number
  if (max === red) hue = (green - blue) / delta + (green < blue ? 6 : 0)
  else if (max === green) hue = (blue - red) / delta + 2
  else hue = (red - green) / delta + 4
  return [hue * 60, saturation * 100, lightness * 100]
}

function hslToRgb([h, s, l]: [number, number, number]): Rgb {
  const saturation = s / 100
  const lightness = l / 100
  const chroma = (1 - Math.abs(2 * lightness - 1)) * saturation
  const x = chroma * (1 - Math.abs(((h / 60) % 2) - 1))
  const m = lightness - chroma / 2
  const sector = Math.floor((((h % 360) + 360) % 360) / 60)
  const [r, g, b] = [
    [chroma, x, 0],
    [x, chroma, 0],
    [0, chroma, x],
    [0, x, chroma],
    [x, 0, chroma],
    [chroma, 0, x],
  ][sector]
  return [(r + m) * 255, (g + m) * 255, (b + m) * 255]
}

function relativeLuminance(hex: string): number {
  const [r, g, b] = hexToRgb(hex).map((channel) => {
    const value = channel / 255
    return value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4
  })
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

/** WCAG contrast ratio between two `#rrggbb` colours (1 to 21). */
export function contrastRatio(a: string, b: string): number {
  const first = relativeLuminance(a)
  const second = relativeLuminance(b)
  const [lighter, darker] = first > second ? [first, second] : [second, first]
  return (lighter + 0.05) / (darker + 0.05)
}

function mixWithWhite(hex: string, whiteShare: number): string {
  const [r, g, b] = hexToRgb(hex)
  return rgbToHex([r + (255 - r) * whiteShare, g + (255 - g) * whiteShare, b + (255 - b) * whiteShare])
}

function hsl(hex: string, lightness: number): string {
  const [h, s] = rgbToHsl(hexToRgb(hex))
  return rgbToHex(hslToRgb([h, s, lightness]))
}

/** How much white the soft tint may carry: 90% (a clear tint) up to 97% (almost white). */
const SOFT_TINT_SHARES = [0.9, 0.92, 0.94, 0.96, 0.97]

/**
 * The accent actually used. The restaurant's colour is kept whenever it already reads as text on white and on a soft tint of
 * itself (the tint is lightened as far as needed first); otherwise it is darkened (same hue and saturation) until it does.
 * Always terminates: black passes both checks.
 */
function readableAccent(accent: string): { accent: string; soft: string } {
  const [, , lightness] = rgbToHsl(hexToRgb(accent))
  const start = Math.round(lightness)
  for (let l = start; l >= 0; l -= 1) {
    const candidate = l === start ? accent : hsl(accent, l)
    if (contrastRatio(candidate, WHITE) < MIN_CONTRAST) continue
    for (const share of SOFT_TINT_SHARES) {
      const soft = mixWithWhite(candidate, share)
      if (contrastRatio(candidate, soft) >= MIN_CONTRAST) return { accent: candidate, soft }
    }
  }
  const fallback = DEFAULT_THEME.accent
  return { accent: fallback, soft: mixWithWhite(fallback, 0.94) }
}

// ---------------------------------------------------------------------------------------------------------------------
// Reading a theme from the server (defensive)
// ---------------------------------------------------------------------------------------------------------------------

/** Every field is validated on its own: an invalid or missing field falls back to the default for that field only. */
export function parseTheme(input: unknown): Theme {
  const source = input !== null && typeof input === "object" ? (input as Record<string, unknown>) : {}
  const accent = typeof source.accent === "string" && HEX_COLOR.test(source.accent.trim()) ? source.accent.trim().toLowerCase() : DEFAULT_THEME.accent
  const headingFont = THEME_FONTS.find((candidate) => candidate === source.headingFont) ?? DEFAULT_THEME.headingFont
  const bodyFont = THEME_FONTS.find((candidate) => candidate === source.bodyFont) ?? DEFAULT_THEME.bodyFont
  const corners = THEME_CORNERS.find((candidate) => candidate === source.corners) ?? DEFAULT_THEME.corners
  return { accent, headingFont, bodyFont, corners }
}

/** The theme in a storefront payload (`theme`, or `restaurant.theme`), or null when the server sent none. */
export function readThemeFromPayload(payload: unknown): Theme | null {
  if (payload === null || typeof payload !== "object") return null
  const record = payload as Record<string, unknown>
  const restaurant = record.restaurant !== null && typeof record.restaurant === "object" ? (record.restaurant as Record<string, unknown>) : null
  const raw = record.theme ?? restaurant?.theme
  if (raw === null || raw === undefined || typeof raw !== "object") return null
  return parseTheme(raw)
}

// ---------------------------------------------------------------------------------------------------------------------
// Deriving and applying CSS variables
// ---------------------------------------------------------------------------------------------------------------------

/** The CSS variables for a theme. Pure. Never returns an unreadable accent / on-accent pair. */
export function deriveThemeVars(theme: Theme): Record<string, string> {
  const safe = parseTheme(theme)
  const { accent, soft } = readableAccent(safe.accent)
  const [, , lightness] = rgbToHsl(hexToRgb(accent))
  const strong = lightness - 8 >= 4 ? hsl(accent, lightness - 8) : hsl(accent, lightness + 10)
  const onAccent = contrastRatio(WHITE, accent) >= contrastRatio(INK, accent) ? WHITE : INK
  const radii = CORNER_RADII[safe.corners]
  return {
    "--accent": accent,
    "--accent-strong": strong,
    "--accent-soft": soft,
    "--on-accent": onAccent,
    "--radius-control": `${radii.control}px`,
    "--radius-surface": `${radii.surface}px`,
    "--font-sans": FONT_STACKS[safe.bodyFont],
    "--font-heading": FONT_STACKS[safe.headingFont],
  }
}

const FONT_LINK_ATTRIBUTE = "data-theme-font"

/**
 * Load a non-default font. Resolves the stack back to the default font if the stylesheet cannot be fetched, so the page
 * never ends up with a half-loaded face. Returns the link element (null for the default font or when already requested).
 */
export function loadThemeFont(font: ThemeFont, target: HTMLElement = document.documentElement): HTMLLinkElement | null {
  const href = FONT_HREF[font]
  if (!href) return null
  const doc = target.ownerDocument
  const existing = doc.querySelector(`link[${FONT_LINK_ATTRIBUTE}="${font}"]`)
  if (existing) return null
  const link = doc.createElement("link")
  link.rel = "stylesheet"
  link.href = href
  link.setAttribute(FONT_LINK_ATTRIBUTE, font)
  link.addEventListener("error", () => {
    link.remove()
    if (target.style.getPropertyValue("--font-sans") === FONT_STACKS[font]) {
      target.style.setProperty("--font-sans", FONT_STACKS[DEFAULT_THEME.bodyFont])
    }
    if (target.style.getPropertyValue("--font-heading") === FONT_STACKS[font]) {
      target.style.setProperty("--font-heading", FONT_STACKS[DEFAULT_THEME.headingFont])
    }
  })
  doc.head.appendChild(link)
  return link
}

/** Write the theme's variables onto `element` (the document root by default) and load its font. Returns the variables set. */
export function applyTheme(theme: Theme | null | undefined, element: HTMLElement = document.documentElement): Record<string, string> {
  const resolved = parseTheme(theme ?? DEFAULT_THEME)
  const vars = deriveThemeVars(resolved)
  for (const [name, value] of Object.entries(vars)) element.style.setProperty(name, value)
  loadThemeFont(resolved.bodyFont, element)
  if (resolved.headingFont !== resolved.bodyFont) loadThemeFont(resolved.headingFont, element)
  const meta = element.ownerDocument.querySelector('meta[name="theme-color"]')
  if (meta) meta.setAttribute("content", vars["--accent"])
  return vars
}

/** Remove every runtime override, so the defaults in index.css apply again. */
export function resetTheme(element: HTMLElement = document.documentElement): void {
  for (const name of ["--accent", "--accent-strong", "--accent-soft", "--on-accent", "--radius-control", "--radius-surface", "--font-sans", "--font-heading"]) {
    element.style.removeProperty(name)
  }
}
