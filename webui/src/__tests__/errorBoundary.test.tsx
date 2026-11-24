import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen } from "@testing-library/react"

import { ErrorBoundary } from "@/components/error-boundary"
import { isStaleChunkError, pageControls } from "@/lib/stale-version"

function Boom({ message }: { message: string }): never {
  throw new Error(message)
}

describe("storefront error boundary", () => {
  beforeEach(() => {
    window.sessionStorage.clear()
    vi.spyOn(console, "error").mockImplementation(() => undefined)
    vi.spyOn(pageControls, "reload").mockImplementation(() => undefined)
  })
  afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
  })

  it("shows what the customer needs instead of a blank page when something crashes", () => {
    render(
      <ErrorBoundary>
        <Boom message="Cannot read properties of undefined" />
      </ErrorBoundary>,
    )
    const box = screen.getByTestId("storefront-error")
    expect(box.textContent).toContain("Something went wrong")
    expect(box.textContent).toContain("Your cart is saved on this phone")
    // The technical message never reaches the customer.
    expect(box.textContent).not.toContain("Cannot read properties")
    fireEvent.click(screen.getByRole("button", { name: "Reload page" }))
    expect(pageControls.reload).toHaveBeenCalledTimes(1)
  })

  it("renders its children untouched when nothing is wrong", () => {
    render(
      <ErrorBoundary>
        <p>Menu</p>
      </ErrorBoundary>,
    )
    expect(screen.getByText("Menu")).toBeTruthy()
    expect(screen.queryByTestId("storefront-error")).toBeNull()
  })

  it("after an update, a missing file reloads the page once and says the menu was updated", () => {
    const message = "Failed to fetch dynamically imported module: https://x.example/assets/Menu-abc123.js"
    render(
      <ErrorBoundary>
        <Boom message={message} />
      </ErrorBoundary>,
    )
    expect(screen.getByTestId("storefront-error").textContent).toContain("The menu has been updated")
    expect(pageControls.reload).toHaveBeenCalledTimes(1)
  })

  it("never reloads twice in one visit, so a real failure cannot loop", () => {
    window.sessionStorage.setItem("orderpilot.storefront.reloadedForNewVersion", "1")
    render(
      <ErrorBoundary>
        <Boom message="Failed to fetch dynamically imported module: https://x.example/a.js" />
      </ErrorBoundary>,
    )
    expect(pageControls.reload).not.toHaveBeenCalled()
    expect(screen.getByRole("button", { name: "Reload page" })).toBeTruthy()
  })

  it("an ordinary crash does not reload by itself", () => {
    render(
      <ErrorBoundary>
        <Boom message="x is not a function" />
      </ErrorBoundary>,
    )
    expect(pageControls.reload).not.toHaveBeenCalled()
  })

  it("recognises the ways a browser reports a replaced file", () => {
    for (const text of ["Failed to fetch dynamically imported module", "error loading dynamically imported module", "ChunkLoadError: Loading chunk 4 failed", "Importing a module script failed.", "Unable to preload CSS for /assets/x.css"]) {
      expect(isStaleChunkError(new Error(text))).toBe(true)
    }
    expect(isStaleChunkError(new Error("x is not a function"))).toBe(false)
    expect(isStaleChunkError(null)).toBe(false)
  })
})
