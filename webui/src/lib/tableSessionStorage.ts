export type TableSessionCredential = { sessionId: string; token: string }

function key(slug: string, table: string) {
  return `orderpilot:dinein-session:${slug}:${table}`
}

export function getTableSessionCredential(slug: string, table: string): TableSessionCredential | null {
  try {
    const raw = window.localStorage.getItem(key(slug, table))
    if (!raw) return null
    const parsed = JSON.parse(raw)
    return typeof parsed?.sessionId === "string" && typeof parsed?.token === "string"
      ? { sessionId: parsed.sessionId, token: parsed.token }
      : null
  } catch {
    return null
  }
}

export function saveTableSessionCredential(slug: string, table: string, sessionId: string, token: string) {
  window.localStorage.setItem(key(slug, table), JSON.stringify({ sessionId, token }))
}

export function clearTableSessionCredential(slug: string, table: string) {
  window.localStorage.removeItem(key(slug, table))
}
