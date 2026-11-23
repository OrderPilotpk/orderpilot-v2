import { useState } from 'react';
import type { BusinessHour } from '../../types';
import { Switch } from '../ui/switch';
import { WEEK_DAYS, isUniformWeek, toInputTime, toServerTime, weekProblem, weekWithSameTimes } from '../../lib/businessHours';

interface WeeklyHoursEditorProps {
  /** Seven rows, Monday to Sunday (see buildWeek). */
  value: BusinessHour[];
  onChange: (week: BusinessHour[]) => void;
}

/**
 * Which days a restaurant is open and from when to when, one row per day. The customer-facing bot and the
 * ordering rules read exactly this schedule: orders are refused while closed, and the bot answers "are you open?"
 * from it. A closing time earlier than the opening time means the restaurant closes after midnight.
 */
export function WeeklyHoursEditor({ value, onChange }: WeeklyHoursEditorProps) {
  // Until the owner ticks the box, follow the saved schedule: one timing for the whole week unless the days really differ.
  const [chosenDifferent, setChosenDifferent] = useState<boolean | null>(null);
  const differentDays = chosenDifferent ?? !isUniformWeek(value);

  const update = (dayKey: number, patch: Partial<BusinessHour>) =>
    onChange(value.map((row) => (Number(row.day_of_week) === dayKey ? { ...row, ...patch } : row)));

  const firstOpen = value.find((row) => !row.is_closed);
  const copyToAll = () => {
    if (!firstOpen) return;
    onChange(value.map((row) => (row.is_closed ? row : { ...row, open_time: firstOpen.open_time, close_time: firstOpen.close_time })));
  };
  const problem = weekProblem(value);

  const toggleDifferentDays = (different: boolean) => {
    setChosenDifferent(different);
    // Going back to one timing: every day opens with the first open day's times.
    if (!different && firstOpen) onChange(weekWithSameTimes(value, firstOpen.open_time, firstOpen.close_time));
  };
  const sameOpen = (firstOpen ?? value[0])?.open_time ?? '';
  const sameClose = (firstOpen ?? value[0])?.close_time ?? '';
  const updateAll = (patch: { open_time?: string; close_time?: string }) =>
    onChange(weekWithSameTimes(value, patch.open_time ?? sameOpen, patch.close_time ?? sameClose));

  const timeBox =
    'h-11 rounded-lg border border-line bg-paper px-2 text-base text-ink sm:h-9 sm:text-sm focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent';

  return (
    <div className="space-y-2" data-testid="weekly-hours-editor">
      <label className="flex min-h-11 cursor-pointer items-center gap-3 text-sm font-medium text-ink">
        <input
          type="checkbox"
          checked={differentDays}
          onChange={(e) => toggleDifferentDays(e.target.checked)}
          className="size-5 rounded border-line-strong text-accent focus:ring-accent"
        />
        My timings are different on different days
      </label>

      {!differentDays && (
        <div className="flex flex-wrap items-center gap-2 rounded-xl border border-line bg-paper px-3 py-3" data-testid="same-hours-row">
          <span className="text-sm font-medium text-ink">Every day</span>
          <input
            type="time"
            aria-label="Opening time for every day"
            value={toInputTime(sameOpen)}
            onChange={(e) => updateAll({ open_time: toServerTime(e.target.value) })}
            className={timeBox}
          />
          <span className="text-sm text-ink-muted">to</span>
          <input
            type="time"
            aria-label="Closing time for every day"
            value={toInputTime(sameClose)}
            onChange={(e) => updateAll({ close_time: toServerTime(e.target.value) })}
            className={timeBox}
          />
        </div>
      )}

      {differentDays && <ul className="divide-y divide-line rounded-xl border border-line bg-paper">
        {WEEK_DAYS.map((day) => {
          const row = value.find((r) => Number(r.day_of_week) === day.key);
          if (!row) return null;

          return (
            <li key={day.key} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5">
              <div className="flex w-32 items-center gap-2">
                <Switch
                  checked={!row.is_closed}
                  onCheckedChange={(open) => update(day.key, { is_closed: !open })}
                  aria-label={`Open on ${day.label}`}
                />
                <span className="text-sm font-medium text-ink">{day.label}</span>
              </div>

              {row.is_closed ? (
                <span className="text-sm text-ink-muted">Closed</span>
              ) : (
                <div className="flex items-center gap-2">
                  <input
                    type="time"
                    aria-label={`${day.label} opening time`}
                    value={toInputTime(row.open_time)}
                    onChange={(e) => update(day.key, { open_time: toServerTime(e.target.value) })}
                    className="h-11 rounded-lg border border-line bg-paper px-2 text-base text-ink sm:h-9 sm:text-sm focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
                  />
                  <span className="text-sm text-ink-muted">to</span>
                  <input
                    type="time"
                    aria-label={`${day.label} closing time`}
                    value={toInputTime(row.close_time)}
                    onChange={(e) => update(day.key, { close_time: toServerTime(e.target.value) })}
                    className="h-11 rounded-lg border border-line bg-paper px-2 text-base text-ink sm:h-9 sm:text-sm focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
                  />
                </div>
              )}
            </li>
          );
        })}
      </ul>}

      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-[11px] leading-snug text-ink-muted">
          Closing earlier than opening means you close after midnight (for example 12:00 PM to 2:00 AM).
        </p>
        {differentDays && (
          <button
            type="button"
            onClick={copyToAll}
            disabled={!firstOpen}
            className="text-[11px] font-semibold text-accent-strong hover:text-accent-strong disabled:text-ink-subtle"
          >
            Use the first open day&apos;s times for every open day
          </button>
        )}
      </div>

      {problem && (
        <p role="alert" className="text-xs font-medium text-danger">
          {problem}
        </p>
      )}
    </div>
  );
}
