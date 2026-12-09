import { useSyncExternalStore } from 'react';

/**
 * No read endpoint reports the rollout control, so it is learned from the first refused mutation (409 SUBSCRIPTION_SERVICING_DISABLED) and
 * remembered for the page's lifetime: every mutating control is then disabled and a banner explains it. "Check again" clears it; the
 * next attempt sets it again if the server still refuses.
 */
let disabled = false;
const listeners = new Set<() => void>();
const emit = () => listeners.forEach((l) => l());

export const servicingStore = {
  markDisabled() { if (!disabled) { disabled = true; emit(); } },
  reset() { if (disabled) { disabled = false; emit(); } },
  get: () => disabled,
};

export const useServicingDisabled = (): boolean =>
  useSyncExternalStore((cb) => { listeners.add(cb); return () => { listeners.delete(cb); }; }, servicingStore.get, servicingStore.get);
