import React from 'react';
import { Calendar, Filter, Menu } from 'lucide-react';
import { BusinessType } from '../mock/mockAdminData';

interface AdminHeaderProps {
  title: string;
  subtitle?: string;
  onMobileMenuToggle?: () => void;
  // Controls
  dateRange?: string;
  onDateRangeChange?: (range: string) => void;
  selectedType?: BusinessType | 'all';
  onTypeChange?: (type: BusinessType | 'all') => void;
  primaryAction?: React.ReactNode;
}

const selectClass =
  'min-h-11 sm:min-h-10 rounded-lg border border-line-strong bg-paper pl-9 pr-8 text-sm font-medium text-ink focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30';

/** A SuperAdmin page title: one heading, one plain sentence of purpose, and the page's own controls on the right. */
export function AdminHeader({
  title,
  subtitle,
  onMobileMenuToggle,
  dateRange,
  onDateRangeChange,
  selectedType,
  onTypeChange,
  primaryAction,
}: AdminHeaderProps) {
  return (
    <div className="mb-6 flex flex-col justify-between gap-4 border-b border-line pb-4 sm:flex-row sm:items-center">
      <div className="flex items-center gap-3">
        {onMobileMenuToggle && (
          <button
            type="button"
            onClick={onMobileMenuToggle}
            aria-label="Open menu"
            className="flex h-11 w-11 items-center justify-center rounded-lg border border-line text-ink hover:bg-counter lg:hidden"
          >
            <Menu className="h-5 w-5" />
          </button>
        )}
        <div>
          <h1 className="text-2xl font-semibold tracking-tight text-ink">{title}</h1>
          {subtitle && <p className="mt-0.5 text-sm text-ink-muted">{subtitle}</p>}
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2.5">
        {onDateRangeChange && (
          <label className="relative">
            <span className="sr-only">Period</span>
            <Calendar className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
            <select value={dateRange || 'last_30'} onChange={(e) => onDateRangeChange(e.target.value)} className={selectClass}>
              <option value="today">Today</option>
              <option value="last_7">Last 7 days</option>
              <option value="last_30">Last 30 days</option>
              <option value="custom">Custom range</option>
            </select>
          </label>
        )}

        {onTypeChange && (
          <label className="relative">
            <span className="sr-only">Business type</span>
            <Filter className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
            <select value={selectedType || 'all'} onChange={(e) => onTypeChange(e.target.value as BusinessType | 'all')} className={selectClass}>
              <option value="all">All business types</option>
              <option value="restaurant">Restaurant</option>
              <option value="salon">Salon</option>
              <option value="clinic">Clinic</option>
              <option value="ecommerce">Ecommerce</option>
              <option value="agency">Agency</option>
              <option value="other">Other</option>
            </select>
          </label>
        )}

        {primaryAction}
      </div>
    </div>
  );
}
