import { Menu, Bell, Calendar, CheckCircle2 } from 'lucide-react';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { SearchInput } from '../shared/SearchInput';

export function Topbar() {
  const { toggleSidebar } = useUIStore();
  const { currentWorkspace, currentUser } = useWorkspaceStore();

  const formattedDate = new Intl.DateTimeFormat('en-US', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  }).format(new Date());

  return (
    <header className="sticky top-0 z-30 h-16 bg-white/95 backdrop-blur-sm border-b border-brand-border px-4 sm:px-6 flex items-center justify-between gap-4">
      {/* Left: Mobile Toggle & Search */}
      <div className="flex items-center gap-3 flex-1 max-w-lg">
        <button
          onClick={toggleSidebar}
          className="p-2 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg transition-colors lg:hidden shrink-0"
          aria-label="Toggle menu"
        >
          <Menu className="w-5 h-5" />
        </button>

        <div className="w-full">
          <SearchInput
            placeholder="Search orders, customers, menu items... (⌘K)"
            shortcut="⌘K"
          />
        </div>
      </div>

      {/* Right: Date, Live WhatsApp Badge, Notifications, Avatar */}
      <div className="flex items-center gap-3 sm:gap-4 shrink-0">
        {/* Date Display */}
        <div className="hidden md:flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-brand-border bg-brand-bg text-xs font-medium text-brand-slate">
          <Calendar className="w-3.5 h-3.5 text-brand-muted" />
          <span>{formattedDate}</span>
        </div>

        {/* WhatsApp Connection Indicator */}
        <div className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-status-success-bg border border-status-success/20 text-status-success-text text-xs font-semibold">
          <span className="relative flex h-2 w-2">
            <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-status-success opacity-75"></span>
            <span className="relative inline-flex rounded-full h-2 w-2 bg-status-success"></span>
          </span>
          <span className="hidden sm:inline">WhatsApp Connected</span>
          <span className="sm:hidden">Live</span>
        </div>

        {/* Notification Bell */}
        <button
          type="button"
          className="relative p-2 text-brand-muted hover:text-brand-navy hover:bg-brand-bg rounded-lg transition-colors"
          title="Notifications"
        >
          <Bell className="w-4 h-4" />
          <span className="absolute top-1.5 right-1.5 w-2 h-2 bg-status-danger rounded-full ring-2 ring-white" />
        </button>

        {/* User Mini Avatar */}
        <div className="w-8 h-8 rounded-full bg-brand-navy flex items-center justify-center text-white text-xs font-bold shrink-0">
          {currentUser.name
            .split(' ')
            .map((n) => n[0])
            .join('')}
        </div>
      </div>
    </header>
  );
}
