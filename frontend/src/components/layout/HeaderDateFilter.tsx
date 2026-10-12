import { useState, useRef, useEffect } from 'react';
import { Calendar, ChevronDown, Check, RotateCcw } from 'lucide-react';
import { useLocation } from 'react-router-dom';
import { useDateFilterStore, DateFilterPreset, DateFilterScope } from '../../store/dateFilter.store';
import { cn } from '../../lib/utils';

export function HeaderDateFilter() {
  const location = useLocation();
  const isDashboard = location.pathname === '/' || location.pathname === '/dashboard';
  const isAnalytics = location.pathname.startsWith('/analytics');
  const scope: DateFilterScope = isAnalytics ? 'analytics' : 'orders';

  if (isDashboard) {
    return null;
  }

  const {
    getFilter,
    setPreset,
    setCustomRange,
    resetFilter,
    getDisplayLabel,
    getCompactDisplayLabel,
    setActiveScope,
  } = useDateFilterStore();

  useEffect(() => {
    setActiveScope(scope);
  }, [scope, setActiveScope]);

  const activeFilter = getFilter(scope);
  const preset = activeFilter.preset;
  const startDate = activeFilter.startDate;
  const endDate = activeFilter.endDate;

  const [isOpen, setIsOpen] = useState(false);
  const [customStart, setCustomStart] = useState(startDate || '');
  const [customEnd, setCustomEnd] = useState(endDate || '');
  const popoverRef = useRef<HTMLDivElement>(null);

  // Sync custom inputs when active filter dates change
  useEffect(() => {
    setCustomStart(startDate || '');
    setCustomEnd(endDate || '');
  }, [startDate, endDate]);

  // Close dropdown on click outside
  useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
      if (popoverRef.current && !popoverRef.current.contains(event.target as Node)) {
        setIsOpen(false);
      }
    };
    if (isOpen) {
      document.addEventListener('mousedown', handleClickOutside);
    }
    return () => {
      document.removeEventListener('mousedown', handleClickOutside);
    };
  }, [isOpen]);

  const handleSelectPreset = (p: DateFilterPreset) => {
    setPreset(p, scope);
    if (p !== 'custom') {
      setIsOpen(false);
    }
  };

  const handleApplyCustom = (e: React.FormEvent) => {
    e.preventDefault();
    if (customStart && customEnd) {
      const start = customStart <= customEnd ? customStart : customEnd;
      const end = customStart <= customEnd ? customEnd : customStart;
      setCustomRange(start, end, scope);
      setIsOpen(false);
    }
  };

  const presetsList: { id: DateFilterPreset; label: string }[] = [
    { id: 'today', label: 'Today' },
    { id: 'yesterday', label: 'Yesterday' },
    { id: '7days', label: 'Last 7 Days' },
    { id: '30days', label: 'Last 30 Days' },
    { id: 'thisMonth', label: 'This Month' },
    { id: 'all', label: 'All Dates' },
    { id: 'custom', label: 'Custom Range...' },
  ];

  const isCustomOrNonToday = preset !== 'today' && preset !== 'all';

  return (
    <div className="relative" ref={popoverRef}>
      {/* Date Filter Button */}
      <button
        type="button"
        onClick={() => setIsOpen(!isOpen)}
        className={cn(
          'flex items-center gap-1.5 sm:gap-2 px-2 sm:px-3 py-1.5 rounded-lg border text-xs font-semibold transition-all duration-150 shadow-xs shrink-0',
          isCustomOrNonToday
            ? 'bg-brand-primary-light/40 border-brand-primary/40 text-brand-primary hover:bg-brand-primary-light/60'
            : 'bg-brand-bg border-brand-border text-brand-slate hover:bg-slate-100 hover:border-brand-border-dark'
        )}
        title={isAnalytics ? 'Filter Analytics by Date Range' : 'Filter Orders by Date Range'}
      >
        <Calendar className={cn('w-3.5 h-3.5 shrink-0', isCustomOrNonToday ? 'text-brand-primary' : 'text-brand-muted')} />
        <span className="hidden sm:inline">{getDisplayLabel(scope)}</span>
        <span className="sm:hidden">{getCompactDisplayLabel(scope)}</span>
        <ChevronDown className={cn('w-3 h-3 shrink-0 transition-transform', isOpen && 'rotate-180')} />
      </button>

      {/* Popover Dropdown */}
      {isOpen && (
        <div className="absolute left-0 sm:left-auto sm:right-0 mt-2 w-72 max-w-[calc(100vw-2.5rem)] bg-white rounded-xl shadow-modal border border-brand-border z-50 p-3.5 animate-in fade-in zoom-in-95 duration-100">
          <div className="flex items-center justify-between pb-2.5 mb-2.5 border-b border-brand-border">
            <div className="flex items-center gap-1.5">
              <span className="text-xs font-bold text-brand-navy">
                {isAnalytics ? 'Analytics Date Range' : 'Orders Date Range'}
              </span>
              <span className="text-[10px] uppercase font-bold tracking-wider px-1.5 py-0.5 rounded bg-slate-100 text-brand-muted">
                {scope}
              </span>
            </div>
            {preset !== 'today' && (
              <button
                type="button"
                onClick={() => {
                  resetFilter(scope, 'today');
                  setIsOpen(false);
                }}
                className="flex items-center gap-1 text-[11px] font-semibold text-brand-muted hover:text-brand-navy"
                title="Reset back to Today"
              >
                <RotateCcw className="w-3 h-3" />
                Reset
              </button>
            )}
          </div>

          {/* Quick Presets */}
          <div className="grid grid-cols-2 gap-1.5 mb-3">
            {presetsList.map((item) => (
              <button
                key={item.id}
                type="button"
                onClick={() => handleSelectPreset(item.id)}
                className={cn(
                  'flex items-center justify-between px-2.5 py-1.5 rounded-lg text-xs font-medium transition-colors text-left',
                  preset === item.id
                    ? 'bg-brand-navy text-white font-bold'
                    : 'bg-brand-bg text-brand-slate hover:bg-slate-200/60'
                )}
              >
                <span>{item.label}</span>
                {preset === item.id && <Check className="w-3.5 h-3.5 text-white shrink-0" />}
              </button>
            ))}
          </div>

          {/* Custom Date Inputs (when preset === 'custom') */}
          {preset === 'custom' && (
            <form onSubmit={handleApplyCustom} className="pt-2 border-t border-brand-border/60 space-y-2.5">
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block text-[10px] font-bold uppercase text-brand-muted mb-1">
                    Start Date
                  </label>
                  <input
                    type="date"
                    value={customStart}
                    onChange={(e) => setCustomStart(e.target.value)}
                    className="w-full px-2 py-1 rounded-md border border-brand-border text-xs text-brand-navy focus:outline-none focus:border-brand-primary"
                    required
                  />
                </div>
                <div>
                  <label className="block text-[10px] font-bold uppercase text-brand-muted mb-1">
                    End Date
                  </label>
                  <input
                    type="date"
                    value={customEnd}
                    onChange={(e) => setCustomEnd(e.target.value)}
                    className="w-full px-2 py-1 rounded-md border border-brand-border text-xs text-brand-navy focus:outline-none focus:border-brand-primary"
                    required
                  />
                </div>
              </div>

              <button
                type="submit"
                className="w-full py-1.5 rounded-lg bg-brand-primary text-white font-bold text-xs hover:bg-brand-primary-dark transition-colors"
              >
                Apply Range
              </button>
            </form>
          )}
        </div>
      )}
    </div>
  );
}
