import { useSyncExternalStore } from 'react';

/**
 * Which chat alerts the owner dismissed (kept for the browser session). One shared place, so a Dismiss pressed on the Home list also
 * clears the yellow alert strip and the sound, and the other way round.
 */
export const DISMISSED_CHATS_KEY = 'orderpilot_dismissed_chat_alerts';

const listeners = new Set<() => void>();
let lastRaw: string | null | undefined;
let lastSet: ReadonlySet<string> = new Set();

function snapshot(): ReadonlySet<string> {
  let raw: string | null = null;
  try {
    raw = sessionStorage.getItem(DISMISSED_CHATS_KEY);
  } catch {
    // no storage: nothing is remembered
  }
  if (raw !== lastRaw) {
    lastRaw = raw;
    try {
      lastSet = new Set<string>(JSON.parse(raw || '[]'));
    } catch {
      lastSet = new Set();
    }
  }

  return lastSet;
}

function write(keys: Set<string>) {
  try {
    sessionStorage.setItem(DISMISSED_CHATS_KEY, JSON.stringify([...keys]));
  } catch {
    // ignore
  }
  listeners.forEach((listener) => listener());
}

export function dismissChatKeys(keys: string[]) {
  write(new Set([...snapshot(), ...keys]));
}

/** Forget the dismissals that no longer apply (the chat moved on), so the same thing alerts again if it happens later. */
export function keepDismissed(stillApplies: (key: string) => boolean) {
  const current = snapshot();
  const next = new Set([...current].filter(stillApplies));
  if (next.size !== current.size) write(next);
}

export function useDismissedChats(): ReadonlySet<string> {
  return useSyncExternalStore(
    (listener) => {
      listeners.add(listener);

      return () => listeners.delete(listener);
    },
    snapshot,
    snapshot
  );
}
