import { useLayoutEffect } from "react"

/**
 * The keyboard focus ring used on every interactive element inside the dialogs and the checkout.
 * (index.css also draws a plain outline for any focus-visible control; this class is the explicit ring, in the accent colour.)
 */
export const FOCUS_RING = "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2"

/**
 * Remembers which element had focus when `open` turned true and puts focus back on it when `open` turns false (or the component
 * goes away). Without this, closing a window with Escape drops focus at the top of the page and a keyboard user loses their place.
 */
export function useFocusReturn(open: boolean) {
  useLayoutEffect(() => {
    if (!open) return

    const active = document.activeElement
    const opener = active instanceof HTMLElement && active !== document.body ? active : null
    const again = opener ? twinSelector(opener) : null

    return () => {
      // The opener may have been replaced while the window was open (a "View cart" bar that hides itself): find its twin by name.
      const target = opener?.isConnected ? opener : again ? document.querySelector<HTMLElement>(again) : null
      target?.focus({ preventScroll: true })
    }
  }, [open])
}

/** A selector that finds the same control again if React draws a new copy of it: by test id, id or accessible label. */
function twinSelector(element: HTMLElement): string | null {
  const escape = (value: string) => value.replace(/(["\\])/g, "\\$1")
  const testId = element.getAttribute("data-testid")
  if (testId) return `[data-testid="${escape(testId)}"]`
  if (element.id) return `[id="${escape(element.id)}"]`
  const label = element.getAttribute("aria-label")
  if (label) return `${element.tagName.toLowerCase()}[aria-label="${escape(label)}"]`

  return null
}
