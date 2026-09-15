import { useState } from 'react';
import { Settings, Shield, Bell, Cpu, MessageSquare, Save, Eye, EyeOff, CheckCircle2 } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { DEFAULT_PLATFORM_SETTINGS, PlatformSettings, BusinessType } from '../mock/mockAdminData';

export function PlatformSettingsPage() {
  const [settings, setSettings] = useState<PlatformSettings>(DEFAULT_PLATFORM_SETTINGS);
  const [showSecretKey, setShowSecretKey] = useState(false);
  const [saveToast, setSaveToast] = useState(false);

  const handleSave = (e: React.FormEvent) => {
    e.preventDefault();
    setSaveToast(true);
    setTimeout(() => setSaveToast(false), 3000);
  };

  const toggleBusinessType = (typeKey: BusinessType) => {
    setSettings((prev) => ({
      ...prev,
      businessTypes: {
        ...prev.businessTypes,
        [typeKey]: !prev.businessTypes[typeKey],
      },
    }));
  };

  const toggleNotification = (notifKey: keyof PlatformSettings['notifications']) => {
    setSettings((prev) => ({
      ...prev,
      notifications: {
        ...prev.notifications,
        [notifKey]: !prev.notifications[notifKey],
      },
    }));
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Platform Settings"
        subtitle="Global platform configuration, signup defaults, gateway secrets, and notification preferences."
        primaryAction={
          <button
            onClick={handleSave}
            className="inline-flex items-center gap-2 px-4 py-2 text-xs font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-xs transition-all"
          >
            <Save className="w-4 h-4" />
            Save Platform Settings
          </button>
        }
      />

      {saveToast && (
        <div className="p-3 bg-emerald-50 border border-emerald-200 rounded-xl text-xs font-semibold text-emerald-800 flex items-center justify-between animate-in fade-in duration-150">
          <span className="flex items-center gap-2">
            <CheckCircle2 className="w-4 h-4 text-emerald-600" />
            Platform settings successfully updated!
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
                value={settings.general.platformName}
                onChange={(e) =>
                  setSettings({ ...settings, general: { ...settings.general, platformName: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Support Email</label>
              <input
                type="email"
                value={settings.general.supportEmail}
                onChange={(e) =>
                  setSettings({ ...settings, general: { ...settings.general, supportEmail: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Default Platform Currency</label>
              <select
                value={settings.general.defaultCurrency}
                onChange={(e) =>
                  setSettings({ ...settings, general: { ...settings.general, defaultCurrency: e.target.value } })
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
                value={settings.general.timezone}
                onChange={(e) =>
                  setSettings({ ...settings, general: { ...settings.general, timezone: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
              />
            </div>
          </div>
        </div>

        {/* 2. SIGNUP */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Registration & Onboarding</h2>
            <p className="text-xs text-brand-muted">Control new business signup rules</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs">
            <div className="flex items-center justify-between bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
              <div>
                <span className="font-semibold text-brand-navy block">Allow New Registrations</span>
                <span className="text-[11px] text-brand-muted">Enable self-serve signup</span>
              </div>
              <input
                type="checkbox"
                checked={settings.signup.allowNewRegistrations}
                onChange={(e) =>
                  setSettings({ ...settings, signup: { ...settings.signup, allowNewRegistrations: e.target.checked } })
                }
                className="w-4 h-4 text-brand-primary border-brand-border rounded focus:ring-brand-primary"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Default Trial Days</label>
              <input
                type="number"
                value={settings.signup.defaultTrialDays}
                onChange={(e) =>
                  setSettings({
                    ...settings,
                    signup: { ...settings.signup, defaultTrialDays: parseInt(e.target.value) || 14 },
                  })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-semibold"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Default Signup Plan</label>
              <select
                value={settings.signup.defaultPlan}
                onChange={(e) =>
                  setSettings({ ...settings, signup: { ...settings.signup, defaultPlan: e.target.value as any } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-semibold"
              >
                <option value="Starter">Starter Plan</option>
                <option value="Pro">Pro Plan</option>
              </select>
            </div>
          </div>
        </div>

        {/* 3. BUSINESS TYPES */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Supported Business Verticals</h2>
            <p className="text-xs text-brand-muted">Toggle available business types across platform</p>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 text-xs">
            {(['restaurant', 'salon', 'clinic', 'ecommerce', 'agency', 'other'] as BusinessType[]).map((typeKey) => {
              const isEnabled = settings.businessTypes[typeKey];
              return (
                <div
                  key={typeKey}
                  onClick={() => toggleBusinessType(typeKey)}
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
              );
            })}
          </div>
        </div>

        {/* 4. AI PLATFORM SETTINGS */}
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
                value={settings.ai.defaultModel}
                disabled
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs bg-slate-100 text-slate-700 font-semibold"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">AI Failure Fallback</label>
              <input
                type="text"
                value={settings.ai.aiFailureFallback}
                onChange={(e) =>
                  setSettings({ ...settings, ai: { ...settings.ai, aiFailureFallback: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs"
              />
            </div>

            <div className="flex items-center justify-between bg-brand-bg/50 p-3 rounded-xl border border-brand-border/60">
              <div>
                <span className="font-semibold text-brand-navy block">AI Engine Enabled</span>
                <span className="text-[11px] text-brand-muted">Global AI master switch</span>
              </div>
              <input
                type="checkbox"
                checked={settings.ai.aiPlatformEnabled}
                onChange={(e) =>
                  setSettings({ ...settings, ai: { ...settings.ai, aiPlatformEnabled: e.target.checked } })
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
              <label className="block font-semibold text-brand-navy mb-1">Gateway WebSocket URL</label>
              <input
                type="text"
                value={settings.whatsapp.gatewayUrl}
                onChange={(e) =>
                  setSettings({ ...settings, whatsapp: { ...settings.whatsapp, gatewayUrl: e.target.value } })
                }
                className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-mono"
              />
            </div>

            <div>
              <label className="block font-semibold text-brand-navy mb-1">Gateway Secret Key</label>
              <div className="relative">
                <input
                  type={showSecretKey ? 'text' : 'password'}
                  value={settings.whatsapp.secretKey}
                  readOnly
                  className="w-full px-3 py-1.5 border border-brand-border rounded-lg text-xs font-mono pr-10 bg-slate-50"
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

          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-xs">
            {[
              { key: 'newBusinessSignup', label: 'New Business Signup' },
              { key: 'subscriptionExpired', label: 'Subscription Expired' },
              { key: 'whatsappDisconnected', label: 'WhatsApp Disconnected' },
              { key: 'criticalAiError', label: 'Critical AI Error' },
              { key: 'supportTicket', label: 'Support Ticket Created' },
            ].map((n) => {
              const isChecked = settings.notifications[n.key as keyof PlatformSettings['notifications']];
              return (
                <div
                  key={n.key}
                  onClick={() => toggleNotification(n.key as any)}
                  className="p-3 rounded-xl bg-brand-bg/50 border border-brand-border/60 flex items-center justify-between cursor-pointer"
                >
                  <span className="font-semibold text-brand-navy">{n.label}</span>
                  <input
                    type="checkbox"
                    checked={isChecked}
                    onChange={() => {}}
                    className="w-4 h-4 text-brand-primary rounded"
                  />
                </div>
              );
            })}
          </div>
        </div>

        <div className="flex justify-end pt-2">
          <button
            type="submit"
            className="px-6 py-2.5 font-semibold text-xs text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-md flex items-center gap-2"
          >
            <Save className="w-4 h-4" />
            Save Platform Settings
          </button>
        </div>
      </form>
    </div>
  );
}
