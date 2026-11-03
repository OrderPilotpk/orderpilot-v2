/**
 * A tab that was opened before a deploy still points at the old file names. When it moves to a page it has not loaded
 * yet, the browser asks for a file that is no longer there ("error loading dynamically imported module"). The cure is
 * to load the page again, which fetches the new index.html and the new files.
 */

const RELOAD_KEY = 'orderpilot_version_reload_at';
/** One automatic reload per minute: if the files are really missing, the owner sees the message instead of a loop. */
const RELOAD_WINDOW_MS = 60_000;

/** Kept as an object so tests can watch the reload without leaving the page. */
export const pageControls = {
  reload: () => window.location.reload(),
};

const STALE_CHUNK_PATTERN =
  /dynamically imported module|importing a module script failed|failed to fetch dynamically|loading chunk [\w-]+ failed|loading css chunk|chunkloaderror|unable to preload css/i;

/** Whether this error means "the files of this page changed under an open tab". */
export function isStaleChunkError(error: unknown): boolean {
  if (error === null || error === undefined) return false;
  const text = error instanceof Error ? `${error.name}: ${error.message}` : typeof error === 'string' ? error : String((error as { message?: unknown }).message ?? '');

  return STALE_CHUNK_PATTERN.test(text);
}

/** Reloads the page to pick up the new version. Returns false (and does nothing) when it already did so a moment ago. */
export function reloadForNewVersion(now: number = Date.now()): boolean {
  try {
    const last = Number(sessionStorage.getItem(RELOAD_KEY) || 0);
    if (now - last < RELOAD_WINDOW_MS) return false;
    sessionStorage.setItem(RELOAD_KEY, String(now));
  } catch {
    // Storage blocked: reload this one time anyway.
  }
  pageControls.reload();

  return true;
}

/**
 * Vite fires this event when a page file cannot be loaded. Reload once to get the new version; if a reload was just
 * done, let the error reach the error page instead.
 */
export function installStaleVersionHandler(): () => void {
  const onPreloadError = (event: Event) => {
    if (reloadForNewVersion()) event.preventDefault();
  };
  window.addEventListener('vite:preloadError', onPreloadError);

  return () => window.removeEventListener('vite:preloadError', onPreloadError);
}
