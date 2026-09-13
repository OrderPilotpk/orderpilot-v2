import { create } from 'zustand';
import { format, startOfDay, endOfDay, subDays, startOfMonth } from 'date-fns';

export type DateFilterPreset = 'all' | 'today' | 'yesterday' | '7days' | '30days' | 'thisMonth' | 'custom';

interface DateFilterState {
  preset: DateFilterPreset;
  startDate: string | null; // ISO YYYY-MM-DD or full timestamp
  endDate: string | null;
  setPreset: (preset: DateFilterPreset) => void;
  setCustomRange: (start: string, end: string) => void;
  resetFilter: () => void;
  isDateInFilter: (dateInput: string | Date) => boolean;
  getDisplayLabel: () => string;
}

const getPresetDates = (preset: DateFilterPreset): { startDate: string | null; endDate: string | null } => {
  const now = new Date();
  switch (preset) {
    case 'today': {
      const todayStr = format(now, 'yyyy-MM-dd');
      return { startDate: todayStr, endDate: todayStr };
    }
    case 'yesterday': {
      const yestStr = format(subDays(now, 1), 'yyyy-MM-dd');
      return { startDate: yestStr, endDate: yestStr };
    }
    case '7days': {
      return {
        startDate: format(subDays(now, 6), 'yyyy-MM-dd'),
        endDate: format(now, 'yyyy-MM-dd'),
      };
    }
    case '30days': {
      return {
        startDate: format(subDays(now, 29), 'yyyy-MM-dd'),
        endDate: format(now, 'yyyy-MM-dd'),
      };
    }
    case 'thisMonth': {
      return {
        startDate: format(startOfMonth(now), 'yyyy-MM-dd'),
        endDate: format(now, 'yyyy-MM-dd'),
      };
    }
    case 'all':
    default:
      return { startDate: null, endDate: null };
  }
};

export const useDateFilterStore = create<DateFilterState>((set, get) => {
  const initialPreset: DateFilterPreset = 'all';
  const initialRange = getPresetDates(initialPreset);

  return {
    preset: initialPreset,
    startDate: initialRange.startDate,
    endDate: initialRange.endDate,

    setPreset: (preset) => {
      if (preset === 'custom') {
        const todayStr = format(new Date(), 'yyyy-MM-dd');
        set({ preset: 'custom', startDate: todayStr, endDate: todayStr });
        return;
      }
      const range = getPresetDates(preset);
      set({ preset, startDate: range.startDate, endDate: range.endDate });
    },

    setCustomRange: (start, end) => {
      set({
        preset: 'custom',
        startDate: start || null,
        endDate: end || null,
      });
    },

    resetFilter: () => {
      set({
        preset: 'all',
        startDate: null,
        endDate: null,
      });
    },

    isDateInFilter: (dateInput) => {
      const { startDate, endDate } = get();
      if (!startDate && !endDate) return true;

      try {
        const targetDate = new Date(dateInput);
        if (isNaN(targetDate.getTime())) return true;

        if (startDate) {
          const start = startOfDay(new Date(startDate));
          if (targetDate < start) return false;
        }

        if (endDate) {
          const end = endOfDay(new Date(endDate));
          if (targetDate > end) return false;
        }

        return true;
      } catch {
        return true;
      }
    },

    getDisplayLabel: () => {
      const { preset, startDate, endDate } = get();
      if (preset === 'all' || (!startDate && !endDate)) {
        return format(new Date(), 'MMM d, yyyy'); // Default current date badge
      }

      if (startDate && endDate && startDate === endDate) {
        return format(new Date(startDate), 'MMM d, yyyy');
      }

      if (startDate && endDate) {
        const startFormatted = format(new Date(startDate), 'MMM d');
        const endFormatted = format(new Date(endDate), 'MMM d, yyyy');
        return `${startFormatted} - ${endFormatted}`;
      }

      if (startDate) {
        return `From ${format(new Date(startDate), 'MMM d, yyyy')}`;
      }

      if (endDate) {
        return `Until ${format(new Date(endDate), 'MMM d, yyyy')}`;
      }

      return format(new Date(), 'MMM d, yyyy');
    },
  };
});
