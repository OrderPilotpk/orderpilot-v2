import type { QueryClient, QueryKey } from '@tanstack/react-query';

/** What every cached list under a key held before an optimistic change, so a refused change can be put back exactly. */
export type ListSnapshot = Array<[QueryKey, unknown]>;

/**
 * Changes one row, at once, in every cached list under `prefix` (for example a switch on a menu row), before the server answers.
 * Running fetches for those lists are cancelled first so an older answer cannot overwrite the change. Returns the previous lists.
 */
export async function patchCachedRow<T extends { id: string }>(
  queryClient: QueryClient,
  prefix: QueryKey,
  id: string,
  patch: (row: T) => T,
): Promise<ListSnapshot> {
  await queryClient.cancelQueries({ queryKey: prefix });
  const snapshot = queryClient.getQueriesData({ queryKey: prefix });
  queryClient.setQueriesData({ queryKey: prefix }, (old: unknown) =>
    Array.isArray(old) ? old.map((row: T) => (row && row.id === id ? patch(row) : row)) : old,
  );
  return snapshot;
}

/** Puts back what `patchCachedRow` changed (the server refused or could not be reached). */
export function restoreCachedLists(queryClient: QueryClient, snapshot: ListSnapshot | undefined): void {
  snapshot?.forEach(([key, data]) => queryClient.setQueryData(key, data));
}
