import { createContext, useContext } from 'react';

export const AppShellContext = createContext(false);

export function useInAppShell(): boolean {
  return useContext(AppShellContext);
}
