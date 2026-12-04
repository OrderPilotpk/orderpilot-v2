/**
 * Which menu category the customer is reading, so the category bar can follow the page as they scroll.
 *
 * `sections` are the category sections in page order with the distance of their top edge from the top of the screen; `offset` is how
 * far from the top a section counts as "reached" (the space the sticky header takes: the same margin the page leaves when a category
 * is clicked). The active category is the last section whose top has reached the offset. Before the first one has, the first is
 * active. At the very bottom of the page the last one is active, even when it is too short for its top ever to reach the offset.
 */
export interface SectionTop {
  id: string
  top: number
}

/** A section within this many pixels of the offset counts as reached (browsers round the end of a smooth scroll). */
export const SCROLL_SPY_TOLERANCE = 8

/** How long a click on a category may take to scroll the page there before the scroll-spy listens to the page again. */
export const SCROLL_SPY_CLICK_LOCK_MS = 1500

export function pickActiveCategory(sections: SectionTop[], offset: number, atBottom: boolean): string | null {
  if (sections.length === 0) return null
  if (atBottom) return sections[sections.length - 1].id

  let active = sections[0].id
  for (const section of sections) {
    if (section.top <= offset + SCROLL_SPY_TOLERANCE) active = section.id
    else break
  }

  return active
}

/** The scroll position that puts the active button of a horizontal bar in the middle of it (null when it is already fully in view). */
export function barScrollLeftFor(button: { offsetLeft: number; offsetWidth: number }, bar: { scrollLeft: number; clientWidth: number; scrollWidth: number }): number | null {
  if (bar.scrollWidth <= bar.clientWidth + 2) return null

  const left = button.offsetLeft
  const right = left + button.offsetWidth
  if (left >= bar.scrollLeft && right <= bar.scrollLeft + bar.clientWidth) return null

  return Math.max(0, Math.min(bar.scrollWidth - bar.clientWidth, left - (bar.clientWidth - button.offsetWidth) / 2))
}
