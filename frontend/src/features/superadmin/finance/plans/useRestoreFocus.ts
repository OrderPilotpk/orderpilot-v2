import { useCallback, useRef } from 'react';

/**
 * Focus return for dialogs that are opened by state (a row button sets `action`) instead of a Radix `Trigger`. Radix Dialog cancels the
 * browser's own "return focus" and focuses its Trigger instead; without a Trigger, focus would drop to <body> on close and keyboard users
 * would lose their place in the table. `remember()` records the control that opened the dialog (ignoring focus that is already inside a
 * dialog, so editor -> publish keeps the original opener); `onCloseAutoFocus` puts focus back, or on `fallbackSelector` when the opener
 * is gone (for example the row was archived out of the filtered list).
 */
export function useRestoreFocus(fallbackSelector: string) {
  const opener = useRef<HTMLElement | null>(null);

  const remember = useCallback(() => {
    const active = document.activeElement as HTMLElement | null;
    if (active && active !== document.body && !active.closest('[role="dialog"]')) opener.current = active;
  }, []);

  const onCloseAutoFocus = useCallback((event: Event) => {
    event.preventDefault();
    const el = opener.current;
    const usable = el && el.isConnected && !(el as HTMLButtonElement).disabled ? el : null;
    (usable ?? document.querySelector<HTMLElement>(fallbackSelector))?.focus();
  }, [fallbackSelector]);

  return { remember, onCloseAutoFocus };
}
