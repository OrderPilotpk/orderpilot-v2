/** Shared classes of the Restaurants directory tables: a real table from xl up, a stack of labelled cards below it (no sideways scrolling on phones). */
export const directoryTableClass = 'w-full text-left text-sm max-xl:block xl:min-w-[52rem]';
export const directoryHeadClass = 'bg-slate-50 text-xs text-slate-500 max-xl:sr-only';
export const directoryBodyClass = 'divide-y divide-slate-100 max-xl:block';
export const directoryRowClass = 'cursor-pointer hover:bg-slate-50 max-xl:block max-xl:space-y-1 max-xl:p-3';
export const directoryCellClass =
  'px-3 py-3 align-top max-xl:block max-xl:px-0 max-xl:py-1 before:mb-0.5 before:hidden before:text-[11px] before:font-medium before:uppercase before:tracking-wide before:text-slate-400 before:content-[attr(data-label)] max-xl:before:block';
