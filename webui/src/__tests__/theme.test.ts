import { afterEach, describe, expect, it } from "vitest"

import css from "../index.css?raw"


import {
  DEFAULT_THEME,
  THEME_CORNERS,
  THEME_FONTS,
  applyTheme,
  contrastRatio,
  deriveThemeVars,
  loadThemeFont,
  parseTheme,
  readThemeFromPayload,
  resetTheme,
} from "../lib/theme"

const WHITE = "#ffffff"

afterEach(() => {
  resetTheme()
  document.head.querySelectorAll("link[data-theme-font]").forEach((node) => node.remove())
  document.head.querySelectorAll('meta[name="theme-color"]').forEach((node) => node.remove())
})

describe("deriveThemeVars: the readability guarantee", () => {
  const accents = ["#15803d", "#b91c1c", "#1d4ed8", "#000000", "#ffffff", "#fde047", "#facc15", "#ffff00", "#f5f5f5", "#7dd3fc", "#fb923c", "#a3e635", "#22d3ee", "#ff00ff"]

  it.each(accents)("accent %s is readable as text on white and on its own soft tint, and the pair with on-accent is readable", (accent) => {
    const vars = deriveThemeVars({ ...DEFAULT_THEME, accent })
    expect(contrastRatio(vars["--accent"], WHITE)).toBeGreaterThanOrEqual(4.5)
    expect(contrastRatio(vars["--accent"], vars["--accent-soft"])).toBeGreaterThanOrEqual(4.5)
    expect(contrastRatio(vars["--on-accent"], vars["--accent"])).toBeGreaterThanOrEqual(4.5)
    expect(contrastRatio(vars["--on-accent"], vars["--accent-strong"])).toBeGreaterThanOrEqual(4.5)
  })

  it("keeps a colour that is already readable exactly as the restaurant chose it", () => {
    expect(deriveThemeVars({ ...DEFAULT_THEME, accent: "#b91c1c" })["--accent"]).toBe("#b91c1c")
  })

  it("darkens a light colour instead of using it or rejecting it, keeping its hue", () => {
    const vars = deriveThemeVars({ ...DEFAULT_THEME, accent: "#fde047" })
    expect(vars["--accent"]).not.toBe("#fde047")
    const [r, g, b] = [1, 3, 5].map((index) => parseInt(vars["--accent"].slice(index, index + 2), 16))
    expect(r).toBeGreaterThan(b)
    expect(g).toBeGreaterThan(b) // still a yellow
  })

  it("gives a very dark accent a hover shade that differs from it", () => {
    const vars = deriveThemeVars({ ...DEFAULT_THEME, accent: "#000000" })
    expect(vars["--accent-strong"]).not.toBe(vars["--accent"])
  })
})

describe("deriveThemeVars: corners and fonts", () => {
  it("maps each corner style to its two radii", () => {
    const radii = Object.fromEntries(
      THEME_CORNERS.map((corners) => {
        const vars = deriveThemeVars({ ...DEFAULT_THEME, corners })
        return [corners, [vars["--radius-control"], vars["--radius-surface"]]]
      }),
    )
    expect(radii).toEqual({ sharp: ["4px", "6px"], soft: ["8px", "12px"], round: ["12px", "20px"] })
  })

  it("puts the chosen body font first in --font-sans and the heading font in --font-heading, each with a safe fallback", () => {
    const vars = deriveThemeVars({ ...DEFAULT_THEME, bodyFont: "lora", headingFont: "playfair-display" })
    expect(vars["--font-sans"]).toMatch(/^"Lora", .*serif/)
    expect(vars["--font-heading"]).toMatch(/^"Playfair Display", .*serif/)
    expect(deriveThemeVars({ ...DEFAULT_THEME, bodyFont: "inter" })["--font-sans"]).toMatch(/^"Inter", .*sans-serif/)
    expect(deriveThemeVars({ ...DEFAULT_THEME, headingFont: "montserrat" })["--font-heading"]).toMatch(/^"Montserrat", .*sans-serif/)
    expect(deriveThemeVars(DEFAULT_THEME)["--font-heading"]).toMatch(/^"Poppins", /)
    expect(deriveThemeVars(DEFAULT_THEME)["--font-sans"]).toMatch(/^"DM Sans", /)
  })

  it("the defaults in index.css are exactly what the default theme derives (no flash when it is applied)", () => {
    const vars = deriveThemeVars(DEFAULT_THEME)
    for (const name of ["--accent", "--accent-strong", "--accent-soft", "--on-accent"]) {
      expect(css).toContain(`${name}: ${vars[name]};`)
    }
    expect(css).toContain(`--radius-control: ${vars["--radius-control"]};`)
    expect(css).toContain(`--radius-surface: ${vars["--radius-surface"]};`)
    expect(css).toContain(`--font-sans: ${vars["--font-sans"]};`)
    expect(css).toContain(`--font-heading: ${vars["--font-heading"]};`)
  })
})

describe("parseTheme and readThemeFromPayload ignore anything invalid, field by field", () => {
  it("returns the defaults for anything that is not an object", () => {
    for (const input of [null, undefined, "x", 5, [], true]) expect(parseTheme(input)).toEqual(DEFAULT_THEME)
  })

  it("keeps valid fields and falls back only for the invalid ones", () => {
    expect(parseTheme({ accent: "#B91C1C", headingFont: "lora", bodyFont: "inter", corners: "round" })).toEqual({ accent: "#b91c1c", headingFont: "lora", bodyFont: "inter", corners: "round" })
    expect(parseTheme({ accent: "red", headingFont: "comic-sans", bodyFont: "papyrus", corners: "round" })).toEqual({ ...DEFAULT_THEME, corners: "round" })
    expect(parseTheme({ accent: "#12345", headingFont: 7, bodyFont: null, corners: null })).toEqual(DEFAULT_THEME)
    expect(parseTheme({ accent: "#abcdefg", bodyFont: "montserrat" })).toEqual({ ...DEFAULT_THEME, bodyFont: "montserrat" })
    expect(parseTheme({ headingFont: "inter", bodyFont: "garbage" })).toEqual({ ...DEFAULT_THEME, headingFont: "inter" })
  })

  it("rejects script-like values in every field", () => {
    expect(parseTheme({ accent: "#fff;} body{display:none", headingFont: 'x"; y', bodyFont: "<i>", corners: "<b>" })).toEqual(DEFAULT_THEME)
  })

  it("reads the theme from the payload or from payload.restaurant, and reports none when the server sent none", () => {
    expect(readThemeFromPayload({ theme: { accent: "#1d4ed8" } })).toEqual({ ...DEFAULT_THEME, accent: "#1d4ed8" })
    expect(readThemeFromPayload({ restaurant: { theme: { corners: "sharp" } } })).toEqual({ ...DEFAULT_THEME, corners: "sharp" })
    expect(readThemeFromPayload({ restaurant: { name: "x" } })).toBeNull()
    expect(readThemeFromPayload({ theme: "blue" })).toBeNull()
    expect(readThemeFromPayload(null)).toBeNull()
    expect(readThemeFromPayload(undefined)).toBeNull()
  })

  it("exposes exactly six fonts and three corner styles", () => {
    expect(THEME_FONTS).toEqual(["poppins", "dm-sans", "inter", "lora", "playfair-display", "montserrat"])
    expect(THEME_CORNERS).toHaveLength(3)
  })
})

describe("applyTheme", () => {
  it("writes the variables onto the element and returns them", () => {
    const element = document.createElement("div")
    const vars = applyTheme({ accent: "#b91c1c", headingFont: "poppins", bodyFont: "dm-sans", corners: "round" }, element)
    expect(element.style.getPropertyValue("--accent")).toBe("#b91c1c")
    expect(element.style.getPropertyValue("--radius-surface")).toBe("20px")
    expect(vars["--on-accent"]).toBe("#ffffff")
  })

  it("applies the default theme when given none, and resetTheme removes every override", () => {
    applyTheme(null)
    expect(document.documentElement.style.getPropertyValue("--accent")).toBe("#15803d")
    resetTheme()
    expect(document.documentElement.style.getPropertyValue("--accent")).toBe("")
  })

  it("keeps the browser theme colour in step with the accent", () => {
    const meta = document.createElement("meta")
    meta.setAttribute("name", "theme-color")
    meta.setAttribute("content", "#000000")
    document.head.appendChild(meta)
    applyTheme({ ...DEFAULT_THEME, accent: "#1d4ed8" })
    expect(meta.getAttribute("content")).toBe("#1d4ed8")
  })

  it("applying an invalid theme object still yields a readable default", () => {
    const vars = applyTheme({ accent: "nope" } as never, document.createElement("div"))
    expect(vars["--accent"]).toBe("#15803d")
  })
})

describe("font loading", () => {
  it("loads a font that is not shipped with the page once, and never loads the shipped ones", () => {
    expect(loadThemeFont("poppins")).toBeNull()
    expect(loadThemeFont("dm-sans")).toBeNull()
    const first = loadThemeFont("lora")
    expect(first?.href).toContain("family=Lora")
    expect(loadThemeFont("lora")).toBeNull()
    expect(document.head.querySelectorAll('link[data-theme-font="lora"]')).toHaveLength(1)
  })

  it("loads both chosen fonts, and only one link when they are the same", () => {
    applyTheme({ ...DEFAULT_THEME, headingFont: "playfair-display", bodyFont: "inter" }, document.createElement("div"))
    expect(document.head.querySelectorAll('link[data-theme-font="playfair-display"]')).toHaveLength(1)
    expect(document.head.querySelectorAll('link[data-theme-font="inter"]')).toHaveLength(1)
    applyTheme({ ...DEFAULT_THEME, headingFont: "montserrat", bodyFont: "montserrat" }, document.createElement("div"))
    expect(document.head.querySelectorAll('link[data-theme-font="montserrat"]')).toHaveLength(1)
  })

  it("falls back to the default font when the stylesheet fails to load", () => {
    const element = document.documentElement
    applyTheme({ ...DEFAULT_THEME, bodyFont: "lora", headingFont: "lora" }, element)
    expect(element.style.getPropertyValue("--font-sans")).toMatch(/^"Lora"/)
    document.head.querySelector('link[data-theme-font="lora"]')!.dispatchEvent(new Event("error"))
    expect(element.style.getPropertyValue("--font-sans")).toMatch(/^"DM Sans"/)
    expect(element.style.getPropertyValue("--font-heading")).toMatch(/^"Poppins"/)
    expect(document.head.querySelector('link[data-theme-font="lora"]')).toBeNull()
  })

  it("does not undo a font chosen later when an earlier font fails", () => {
    const element = document.documentElement
    applyTheme({ ...DEFAULT_THEME, bodyFont: "lora" }, element)
    const lora = document.head.querySelector('link[data-theme-font="lora"]')!
    applyTheme({ ...DEFAULT_THEME, bodyFont: "inter" }, element)
    lora.dispatchEvent(new Event("error"))
    expect(element.style.getPropertyValue("--font-sans")).toMatch(/^"Inter"/)
  })
})
