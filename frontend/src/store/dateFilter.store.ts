import { create } from 'zustand';
import { format, startOfDay, endOfDay, subDays, startOfMonth } from 'date-fns';

export type DateFilterPreset = 'all' | 'today' | 'yesterday' | '7days' | '30days' | 'thisMonth' | 'custom';
export type DateFilterScope = 'orders' | 'analytics' | 'customers';

export interface DateRangeFilter {
  preset: DateFilterPreset;
  startDate: string | null; // ISO YYYY-MM-DD
  endDate: string | null;
}

interface DateFilterState {
  activeScope: DateFilterScope;
  ordersFilter: DateRangeFilter;
  analyticsFilter: DateRangeFilter;
  customersFilter: DateRangeFilter;

  // Direct backwards-compatible properties mirroring activeScope
  preset: DateFilterPreset;
  startDate: string | null;
  endDate: string | null;

  setActiveScope: (scope: DateFilterScope) => void;
  getFilter: (scope?: DateFilterScope) => DateRangeFilter;
  setPreset: (preset: DateFilterPreset, scope?: DateFilterScope) => void;
  setCustomRange: (start: string, end: string, scope?: DateFilterScope) => void;
  resetFilter: (scope?: DateFilterScope, resetTo?: DateFilterPreset) => void;
  isDateInFilter: (dateInput: string | Date, scope?: DateFilterScope) => boolean;
  getDisplayLabel: (scope?: DateFilterScope) => string;
  getCompactDisplayLabel: (scope?: DateFilterScope) => string;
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

const parseLocalDate = (dateStr: string): Date => {
  return new Date(`${dateStr}T00:00:00`);
};

const scopeKey = (scope: DateFilterScope): 'ordersFilter' | 'analyticsFilter' | 'customersFilter' =>
  scope === 'analytics' ? 'analyticsFilter' : scope === 'customers' ? 'customersFilter' : 'ordersFilter';

const defaultPresetForScope = (scope: DateFilterScope): DateFilterPreset =>
  scope === 'customers' ? 'thisMonth' : 'today';

export const useDateFilterStore = create<DateFilterState>((set, get) => {
  // Orders & Analytics default to 'today'; Customers defaults to 'thisMonth'
  const initialPreset: DateFilterPreset = 'today';
  const initialRange = getPresetDates(initialPreset);
  const initialCustomersRange = getPresetDates('thisMonth');

  const initialOrders: DateRangeFilter = {
    preset: initialPreset,
    startDate: initialRange.startDate,
    endDate: initialRange.endDate,
  };

  const initialAnalytics: DateRangeFilter = {
    preset: initialPreset,
    startDate: initialRange.startDate,
    endDate: initialRange.endDate,
  };

  const initialCustomers: DateRangeFilter = {
    preset: 'thisMonth',
    startDate: initialCustomersRange.startDate,
    endDate: initialCustomersRange.endDate,
  };

  return {
    activeScope: 'orders',
    ordersFilter: initialOrders,
    analyticsFilter: initialAnalytics,
    customersFilter: initialCustomers,

    // Initial backwards-compatible values
    preset: initialOrders.preset,
    startDate: initialOrders.startDate,
    endDate: initialOrders.endDate,

    setActiveScope: (scope: DateFilterScope) => {
      const current = get()[scopeKey(scope)];
      set({
        activeScope: scope,
        preset: current.preset,
        startDate: current.startDate,
        endDate: current.endDate,
      });
    },

    getFilter: (scope?: DateFilterScope) => {
      const targetScope = scope || get().activeScope;
      return get()[scopeKey(targetScope)];
    },

    setPreset: (preset, scope) => {
      const targetScope = scope || get().activeScope;
      const todayStr = format(new Date(), 'yyyy-MM-dd');

      const range = preset === 'custom'
        ? { startDate: todayStr, endDate: todayStr }
        : getPresetDates(preset);

      const updatedFilter: DateRangeFilter = {
        preset,
        startDate: range.startDate,
        endDate: range.endDate,
      };

      const partialUpdate: Partial<DateFilterState> = {
        [scopeKey(targetScope)]: updatedFilter,
      };

      if (targetScope === get().activeScope) {
        partialUpdate.preset = updatedFilter.preset;
        partialUpdate.startDate = updatedFilter.startDate;
        partialUpdate.endDate = updatedFilter.endDate;
      }

      set(partialUpdate as DateFilterState);
    },

    setCustomRange: (start, end, scope) => {
      const targetScope = scope || get().activeScope;
      let validStart = start || null;
      let validEnd = end || null;
      if (validStart && validEnd && validStart > validEnd) {
        const temp = validStart;
        validStart = validEnd;
        validEnd = temp;
      }
      const updatedFilter: DateRangeFilter = {
        preset: 'custom',
        startDate: validStart,
        endDate: validEnd,
      };

      const partialUpdate: Partial<DateFilterState> = {
        [scopeKey(targetScope)]: updatedFilter,
      };

      if (targetScope === get().activeScope) {
        partialUpdate.preset = updatedFilter.preset;
        partialUpdate.startDate = updatedFilter.startDate;
        partialUpdate.endDate = updatedFilter.endDate;
      }

      set(partialUpdate as DateFilterState);
    },

    resetFilter: (scope, resetTo) => {
      const targetScope = scope || get().activeScope;
      const targetPreset = resetTo ?? defaultPresetForScope(targetScope);
      const range = getPresetDates(targetPreset);

      const updatedFilter: DateRangeFilter = {
        preset: targetPreset,
        startDate: range.startDate,
        endDate: range.endDate,
      };

      const partialUpdate: Partial<DateFilterState> = {
        [scopeKey(targetScope)]: updatedFilter,
      };

      if (targetScope === get().activeScope) {
        partialUpdate.preset = updatedFilter.preset;
        partialUpdate.startDate = updatedFilter.startDate;
        partialUpdate.endDate = updatedFilter.endDate;
      }

      set(partialUpdate as DateFilterState);
    },

    isDateInFilter: (dateInput, scope) => {
      const targetScope = scope || 'orders';
      const filter = get()[scopeKey(targetScope)];
      const { startDate, endDate, preset } = filter;

      if (preset === 'all' || (!startDate && !endDate)) return true;

      try {
        const targetDate = new Date(dateInput);
        if (isNaN(targetDate.getTime())) return true;

        if (startDate) {
          const start = startOfDay(parseLocalDate(startDate));
          if (targetDate < start) return false;
        }

        if (endDate) {
          const end = endOfDay(parseLocalDate(endDate));
          if (targetDate > end) return false;
        }

        return true;
      } catch {
        return true;
      }
    },

    getDisplayLabel: (scope) => {
      const targetScope = scope || get().activeScope;
      const { preset, startDate, endDate } = get()[scopeKey(targetScope)];

      if (preset === 'all' || (!startDate && !endDate)) {
        return 'All Dates';
      }

      if (preset === 'today') {
        return format(new Date(), 'MMM d, yyyy');
      }

      if (preset === 'yesterday' && startDate) {
        return `Yesterday (${format(parseLocalDate(startDate), 'MMM d')})`;
      }

      if (preset === '7days') {
        return 'Last 7 Days';
      }

      if (preset === '30days') {
        return 'Last 30 Days';
      }

      if (preset === 'thisMonth') {
        return 'This Month';
      }

      if (startDate && endDate && startDate === endDate) {
        return format(parseLocalDate(startDate), 'MMM d, yyyy');
      }

      if (startDate && endDate) {
        const startFormatted = format(parseLocalDate(startDate), 'MMM d');
        const endFormatted = format(parseLocalDate(endDate), 'MMM d, yyyy');
        return `${startFormatted} - ${endFormatted}`;
      }

      if (startDate) {
        return `From ${format(parseLocalDate(startDate), 'MMM d, yyyy')}`;
      }

      if (endDate) {
        return `Until ${format(parseLocalDate(endDate), 'MMM d, yyyy')}`;
      }

      return format(new Date(), 'MMM d, yyyy');
    },

    getCompactDisplayLabel: (scope) => {
      const targetScope = scope || get().activeScope;
      const { preset, startDate, endDate } = get()[scopeKey(targetScope)];

      if (preset === 'all' || (!startDate && !endDate)) {
        return 'All';
      }

      if (preset === 'today') {
        return format(new Date(), 'MMM d');
      }

      if (preset === 'yesterday') {
        return 'Yesterday';
      }

      if (preset === '7days') {
        return '7 Days';
      }

      if (preset === '30days') {
        return '30 Days';
      }

      if (preset === 'thisMonth') {
        return 'This Month';
      }

      if (startDate && endDate && startDate === endDate) {
        return format(parseLocalDate(startDate), 'MMM d');
      }

      if (startDate && endDate) {
        const startFormatted = format(parseLocalDate(startDate), 'MMM d');
        const endFormatted = format(parseLocalDate(endDate), 'MMM d');
        return `${startFormatted}-${endFormatted}`;
      }

      if (startDate) {
        return format(parseLocalDate(startDate), 'MMM d');
      }

      return format(new Date(), 'MMM d');
    },
  };
});
