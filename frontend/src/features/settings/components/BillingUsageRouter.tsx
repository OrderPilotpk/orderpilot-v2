import { useQuery } from '@tanstack/react-query';
import { AlertCircle, Loader2, Settings2, ShieldAlert } from 'lucide-react';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { subscriptionBillingApi } from '../../../api/subscription-billing.api';
import { ApiError } from '../../../api/http';
import { BillingUsageSettings } from './BillingUsageSettings';
import { MonthlyBillingSettings } from './MonthlyBillingSettings';

export function BillingUsageRouter() {
  const { currentWorkspace } = useWorkspaceStore();
  const overview = useQuery({
    queryKey: ['subscription-billing-overview', currentWorkspace.id],
    queryFn: subscriptionBillingApi.overview,
    enabled: Boolean(currentWorkspace.id),
  });

  if (overview.isLoading) {
    return (
      <div className="flex min-h-48 items-center justify-center">
        <Loader2 className="h-6 w-6 animate-spin text-slate-400" />
      </div>
    );
  }

  if (overview.isError) {
    const error = overview.error;
    const isSuspended =
      (error instanceof ApiError && (error.status === 403 || error.code === 'BUSINESS_SUSPENDED')) ||
      (typeof error === 'object' && error !== null && 'code' in error && (error as any).code === 'BUSINESS_SUSPENDED') ||
      (error instanceof Error && error.message.includes('BUSINESS_SUSPENDED'));

    if (isSuspended) {
      return (
        <div className="flex gap-3 rounded-2xl border border-red-200 bg-red-50 p-5 text-red-800" role="alert">
          <ShieldAlert className="h-5 w-5 shrink-0 text-red-600" />
          <div>
            <p className="font-bold">Account suspended by security policy</p>
            <p className="mt-1 text-sm text-red-700">
              Access to this business workspace and billing is blocked by platform security policy.
              Payment submission cannot bypass security suspension. Please contact platform support.
            </p>
          </div>
        </div>
      );
    }

    return (
      <div className="flex gap-3 rounded-2xl border border-red-200 bg-red-50 p-5 text-red-700">
        <AlertCircle className="h-5 w-5" />
        <div>
          <p className="font-bold">Unable to load OrderPilot Billing</p>
          <p className="mt-1 text-sm">Please retry in a moment.</p>
        </div>
      </div>
    );
  }

  if (overview.data?.billing_model === 'pay_per_order') return <BillingUsageSettings />;
  if (overview.data?.billing_model === 'monthly_subscription') {
    return <MonthlyBillingSettings key={currentWorkspace.id} overview={overview.data} />;
  }

  return (
    <div className="rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-xs">
      <Settings2 className="mx-auto h-10 w-10 text-slate-400" />
      <h1 className="mt-3 text-lg font-bold text-slate-900">Billing is being configured</h1>
      <p className="mx-auto mt-2 max-w-md text-sm text-slate-500">
        Your business does not yet have an effective OrderPilot billing model. Contact the platform team if this account
        should already be active.
      </p>
    </div>
  );
}
