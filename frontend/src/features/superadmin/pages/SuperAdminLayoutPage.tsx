import { useState } from 'react';
import { Outlet } from 'react-router-dom';
import { AdminSidebar } from '../components/AdminSidebar';
import { Menu, X } from 'lucide-react';
import { useAdminNotifications } from '../../../hooks/useAdminNotifications';
import { BrandLogo } from '../../../components/shared/BrandLogo';

export function SuperAdminLayoutPage() {
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  // Pops up a message when a restaurant submits a payment (announced here only, so it appears once).
  useAdminNotifications({ announce: true });

  return (
    <div className="min-h-screen bg-counter text-ink flex font-sans antialiased">
      {/* Desktop sidebar */}
      <div className="hidden lg:block w-64 shrink-0 h-screen sticky top-0">
        <AdminSidebar />
      </div>

      {/* Phone drawer */}
      {mobileMenuOpen && (
        <div onClick={() => setMobileMenuOpen(false)} className="lg:hidden fixed inset-0 z-40 bg-ink/40" aria-hidden="true" />
      )}
      <div
        className={`lg:hidden fixed inset-y-0 left-0 z-50 w-64 transform transition-transform duration-200 ease-out motion-reduce:transition-none ${
          mobileMenuOpen ? 'translate-x-0' : '-translate-x-full'
        }`}
      >
        <AdminSidebar onNavClick={() => setMobileMenuOpen(false)} />
      </div>

      <div className="flex-1 flex flex-col min-w-0 min-h-screen">
        <header className="lg:hidden sticky top-0 z-30 flex h-14 items-center gap-2 border-b border-line bg-paper px-2">
          <button
            type="button"
            onClick={() => setMobileMenuOpen(!mobileMenuOpen)}
            aria-label={mobileMenuOpen ? 'Close menu' : 'Open menu'}
            aria-expanded={mobileMenuOpen}
            className="flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-counter hover:text-ink"
          >
            {mobileMenuOpen ? <X className="h-5 w-5" /> : <Menu className="h-5 w-5" />}
          </button>
          <BrandLogo className="h-7 w-auto" />
          <span className="text-xs font-medium text-ink-muted">Super admin</span>
        </header>

        <main className="flex-1 p-4 sm:p-6 lg:p-8 max-w-7xl w-full mx-auto">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
