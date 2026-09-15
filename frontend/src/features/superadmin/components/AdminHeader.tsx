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
    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-brand-border/60 mb-6">
      <div className="flex items-center gap-3">
        {onMobileMenuToggle && (
          <button
            onClick={onMobileMenuToggle}
            className="lg:hidden p-2 rounded-lg text-brand-slate hover:bg-brand-bg border border-brand-border"
          >
            <Menu className="w-5 h-5" />
          </button>
        )}
        <div>
          <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-brand-navy">{title}</h1>
          {subtitle && <p className="text-xs sm:text-sm text-brand-muted mt-0.5 font-normal">{subtitle}</p>}
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2.5 sm:gap-3">
        {/* Date Range Selector */}
        {onDateRangeChange && (
          <div className="flex items-center gap-1.5 bg-white border border-brand-border rounded-lg px-2.5 py-1.5 text-xs text-brand-navy shadow-xs">
            <Calendar className="w-3.5 h-3.5 text-brand-muted" />
            <select
              value={dateRange || 'last_30'}
              onChange={(e) => onDateRangeChange(e.target.value)}
              className="bg-transparent font-medium focus:outline-none cursor-pointer text-xs"
            >
              <option value="today">Today</option>
              <option value="last_7">Last 7 Days</option>
              <option value="last_30">Last 30 Days</option>
              <option value="custom">Custom Range</option>
            </select>
          </div>
        )}

        {/* Business Type Filter */}
        {onTypeChange && (
          <div className="flex items-center gap-1.5 bg-white border border-brand-border rounded-lg px-2.5 py-1.5 text-xs text-brand-navy shadow-xs">
            <Filter className="w-3.5 h-3.5 text-brand-muted" />
            <select
              value={selectedType || 'all'}
              onChange={(e) => onTypeChange(e.target.value as BusinessType | 'all')}
              className="bg-transparent font-medium focus:outline-none cursor-pointer text-xs capitalize"
            >
              <option value="all">All Business Types</option>
              <option value="restaurant">Restaurant</option>
              <option value="salon">Salon</option>
              <option value="clinic">Clinic</option>
              <option value="ecommerce">Ecommerce</option>
              <option value="agency">Agency</option>
              <option value="other">Other</option>
            </select>
          </div>
        )}

        {/* Primary Page Action Button */}
        {primaryAction}
      </div>
    </div>
  );
}
