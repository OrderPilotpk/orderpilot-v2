import { describe, it, expect } from 'vitest';
import { buildWeek, hasOpenDay, sameWeek, toInputTime, toServerTime, weekProblem, WEEK_DAYS } from '../lib/businessHours';

describe('business hours helpers', () => {
  it('turns server times into what a time box shows, and back', () => {
    expect(toInputTime('09:30:00')).toBe('09:30');
    expect(toInputTime('9:30')).toBe('09:30');
    expect(toInputTime('00:00:00')).toBe('00:00');
    expect(toInputTime('25:00')).toBe('');
    expect(toInputTime('noon')).toBe('');
    expect(toInputTime(null)).toBe('');
    expect(toServerTime('23:15')).toBe('23:15:00');
    expect(toServerTime('')).toBe('');
  });

  it('lists the week Monday first', () => {
    expect(WEEK_DAYS.map((d) => d.key)).toEqual([1, 2, 3, 4, 5, 6, 0]);
  });

  it('with nothing saved gives seven open days with the default times', () => {
    const week = buildWeek([]);

    expect(week.map((d) => d.day_of_week)).toEqual([1, 2, 3, 4, 5, 6, 0]);
    expect(week.every((d) => !d.is_closed && d.open_time === '12:00:00' && d.close_time === '00:00:00')).toBe(true);
  });

  it('with only an old opening and closing pair opens every day with that pair', () => {
    const week = buildWeek(undefined, { open: '09:00', close: '23:00' });

    expect(week.every((d) => !d.is_closed && d.open_time === '09:00:00' && d.close_time === '23:00:00')).toBe(true);
  });

  it('keeps saved rows as they are and treats a missing day as closed, like the backend', () => {
    const week = buildWeek([
      { day_of_week: 1, open_time: '10:00:00', close_time: '22:00:00', is_closed: false },
      { day_of_week: 5, open_time: '14:00:00', close_time: '23:00:00', is_closed: false },
      { day_of_week: 0, open_time: '10:00:00', close_time: '22:00:00', is_closed: true },
    ]);
    const day = (key: number) => week.find((d) => d.day_of_week === key)!;

    expect(day(1)).toMatchObject({ is_closed: false, open_time: '10:00:00' });
    expect(day(5)).toMatchObject({ is_closed: false, open_time: '14:00:00', close_time: '23:00:00' });
    expect(day(0).is_closed).toBe(true);
    expect(day(2).is_closed).toBe(true);
  });

  it('reports a week with no open day or an open day without times', () => {
    const closed = buildWeek([]).map((d) => ({ ...d, is_closed: true }));
    expect(hasOpenDay(closed)).toBe(false);
    expect(weekProblem(closed)).toMatch(/at least one day/i);

    const noTime = buildWeek([]).map((d, i) => (i === 2 ? { ...d, open_time: '' } : d));
    expect(weekProblem(noTime)).toMatch(/Wednesday needs an opening and a closing time/);

    expect(weekProblem(buildWeek([]))).toBeNull();
  });

  it('compares weeks ignoring row order and time format', () => {
    const a = buildWeek([{ day_of_week: 1, open_time: '10:00', close_time: '22:00', is_closed: false }]);
    const b = buildWeek([{ day_of_week: 1, open_time: '10:00:00', close_time: '22:00:00', is_closed: false }]);

    expect(sameWeek(a, b)).toBe(true);
    expect(sameWeek(a, buildWeek([]))).toBe(false);
  });
});
