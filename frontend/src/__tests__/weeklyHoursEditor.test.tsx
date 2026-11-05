// @vitest-environment jsdom
import { useState } from 'react';
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

import { WeeklyHoursEditor } from '../components/shared/WeeklyHoursEditor';
import { buildWeek, isUniformWeek, weekWithSameTimes } from '../lib/businessHours';
import type { BusinessHour } from '../types';

afterEach(cleanup);

function Harness({ initial, onWeek }: { initial: BusinessHour[]; onWeek?: (week: BusinessHour[]) => void }) {
  const [week, setWeek] = useState(initial);
  return (
    <WeeklyHoursEditor
      value={week}
      onChange={(next) => {
        setWeek(next);
        onWeek?.(next);
      }}
    />
  );
}

const sameWeek = () => buildWeek([], { open: '10:00', close: '23:00' });
const mixedWeek = () =>
  buildWeek([
    { day_of_week: 1, open_time: '10:00:00', close_time: '22:00:00', is_closed: false },
    { day_of_week: 2, open_time: '12:00:00', close_time: '23:00:00', is_closed: false },
    { day_of_week: 3, open_time: '12:00:00', close_time: '23:00:00', is_closed: true },
  ]);

describe('week helpers', () => {
  it('knows when one timing covers the whole week', () => {
    expect(isUniformWeek(sameWeek())).toBe(true);
    expect(isUniformWeek(mixedWeek())).toBe(false);
    const withClosedDay = sameWeek().map((d, i) => (i === 0 ? { ...d, is_closed: true } : d));
    expect(isUniformWeek(withClosedDay)).toBe(false);
  });

  it('applies one timing to all seven days and opens them', () => {
    const week = weekWithSameTimes(mixedWeek(), '09:00:00', '21:00:00');
    expect(week).toHaveLength(7);
    expect(week.every((d) => !d.is_closed && d.open_time === '09:00:00' && d.close_time === '21:00:00')).toBe(true);
  });
});

describe('WeeklyHoursEditor', () => {
  it('shows a single timing for the whole week when every day is the same', () => {
    render(<Harness initial={sameWeek()} />);
    expect((screen.getByLabelText('My timings are different on different days') as HTMLInputElement).checked).toBe(false);
    expect(screen.getByTestId('same-hours-row')).toBeTruthy();
    expect(screen.queryByLabelText('Monday opening time')).toBeNull();
    expect((screen.getByLabelText('Opening time for every day') as HTMLInputElement).value).toBe('10:00');
  });

  it('editing the single timing changes every day', () => {
    let latest: BusinessHour[] = [];
    render(<Harness initial={sameWeek()} onWeek={(w) => (latest = w)} />);
    fireEvent.change(screen.getByLabelText('Opening time for every day'), { target: { value: '08:30' } });
    fireEvent.change(screen.getByLabelText('Closing time for every day'), { target: { value: '22:15' } });
    expect(latest).toHaveLength(7);
    expect(latest.every((d) => d.open_time === '08:30:00' && d.close_time === '22:15:00' && !d.is_closed)).toBe(true);
  });

  it('shows the day-by-day list when the saved days differ', () => {
    render(<Harness initial={mixedWeek()} />);
    expect((screen.getByLabelText('My timings are different on different days') as HTMLInputElement).checked).toBe(true);
    expect(screen.getByLabelText('Monday opening time')).toBeTruthy();
    expect(screen.queryByTestId('same-hours-row')).toBeNull();
  });

  it('ticking the box reveals the per-day rows; unticking goes back to one timing', () => {
    let latest: BusinessHour[] = [];
    render(<Harness initial={sameWeek()} onWeek={(w) => (latest = w)} />);
    const box = screen.getByLabelText('My timings are different on different days');
    fireEvent.click(box);
    expect(screen.getByLabelText('Monday opening time')).toBeTruthy();
    expect(screen.queryByTestId('same-hours-row')).toBeNull();

    fireEvent.change(screen.getByLabelText('Tuesday opening time'), { target: { value: '15:00' } });
    fireEvent.click(box);
    expect(screen.getByTestId('same-hours-row')).toBeTruthy();
    // back to one timing: the first open day's times for every day
    expect(latest.every((d) => d.open_time === '10:00:00' && !d.is_closed)).toBe(true);
  });
});
