import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { RefreshCw } from 'lucide-react';
import { useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { AdminHeader } from '../components/AdminHeader';
import { AiDiagnostics } from '../ai/AiDiagnostics';
import { AiBusinessUsage } from '../ai/AiBusinessUsage';

type AiUsageSection = 'businesses' | 'diagnostics';

const sections: Array<{ key: AiUsageSection; label: string }> = [
  { key: 'businesses', label: 'Businesses' },
  { key: 'diagnostics', label: 'Diagnostics' },
];

export function AiUsageMonitoringPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const queryClient = useQueryClient();
  const [isRefreshing, setIsRefreshing] = useState(false);

  const rawSection = searchParams.get('section') as AiUsageSection | null;
  const activeSection: AiUsageSection = sections.some((section) => section.key === rawSection) ? rawSection! : 'businesses';

  const setSection = (section: AiUsageSection) => {
    setSearchParams({ section });
  };

  const handleRefresh = async () => {
    setIsRefreshing(true);
    try {
      if (activeSection === 'businesses') {
        await queryClient.invalidateQueries({ queryKey: ['admin-ai-businesses'] });
      } else if (activeSection === 'diagnostics') {
        await queryClient.invalidateQueries({ queryKey: ['admin-ai-diagnostics'] });
      }
      toast.success('Refreshed');
    } catch {
      toast.error('Could not refresh. Try again.');
    } finally {
      setIsRefreshing(false);
    }
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        title="AI Monitoring"
        subtitle="Whether the assistant is answering, how much each business uses it, and what failed."
        primaryAction={
          <div className="flex items-center gap-2">
            <span className="rounded-full border border-line bg-counter px-2.5 py-0.5 text-xs font-semibold text-ink">Internal only</span>
            <button
              type="button"
              onClick={handleRefresh}
              disabled={isRefreshing}
              className="inline-flex min-h-11 items-center gap-2 rounded-lg border border-line-strong bg-paper px-4 text-sm font-medium text-ink hover:bg-counter disabled:opacity-50 sm:min-h-10"
            >
              <RefreshCw className={`h-4 w-4 ${isRefreshing ? 'animate-spin' : ''}`} aria-hidden="true" />
              {isRefreshing ? 'Refreshing…' : 'Refresh'}
            </button>
          </div>
        }
      />

      {/* One level of sections, addressable with ?section=. */}
      <nav aria-label="AI Monitoring sections" className="-mx-1 flex items-end gap-1 overflow-x-auto border-b border-line px-1">
        {sections.map(({ key, label }) => (
          <button
            key={key}
            type="button"
            aria-current={activeSection === key ? 'page' : undefined}
            onClick={() => setSection(key)}
            className={`min-h-11 whitespace-nowrap border-b-2 px-3 text-sm font-medium transition-colors ${
              activeSection === key ? 'border-accent text-ink' : 'border-transparent text-ink-muted hover:text-ink'
            }`}
          >
            {label}
          </button>
        ))}
      </nav>

      {activeSection === 'businesses' && <AiBusinessUsage />}
      {activeSection === 'diagnostics' && <AiDiagnostics />}
    </div>
  );
}
