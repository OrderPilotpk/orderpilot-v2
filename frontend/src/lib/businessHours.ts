import type { BusinessHour } from '../types';

/** Monday first, the way a restaurant thinks about a week. day_of_week uses 0 = Sunday, like the backend. */
export const WEEK_DAYS: ReadonlyArray<{ key: number; label: string; short: string }> = [
  { key: 1, label: 'Monday', short: 'Mon' },
  { key: 2, label: 'Tuesday', short: 'Tue' },
  { key: 3, label: 'Wednesday', short: 'Wed' },
  { key: 4, label: 'Thursday', short: 'Thu' },
  { key: 5, label: 'Friday', short: 'Fri' },
  { key: 6, label: 'Saturday', short: 'Sat' },
  { key: 0, label: 'Sunday', short: 'Sun' },
];

export const DEFAULT_OPEN_TIME = '12:00:00';
export const DEFAULT_CLOSE_TIME = '00:00:00';

/** "9:30", "09:30" or "09:30:00" become "09:30" (what a time input shows); anything else is empty. */
export function toInputTime(value?: string | null): string {
  const match = /^(\d{1,2}):(\d{2})(?::\d{2})?$/.exec(String(value ?? '').trim());
  if (!match) return '';
  const hours = Number(match[1]);
  const minutes = Number(match[2]);
  if (hours > 23 || minutes > 59) return '';

  return `${String(hours).padStart(2, '0')}:${match[2]}`;
}

/** "09:30" becomes "09:30:00", the format the backend stores. */
export function toServerTime(value: string): string {
  const input = toInputTime(value);

  return input ? `${input}:00` : '';
}

function orderedFromKey(rows: BusinessHour[]): BusinessHour[] {
  return WEEK_DAYS.map((day) => rows.find((row) => Number(row.day_of_week) === day.key) as BusinessHour);
}

/**
 * Seven rows, Monday to Sunday, from whatever the server has:
 * - saved rows are used as they are; a day with no row is closed (the backend treats it the same way);
 * - no rows but one legacy opening/closing pair: every day is open with that pair;
 * - nothing at all: every day open with the default times.
 */
export function buildWeek(
  hours?: BusinessHour[] | null,
  legacy?: { open?: string | null; close?: string | null }
): BusinessHour[] {
  const rows = (hours ?? []).filter((row) => row && Number.isInteger(Number(row.day_of_week)));
  const openFallback = toServerTime(legacy?.open ?? '') || DEFAULT_OPEN_TIME;
  const closeFallback = toServerTime(legacy?.close ?? '') || DEFAULT_CLOSE_TIME;

  if (rows.length === 0) {
    return WEEK_DAYS.map((day) => ({ day_of_week: day.key, open_time: openFallback, close_time: closeFallback, is_closed: false }));
  }

  return orderedFromKey(rows).map((row, index) =>
    row
      ? {
          day_of_week: WEEK_DAYS[index].key,
          open_time: toServerTime(row.open_time) || DEFAULT_OPEN_TIME,
          close_time: toServerTime(row.close_time) || DEFAULT_CLOSE_TIME,
          is_closed: Boolean(row.is_closed),
        }
      : { day_of_week: WEEK_DAYS[index].key, open_time: DEFAULT_OPEN_TIME, close_time: DEFAULT_CLOSE_TIME, is_closed: true }
  );
}

export function hasOpenDay(week: BusinessHour[]): boolean {
  return week.some((day) => !day.is_closed);
}

/** Every open day needs an opening and a closing time. */
export function weekProblem(week: BusinessHour[]): string | null {
  if (!hasOpenDay(week)) return 'Choose at least one day when you are open.';
  const incomplete = week.find((day) => !day.is_closed && (!toInputTime(day.open_time) || !toInputTime(day.close_time)));
  if (incomplete) {
    const label = WEEK_DAYS.find((d) => d.key === Number(incomplete.day_of_week))?.label ?? 'A day';

    return `${label} needs an opening and a closing time.`;
  }

  return null;
}

export function sameWeek(a: BusinessHour[], b: BusinessHour[]): boolean {
  return JSON.stringify(buildWeek(a)) === JSON.stringify(buildWeek(b));
}

/** True when every day is open with the same opening and closing time (one timing is enough for the whole week). */
export function isUniformWeek(week: BusinessHour[]): boolean {
  if (week.length === 0 || week.some((day) => day.is_closed)) return false;
  const [first] = week;

  return week.every((day) => day.open_time === first.open_time && day.close_time === first.close_time);
}

/** The same opening and closing time on all seven days, every day open. */
export function weekWithSameTimes(week: BusinessHour[], openTime: string, closeTime: string): BusinessHour[] {
  return week.map((day) => ({ ...day, open_time: openTime, close_time: closeTime, is_closed: false }));
}
