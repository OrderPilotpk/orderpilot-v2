/**
 * The restaurant's logo and name, remembered on this device after the first visit, so the loading screen of the next
 * visit can show the restaurant's own logo before the menu has arrived. Purely cosmetic: it is never used for anything else.
 */
export type CachedBrand = { name: string; logoUrl: string | null }

const keyFor = (slug: string) => `op:brand:${slug}`

export function saveBrand(slug: string, brand: CachedBrand): void {
  if (!slug) return
  try {
    window.localStorage.setItem(keyFor(slug), JSON.stringify(brand))
  } catch {
    // storage full or blocked: the loading screen simply has no logo next time
  }
}

export function readBrand(slug: string): CachedBrand | null {
  if (!slug) return null
  try {
    const raw = window.localStorage.getItem(keyFor(slug))
    if (!raw) return null
    const parsed = JSON.parse(raw) as Partial<CachedBrand>
    if (typeof parsed.name !== "string") return null

    return { name: parsed.name, logoUrl: typeof parsed.logoUrl === "string" && parsed.logoUrl.trim() ? parsed.logoUrl : null }
  } catch {
    return null
  }
}
