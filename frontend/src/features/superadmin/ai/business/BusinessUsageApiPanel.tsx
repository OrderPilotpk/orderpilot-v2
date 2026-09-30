import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { KeyRound, RefreshCw, Settings2 } from 'lucide-react';
import { toast } from 'sonner';
import { adminAiApi } from '../api/adminAiApi';

export function BusinessUsageApiPanel({ businessId, businessName }: { businessId: string; businessName: string }) {
  const client = useQueryClient();
  const [mode, setMode] = useState<'managed' | 'business_api' | null>(null);
  const [modelId, setModelId] = useState<string | null | undefined>(undefined);
  const [reason, setReason] = useState('');
  const [apiKey, setApiKey] = useState('');
  const detail = useQuery({ queryKey: ['admin-ai-business-usage', businessId], queryFn: () => adminAiApi.getBusinessUsage(businessId) });
  const models = useQuery({ queryKey: ['admin-ai-models'], queryFn: adminAiApi.getModels });
  const refresh = () => client.invalidateQueries({ queryKey: ['admin-ai-business-usage', businessId] });
  const configuration = useMutation({
    mutationFn: () => adminAiApi.updateProvider(businessId, { provider_mode: mode ?? detail.data!.ai.provider.provider_mode as 'managed' | 'business_api', selected_model_id: modelId === undefined ? detail.data!.ai.provider.selected_model?.id ?? null : modelId, reason }),
    onSuccess: () => { toast.success('AI configuration updated'); setReason(''); refresh(); },
    onError: (error: Error) => toast.error(error.message),
  });
  const saveKey = useMutation({ mutationFn: () => adminAiApi.saveCredential(businessId, apiKey), onSuccess: () => { toast.success('BYOK credential saved'); setApiKey(''); refresh(); }, onError: (e: Error) => toast.error(e.message) });
  const removeKey = useMutation({ mutationFn: () => adminAiApi.removeCredential(businessId), onSuccess: () => { toast.success('BYOK credential removed'); refresh(); }, onError: (e: Error) => toast.error(e.message) });
  const testKey = useMutation({ mutationFn: () => adminAiApi.verifyCredential(businessId), onSuccess: () => { toast.success('BYOK connection verified'); refresh(); }, onError: (e: Error) => toast.error(e.message) });

  if (detail.isLoading || models.isLoading) return <State label="Loading AI configuration…" />;
  if (detail.isError || models.isError || !detail.data) return <State label="Unable to load AI configuration." error onRetry={() => { detail.refetch(); models.refetch(); }} />;
  const provider = detail.data.ai.provider;
  const currentMode = mode ?? provider.provider_mode as 'managed' | 'business_api';
  const currentModel = modelId === undefined ? provider.selected_model?.id ?? '' : modelId ?? '';

  return <div className="space-y-5">
    <header className="flex flex-wrap items-center justify-between gap-3"><div><h2 className="text-base font-bold text-brand-navy">AI Configuration</h2><p className="text-xs text-brand-muted">SuperAdmin-only runtime controls for {businessName}. Owners cannot change these settings.</p></div><button type="button" onClick={() => refresh()} className="inline-flex items-center gap-2 rounded-lg border border-brand-border px-3 py-2 text-xs font-semibold"><RefreshCw className="h-3.5 w-3.5" /> Refresh</button></header>
    <section className="rounded-2xl border border-brand-border bg-white p-5 shadow-xs">
      <div className="flex items-center gap-2"><Settings2 className="h-4 w-4 text-brand-primary" /><h3 className="text-sm font-bold text-brand-navy">Runtime policy</h3></div>
      <div className="mt-4 grid gap-4 md:grid-cols-2">
        <label className="text-xs font-semibold text-brand-muted">Provider mode<select value={currentMode} onChange={(e) => setMode(e.target.value as 'managed' | 'business_api')} className="mt-1.5 w-full rounded-lg border border-brand-border px-3 py-2 text-sm text-brand-navy"><option value="managed">Managed by OrderPilot</option><option value="business_api">Business API (BYOK)</option></select></label>
        <label className="text-xs font-semibold text-brand-muted">Model<select value={currentModel} onChange={(e) => setModelId(e.target.value || null)} className="mt-1.5 w-full rounded-lg border border-brand-border px-3 py-2 text-sm text-brand-navy"><option value="">Inherit global default</option>{models.data?.filter((m) => m.status === 'active' && m.enabled_for_businesses).map((m) => <option key={m.id} value={m.id}>{m.display_name}</option>)}</select></label>
      </div>
      <label className="mt-4 block text-xs font-semibold text-brand-muted">Reason<input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} placeholder="Required for the audit trail" className="mt-1.5 w-full rounded-lg border border-brand-border px-3 py-2 text-sm text-brand-navy" /></label>
      <button type="button" disabled={!reason.trim() || configuration.isPending} onClick={() => configuration.mutate()} className="mt-4 rounded-lg bg-brand-primary px-4 py-2 text-xs font-semibold text-white disabled:opacity-50">Save runtime policy</button>
    </section>
    <section className="rounded-2xl border border-brand-border bg-white p-5 shadow-xs">
      <div className="flex items-center gap-2"><KeyRound className="h-4 w-4 text-brand-primary" /><h3 className="text-sm font-bold text-brand-navy">BYOK credential</h3></div>
      <p className="mt-2 text-xs text-brand-muted">Status: {provider.credential.configured ? `${provider.credential.status} ••••${provider.credential.last_four ?? ''}` : 'Not configured'}{provider.credential.verified_at ? ` · verified ${new Date(provider.credential.verified_at).toLocaleString()}` : ''}</p>
      <label className="mt-4 block text-xs font-semibold text-brand-muted">New Gemini API key<input type="password" autoComplete="new-password" value={apiKey} onChange={(e) => setApiKey(e.target.value)} className="mt-1.5 w-full rounded-lg border border-brand-border px-3 py-2 text-sm" /></label>
      <div className="mt-4 flex flex-wrap gap-2"><button type="button" disabled={apiKey.length < 8 || saveKey.isPending} onClick={() => saveKey.mutate()} className="rounded-lg bg-brand-primary px-4 py-2 text-xs font-semibold text-white disabled:opacity-50">{provider.credential.configured ? 'Replace key' : 'Save key'}</button><button type="button" disabled={!provider.credential.configured || testKey.isPending} onClick={() => testKey.mutate()} className="rounded-lg border border-brand-border px-4 py-2 text-xs font-semibold">Test connection</button><button type="button" disabled={!provider.credential.configured || removeKey.isPending} onClick={() => { if (window.confirm('Remove this BYOK credential? BYOK runtime will stop until a replacement is saved.')) removeKey.mutate(); }} className="rounded-lg border border-rose-200 px-4 py-2 text-xs font-semibold text-rose-700">Remove key</button></div>
    </section>
  </div>;
}

function State({ label, error = false, onRetry }: { label: string; error?: boolean; onRetry?: () => void }) {
  return <div className={`rounded-2xl border p-8 text-center text-sm ${error ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-brand-border bg-white text-brand-muted'}`}><p>{label}</p>{onRetry && <button type="button" onClick={onRetry} className="mt-3 rounded border px-3 py-1.5 text-xs">Retry</button>}</div>;
}
