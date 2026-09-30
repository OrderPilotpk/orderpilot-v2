import React, { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { BarChart3, Building2, RefreshCw, Settings2, Stethoscope } from 'lucide-react';
import { useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { AdminHeader } from '../components/AdminHeader';
import { AiDiagnostics } from '../ai/AiDiagnostics';
import { AiBusinessUsage } from '../ai/AiBusinessUsage';
import { AiModelsPricing } from '../ai/AiModelsPricing';
import { AiUsageOverview } from '../ai/AiUsageOverview';
import { Button } from '../../../components/ui/button';
import { Badge } from '../../../components/ui/badge';

type AiUsageSection = 'overview' | 'businesses' | 'models' | 'diagnostics';

const sections: Array<{ key: AiUsageSection; label: string; icon: typeof BarChart3 }> = [
  { key: 'overview', label: 'Overview', icon: BarChart3 },
  { key: 'businesses', label: 'Businesses', icon: Building2 },
  { key: 'models', label: 'Models & Pricing', icon: Settings2 },
  { key: 'diagnostics', label: 'Diagnostics', icon: Stethoscope },
];

export function AiUsageMonitoringPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const queryClient = useQueryClient();
  const [isRefreshing, setIsRefreshing] = useState(false);

  const rawSection = searchParams.get('section') as AiUsageSection | null;
  const activeSection: AiUsageSection = sections.some((section) => section.key === rawSection)
    ? rawSection!
    : 'overview';

  const setSection = (section: AiUsageSection) => {
    setSearchParams({ section });
  };

  const handleRefresh = async () => {
    setIsRefreshing(true);
    try {
      if (activeSection === 'overview') {
        await queryClient.invalidateQueries({ queryKey: ['admin-ai-overview'] });
      } else if (activeSection === 'businesses') {
        await queryClient.invalidateQueries({ queryKey: ['admin-ai-businesses'] });
      } else if (activeSection === 'models') {
        await queryClient.invalidateQueries({ queryKey: ['admin-ai-models'] });
        await queryClient.invalidateQueries({ queryKey: ['admin-ai-managed-fee'] });
      } else if (activeSection === 'diagnostics') {
        await queryClient.invalidateQueries({ queryKey: ['admin-ai-diagnostics'] });
      }
      toast.success('Telemetry data refreshed');
    } catch {
      toast.error('Failed to refresh telemetry');
    } finally {
      setIsRefreshing(false);
    }
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        title="AI & Platform Costs"
        subtitle="Internal provider usage, cost, and runtime health telemetry."
        primaryAction={
          <div className="flex items-center gap-2">
            <Badge variant="outline" className="border-emerald-300 bg-emerald-50/50 text-[#16A34A] text-xs font-semibold py-1">
              Internal Only
            </Badge>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={handleRefresh}
              disabled={isRefreshing}
              className="rounded-xl border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50 h-9"
            >
              <RefreshCw className={`mr-1.5 h-3.5 w-3.5 ${isRefreshing ? 'animate-spin text-[#16A34A]' : ''}`} />
              {isRefreshing ? 'Refreshing…' : 'Refresh'}
            </Button>
          </div>
        }
      />

      {/* Navigation tabs */}
      <div className="overflow-x-auto">
        <div className="flex min-w-max items-center gap-1 rounded-xl border border-slate-200/80 bg-white p-1 shadow-xs">
          {sections.map(({ key, label, icon: Icon }) => (
            <button
              key={key}
              type="button"
              onClick={() => setSection(key)}
              className={`flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-semibold transition-colors ${
                activeSection === key
                  ? 'bg-[#16A34A] text-white shadow-xs'
                  : 'text-slate-500 hover:bg-slate-50 hover:text-slate-900'
              }`}
            >
              <Icon className="h-3.5 w-3.5" />
              {label}
            </button>
          ))}
        </div>
      </div>

      {/* Content Panes */}
      {activeSection === 'overview' && <AiUsageOverview />}
      {activeSection === 'businesses' && <AiBusinessUsage />}
      {activeSection === 'models' && <AiModelsPricing />}
      {activeSection === 'diagnostics' && <AiDiagnostics />}
    </div>
  );
}
