import { useState, useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Save, Eye, EyeOff, CheckCircle2, RefreshCw, AlertCircle } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { superAdminApi } from '../../../api/superadmin.api';

export interface BackendPlatformSettings {
  general: {
    platformName: string;
    supportEmail: string;
    defaultCurrency: string;
    defaultTimezone: string;
    allowPublicSignups: boolean;
    maintenanceMode: boolean;
  };
  defaults: {
    defaultPlan: string;
    trialDays: number;
    autoVerifyEmails: boolean;
    maxTeamMembersPerBusiness: number;
  };
  businessTypes: Record<string, boolean>;
  gateway: {
    baileysServerUrl: string;
    metaCloudWebhookUrl: string;
    sessionSecret: string;
    enableCoexistence: boolean;
  };
  aiEngine: {
    defaultModel: string;
    maxTokensPerReply: number;
    ragSimilarityThreshold: number;
    fallbackToHuman: boolean;
  };
  notifications: {
    adminNewSignupAlerts: boolean;
    gatewayDisconnections: boolean;
    aiFailureSpikes: boolean;
    dailyReportEmail: string;
  };
}

export function PlatformSettingsPage() {
  const queryClient = useQueryClient();
  const [showSecretKey, setShowSecretKey] = useState(false);
  const [saveToast, setSaveToast] = useState(false);

  // Fetch real platform settings from API
  const { data: apiData, isLoading, error, refetch } = useQuery({
    queryKey: ['superadmin-settings'],
    queryFn: async () => {
      const data = await superAdminApi.getPlatformSettings();
      return data as BackendPlatformSettings;
    },
  });

  const [formState, setFormState] = useState<BackendPlatformSettings | null>(null);

  useEffect(() => {
    if (apiData) {
      setFormState(apiData);
    }
  }, [apiData]);

  // Mutation to save settings to DB
  const saveMutation = useMutation({
    mutationFn: async (updated: BackendPlatformSettings) => {
      const data = await superAdminApi.updatePlatformSettings(updated);
      return data;
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-settings'] });
      setSaveToast(true);
      setTimeout(() => setSaveToast(false), 4000);
    },
  });



  const handleSave = (e: React.FormEvent) => {
    e.preventDefault();
    if (formState) {
      saveMutation.mutate(formState);
    }
  };

  if (isLoading || !formState) {
    return (
      <div className="space-y-6">
        <AdminHeader
          title="Platform Settings"
          subtitle="Global platform configuration, signup defaults, gateway secrets, and notification preferences."
        />
        <div className="bg-white rounded-2xl border border-brand-border/80 p-12 text-center flex flex-col items-center justify-center space-y-3 shadow-xs">
          <RefreshCw className="w-8 h-8 text-brand-primary animate-spin" />
          <p className="text-sm font-semibold text-brand-navy">Loading Live Platform Settings from Database...</p>
        </div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="space-y-6">
        <AdminHeader
          title="Platform Settings"
          subtitle="Global platform configuration, signup defaults, gateway secrets, and notification preferences."
        />
        <div className="bg-rose-50 border border-rose-200 rounded-2xl p-6 text-rose-800 space-y-3">
          <div className="flex items-center gap-2 font-bold text-sm">
            <AlertCircle className="w-5 h-5 text-rose-600" />
            Failed to Load Platform Settings
          </div>
          <p className="text-xs text-rose-700 font-medium">
            Could not fetch live platform configuration from the backend API.
          </p>
          <button
            onClick={() => refetch()}
            className="px-4 py-2 bg-rose-600 text-white rounded-xl text-xs font-semibold hover:bg-rose-700"
          >
            Retry Loading Settings
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Platform Settings"
        subtitle="Global platform configuration, signup defaults, gateway secrets, and notification preferences."
        primaryAction={
          <button
            onClick={handleSave}
            disabled={saveMutation.isPending}
            className="inline-flex items-center gap-2 px-4 py-2 text-xs font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover disabled:opacity-50 rounded-xl shadow-xs transition-all"
          >
            {saveMutation.isPending ? (
              <RefreshCw className="w-4 h-4 animate-spin" />
            ) : (
              <Save className="w-4 h-4" />
            )}
            Save Platform Settings
          </button>
        }
      />

      {saveToast && (
        <div className="p-3 bg-emerald-50 border border-emerald-200 rounded-xl text-xs font-semibold text-emerald-800 flex items-center justify-between animate-in fade-in duration-150">
          <span className="flex items-center gap-2">
            <CheckCircle2 className="w-4 h-4 text-emerald-600" />
            Platform settings successfully saved to database!
          </span>
          <button onClick={() => setSaveToast(false)} className="text-emerald-900 hover:underline">
            Dismiss
          </button>
        </div>
      )}

      <form onSubmit={handleSave} className="space-y-6">
        {/* 1. GENERAL */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">General Settings</h2>
            <p className="text-xs text-brand-muted">Core platform metadata</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
            <div>
              <label className="block font-semibold text-brand-navy mb-1">Platform Name</label>
              <input
                type="text"
                value={formState.general.platformName}
                onChange={(e) =>
                  setFormState({ ...formState, general: { ...formState.general, platformName: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Support Email</label>
              <input
                type="email"
                value={formState.general.supportEmail}
                onChange={(e) =>
                  setFormState({ ...formState, general: { ...formState.general, supportEmail: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Default Platform Currency</label>
              <select
                value={formState.general.defaultCurrency}
                onChange={(e) =>
                  setFormState({ ...formState, general: { ...formState.general, defaultCurrency: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-semibold"
              >
                <option value="PKR">PKR (Pakistani Rupee)</option>
                <option value="USD">USD (US Dollar)</option>
                <option value="AED">AED (UAE Dirham)</option>
              </select>
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Timezone</label>
              <input
                type="text"
                value={formState.general.defaultTimezone}
                onChange={(e) =>
                  setFormState({ ...formState, general: { ...formState.general, defaultTimezone: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
              />
            </div>
          </div>
        </div>

        {/* 2. REGISTRATION */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Registration & Onboarding Defaults</h2>
            <p className="text-xs text-brand-muted">Control new business signup rules</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs">
            <div className="flex items-center justify-between bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
              <div>
                <span className="font-semibold text-brand-navy block">Allow New Registrations</span>
                <span className="text-[11px] text-brand-muted">Enable public self-serve signup</span>
              </div>
              <input
                type="checkbox"
                checked={formState.general.allowPublicSignups}
                onChange={(e) =>
                  setFormState({
                    ...formState,
                    general: { ...formState.general, allowPublicSignups: e.target.checked },
                  })
                }
                className="w-4 h-4 text-brand-primary border-brand-border rounded focus:ring-brand-primary"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Default Trial Days</label>
              <input
                type="number"
                value={formState.defaults.trialDays}
                onChange={(e) =>
                  setFormState({
                    ...formState,
                    defaults: { ...formState.defaults, trialDays: parseInt(e.target.value) || 14 },
                  })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-semibold"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Default Signup Plan</label>
              <select
                value={formState.defaults.defaultPlan}
                onChange={(e) =>
                  setFormState({ ...formState, defaults: { ...formState.defaults, defaultPlan: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-semibold"
              >
                <option value="Starter">Starter Plan</option>
                <option value="Pro">Pro Plan</option>
                <option value="Business">Business Plan</option>
              </select>
            </div>
          </div>
        </div>

        {/* 3. BUSINESS VERTICALS */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Supported Business Verticals</h2>
            <p className="text-xs text-brand-muted">Toggle enabled business categories across platform</p>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
            {Object.entries(formState.businessTypes).map(([typeKey, isEnabled]) => (
              <div
                key={typeKey}
                onClick={() =>
                  setFormState({
                    ...formState,
                    businessTypes: {
                      ...formState.businessTypes,
                      [typeKey]: !isEnabled,
                    },
                  })
                }
                className={`p-3 rounded-xl border cursor-pointer transition-all flex items-center justify-between ${
                  isEnabled
                    ? 'bg-emerald-50/50 border-emerald-200 text-emerald-900 font-bold'
                    : 'bg-slate-50 border-slate-200 text-slate-400 font-medium'
                }`}
              >
                <span className="capitalize">{typeKey}</span>
                <input
                  type="checkbox"
                  checked={isEnabled}
                  onChange={() => {}}
                  className="w-4 h-4 text-emerald-600 rounded"
                />
              </div>
            ))}
          </div>
        </div>

        {/* 4. AI ENGINE */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">AI Engine Configuration</h2>
            <p className="text-xs text-brand-muted">Global Gemini LLM platform defaults</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs">
            <div>
              <label className="block font-semibold text-brand-navy mb-1">Default AI Model</label>
              <input
                type="text"
                value={formState.aiEngine.defaultModel}
                onChange={(e) =>
                  setFormState({
                    ...formState,
                    aiEngine: { ...formState.aiEngine, defaultModel: e.target.value },
                  })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-semibold"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Max Tokens per Reply</label>
              <input
                type="number"
                value={formState.aiEngine.maxTokensPerReply}
                onChange={(e) =>
                  setFormState({
                    ...formState,
                    aiEngine: { ...formState.aiEngine, maxTokensPerReply: parseInt(e.target.value) || 400 },
                  })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-semibold"
              />
            </div>

            <div className="flex items-center justify-between bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
              <div>
                <span className="font-semibold text-brand-navy block">Human Fallback on Failure</span>
                <span className="text-[11px] text-brand-muted">Route to human if AI encounters error</span>
              </div>
              <input
                type="checkbox"
                checked={formState.aiEngine.fallbackToHuman}
                onChange={(e) =>
                  setFormState({
                    ...formState,
                    aiEngine: { ...formState.aiEngine, fallbackToHuman: e.target.checked },
                  })
                }
                className="w-4 h-4 text-brand-primary rounded"
              />
            </div>
          </div>
        </div>

        {/* 5. WHATSAPP GATEWAY */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">WhatsApp Gateway Integration</h2>
            <p className="text-xs text-brand-muted">Baileys gateway WebSocket endpoints and secret credentials</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
            <div>
              <label className="block font-semibold text-brand-navy mb-1">Gateway Server URL</label>
              <input
                type="text"
                value={formState.gateway.baileysServerUrl}
                onChange={(e) =>
                  setFormState({
                    ...formState,
                    gateway: { ...formState.gateway, baileysServerUrl: e.target.value },
                  })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-mono"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Gateway Secret Key</label>
              <div className="relative">
                <input
                  type={showSecretKey ? 'text' : 'password'}
                  value={formState.gateway.sessionSecret}
                  onChange={(e) =>
                    setFormState({
                      ...formState,
                      gateway: { ...formState.gateway, sessionSecret: e.target.value },
                    })
                  }
                  className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-mono pr-10"
                />
                <button
                  type="button"
                  onClick={() => setShowSecretKey(!showSecretKey)}
                  className="absolute right-2.5 top-1/2 -translate-y-1/2 text-brand-muted hover:text-brand-navy"
                >
                  {showSecretKey ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                </button>
              </div>
            </div>
          </div>
        </div>

        {/* 6. ADMIN NOTIFICATIONS */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Admin Email & Alert Notifications</h2>
            <p className="text-xs text-brand-muted">Receive automatic alerts on critical events</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
            <div
              onClick={() =>
                setFormState({
                  ...formState,
                  notifications: {
                    ...formState.notifications,
                    adminNewSignupAlerts: !formState.notifications.adminNewSignupAlerts,
                  },
                })
              }
              className="p-3 rounded-xl bg-brand-bg/50 border border-brand-border/60 flex items-center justify-between cursor-pointer"
            >
              <span className="font-semibold text-brand-navy">New Signup Alerts</span>
              <input
                type="checkbox"
                checked={formState.notifications.adminNewSignupAlerts}
                onChange={() => {}}
                className="w-4 h-4 text-brand-primary rounded"
              />
            </div>

            <div
              onClick={() =>
                setFormState({
                  ...formState,
                  notifications: {
                    ...formState.notifications,
                    gatewayDisconnections: !formState.notifications.gatewayDisconnections,
                  },
                })
              }
              className="p-3 rounded-xl bg-brand-bg/50 border border-brand-border/60 flex items-center justify-between cursor-pointer"
            >
              <span className="font-semibold text-brand-navy">Gateway Disconnection Alerts</span>
              <input
                type="checkbox"
                checked={formState.notifications.gatewayDisconnections}
                onChange={() => {}}
                className="w-4 h-4 text-brand-primary rounded"
              />
            </div>

            <div
              onClick={() =>
                setFormState({
                  ...formState,
                  notifications: {
                    ...formState.notifications,
                    aiFailureSpikes: !formState.notifications.aiFailureSpikes,
                  },
                })
              }
              className="p-3 rounded-xl bg-brand-bg/50 border border-brand-border/60 flex items-center justify-between cursor-pointer"
            >
              <span className="font-semibold text-brand-navy">AI Error Spike Alerts</span>
              <input
                type="checkbox"
                checked={formState.notifications.aiFailureSpikes}
                onChange={() => {}}
                className="w-4 h-4 text-brand-primary rounded"
              />
            </div>
          </div>
        </div>

        <div className="flex justify-end pt-2">
          <button
            type="submit"
            disabled={saveMutation.isPending}
            className="px-6 py-2.5 font-semibold text-xs text-white bg-brand-primary hover:bg-brand-primary-hover disabled:opacity-50 rounded-xl shadow-md flex items-center gap-2"
          >
            {saveMutation.isPending ? (
              <RefreshCw className="w-4 h-4 animate-spin" />
            ) : (
              <Save className="w-4 h-4" />
            )}
            Save Platform Settings
          </button>
        </div>
      </form>
    </div>
  );
}
