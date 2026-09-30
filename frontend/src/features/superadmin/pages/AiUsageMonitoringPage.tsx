import { useSearchParams } from 'react-router-dom';
import { BarChart3, Building2, FileText, RefreshCw, Settings2 } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { AiBillingStatements } from '../ai/AiBillingStatements';
import { AiBusinessUsage } from '../ai/AiBusinessUsage';
import { AiModelsPricing } from '../ai/AiModelsPricing';
import { AiUsageOverview } from '../ai/AiUsageOverview';

type AiUsageSection = 'overview' | 'businesses' | 'models' | 'billing';

const sections: Array<{ key: AiUsageSection; label: string; icon: typeof BarChart3 }> = [
  { key: 'overview', label: 'Overview', icon: BarChart3 },
  { key: 'businesses', label: 'Businesses', icon: Building2 },
  { key: 'models', label: 'Models & Pricing', icon: Settings2 },
  { key: 'billing', label: 'Billing & Statements', icon: FileText },
];

export function AiUsageMonitoringPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const rawSection = searchParams.get('section') as AiUsageSection | null;
  const activeSection: AiUsageSection = sections.some((section) => section.key === rawSection) ? rawSection! : 'overview';
  const setSection = (section: AiUsageSection) => setSearchParams({ section });

  return <div className="space-y-5">
    <AdminHeader title="AI & Platform Costs" subtitle="Internal provider usage and cost telemetry. This area is not restaurant commercial billing." primaryAction={<button type="button" className="flex items-center gap-2 rounded-xl border border-brand-border bg-white px-3 py-2 text-xs font-semibold text-brand-navy shadow-xs hover:bg-brand-bg"><RefreshCw className="h-3.5 w-3.5" /> Refresh</button>} />
    <div className="overflow-x-auto"><div className="flex min-w-max items-center gap-1 rounded-xl border border-brand-border bg-white p-1 shadow-xs">{sections.map(({ key, label, icon: Icon }) => <button key={key} type="button" onClick={() => setSection(key)} className={`flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-semibold transition-colors sm:px-4 ${activeSection === key ? 'bg-brand-primary text-white shadow-xs' : 'text-brand-muted hover:bg-brand-bg hover:text-brand-navy'}`}><Icon className="h-3.5 w-3.5" />{label}</button>)}</div></div>
    {activeSection === 'overview' && <AiUsageOverview />}
    {activeSection === 'businesses' && <AiBusinessUsage />}
    {activeSection === 'models' && <AiModelsPricing />}
    {activeSection === 'billing' && <AiBillingStatements />}
  </div>;
}
