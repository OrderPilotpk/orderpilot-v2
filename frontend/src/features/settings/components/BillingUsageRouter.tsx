import { useQuery } from '@tanstack/react-query';
import { AlertCircle, Loader2, Settings2 } from 'lucide-react';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { subscriptionBillingApi } from '../../../api/subscription-billing.api';
import { BillingUsageSettings } from './BillingUsageSettings';
import { MonthlyBillingSettings } from './MonthlyBillingSettings';

export function BillingUsageRouter() {
  const { currentWorkspace } = useWorkspaceStore();
  const overview = useQuery({ queryKey: ['subscription-billing-overview', currentWorkspace.id], queryFn: subscriptionBillingApi.overview, enabled: Boolean(currentWorkspace.id) });
  if (overview.isLoading) return <div className="flex min-h-48 items-center justify-center"><Loader2 className="h-6 w-6 animate-spin text-slate-400" /></div>;
  if (overview.isError) return <div className="flex gap-3 rounded-2xl border border-red-200 bg-red-50 p-5 text-red-700"><AlertCircle className="h-5 w-5" /><div><p className="font-bold">Unable to load OrderPilot Billing</p><p className="mt-1 text-sm">Please retry in a moment.</p></div></div>;
  if (overview.data?.billing_model === 'pay_per_order') return <BillingUsageSettings />;
  if (overview.data?.billing_model === 'monthly_subscription') return <MonthlyBillingSettings key={currentWorkspace.id} overview={overview.data} />;
  return <div className="rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-xs"><Settings2 className="mx-auto h-10 w-10 text-slate-400" /><h1 className="mt-3 text-lg font-bold text-slate-900">Billing is being configured</h1><p className="mx-auto mt-2 max-w-md text-sm text-slate-500">Your business does not yet have an effective OrderPilot billing model. Contact the platform team if this account should already be active.</p></div>;
}
