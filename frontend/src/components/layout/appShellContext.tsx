import { createContext, useContext } from 'react';

export const AppShellContext = createContext(false);

/** True while the shell shows the wallet banner at the top of every page, so a page does not repeat the same warning. */
export const TopWalletBannerContext = createContext(false);

export function useInAppShell(): boolean {
  return useContext(AppShellContext);
}
