/** One place for the browser actions, so a test can replace them. */
export const pageControls = {
  reload: () => window.location.reload(),
}

/** Remembers, for this visit only, that the page already reloaded itself once after an update. */
export const RELOADED_KEY = "orderpilot.storefront.reloadedForNewVersion"

/**
 * The usual cause after a deploy: a tab that was open before the update asks for a file that has been replaced. The browser
 * reports it as a failed module import.
 */
export function isStaleChunkError(error: unknown): boolean {
  const text = error instanceof Error ? `${error.name} ${error.message}` : String(error ?? "")

  return /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module|ChunkLoadError|Unable to preload CSS/i.test(text)
}
