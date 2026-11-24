import { Component, type ErrorInfo, type ReactNode } from "react"

import { StoreMessage } from "@/components/store-message"
import { Button } from "@/components/ui/button"
import { isStaleChunkError, pageControls, RELOADED_KEY } from "@/lib/stale-version"

type Props = { children: ReactNode }
type State = { error: Error | null }

/**
 * Catches a crash anywhere in the storefront so a customer never sees a blank white page. They see a short, plain message
 * and a Reload button; the cart is kept on their phone, so nothing they chose is lost. After a deploy the page reloads itself
 * once (and only once, so it can never loop).
 */
export class ErrorBoundary extends Component<Props, State> {
  state: State = { error: null }

  static getDerivedStateFromError(error: Error): State {
    return { error }
  }

  componentDidCatch(error: Error, info: ErrorInfo) {
    // No customer data is written: only what went wrong and where.
    console.error("Storefront crashed:", error.name, error.message, info.componentStack?.split("\n").slice(0, 4).join("\n"))

    if (!isStaleChunkError(error)) return
    try {
      if (window.sessionStorage.getItem(RELOADED_KEY) === "1") return
      window.sessionStorage.setItem(RELOADED_KEY, "1")
    } catch {
      return
    }
    pageControls.reload()
  }

  render() {
    if (!this.state.error) return this.props.children

    const isNewVersion = isStaleChunkError(this.state.error)

    return (
      <StoreMessage
        actions={<Button onClick={() => pageControls.reload()}>Reload page</Button>}
        testId="storefront-error"
        title={isNewVersion ? "The menu has been updated" : "Something went wrong"}
      >
        {isNewVersion
          ? "This page was opened before an update. Reload it to continue. Your cart is saved on this phone."
          : "The page could not be shown. Reloading usually fixes it. Your cart is saved on this phone. If it keeps happening, please call the restaurant."}
      </StoreMessage>
    )
  }
}
