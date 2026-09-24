import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  AlertCircle,
  BarChart3,
  Check,
  CheckCircle2,
  ChevronDown,
  CircleDollarSign,
  FileText,
  KeyRound,
  Layers3,
  Link2,
  Loader2,
  MessageSquare,
  Radio,
  ShieldCheck,
  Sparkles,
  WalletCards,
  XCircle,
} from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader } from '../../../components/ui/card';
import { Skeleton } from '../../../components/ui/skeleton';
import { useWorkspaceStore } from '../../../store/workspace.store';
import {
  aiUsageApi,
  formatDate,
  formatMoney,
  formatPeriod,
  formatTokens,
  type AiProviderCall,
  type BillingStatement,
  type ProviderMode,
} from '../api/aiUsageApi';

interface UsageApiSettingsProps {
  isActive?: boolean;
}

interface MetricCardProps {
  label: string;
  value: string;
  helper?: string;
  icon: typeof CircleDollarSign;
  tone?: 'green' | 'blue' | 'slate' | 'amber';
}

function MetricCard({ label, value, helper, icon: Icon, tone = 'green' }: MetricCardProps) {
  const toneClasses = {
    green: 'bg-emerald-50 text-[#16A34A] border-emerald-200/70',
    blue: 'bg-blue-50 text-blue-600 border-blue-200/70',
    slate: 'bg-slate-100 text-slate-600 border-slate-200',
    amber: 'bg-amber-50 text-amber-600 border-amber-200/70',
  }[tone];

  return (
    <div className="min-w-0 rounded-xl border border-slate-200/80 bg-white p-4 shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
      <div className="flex items-start justify-between gap-3">
        <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">{label}</span>
        <span className={'flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border ' + toneClasses}>
          <Icon className="h-4 w-4" />
        </span>
      </div>
      <div className="mt-3 break-words text-xl font-bold tracking-tight text-slate-900">{value}</div>
      {helper && <div className="mt-1 text-[11px] text-slate-500">{helper}</div>}
    </div>
  );
}

function SectionHeading({ icon: Icon, title, description }: { icon: typeof Link2; title: string; description: string }) {
  return (
    <div className="flex items-start gap-3 border-b border-slate-100 pb-4">
      <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-emerald-200/70 bg-emerald-50 text-[#16A34A]">
        <Icon className="h-4 w-4" />
      </div>
      <div>
        <h2 className="text-base font-bold text-slate-900">{title}</h2>
        <p className="mt-0.5 text-xs text-slate-500">{description}</p>
      </div>
    </div>
  );
}

function StatusBadge({ status }: { status: string }) {
  const normalized = status.toLowerCase();
  const successful = ['success', 'successful', 'calculated', 'connected', 'valid'].includes(normalized);
  const warning = ['warning', 'pending', 'unverified', 'unresolved'].includes(normalized);
  return (
    <span className={'inline-flex items-center gap-1.5 rounded-full px-2 py-1 text-[10px] font-bold ' + (
      successful ? 'bg-emerald-50 text-emerald-700' : warning ? 'bg-amber-50 text-amber-700' : 'bg-red-50 text-red-700'
    )}>
      {successful ? <CheckCircle2 className="h-3 w-3" /> : warning ? <AlertCircle className="h-3 w-3" /> : <XCircle className="h-3 w-3" />}
      {status}
    </span>
  );
}

function formatModelName(call: AiProviderCall): string {
  return call.actual_model || call.requested_model || 'Unknown model';
}

function formatStatementKind(statement: BillingStatement): string {
  return statement.billing_type === 'prepaid' ? 'Usage Summary' : 'Billing Statement';
}

export function UsageApiSettings({ isActive = true }: UsageApiSettingsProps) {
  const { currentWorkspace } = useWorkspaceStore();
  const queryClient = useQueryClient();
  const [businessApiKey, setBusinessApiKey] = useState('');
  const [showApiKey, setShowApiKey] = useState(false);
  const [showAllActivity, setShowAllActivity] = useState(false);

  const usageQuery = useQuery({
    queryKey: ['owner-ai-usage', currentWorkspace.id],
    queryFn: aiUsageApi.getOwnerUsage,
    enabled: isActive && Boolean(currentWorkspace.id),
  });
  const modelsQuery = useQuery({
    queryKey: ['owner-ai-models'],
    queryFn: aiUsageApi.getApprovedModels,
    enabled: isActive && Boolean(currentWorkspace.id),
  });
  const callsQuery = useQuery({
    queryKey: ['owner-ai-provider-calls', currentWorkspace.id],
    queryFn: () => aiUsageApi.getProviderCalls(1, 100),
    enabled: isActive && showAllActivity && Boolean(currentWorkspace.id),
  });

  const invalidateOwnerAi = async () => {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['owner-ai-usage', currentWorkspace.id] }),
      queryClient.invalidateQueries({ queryKey: ['owner-ai-provider-calls', currentWorkspace.id] }),
    ]);
  };

  const providerMutation = useMutation({
    mutationFn: aiUsageApi.updateProviderConfiguration,
    onSuccess: async () => {
      toast.success('AI provider settings updated');
      await invalidateOwnerAi();
    },
    onError: (error: Error) => toast.error(error.message || 'Unable to update AI provider settings.'),
  });
  const credentialMutation = useMutation({
    mutationFn: aiUsageApi.saveBusinessCredential,
    onSuccess: async () => {
      setBusinessApiKey('');
      setShowApiKey(false);
      toast.success('Business API credential saved');
      await invalidateOwnerAi();
    },
    onError: (error: Error) => toast.error(error.message || 'Unable to save the Business API credential.'),
  });
  const removeCredentialMutation = useMutation({
    mutationFn: aiUsageApi.removeBusinessCredential,
    onSuccess: async () => {
      setBusinessApiKey('');
      toast.success('Business API credential removed');
      await invalidateOwnerAi();
    },
    onError: (error: Error) => toast.error(error.message || 'Unable to remove the Business API credential.'),
  });

  const usage = usageQuery.data;
  const provider = usage?.ai.provider;
  const billing = usage?.billing;
  const models = modelsQuery.data ?? [];
  const calls = showAllActivity ? (callsQuery.data?.data ?? []) : (usage?.recent_provider_calls.data ?? []);
  const latestStatement = usage?.recent_statements.data[0];
  const selectedModelId = provider?.selected_model?.id ?? '';
  const isMutating = providerMutation.isPending || credentialMutation.isPending || removeCredentialMutation.isPending;
  const recentTokenTotals = useMemo(() => calls.reduce(
    (totals, call) => ({
      input: totals.input + (call.token_summary.input ?? 0),
      output: totals.output + (call.token_summary.output ?? 0),
    }),
    { input: 0, output: 0 },
  ), [calls]);

  if (!currentWorkspace.id || usageQuery.isLoading || modelsQuery.isLoading) {
    return (
      <div className="space-y-5" aria-label="Loading AI usage and API settings">
        <Skeleton className="h-16 w-full rounded-2xl" />
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
          {Array.from({ length: 5 }).map((_, index) => <Skeleton key={index} className="h-28 rounded-xl" />)}
        </div>
        <Skeleton className="h-96 w-full rounded-2xl" />
        <Skeleton className="h-80 w-full rounded-2xl" />
      </div>
    );
  }

  if (usageQuery.isError || modelsQuery.isError || !usage || !provider || !billing) {
    return (
      <Card className="rounded-2xl border border-red-200 bg-red-50/60 p-6">
        <div className="flex items-start gap-3 text-red-800">
          <AlertCircle className="mt-0.5 h-5 w-5 shrink-0" />
          <div>
            <h2 className="font-bold">Unable to load Usage &amp; API</h2>
            <p className="mt-1 text-sm text-red-700">{(usageQuery.error as Error | null)?.message || 'Please try again.'}</p>
            <Button type="button" variant="outline" className="mt-4" onClick={() => { void usageQuery.refetch(); void modelsQuery.refetch(); }}>
              Retry
            </Button>
          </div>
        </div>
      </Card>
    );
  }

  const managed = provider.provider_mode === 'managed';
  const prepaid = billing.billing_type === 'prepaid';
  const credential = provider.credential;
  const billingTotal = prepaid ? billing.consumed : billing.current_accrued_charges;
  const statementProviderCost = latestStatement?.provider_cost_pkr ?? null;
  const statementFee = latestStatement?.managed_service_fee_pkr ?? null;
  const modelOptions = models;

  const updateProvider = (nextMode: ProviderMode, nextModelId: string | null = selectedModelId || null) => {
    providerMutation.mutate({ provider_mode: nextMode, selected_model_id: nextModelId });
  };

  return (
    <div className="space-y-5">
      <div className="rounded-2xl border border-emerald-200/70 bg-emerald-50/50 p-4 text-xs text-slate-600">
        <div className="flex items-start gap-3">
          <Sparkles className="mt-0.5 h-4 w-4 shrink-0 text-[#16A34A]" />
          <p>Usage, provider, and billing information is loaded from OrderPilot. Billing arrangements and budget allocations are managed by OrderPilot admin.</p>
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <MetricCard label="Provider Calls" value={usage.recent_provider_calls.meta.total.toLocaleString()} helper="Recorded provider attempts" icon={MessageSquare} tone="blue" />
        <MetricCard label="Input Tokens" value={formatTokens(recentTokenTotals.input)} helper="Loaded provider calls" icon={FileText} tone="slate" />
        <MetricCard label="Output Tokens" value={formatTokens(recentTokenTotals.output)} helper="Loaded provider calls" icon={Layers3} tone="blue" />
        <MetricCard label="Provider Cost" value={managed ? formatMoney(statementProviderCost) : 'Not applicable'} helper={managed ? 'Latest statement snapshot' : 'Business API estimate only'} icon={CircleDollarSign} tone="amber" />
        <MetricCard label="Billable AI Total" value={managed ? formatMoney(billingTotal) : formatMoney(billing.consumed)} helper={managed ? 'Recorded accounting value' : 'OrderPilot charge'} icon={WalletCards} />
      </div>

      <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
        <CardHeader className="p-5 pb-0 sm:p-6 sm:pb-0">
          <SectionHeading icon={Link2} title="Connection & Model" description="Choose how your business connects to Gemini and which approved model it uses." />
        </CardHeader>
        <CardContent className="space-y-5 p-5 sm:p-6">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {([
              { key: 'managed' as const, title: 'Managed by OrderPilot', description: 'OrderPilot provides and manages the Gemini API, usage tracking, and billing.' },
              { key: 'business_api' as const, title: 'Use Business API', description: 'Use your own Google Gemini API key and pay Google directly.' },
            ]).map((option) => (
              <button
                key={option.key}
                type="button"
                disabled={isMutating}
                onClick={() => updateProvider(option.key)}
                className={'rounded-xl border p-4 text-left transition-all disabled:cursor-not-allowed disabled:opacity-60 ' + (provider.provider_mode === option.key ? 'border-[#16A34A] bg-emerald-50/70 ring-1 ring-[#16A34A]' : 'border-slate-200 bg-white hover:border-emerald-300 hover:bg-slate-50')}
              >
                <div className="flex items-start gap-3">
                  <span className={'mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2 ' + (provider.provider_mode === option.key ? 'border-[#16A34A]' : 'border-slate-400')}>
                    {provider.provider_mode === option.key && <span className="h-2.5 w-2.5 rounded-full bg-[#16A34A]" />}
                  </span>
                  <div>
                    <div className="text-sm font-bold text-slate-900">{option.title}</div>
                    <p className="mt-1 text-xs leading-5 text-slate-500">{option.description}</p>
                  </div>
                </div>
              </button>
            ))}
          </div>

          <div className="grid grid-cols-1 gap-5 lg:grid-cols-[1fr_1.05fr]">
            <div className="rounded-xl border border-slate-200/80 bg-slate-50/60 p-4">
              <div className="mb-2 flex items-center justify-between">
                <label htmlFor="ai-model" className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Selected Model</label>
                <span className="text-[11px] text-slate-400">Admin-approved</span>
              </div>
              <div className="relative">
                <select
                  id="ai-model"
                  value={selectedModelId}
                  disabled={isMutating || modelOptions.length === 0}
                  onChange={(event) => updateProvider(provider.provider_mode, event.target.value || null)}
                  className="h-11 w-full appearance-none rounded-xl border border-slate-200 bg-white px-3 pr-9 text-sm font-semibold text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] disabled:opacity-60"
                >
                  {modelOptions.length === 0 && <option value="">No approved models available</option>}
                  {modelOptions.map((model) => <option key={model.id} value={model.id}>{model.display_name}</option>)}
                </select>
                <ChevronDown className="pointer-events-none absolute right-3 top-3.5 h-4 w-4 text-slate-500" />
              </div>
              <p className="mt-2 text-xs text-slate-500">Models can only be selected from the approved catalog.</p>
            </div>

            <div className="rounded-xl border border-slate-200/80 bg-slate-50/60 p-4">
              {managed ? (
                <div className="flex min-h-[132px] flex-col justify-between">
                  <div className="flex items-center gap-2 text-sm font-bold text-slate-900"><ShieldCheck className="h-4 w-4 text-[#16A34A]" /> Credential &amp; connection status</div>
                  <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div><div className="text-[11px] text-slate-500">Status</div><div className="mt-1"><StatusBadge status={provider.connection_status} /></div></div>
                    <div><div className="text-[11px] text-slate-500">Credential Owner</div><div className="mt-1 text-xs font-bold text-slate-900">OrderPilot</div></div>
                    <div><div className="text-[11px] text-slate-500">Runtime</div><div className="mt-1 text-xs font-bold text-slate-900">{provider.runtime_state}</div></div>
                  </div>
                  <p className="text-xs text-slate-500">OrderPilot manages the provider credential, usage tracking, and billing for this business.</p>
                </div>
              ) : (
                <div>
                  <div className="flex items-center gap-2 text-sm font-bold text-slate-900"><KeyRound className="h-4 w-4 text-[#16A34A]" /> Business API credential</div>
                  <div className="mt-3 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
                    <div><div className="text-[11px] text-slate-500">Configured</div><div className="mt-1 font-bold text-slate-900">{credential.configured ? 'Yes' : 'No'}</div></div>
                    <div><div className="text-[11px] text-slate-500">Last Four</div><div className="mt-1 font-bold text-slate-900">{credential.last_four ? '•••• ' + credential.last_four : '—'}</div></div>
                    <div><div className="text-[11px] text-slate-500">Status</div><div className="mt-1"><StatusBadge status={credential.status || 'not configured'} /></div></div>
                    <div><div className="text-[11px] text-slate-500">Configured By</div><div className="mt-1 font-bold text-slate-900">{credential.configured_by || '—'}</div></div>
                  </div>
                  <form className="mt-4 flex flex-col gap-2 sm:flex-row" onSubmit={(event) => { event.preventDefault(); if (businessApiKey.trim()) credentialMutation.mutate(businessApiKey); }}>
                    <input
                      aria-label="Business Gemini API key"
                      type={showApiKey ? 'text' : 'password'}
                      value={businessApiKey}
                      onChange={(event) => setBusinessApiKey(event.target.value)}
                      placeholder={credential.configured ? 'Enter a replacement key' : 'Enter Gemini API key'}
                      autoComplete="off"
                      className="h-10 min-w-0 flex-1 rounded-xl border border-slate-200 bg-white px-3 font-mono text-xs text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
                    />
                    <Button type="button" variant="outline" size="icon" aria-label={showApiKey ? 'Hide API key' : 'Show API key'} onClick={() => setShowApiKey((visible) => !visible)}><ShieldCheck className="h-4 w-4" /></Button>
                    <Button type="submit" disabled={!businessApiKey.trim() || isMutating} className="h-10">{credentialMutation.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : credential.configured ? 'Replace key' : 'Save key'}</Button>
                    {credential.configured && <Button type="button" variant="outline" disabled={isMutating} className="h-10" onClick={() => removeCredentialMutation.mutate()}>Remove</Button>}
                  </form>
                  {provider.runtime_state === 'runtime_not_enabled' && <p className="mt-3 rounded-xl bg-slate-100 p-3 text-xs text-slate-600">Business API credential is configured, but this runtime mode is not active yet.</p>}
                </div>
              )}
            </div>
          </div>
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 gap-5 xl:grid-cols-[1.35fr_0.95fr]">
        <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
          <CardHeader className="p-5 pb-0 sm:p-6 sm:pb-0">
            <SectionHeading icon={BarChart3} title="Usage & Billing" description="Review current-period AI usage and backend financial snapshots." />
          </CardHeader>
          <CardContent className="space-y-5 p-5 sm:p-6">
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-5">
              <MetricCard label="Input Tokens" value={formatTokens(recentTokenTotals.input)} icon={FileText} tone="slate" />
              <MetricCard label="Output Tokens" value={formatTokens(recentTokenTotals.output)} icon={FileText} tone="blue" />
              <MetricCard label="Provider Calls" value={usage.recent_provider_calls.meta.total.toLocaleString()} icon={MessageSquare} tone="blue" />
              <MetricCard label="Provider Cost" value={managed ? formatMoney(statementProviderCost) : 'Not applicable'} icon={CircleDollarSign} tone="amber" />
              <MetricCard label="Managed API Service Fee" value={managed ? formatMoney(statementFee) : 'Not applicable'} icon={WalletCards} />
            </div>
            <div className="rounded-xl border border-slate-200/80 bg-slate-50/50 p-4 text-sm text-slate-600">
              {managed ? (
                <p>Billable AI Total: <span className="font-bold text-slate-900">{formatMoney(billingTotal)}</span>. Financial values are calculated and supplied by the backend.</p>
              ) : (
                <p>Provider billing: <span className="font-bold text-slate-900">Paid directly by business to Google</span>. OrderPilot AI Charge: <span className="font-bold text-slate-900">{formatMoney(billing.consumed)}</span>.</p>
              )}
            </div>
          </CardContent>
        </Card>

        <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
          <CardHeader className="p-5 pb-0 sm:p-6 sm:pb-0">
            <SectionHeading icon={WalletCards} title="Billing Status" description="Your billing arrangement is managed by OrderPilot." />
          </CardHeader>
          <CardContent className="space-y-4 p-5 sm:p-6">
            <div className="flex items-center justify-between rounded-xl bg-emerald-50/70 p-3"><span className="text-xs font-semibold text-slate-600">Billing Type</span><span className="text-sm font-bold capitalize text-emerald-700">{billing.billing_type}</span></div>
            {prepaid ? (
              <>
                <div className="grid grid-cols-3 gap-3 text-xs"><div><div className="text-slate-500">Allocated Budget</div><div className="mt-1 font-bold text-slate-900">{formatMoney(billing.allocated_budget)}</div></div><div><div className="text-slate-500">Consumed</div><div className="mt-1 font-bold text-slate-900">{formatMoney(billing.consumed)}</div></div><div><div className="text-slate-500">Remaining Balance</div><div className="mt-1 font-bold text-[#16A34A]">{formatMoney(billing.remaining_balance)}</div></div></div>
                <div><div className="mb-1.5 flex justify-between text-[11px] font-semibold text-slate-500"><span>Budget used</span><span>{billing.used_percent ? billing.used_percent + '%' : '—'}</span></div><div className="h-2 overflow-hidden rounded-full bg-slate-100"><div className="h-full rounded-full bg-[#16A34A]" style={{ width: (billing.used_percent || '0') + '%' }} /></div></div>
                <p className="text-xs text-slate-500">Budget allocations are managed by OrderPilot admin.</p>
              </>
            ) : (
              <div className="space-y-3 text-xs">
                <div><div className="text-slate-500">Current Accrued Charges</div><div className="mt-1 font-bold text-slate-900">{formatMoney(billing.current_accrued_charges)}</div></div>
                <div><div className="text-slate-500">Spend Limit</div><div className="mt-1 font-bold text-slate-900">{formatMoney(billing.spend_limit, 'No spend limit')}</div></div>
                <div><div className="text-slate-500">Remaining Spend Limit</div><div className="mt-1 font-bold text-[#16A34A]">{formatMoney(billing.remaining_spend_limit, 'No spend limit')}</div></div>
              </div>
            )}
            <div className="space-y-2 border-t border-slate-100 pt-4"><div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Alert thresholds</div><div className="flex flex-wrap gap-2">{(billing.alert_thresholds || []).map((threshold) => <span key={threshold} className="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-bold text-slate-600">{threshold}%</span>)}{!billing.alert_thresholds?.length && <span className="text-xs text-slate-500">None configured</span>}</div></div>
            <div className="flex items-center justify-between border-t border-slate-100 pt-4 text-xs"><span className="text-slate-500">Hard stop</span><span className="font-bold text-slate-900">{billing.hard_stop_enabled ? 'Enabled' : 'Disabled'}</span></div>
          </CardContent>
        </Card>
      </div>

      <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
        <CardHeader className="flex flex-col gap-3 p-5 pb-0 sm:flex-row sm:items-center sm:justify-between sm:p-6 sm:pb-0">
          <SectionHeading icon={Radio} title="Recent AI Activity" description="The latest safe provider activity for this business." />
          <Button type="button" variant="outline" disabled={callsQuery.isFetching} onClick={() => setShowAllActivity((visible) => !visible)} className="w-fit rounded-xl text-xs font-semibold">{callsQuery.isFetching && <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />}{showAllActivity ? 'Show Recent Activity' : 'View All Activity'}</Button>
        </CardHeader>
        <CardContent className="p-0 pt-4 sm:pt-5">
          {calls.length === 0 ? (
            <div className="p-8 text-center text-sm text-slate-500">No provider calls recorded yet.</div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full min-w-[850px] text-left text-xs">
                <thead className="border-y border-slate-200/80 bg-slate-50/70 text-[10px] font-bold uppercase tracking-wider text-slate-400"><tr><th className="px-5 py-3">Date &amp; Time</th><th className="px-3 py-3">Model</th><th className="px-3 py-3">Input</th><th className="px-3 py-3">Output</th><th className="px-3 py-3">Provider Cost</th><th className="px-3 py-3">Fee</th><th className="px-5 py-3">Status</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{calls.map((call) => <tr key={call.id} className="text-slate-600 hover:bg-slate-50/70"><td className="whitespace-nowrap px-5 py-3 font-semibold text-slate-900">{formatDate(call.timestamp)}</td><td className="max-w-[220px] truncate px-3 py-3" title={formatModelName(call)}>{formatModelName(call)}</td><td className="px-3 py-3">{formatTokens(call.token_summary.input)}</td><td className="px-3 py-3">{formatTokens(call.token_summary.output)}</td><td className="px-3 py-3 font-semibold text-slate-900">{formatMoney(call.provider_cost_pkr)}</td><td className="px-3 py-3 font-semibold text-slate-900">{formatMoney(call.managed_service_fee_pkr)}</td><td className="px-5 py-3"><StatusBadge status={call.status} /></td></tr>)}</tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>

      <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
        <CardHeader className="p-5 pb-0 sm:p-6 sm:pb-0">
          <SectionHeading icon={FileText} title="Statements" description="Read-only historical usage and billing statements." />
        </CardHeader>
        <CardContent className="space-y-3 p-5 sm:p-6">
          {usage.recent_statements.data.length === 0 ? <div className="rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">No statements or usage summaries are available yet.</div> : usage.recent_statements.data.map((statement) => (
            <div key={statement.id} className="grid grid-cols-1 gap-3 rounded-xl border border-slate-200/80 bg-slate-50/50 p-4 sm:grid-cols-[1.2fr_1fr_1fr_1fr] sm:items-center">
              <div><div className="text-xs font-bold text-slate-900">{formatStatementKind(statement)}</div><div className="mt-1 text-[11px] text-slate-500">{statement.statement_number} · {formatPeriod(statement.period.start, statement.period.end)}</div></div>
              <div><div className="text-[11px] text-slate-500">Billable AI Total</div><div className="mt-1 text-sm font-bold text-slate-900">{formatMoney(statement.billable_ai_total_pkr)}</div></div>
              <div><div className="text-[11px] text-slate-500">{statement.billing_type === 'prepaid' ? 'Usage Summary' : 'Final Payable'}</div><div className="mt-1 text-sm font-bold text-slate-900">{formatMoney(statement.billing_type === 'prepaid' ? statement.billable_ai_total_pkr : statement.final_payable)}</div></div>
              <div><div className="flex flex-wrap gap-2"><StatusBadge status={statement.statement_status} /><StatusBadge status={statement.collection_status} /></div><div className="mt-2 text-[11px] text-slate-500">Outstanding: {formatMoney(statement.outstanding_amount)}</div></div>
            </div>
          ))}
        </CardContent>
      </Card>

      <div className="flex items-center gap-2 text-[11px] text-slate-400"><Check className="h-3.5 w-3.5" /> Statements and provider activity are read-only for business owners.</div>
    </div>
  );
}
