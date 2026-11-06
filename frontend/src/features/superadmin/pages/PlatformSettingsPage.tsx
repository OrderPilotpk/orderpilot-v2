import React, { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import { AiModelCatalogPanel } from '../ai/AiModelCatalogPanel';
import {
  KeyRound,
  RefreshCw,
  Save,
  Settings2,
  CheckCircle2,
  ShieldCheck,
  AlertCircle,
  Server,
  Layers,
} from 'lucide-react';
import { toast } from 'sonner';
import { AdminHeader } from '../components/AdminHeader';
import { superAdminApi } from '../../../api/superadmin.api';
import { adminAiApi } from '../ai/api/adminAiApi';
import { type AiModel } from '../../settings/api/aiUsageApi';
import { Button } from '../../../components/ui/button';
import { Badge } from '../../../components/ui/badge';
import { Skeleton } from '../../../components/ui/skeleton';

interface PlatformSettings {
  general: {
    platformName: string;
    supportEmail: string;
    /** OrderPilot's WhatsApp number shown to visitors of a restaurant whose trial has ended. */
    supportWhatsapp?: string;
    defaultCurrency: string;
    defaultTimezone: string;
    allowPublicSignups: boolean;
  };
  defaults: {
    defaultPlan: string | null;
    trialDays: number;
  };
  gateway: {
    baileysServerUrl: string;
    metaCloudWebhookUrl: string;
    session_secret_configured: boolean;
    enableCoexistence: boolean;
  };
  aiRuntime: {
    defaultModel: { id: string; provider_model_id: string; display_name: string } | null;
    fallbackEnabled: boolean;
    fallbackModels: string[];
    managedCredential: {
      configured: boolean;
      status: string;
      source: string;
      last_verified_at: string | null;
      rotation_mode: string;
    };
  };
}

export function PlatformSettingsPage() {
  const queryClient = useQueryClient();
  const [searchParams, setSearchParams] = useSearchParams();
  const rawSection = searchParams.get('section');
  const activeSection = ['general', 'ai-runtime', 'whatsapp'].includes(rawSection as string) ? rawSection : 'general';
  const setSection = (section: string) => setSearchParams({ section });
  const [form, setForm] = useState<PlatformSettings | null>(null);
  const [modelReason, setModelReason] = useState<string>('');
  const [selectedModel, setSelectedModel] = useState<string>('');

  const settingsQuery = useQuery({
    queryKey: ['superadmin-settings'],
    queryFn: () => superAdminApi.getPlatformSettings() as Promise<PlatformSettings>,
  });

  const modelsQuery = useQuery({
    queryKey: ['admin-ai-models'],
    queryFn: adminAiApi.getModels,
  });

  useEffect(() => {
    if (settingsQuery.data) {
      setForm(settingsQuery.data);
      setSelectedModel(settingsQuery.data.aiRuntime.defaultModel?.id ?? '');
    }
  }, [settingsQuery.data]);

  const saveSettingsMutation = useMutation({
    mutationFn: () =>
      superAdminApi.updatePlatformSettings({
        general: form!.general,
        defaults: form!.defaults,
        gateway: {
          baileysServerUrl: form!.gateway.baileysServerUrl,
          metaCloudWebhookUrl: form!.gateway.metaCloudWebhookUrl,
          enableCoexistence: form!.gateway.enableCoexistence,
        },
      }),
    onSuccess: () => {
      toast.success('Platform settings saved successfully');
      queryClient.invalidateQueries({ queryKey: ['superadmin-settings'] });
    },
    onError: (err: Error) => toast.error(`Saving settings failed: ${err.message}`),
  });

  const setDefaultMutation = useMutation({
    mutationFn: () => adminAiApi.setDefaultModel(selectedModel, modelReason.trim()),
    onSuccess: () => {
      toast.success('Platform global default AI model updated');
      setModelReason('');
      queryClient.invalidateQueries({ queryKey: ['superadmin-settings'] });
      queryClient.invalidateQueries({ queryKey: ['admin-ai-models'] });
      queryClient.invalidateQueries({ queryKey: ['admin-ai-businesses'] });
    },
    onError: (err: Error) => toast.error(`Default model update failed: ${err.message}`),
  });

  const testManagedMutation = useMutation({
    mutationFn: adminAiApi.testManagedCredential,
    onSuccess: (res) => {
      if (res.status === 'valid' || res.status === 'active') {
        toast.success('Managed Gemini credential verified successfully');
      } else {
        toast.info(`Managed credential status: ${res.status}`);
      }
      queryClient.invalidateQueries({ queryKey: ['superadmin-settings'] });
    },
    onError: (err: Error) => toast.error(`Managed credential verification failed: ${err.message}`),
  });

  if (settingsQuery.isLoading || modelsQuery.isLoading || !form) {
    return (
      <div className="space-y-6">
        <Skeleton className="h-24 rounded-2xl" />
        <Skeleton className="h-64 rounded-2xl" />
        <Skeleton className="h-64 rounded-2xl" />
      </div>
    );
  }

  if (settingsQuery.isError || modelsQuery.isError) {
    return (
      <div className="rounded-2xl border border-rose-200 bg-rose-50/60 p-8 text-center">
        <AlertCircle className="mx-auto h-7 w-7 text-rose-600" />
        <h3 className="mt-2 text-sm font-bold text-rose-800">Unable to load platform settings</h3>
        <p className="mt-1 text-xs text-rose-600">Please verify connection and retry.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => {
            settingsQuery.refetch();
            modelsQuery.refetch();
          }}
          className="mt-3 rounded-xl border-rose-300 text-rose-700 text-xs"
        >
          <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
        </Button>
      </div>
    );
  }

  // Canonical eligible primary models
  const eligibleModels = (modelsQuery.data ?? []).filter(
    (m: AiModel) =>
      m.provider === 'gemini' &&
      m.status === 'active' &&
      (m.approval_status === 'approved' || m.approval_status === undefined) &&
      (m.runtime_compatible ?? true) &&
      (m.business_selectable ?? m.enabled_for_businesses) &&
      !m.fallback_only &&
      !m.is_internal
  );

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Platform Settings"
        subtitle="Authoritative platform defaults, onboarding parameters, and AI runtime infrastructure configuration."
        primaryAction={
          <Button
            type="button"
            disabled={saveSettingsMutation.isPending}
            onClick={() => saveSettingsMutation.mutate()}
            className="bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl text-xs font-semibold h-9 px-4"
          >
            <Save className="mr-1.5 h-3.5 w-3.5" />
            {saveSettingsMutation.isPending ? 'Saving…' : 'Save Settings'}
          </Button>
        }
      />


      {/* Navigation tabs */}
      <div className="overflow-x-auto mb-6">
        <div className="flex min-w-max items-center gap-1 rounded-xl border border-slate-200/80 bg-white p-1 shadow-xs">
          <button
            type="button"
            onClick={() => setSection('general')}
            className={`flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-semibold transition-colors ${
              activeSection === 'general' ? 'bg-[#16A34A] text-white shadow-xs' : 'text-slate-500 hover:bg-slate-50 hover:text-slate-900'
            }`}
          >
            General Defaults
          </button>
          <button
            type="button"
            onClick={() => setSection('ai-runtime')}
            className={`flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-semibold transition-colors ${
              activeSection === 'ai-runtime' ? 'bg-[#16A34A] text-white shadow-xs' : 'text-slate-500 hover:bg-slate-50 hover:text-slate-900'
            }`}
          >
            AI Runtime
          </button>
          <button
            type="button"
            onClick={() => setSection('whatsapp')}
            className={`flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-semibold transition-colors ${
              activeSection === 'whatsapp' ? 'bg-[#16A34A] text-white shadow-xs' : 'text-slate-500 hover:bg-slate-50 hover:text-slate-900'
            }`}
          >
            WhatsApp Gateway
          </button>
        </div>
      </div>

      {/* 1. General Platform Settings */}
      {activeSection === 'general' && (
      <div className="space-y-6">
      <section className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs space-y-4">
        <h2 className="text-sm font-bold text-slate-900">General Platform Defaults</h2>
        <div className="grid gap-4 md:grid-cols-2 text-xs">
          <div>
            <label htmlFor="settings-platform-name" className="font-semibold text-slate-700 block mb-1">
              Platform Name
            </label>
            <input
              id="settings-platform-name"
              type="text"
              value={form.general.platformName}
              onChange={(e) =>
                setForm({ ...form, general: { ...form.general, platformName: e.target.value } })
              }
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>

          <div>
            <label htmlFor="settings-support-email" className="font-semibold text-slate-700 block mb-1">
              Support Email
            </label>
            <input
              id="settings-support-email"
              type="email"
              value={form.general.supportEmail}
              onChange={(e) =>
                setForm({ ...form, general: { ...form.general, supportEmail: e.target.value } })
              }
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>

          <div>
            <label htmlFor="settings-support-whatsapp" className="font-semibold text-slate-700 block mb-1">
              Support WhatsApp Number
            </label>
            <input
              id="settings-support-whatsapp"
              type="tel"
              placeholder="e.g. 0311 0139271 or +92 311 0139271"
              value={form.general.supportWhatsapp ?? ''}
              onChange={(e) =>
                setForm({ ...form, general: { ...form.general, supportWhatsapp: e.target.value } })
              }
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
            <p className="mt-1 text-[11px] text-slate-500">
              Shown as a &quot;Contact us on WhatsApp&quot; button on the web menu of a restaurant whose free trial has ended.
            </p>
          </div>

          <div>
            <label htmlFor="settings-default-currency" className="font-semibold text-slate-700 block mb-1">
              Default Currency
            </label>
            <input
              id="settings-default-currency"
              type="text"
              value={form.general.defaultCurrency}
              onChange={(e) =>
                setForm({ ...form, general: { ...form.general, defaultCurrency: e.target.value } })
              }
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>

          <div>
            <label htmlFor="settings-default-timezone" className="font-semibold text-slate-700 block mb-1">
              Default Timezone
            </label>
            <input
              id="settings-default-timezone"
              type="text"
              value={form.general.defaultTimezone}
              onChange={(e) =>
                setForm({ ...form, general: { ...form.general, defaultTimezone: e.target.value } })
              }
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>
        </div>

        <label className="flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer pt-2">
          <input
            type="checkbox"
            checked={form.general.allowPublicSignups}
            onChange={(e) =>
              setForm({
                ...form,
                general: { ...form.general, allowPublicSignups: e.target.checked },
              })
            }
            className="rounded text-[#16A34A] focus:ring-[#16A34A]"
          />
          Allow Public Self-Signups (creates pending business approval)
        </label>
      </section>

      {/* 2. Onboarding Defaults */}
      <section className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs space-y-4">
        <h2 className="text-sm font-bold text-slate-900">Onboarding &amp; Trial Parameters</h2>
        <div className="grid gap-4 md:grid-cols-2 text-xs">
          <div>
            <label htmlFor="settings-default-plan" className="font-semibold text-slate-700 block mb-1">
              Default Subscription Plan
            </label>
            <select
              id="settings-default-plan"
              value={form.defaults.defaultPlan ?? ''}
              onChange={(e) =>
                setForm({
                  ...form,
                  defaults: { ...form.defaults, defaultPlan: e.target.value || null },
                })
              }
              className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">No automatic plan (Manual approval)</option>
              <option value="Starter">Starter</option>
              <option value="Pro">Pro</option>
              <option value="Business">Business</option>
            </select>
          </div>

          <div>
            <label htmlFor="settings-trial-days" className="font-semibold text-slate-700 block mb-1">
              Trial Duration (Days)
            </label>
            <input
              id="settings-trial-days"
              type="number"
              min="0"
              max="365"
              value={String(form.defaults.trialDays)}
              onChange={(e) =>
                setForm({
                  ...form,
                  defaults: { ...form.defaults, trialDays: Math.max(0, Number(e.target.value)) },
                })
              }
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>
        </div>
      </section>

            </div>
      )}

      {/* 3. AI Runtime & Global Model Policy */}
      {activeSection === 'ai-runtime' && (
      <div className="space-y-6">
      <section className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs space-y-5">
        <div className="flex items-center gap-2.5 border-b border-slate-100 pb-3">
          <div className="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-50 text-[#16A34A]">
            <Settings2 className="h-4 w-4" />
          </div>
          <div>
            <h2 className="text-sm font-bold text-slate-900">AI Runtime Model Authority</h2>
            <p className="text-xs text-slate-500">
              Platform global default model inherited by all businesses without an explicit override.
            </p>
          </div>
        </div>

        <div className="grid gap-4 md:grid-cols-2 text-xs">
          <div>
            <label htmlFor="settings-global-model-select" className="font-semibold text-slate-700 block mb-1">
              Global Default Model <span className="text-rose-500">*</span>
            </label>
            <select
              id="settings-global-model-select"
              value={selectedModel}
              onChange={(e) => setSelectedModel(e.target.value)}
              className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            >
              {eligibleModels.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.display_name} ({m.provider_model_id})
                </option>
              ))}
            </select>
          </div>

          <div>
            <label htmlFor="settings-model-reason" className="font-semibold text-slate-700 block mb-1">
              Reason for Global Model Change <span className="text-rose-500">*</span>
            </label>
            <input
              id="settings-model-reason"
              type="text"
              value={modelReason}
              onChange={(e) => setModelReason(e.target.value)}
              placeholder="e.g. Upgrading platform baseline to Gemini 1.5 Pro"
              maxLength={500}
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
            />
          </div>
        </div>

        <Button
          type="button"
          disabled={!selectedModel || !modelReason.trim() || setDefaultMutation.isPending}
          onClick={() => setDefaultMutation.mutate()}
          className="bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl text-xs font-semibold h-9 px-4"
        >
          {setDefaultMutation.isPending ? 'Updating Global Model…' : 'Apply Global Model Change'}
        </Button>

        {/* Fallback Policy Banner */}
        <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-4 text-xs space-y-1.5">
          <div className="flex items-center gap-2">
            <Layers className="h-4 w-4 text-[#16A34A]" />
            <span className="font-bold text-slate-900">Runtime Failover Order (Read-Only)</span>
          </div>
          <p className="text-slate-600 font-mono text-[11px]">
            {form.aiRuntime.fallbackModels.length > 0
              ? form.aiRuntime.fallbackModels.join(' → ')
              : 'Configured via config/ai.php'}
          </p>
          <p className="text-[11px] text-slate-400">
            If the primary model returns rate-limiting or provider downtime, execution automatically cascades through this failover sequence.
          </p>
        </div>
      </section>

      {/* 4. Managed Gemini Credential */}
      <section className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs space-y-4">
        <div className="flex items-center gap-2.5 border-b border-slate-100 pb-3">
          <div className="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-50 text-[#16A34A]">
            <KeyRound className="h-4 w-4" />
          </div>
          <div>
            <h2 className="text-sm font-bold text-slate-900">Managed Gemini API Infrastructure</h2>
            <p className="text-xs text-slate-500">Platform-wide Gemini credential injected into runtime workers.</p>
          </div>
        </div>

        <div className="grid gap-3 text-xs sm:grid-cols-3">
          <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-3.5">
            <div className="text-[10px] uppercase font-semibold text-slate-400">Secret Status</div>
            <div className="mt-1 font-bold text-slate-900 flex items-center gap-1.5">
              {form.aiRuntime.managedCredential.configured ? (
                <>
                  <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                  <span className="text-emerald-700 capitalize">
                    {form.aiRuntime.managedCredential.status || 'Configured'}
                  </span>
                </>
              ) : (
                <span className="text-rose-600">Missing</span>
              )}
            </div>
          </div>

          <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-3.5">
            <div className="text-[10px] uppercase font-semibold text-slate-400">Credential Source</div>
            <div className="mt-1 font-bold text-slate-900">AWS Secrets Manager</div>
          </div>

          <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-3.5">
            <div className="text-[10px] uppercase font-semibold text-slate-400">Last Verified</div>
            <div className="mt-1 font-semibold text-slate-700">
              {form.aiRuntime.managedCredential.last_verified_at
                ? new Date(form.aiRuntime.managedCredential.last_verified_at).toLocaleString()
                : 'Not verified'}
            </div>
          </div>
        </div>

        <div className="flex items-center gap-3 pt-1">
          <Button
            type="button"
            variant="outline"
            disabled={!form.aiRuntime.managedCredential.configured || testManagedMutation.isPending}
            onClick={() => testManagedMutation.mutate()}
            className="rounded-xl border-slate-200 text-xs font-semibold h-9 px-4 hover:bg-slate-50"
          >
            <RefreshCw
              className={`mr-1.5 h-3.5 w-3.5 ${testManagedMutation.isPending ? 'animate-spin' : ''}`}
            />
            {testManagedMutation.isPending ? 'Testing Connection…' : 'Test Managed Connection'}
          </Button>
        </div>

        <p className="text-[11px] text-slate-400 leading-relaxed">
          Rotation is managed through AWS Secrets Manager; the application never stores or returns the managed key.
        </p>
      </section>

            <AiModelCatalogPanel />
      </div>
      )}

      {/* 5. WhatsApp Infrastructure */}
      {activeSection === 'whatsapp' && (
      <div className="space-y-6">
      <section className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs space-y-4">
        <h2 className="text-sm font-bold text-slate-900">WhatsApp Gateway Infrastructure</h2>
        <div className="grid gap-4 md:grid-cols-2 text-xs">
          <div>
            <label htmlFor="settings-baileys-url" className="font-semibold text-slate-700 block mb-1">
              Baileys Gateway Server URL
            </label>
            <input
              id="settings-baileys-url"
              type="text"
              value={form.gateway.baileysServerUrl}
              onChange={(e) =>
                setForm({ ...form, gateway: { ...form.gateway, baileysServerUrl: e.target.value } })
              }
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>

          <div>
            <label htmlFor="settings-meta-webhook" className="font-semibold text-slate-700 block mb-1">
              Meta Cloud Webhook URL
            </label>
            <input
              id="settings-meta-webhook"
              type="text"
              value={form.gateway.metaCloudWebhookUrl}
              onChange={(e) =>
                setForm({
                  ...form,
                  gateway: { ...form.gateway, metaCloudWebhookUrl: e.target.value },
                })
              }
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>
        </div>

        <p className="text-[11px] text-slate-400">
          Gateway session secret:{' '}
          <span className="font-semibold text-slate-600">
            {form.gateway.session_secret_configured
              ? 'Configured via environment / secret injection'
              : 'Missing'}
          </span>
          . Secrets cannot be edited here.
        </p>
      </section>
      </div>
      )}
    </div>
  );
}
