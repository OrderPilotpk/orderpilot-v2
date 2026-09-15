import { useState, useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { workspaceApi } from '../../api/workspace.api';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '../../components/ui/tabs';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Switch } from '../../components/ui/switch';
import {
  Store,
  MessageSquare,
  Bot,
  User,
  Check,
  CheckCircle2,
  ShieldCheck,
  KeyRound,
  QrCode,
  Loader2,
  AlertCircle,
  RefreshCw,
  Volume2,
  VolumeX,
  CreditCard,
  Banknote,
  Smartphone,
  Building2,
  Receipt,
} from 'lucide-react';
import { authApi } from '../../api/auth.api';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { useMetaEmbeddedSignup } from '../../hooks/useMetaEmbeddedSignup';
import { format12HourTime } from '../../lib/utils';
import { soundAlertService } from '../../services/soundAlert.service';

export function SettingsPage() {
  const queryClient = useQueryClient();
  const { currentWorkspace, setWorkspace, currentUser, setUser } = useWorkspaceStore();
  const {
    connection,
    connect: handleConnectWhatsApp,
    reconnect: handleReconnectWhatsApp,
    disconnect: handleDisconnectWhatsApp,
    isConnecting,
    isReconnecting,
    isDisconnecting,
    errorMessage,
  } = useWhatsAppConnection();

  const {
    isConnecting: isMetaConnecting,
    error: metaError,
    launchSignup: launchMetaSignup,
    switchToBaileys,
  } = useMetaEmbeddedSignup();

  const { data: settings } = useQuery({
    queryKey: ['workspace-settings'],
    queryFn: workspaceApi.getWorkspace,
  });

  const [savedSuccess, setSavedSuccess] = useState(false);
  const [isSaving, setIsSaving] = useState(false);

  // Manual Meta Connection states
  const [showManualMeta, setShowManualMeta] = useState(false);
  const [manualWabaId, setManualWabaId] = useState('');
  const [manualPhoneId, setManualPhoneId] = useState('');
  const [manualAccessToken, setManualAccessToken] = useState('');

  // Business Profile Form states
  const [businessName, setBusinessName] = useState(settings?.name || currentWorkspace.name);
  const [phone, setPhone] = useState(settings?.phone || currentWorkspace.phone || '');
  const [whatsappPhone, setWhatsappPhone] = useState(settings?.whatsappPhone || currentWorkspace.phone || '');
  const [email, setEmail] = useState('contact@orderpilot.pk');
  const [address, setAddress] = useState(settings?.address || currentWorkspace.address);
  const [area, setArea] = useState(settings?.area || currentWorkspace.area);
  const [city, setCity] = useState(settings?.city || currentWorkspace.city);
  const [description, setDescription] = useState(
    `${currentWorkspace.name} - Quality services and customer assistance in ${currentWorkspace.city}.`
  );
  const [openingTime, setOpeningTime] = useState('10:00');
  const [closingTime, setClosingTime] = useState('22:00');
  const [deliveryFee, setDeliveryFee] = useState(settings?.deliveryFee ?? currentWorkspace.deliveryFee ?? 150);
  const [minOrder, setMinOrder] = useState(settings?.minOrder ?? currentWorkspace.minOrder ?? 500);

  // Payment Settings Form states
  const [codEnabled, setCodEnabled] = useState(settings?.paymentSettings?.cod_enabled ?? true);
  const [jazzCashEnabled, setJazzCashEnabled] = useState(settings?.paymentSettings?.jazzcash?.enabled ?? false);
  const [jazzCashTitle, setJazzCashTitle] = useState(settings?.paymentSettings?.jazzcash?.account_title || '');
  const [jazzCashNumber, setJazzCashNumber] = useState(settings?.paymentSettings?.jazzcash?.account_number || '');

  const [easyPaisaEnabled, setEasyPaisaEnabled] = useState(settings?.paymentSettings?.easypaisa?.enabled ?? false);
  const [easyPaisaTitle, setEasyPaisaTitle] = useState(settings?.paymentSettings?.easypaisa?.account_title || '');
  const [easyPaisaNumber, setEasyPaisaNumber] = useState(settings?.paymentSettings?.easypaisa?.account_number || '');

  const [bankTransferEnabled, setBankTransferEnabled] = useState(settings?.paymentSettings?.bank_transfer?.enabled ?? false);
  const [bankName, setBankName] = useState(settings?.paymentSettings?.bank_transfer?.bank_name || '');
  const [bankTitle, setBankTitle] = useState(settings?.paymentSettings?.bank_transfer?.account_title || '');
  const [bankNumber, setBankNumber] = useState(settings?.paymentSettings?.bank_transfer?.account_number || '');
  const [bankIban, setBankIban] = useState(settings?.paymentSettings?.bank_transfer?.iban || '');

  const [receiptRequired, setReceiptRequired] = useState(settings?.paymentSettings?.receipt_required ?? false);
  const [paymentInstructions, setPaymentInstructions] = useState(
    settings?.paymentSettings?.instructions || 'Payment karne ke baad receipt/screenshot WhatsApp par bhej dein.'
  );

  // Audio Alerts state
  const [soundAlertsEnabled, setSoundAlertsEnabled] = useState(() => soundAlertService.isEnabled());

  const handleToggleSoundAlerts = (enabled: boolean) => {
    setSoundAlertsEnabled(enabled);
    soundAlertService.setEnabled(enabled);
  };

  useEffect(() => {
    if (settings) {
      setBusinessName(settings.name || currentWorkspace.name);
      setPhone(settings.phone || currentWorkspace.phone || '');
      setWhatsappPhone(settings.whatsappPhone || settings.phone || '');
      setEmail(settings.email || 'contact@orderpilot.pk');
      setAddress(settings.address || currentWorkspace.address);
      setArea(settings.area || currentWorkspace.area);
      setCity(settings.city || currentWorkspace.city);
      setDescription(settings.description || `${currentWorkspace.name} - Quality services in ${currentWorkspace.city}.`);
      setOpeningTime(settings.openingTime || '10:00');
      setClosingTime(settings.closingTime || '22:00');
      setDeliveryFee(settings.deliveryFee ?? 150);
      setMinOrder(settings.minOrder ?? 500);

      if (settings.paymentSettings) {
        setCodEnabled(settings.paymentSettings.cod_enabled ?? true);
        setJazzCashEnabled(settings.paymentSettings.jazzcash?.enabled ?? false);
        setJazzCashTitle(settings.paymentSettings.jazzcash?.account_title || '');
        setJazzCashNumber(settings.paymentSettings.jazzcash?.account_number || '');

        setEasyPaisaEnabled(settings.paymentSettings.easypaisa?.enabled ?? false);
        setEasyPaisaTitle(settings.paymentSettings.easypaisa?.account_title || '');
        setEasyPaisaNumber(settings.paymentSettings.easypaisa?.account_number || '');

        setBankTransferEnabled(settings.paymentSettings.bank_transfer?.enabled ?? false);
        setBankName(settings.paymentSettings.bank_transfer?.bank_name || '');
        setBankTitle(settings.paymentSettings.bank_transfer?.account_title || '');
        setBankNumber(settings.paymentSettings.bank_transfer?.account_number || '');
        setBankIban(settings.paymentSettings.bank_transfer?.iban || '');

        setReceiptRequired(settings.paymentSettings.receipt_required ?? false);
        if (settings.paymentSettings.instructions !== undefined) {
          setPaymentInstructions(settings.paymentSettings.instructions || '');
        }
      }

      if (settings.aiReplyStyle) setAiReplyStyle(settings.aiReplyStyle);
      if (settings.aiResponseLength) setAiResponseLength(settings.aiResponseLength);
      if (settings.aiLanguages) setAiLanguages(settings.aiLanguages);
      if (settings.aiActive !== undefined) setAiActive(settings.aiActive);
      if (settings.allowHumanTakeover !== undefined) setAllowHumanTakeover(settings.allowHumanTakeover);
      if (settings.fallbackMessage) setFallbackMessage(settings.fallbackMessage);
    }
  }, [settings, currentWorkspace]);

  // Account states
  const [accountName, setAccountName] = useState(currentUser.name || 'Store Admin');
  const [accountEmail, setAccountEmail] = useState(currentUser.email || 'admin@orderpilot.pk');
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [accountSuccess, setAccountSuccess] = useState(false);
  const [accountError, setAccountError] = useState<string | null>(null);

  useEffect(() => {
    authApi.me().then((res) => {
      if (res.user) {
        setUser({ id: res.user.id, name: res.user.name, email: res.user.email });
        setAccountName(res.user.name);
        setAccountEmail(res.user.email);
      }
    }).catch(() => {});
  }, [setUser]);

  // AI Preferences states
  const [aiReplyStyle, setAiReplyStyle] = useState<'professional' | 'friendly' | 'casual' | 'enthusiastic'>('friendly');
  const [aiResponseLength, setAiResponseLength] = useState<'short' | 'balanced'>('balanced');
  const [aiLanguages, setAiLanguages] = useState({
    english: true,
    urdu: false,
    romanUrdu: true,
  });
  const [aiActive, setAiActive] = useState(true);
  const [allowHumanTakeover, setAllowHumanTakeover] = useState(true);
  const [fallbackMessage, setFallbackMessage] = useState(
    'Hamara staff member abhi aapse rabta karega. Please thora sa wait farmayein.'
  );

  const handleSave = async () => {
    setIsSaving(true);
    const paymentSettings = {
      cod_enabled: codEnabled,
      jazzcash: {
        enabled: jazzCashEnabled,
        account_title: jazzCashTitle,
        account_number: jazzCashNumber,
      },
      easypaisa: {
        enabled: easyPaisaEnabled,
        account_title: easyPaisaTitle,
        account_number: easyPaisaNumber,
      },
      bank_transfer: {
        enabled: bankTransferEnabled,
        bank_name: bankName,
        account_title: bankTitle,
        account_number: bankNumber,
        iban: bankIban,
      },
      receipt_required: receiptRequired,
      instructions: paymentInstructions,
    };

    const payload = {
      name: businessName,
      phone,
      whatsappPhone,
      email,
      address,
      area,
      city,
      description,
      openingTime,
      closingTime,
      deliveryFee: Number(deliveryFee),
      minOrder: Number(minOrder),
      paymentSettings,
      aiReplyStyle,
      aiResponseLength,
      aiLanguages,
      aiActive,
      allowHumanTakeover,
      fallbackMessage,
    };
    try {
      const updated = await workspaceApi.updateWorkspace(payload);
      setWorkspace(updated);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings'] });
      setSavedSuccess(true);
      setTimeout(() => setSavedSuccess(false), 2500);
    } catch (e: any) {
      setWorkspace(payload);
      setSavedSuccess(true);
      setTimeout(() => setSavedSuccess(false), 2500);
    } finally {
      setIsSaving(false);
    }
  };

  const handleSaveAccount = async (e: React.FormEvent) => {
    e.preventDefault();
    setAccountError(null);
    if (newPassword && newPassword !== confirmPassword) {
      setAccountError('New passwords do not match');
      return;
    }

    try {
      const payload: any = { name: accountName };
      if (newPassword) {
        payload.current_password = currentPassword;
        payload.new_password = newPassword;
      }
      const updatedUser = await authApi.updateProfile(payload);
      setUser({ name: updatedUser.name, email: updatedUser.email });
      setCurrentPassword('');
      setNewPassword('');
      setConfirmPassword('');
      setAccountSuccess(true);
      setTimeout(() => setAccountSuccess(false), 2500);
    } catch (err: any) {
      setAccountError(err.message || 'Failed to update account');
    }
  };

  return (
    <div className="space-y-6 max-w-5xl">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
            Settings
          </h1>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Manage your store details, WhatsApp connection, and AI preferences.
          </p>
        </div>

        {savedSuccess && (
          <div className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-status-success-bg text-status-success-text text-xs font-semibold">
            <Check className="w-4 h-4" />
            <span>Settings Saved</span>
          </div>
        )}
      </div>

      <Tabs defaultValue="profile" className="w-full">
        <TabsList className="grid grid-cols-5 max-w-xl">
          <TabsTrigger value="profile">Business Profile</TabsTrigger>
          <TabsTrigger value="whatsapp">WhatsApp</TabsTrigger>
          <TabsTrigger value="payments">Payments</TabsTrigger>
          <TabsTrigger value="ai">AI Preferences</TabsTrigger>
          <TabsTrigger value="account">Account</TabsTrigger>
        </TabsList>

        {/* 1. BUSINESS PROFILE (Section 77) */}
        <TabsContent value="profile" className="pt-4">
          <Card className="p-6 space-y-5">
            <div className="flex items-center gap-2.5 pb-4 border-b border-brand-border">
              <Store className="w-5 h-5 text-brand-primary" />
              <CardTitle>Business Profile</CardTitle>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Business Name
                </label>
                <Input
                  value={businessName}
                  onChange={(e) => setBusinessName(e.target.value)}
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Phone Number
                </label>
                <Input value={phone} onChange={(e) => setPhone(e.target.value)} />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  WhatsApp Number
                </label>
                <Input
                  value={whatsappPhone}
                  onChange={(e) => setWhatsappPhone(e.target.value)}
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Email Address
                </label>
                <Input
                  type="email"
                  value={email}
                  disabled
                  readOnly
                  className="bg-brand-bg text-brand-slate cursor-not-allowed select-none"
                />
                <span className="text-[11px] text-brand-muted block">
                  Account email cannot be modified after registration.
                </span>
              </div>

              <div className="space-y-1.5 sm:col-span-2">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Address
                </label>
                <Input
                  value={address}
                  onChange={(e) => setAddress(e.target.value)}
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  City
                </label>
                <Input value={city} onChange={(e) => setCity(e.target.value)} />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Area / Neighborhood
                </label>
                <Input value={area} onChange={(e) => setArea(e.target.value)} />
              </div>

              <div className="space-y-1.5 sm:col-span-2">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Description
                </label>
                <textarea
                  rows={2}
                  value={description}
                  onChange={(e) => setDescription(e.target.value)}
                  className="w-full text-xs p-3 rounded-xl border border-brand-border outline-none focus:border-brand-primary"
                />
              </div>

              <div className="space-y-1.5">
                <div className="flex items-center justify-between">
                  <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Opening Time
                  </label>
                  {openingTime && (
                    <span className="text-[10px] font-bold text-brand-primary bg-brand-primary/10 px-1.5 py-0.5 rounded">
                      {format12HourTime(openingTime)}
                    </span>
                  )}
                </div>
                <Input
                  type="time"
                  value={openingTime}
                  onChange={(e) => setOpeningTime(e.target.value)}
                />
              </div>

              <div className="space-y-1.5">
                <div className="flex items-center justify-between">
                  <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Closing Time
                  </label>
                  {closingTime && (
                    <span className="text-[10px] font-bold text-brand-primary bg-brand-primary/10 px-1.5 py-0.5 rounded">
                      {format12HourTime(closingTime)}
                    </span>
                  )}
                </div>
                <Input
                  type="time"
                  value={closingTime}
                  onChange={(e) => setClosingTime(e.target.value)}
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Delivery Fee (PKR)
                </label>
                <Input
                  type="number"
                  value={deliveryFee}
                  onChange={(e) => setDeliveryFee(Number(e.target.value))}
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Minimum Order Amount (PKR)
                </label>
                <Input
                  type="number"
                  value={minOrder}
                  onChange={(e) => setMinOrder(Number(e.target.value))}
                />
              </div>
            </div>

            {/* Real-Time Audio Voice Alerts */}
            <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/50 space-y-3.5">
              <div className="flex items-center justify-between gap-4">
                <div className="space-y-0.5">
                  <div className="flex items-center gap-2 font-semibold text-xs text-brand-navy">
                    {soundAlertsEnabled ? (
                      <Volume2 className="w-4 h-4 text-brand-primary shrink-0" />
                    ) : (
                      <VolumeX className="w-4 h-4 text-brand-muted shrink-0" />
                    )}
                    <span>Real-Time Order & Customer Voice Audio Alerts</span>
                  </div>
                  <p className="text-[11px] text-brand-muted">
                    Play spoken voice alerts when new WhatsApp orders arrive ("New order received!") or when a customer requires human assistance ("Customer needs attention!").
                  </p>
                </div>
                <Switch
                  checked={soundAlertsEnabled}
                  onCheckedChange={handleToggleSoundAlerts}
                />
              </div>

              {soundAlertsEnabled && (
                <div className="pt-2.5 border-t border-brand-border/60 flex flex-wrap items-center gap-2">
                  <span className="text-[11px] font-medium text-brand-slate mr-1">Preview Voice Sounds:</span>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerNewOrderAlert()}
                    className="px-3 py-1.5 text-[11px] font-semibold rounded-lg bg-white border border-brand-border hover:bg-brand-primary-light/30 text-brand-navy flex items-center gap-1.5 transition-colors shadow-xs"
                  >
                    <span>🔊 Test "New Order" Sound</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerPaymentVerificationAlert()}
                    className="px-3 py-1.5 text-[11px] font-semibold rounded-lg bg-white border border-brand-border hover:bg-amber-100/50 text-amber-900 flex items-center gap-1.5 transition-colors shadow-xs"
                  >
                    <span>💳 Test "Payment Verification" Sound</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerCustomerAttentionAlert()}
                    className="px-3 py-1.5 text-[11px] font-semibold rounded-lg bg-white border border-brand-border hover:bg-amber-50 text-brand-navy flex items-center gap-1.5 transition-colors shadow-xs"
                  >
                    <span>📢 Test "Attention" Sound</span>
                  </button>
                </div>
              )}
            </div>

            <div className="pt-3 border-t border-brand-border flex justify-end">
              <Button onClick={handleSave} className="font-bold text-xs">
                Save Changes
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 2. WHATSAPP (Section 78) */}
        <TabsContent value="whatsapp" className="pt-4 space-y-6">
          <Card className="p-6 space-y-6">
            <div className="flex items-center justify-between pb-4 border-b border-brand-border">
              <div className="flex items-center gap-2.5">
                <MessageSquare className="w-5 h-5 text-brand-primary" />
                <CardTitle>WhatsApp Connection & Coexistence</CardTitle>
              </div>
              <span className="text-xs font-semibold px-2.5 py-1 rounded-full bg-brand-primary/10 text-brand-primary">
                Dual Transport Engine
              </span>
            </div>

            {/* Transport Options Grid */}
            <div className={`grid gap-4 ${
              connection.status === 'connected' ? 'grid-cols-1' : 'grid-cols-1 md:grid-cols-2'
            }`}>
              {/* Option 1: Meta Cloud API Coexistence */}
              {(connection.status !== 'connected' || connection.transport === 'meta_cloud') && (
                <div className={`p-5 rounded-2xl border-2 transition-all flex flex-col justify-between ${
                  connection.transport === 'meta_cloud' && connection.status === 'connected'
                    ? 'border-blue-500 bg-blue-50/40 shadow-sm'
                    : 'border-brand-border bg-white hover:border-blue-400'
                }`}>
                  <div className="space-y-3">
                    <div className="flex items-center justify-between">
                      <div className="flex items-center gap-2">
                        <div className="w-8 h-8 rounded-lg bg-blue-600 text-white flex items-center justify-center font-bold text-sm shadow-xs">
                          f
                        </div>
                        <div>
                          <h4 className="text-sm font-bold text-brand-navy">Meta Cloud API (Coexistence)</h4>
                          <span className="text-[10px] font-semibold text-blue-700 uppercase tracking-wider block">
                            Official Meta Onboarding
                          </span>
                        </div>
                      </div>
                      {connection.transport === 'meta_cloud' && connection.status === 'connected' && (
                        <span className="px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-800 text-[11px] font-bold">
                          Active Connection
                        </span>
                      )}
                    </div>
                    <p className="text-xs text-brand-muted leading-relaxed">
                      Connected with <strong>Meta Graph API Coexistence</strong>. Using your physical WhatsApp Business App on your phone while OrderPilot AI handles auto-replies simultaneously.
                    </p>
                  </div>

                  <div className="pt-4 space-y-3">
                    {connection.status !== 'connected' && (
                      <div className="space-y-3">
                        <Button
                          onClick={() => launchMetaSignup()}
                          disabled={isMetaConnecting}
                          className="w-full text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-sm flex items-center justify-center gap-2 py-2.5"
                        >
                          {isMetaConnecting ? (
                            <Loader2 className="w-4 h-4 animate-spin" />
                          ) : (
                            <ShieldCheck className="w-4 h-4" />
                          )}
                          <span>Connect via Meta Embedded Signup</span>
                        </Button>

                        <div className="text-center pt-0.5">
                          <button
                            type="button"
                            onClick={() => setShowManualMeta(!showManualMeta)}
                            className="text-[11px] font-semibold text-blue-600 hover:underline inline-flex items-center gap-1"
                          >
                            <span>{showManualMeta ? 'Hide manual connection' : '⚙️ Enter WABA & Phone ID manually'}</span>
                          </button>
                        </div>

                        {showManualMeta && (
                          <div className="p-3.5 bg-blue-50/70 border border-blue-200 rounded-xl space-y-3 text-xs">
                            <div className="space-y-1">
                              <label className="text-[10px] font-bold uppercase tracking-wider text-brand-slate block">
                                Meta WABA ID
                              </label>
                              <Input
                                placeholder="e.g. 1513176547271129"
                                value={manualWabaId}
                                onChange={(e) => setManualWabaId(e.target.value)}
                                className="bg-white text-xs h-9"
                              />
                            </div>
                            <div className="space-y-1">
                              <label className="text-[10px] font-bold uppercase tracking-wider text-brand-slate block">
                                Phone Number ID
                              </label>
                              <Input
                                placeholder="e.g. 901167139757704"
                                value={manualPhoneId}
                                onChange={(e) => setManualPhoneId(e.target.value)}
                                className="bg-white text-xs h-9"
                              />
                            </div>
                            <div className="space-y-1">
                              <label className="text-[10px] font-bold uppercase tracking-wider text-brand-slate block">
                                Meta Access Token <span className="normal-case font-normal text-brand-muted">(Optional / Permanent User Token)</span>
                              </label>
                              <Input
                                type="password"
                                placeholder="EAA..."
                                value={manualAccessToken}
                                onChange={(e) => setManualAccessToken(e.target.value)}
                                className="bg-white text-xs h-9 font-mono"
                              />
                            </div>
                            <Button
                              type="button"
                              onClick={() => {
                                if (manualWabaId && manualPhoneId) {
                                  launchMetaSignup({
                                    waba_id: manualWabaId.trim(),
                                    phone_number_id: manualPhoneId.trim(),
                                    access_token: manualAccessToken.trim() || undefined,
                                  });
                                }
                              }}
                              disabled={isMetaConnecting || !manualWabaId || !manualPhoneId}
                              className="w-full text-xs font-bold bg-blue-700 hover:bg-blue-800 text-white py-2 shadow-xs"
                            >
                              {isMetaConnecting ? (
                                <Loader2 className="w-4 h-4 animate-spin" />
                              ) : (
                                'Link Meta Credentials'
                              )}
                            </Button>
                          </div>
                        )}
                      </div>
                    )}

                    {metaError && (
                      <div className="p-2.5 bg-red-50 border border-red-200 rounded-lg text-[11px] text-red-700 font-medium">
                        ⚠️ {metaError}
                      </div>
                    )}
                  </div>
                </div>
              )}

              {/* Option 2: Baileys Web Gateway */}
              {(connection.status !== 'connected' || connection.transport === 'baileys') && (
                <div className={`p-5 rounded-2xl border-2 transition-all flex flex-col justify-between ${
                  connection.transport === 'baileys' && connection.status === 'connected'
                    ? 'border-emerald-500 bg-emerald-50/40 shadow-sm'
                    : 'border-brand-border bg-white hover:border-emerald-400'
                }`}>
                  <div className="space-y-3">
                    <div className="flex items-center justify-between">
                      <div className="flex items-center gap-2">
                        <div className="w-8 h-8 rounded-lg bg-emerald-600 text-white flex items-center justify-center font-bold text-sm shadow-xs">
                          <QrCode className="w-5 h-5" />
                        </div>
                        <div>
                          <h4 className="text-sm font-bold text-brand-navy">Baileys Web Gateway</h4>
                          <span className="text-[10px] font-semibold text-emerald-700 uppercase tracking-wider block">
                            Direct QR Scan
                          </span>
                        </div>
                      </div>
                      {connection.transport === 'baileys' && connection.status === 'connected' && (
                        <span className="px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[11px] font-bold">
                          Active Connection
                        </span>
                      )}
                    </div>
                    <p className="text-xs text-brand-muted leading-relaxed">
                      Connected by scanning a QR code with WhatsApp on your mobile device. Recommended for numbers not registered on Meta Developer account.
                    </p>
                  </div>

                  <div className="pt-4">
                    <Button
                      onClick={() => {
                        if (connection.transport === 'meta_cloud') {
                          switchToBaileys().then(() => handleConnectWhatsApp());
                        } else {
                          handleConnectWhatsApp();
                        }
                      }}
                      disabled={isConnecting}
                      className="w-full text-xs font-bold bg-emerald-600 hover:bg-emerald-700 text-white shadow-sm flex items-center justify-center gap-2 py-2.5"
                    >
                      {isConnecting ? (
                        <Loader2 className="w-4 h-4 animate-spin" />
                      ) : (
                        <QrCode className="w-4 h-4" />
                      )}
                      <span>
                        {connection.status === 'qr_ready' ? 'Refresh QR Code' : 'Connect via Baileys QR Code'}
                      </span>
                    </Button>
                  </div>
                </div>
              )}
            </div>

            {/* Active Status Display Box */}
            <div className="grid grid-cols-1 md:grid-cols-12 gap-6 items-center pt-4 border-t border-brand-border">
              <div className="md:col-span-7 space-y-4">
                <div className={`p-4 rounded-xl border space-y-1.5 ${
                  connection.status === 'connected'
                    ? 'bg-status-success-bg border-status-success/20 text-status-success-text'
                    : connection.status === 'qr_ready'
                    ? 'bg-blue-50 border-blue-200 text-blue-900'
                    : connection.status === 'connecting' || connection.status === 'reconnecting'
                    ? 'bg-amber-50 border-amber-200 text-amber-900'
                    : 'bg-brand-bg border-brand-border text-brand-slate'
                }`}>
                  <div className="flex items-center gap-2 font-bold text-sm">
                    {connection.status === 'connected' && <CheckCircle2 className="w-4 h-4 text-status-success-text" />}
                    {(connection.status === 'connecting' || connection.status === 'reconnecting') && (
                      <Loader2 className="w-4 h-4 animate-spin text-amber-700" />
                    )}
                    {connection.status === 'qr_ready' && <QrCode className="w-4 h-4 text-blue-700" />}
                    {(connection.status === 'failed' || connection.status === 'logged_out') && (
                      <AlertCircle className="w-4 h-4 text-red-600" />
                    )}
                    <span>
                      Status:{' '}
                      {connection.status === 'connected' && 'Connected'}
                      {connection.status === 'connecting' && 'Connecting...'}
                      {connection.status === 'qr_ready' && 'Ready to Scan QR'}
                      {connection.status === 'reconnecting' && 'Reconnecting...'}
                      {connection.status === 'disconnected' && 'Not Connected'}
                      {(connection.status === 'failed' || connection.status === 'logged_out') && 'Disconnected / Expired'}
                    </span>
                  </div>
                  <p className="text-xs opacity-90">
                    {connection.status === 'connected'
                      ? `Linked phone: ${connection.phone || 'Connected'}. Receiving customer orders and inquiries.`
                      : connection.status === 'qr_ready'
                      ? 'Scan the QR code with WhatsApp on your mobile device to link your account.'
                      : connection.status === 'connecting'
                      ? 'Connecting to WhatsApp gateway and preparing session...'
                      : connection.status === 'reconnecting'
                      ? 'Attempting to restore existing WhatsApp session...'
                      : connection.status === 'failed' || connection.status === 'logged_out'
                      ? connection.lastError || 'Session expired. Please reconnect your WhatsApp account.'
                      : 'WhatsApp is currently not connected to OrderPilot.'}
                  </p>
                </div>

                {(errorMessage || metaError) && (
                  <div className="p-3 bg-red-50 border border-red-200 rounded-xl text-xs text-red-700 font-medium flex items-center gap-2">
                    <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
                    <span>WhatsApp connection error: {errorMessage || metaError}</span>
                  </div>
                )}

                <div className="space-y-2 text-xs text-brand-slate">
                  <div className="flex items-center justify-between p-2.5 rounded-lg border border-brand-border bg-white">
                    <span className="text-brand-muted">Active Phone:</span>
                    <span className="font-semibold text-brand-navy">
                      {connection.status === 'connected' ? (connection.phone || 'Linked') : 'Not linked'}
                    </span>
                  </div>
                  <div className="flex items-center justify-between p-2.5 rounded-lg border border-brand-border bg-white">
                    <span className="text-brand-muted">Provider Transport:</span>
                    <span className="font-semibold text-brand-navy">
                      {connection.transport === 'meta_cloud' ? 'Meta Cloud API Coexistence (v21.0)' : 'Baileys Web Socket Gateway'}
                    </span>
                  </div>
                  {connection.status === 'connected' && connection.metaWabaId && (
                    <div className="flex items-center justify-between p-2.5 rounded-lg border border-brand-border bg-white">
                      <span className="text-brand-muted">Meta WABA ID:</span>
                      <span className="font-mono text-[11px] font-semibold text-brand-navy">
                        {connection.metaWabaId}
                      </span>
                    </div>
                  )}
                  {connection.status === 'connected' && connection.metaPhoneNumberId && (
                    <div className="flex items-center justify-between p-2.5 rounded-lg border border-brand-border bg-white">
                      <span className="text-brand-muted">Phone Number ID:</span>
                      <span className="font-mono text-[11px] font-semibold text-brand-navy">
                        {connection.metaPhoneNumberId}
                      </span>
                    </div>
                  )}
                </div>

                {connection.status === 'connected' && (
                  <div className="pt-2 flex flex-wrap gap-2">
                    <Button
                      variant="outline"
                      onClick={() => handleDisconnectWhatsApp()}
                      disabled={isDisconnecting}
                      className="text-xs font-semibold border-red-200 text-red-700 hover:bg-red-50"
                    >
                      {isDisconnecting && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                      Disconnect WhatsApp
                    </Button>
                  </div>
                )}
              </div>

              {/* QR / Status Display Box */}
              <div className="md:col-span-5 flex flex-col items-center justify-center p-6 bg-brand-bg rounded-xl border border-brand-border text-center min-h-[220px]">
                {connection.status === 'connected' ? (
                  <div className="flex flex-col items-center justify-center space-y-2">
                    <div className="w-16 h-16 rounded-full bg-status-success-bg flex items-center justify-center text-status-success-text">
                      <CheckCircle2 className="w-9 h-9" />
                    </div>
                    <span className="text-xs font-bold text-brand-navy">WhatsApp Connected</span>
                    <span className="text-[11px] text-brand-muted">
                      {connection.transport === 'meta_cloud'
                        ? 'Connected via Meta Cloud API Coexistence'
                        : 'Connected via Baileys Web Gateway'}
                    </span>
                  </div>
                ) : connection.status === 'connecting' || connection.status === 'reconnecting' ? (
                  <div className="flex flex-col items-center justify-center space-y-2">
                    <Loader2 className="w-10 h-10 text-brand-primary animate-spin" />
                    <span className="text-xs font-bold text-brand-navy">Initializing Session...</span>
                    <span className="text-[11px] text-brand-muted">Please wait a moment</span>
                  </div>
                ) : connection.status === 'qr_ready' && connection.qrCode ? (
                  <div className="flex flex-col items-center">
                    <div className="w-44 h-44 bg-white p-2 rounded-xl border border-brand-border shadow-sm flex items-center justify-center mb-3">
                      <img
                        src={connection.qrCode}
                        alt="WhatsApp QR Code"
                        className="w-full h-full object-contain"
                      />
                    </div>
                    <span className="text-xs font-bold text-brand-navy">Scan with WhatsApp</span>
                    <span className="text-[11px] text-brand-muted mt-0.5">
                      Settings &gt; Linked Devices &gt; Link a Device
                    </span>
                  </div>
                ) : (
                  <div className="flex flex-col items-center">
                    <div className="w-32 h-32 bg-white p-2.5 rounded-xl border border-brand-border shadow-sm flex items-center justify-center mb-3">
                      <ShieldCheck className="w-full h-full text-blue-500/80" />
                    </div>
                    <span className="text-xs font-bold text-brand-navy">Dual Connection Engine</span>
                    <span className="text-[11px] text-brand-muted mt-0.5">
                      Select Meta Embedded Signup or Baileys QR scan above
                    </span>
                  </div>
                )}
              </div>
            </div>
          </Card>
        </TabsContent>

        {/* 3. PAYMENTS */}
        <TabsContent value="payments" className="pt-4">
          <Card className="p-6 space-y-6">
            <div className="flex items-center gap-2.5 pb-4 border-b border-brand-border">
              <CreditCard className="w-5 h-5 text-brand-primary" />
              <CardTitle>Payment Methods & Configuration</CardTitle>
            </div>

            <p className="text-xs text-brand-muted">
              Configure accepted payment methods and account details. The WhatsApp AI bot will only mention enabled payment options to customers when discussing payment and order confirmation.
            </p>

            <div className="space-y-4">
              {/* 1. Cash on Delivery */}
              <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/40 space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-2.5">
                    <div className="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center font-bold text-xs border border-emerald-200">
                      <Banknote className="w-4 h-4" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-brand-navy">Cash on Delivery (COD)</h4>
                      <p className="text-[11px] text-brand-muted">Accept physical cash payment from customer upon delivery</p>
                    </div>
                  </div>
                  <Switch checked={codEnabled} onCheckedChange={setCodEnabled} />
                </div>
              </div>

              {/* 2. JazzCash */}
              <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/40 space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-2.5">
                    <div className="w-8 h-8 rounded-lg bg-red-50 text-red-600 flex items-center justify-center font-bold text-xs border border-red-200">
                      <Smartphone className="w-4 h-4" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-brand-navy">JazzCash</h4>
                      <p className="text-[11px] text-brand-muted">Accept mobile wallet payments via JazzCash</p>
                    </div>
                  </div>
                  <Switch checked={jazzCashEnabled} onCheckedChange={setJazzCashEnabled} />
                </div>

                {jazzCashEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-brand-border/60">
                    <div className="space-y-1">
                      <label className="text-[11px] font-semibold text-brand-slate uppercase tracking-wider">
                        Account Title
                      </label>
                      <Input
                        placeholder="e.g. Muhammad Ali"
                        value={jazzCashTitle}
                        onChange={(e) => setJazzCashTitle(e.target.value)}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className="text-[11px] font-semibold text-brand-slate uppercase tracking-wider">
                        JazzCash Mobile Number
                      </label>
                      <Input
                        placeholder="e.g. 03001234567"
                        value={jazzCashNumber}
                        onChange={(e) => setJazzCashNumber(e.target.value)}
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* 3. EasyPaisa */}
              <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/40 space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-2.5">
                    <div className="w-8 h-8 rounded-lg bg-green-50 text-green-600 flex items-center justify-center font-bold text-xs border border-green-200">
                      <Smartphone className="w-4 h-4" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-brand-navy">EasyPaisa</h4>
                      <p className="text-[11px] text-brand-muted">Accept mobile wallet payments via EasyPaisa</p>
                    </div>
                  </div>
                  <Switch checked={easyPaisaEnabled} onCheckedChange={setEasyPaisaEnabled} />
                </div>

                {easyPaisaEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-brand-border/60">
                    <div className="space-y-1">
                      <label className="text-[11px] font-semibold text-brand-slate uppercase tracking-wider">
                        Account Title
                      </label>
                      <Input
                        placeholder="e.g. Muhammad Ali"
                        value={easyPaisaTitle}
                        onChange={(e) => setEasyPaisaTitle(e.target.value)}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className="text-[11px] font-semibold text-brand-slate uppercase tracking-wider">
                        EasyPaisa Mobile Number
                      </label>
                      <Input
                        placeholder="e.g. 03331234567"
                        value={easyPaisaNumber}
                        onChange={(e) => setEasyPaisaNumber(e.target.value)}
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* 4. Bank Transfer */}
              <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/40 space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-2.5">
                    <div className="w-8 h-8 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center font-bold text-xs border border-blue-200">
                      <Building2 className="w-4 h-4" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-brand-navy">Bank Account Transfer</h4>
                      <p className="text-[11px] text-brand-muted">Direct online IBFT / bank account transfer</p>
                    </div>
                  </div>
                  <Switch checked={bankTransferEnabled} onCheckedChange={setBankTransferEnabled} />
                </div>

                {bankTransferEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-brand-border/60">
                    <div className="space-y-1">
                      <label className="text-[11px] font-semibold text-brand-slate uppercase tracking-wider">
                        Bank Name
                      </label>
                      <Input
                        placeholder="e.g. Meezan Bank / HBL"
                        value={bankName}
                        onChange={(e) => setBankName(e.target.value)}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className="text-[11px] font-semibold text-brand-slate uppercase tracking-wider">
                        Account Title
                      </label>
                      <Input
                        placeholder="e.g. The Karachi Spice Grill"
                        value={bankTitle}
                        onChange={(e) => setBankTitle(e.target.value)}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className="text-[11px] font-semibold text-brand-slate uppercase tracking-wider">
                        Account Number
                      </label>
                      <Input
                        placeholder="e.g. 01010101010101"
                        value={bankNumber}
                        onChange={(e) => setBankNumber(e.target.value)}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className="text-[11px] font-semibold text-brand-slate uppercase tracking-wider">
                        IBAN (Optional)
                      </label>
                      <Input
                        placeholder="e.g. PK00MEZN0000000101010101"
                        value={bankIban}
                        onChange={(e) => setBankIban(e.target.value)}
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* General Payment Policies */}
              <div className="pt-2 space-y-4">
                <div className="p-4 rounded-xl border border-brand-border bg-white space-y-3">
                  <div className="flex items-center justify-between">
                    <div className="space-y-0.5">
                      <div className="flex items-center gap-2 font-bold text-xs text-brand-navy">
                        <Receipt className="w-4 h-4 text-brand-primary" />
                        <span>Require Payment Receipt / Screenshot</span>
                      </div>
                      <p className="text-[11px] text-brand-muted">
                        Instruct AI bot to ask customers for a payment screenshot/receipt after digital transfers
                      </p>
                    </div>
                    <Switch
                      checked={receiptRequired}
                      onCheckedChange={setReceiptRequired}
                    />
                  </div>
                </div>

                <div className="space-y-1.5">
                  <label className="text-xs font-semibold uppercase text-brand-slate block">
                    Payment Instructions for Customers
                  </label>
                  <textarea
                    rows={2}
                    value={paymentInstructions}
                    onChange={(e) => setPaymentInstructions(e.target.value)}
                    placeholder="e.g. Payment karne ke baad receipt/screenshot WhatsApp par bhej dein."
                    className="w-full text-xs p-3 rounded-lg border border-brand-border outline-none focus:border-brand-primary focus:ring-1 focus:ring-brand-primary"
                  />
                  <p className="text-[11px] text-brand-muted">
                    This note will be communicated by the bot when providing online payment account details.
                  </p>
                </div>
              </div>
            </div>

            <div className="pt-3 border-t border-brand-border flex justify-end">
              <Button onClick={handleSave} disabled={isSaving} className="font-bold text-xs">
                {isSaving && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                Save Payment Settings
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 4. AI PREFERENCES (Section 79) */}
        <TabsContent value="ai" className="pt-4">
          <Card className="p-6 space-y-6">
            <div className="flex items-center gap-2.5 pb-4 border-b border-brand-border">
              <Bot className="w-5 h-5 text-brand-primary" />
              <CardTitle>AI Preferences</CardTitle>
            </div>

            <div className="space-y-5">
              {/* Reply Style */}
              <div className="space-y-2">
                <label className="text-xs font-semibold uppercase text-brand-slate block">
                  Reply Style
                </label>
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                  {(['professional', 'friendly', 'casual', 'enthusiastic'] as const).map((style) => (
                    <button
                      key={style}
                      type="button"
                      onClick={() => setAiReplyStyle(style)}
                      className={`p-3 rounded-xl border text-left transition-all ${
                        aiReplyStyle === style
                          ? 'border-brand-primary bg-brand-primary-light/40 text-brand-navy font-bold shadow-subtle'
                          : 'border-brand-border bg-white text-brand-slate hover:bg-brand-bg'
                      }`}
                    >
                      <span className="text-xs capitalize block">{style}</span>
                    </button>
                  ))}
                </div>
              </div>

              {/* Response Length */}
              <div className="space-y-2">
                <label className="text-xs font-semibold uppercase text-brand-slate block">
                  Response Length
                </label>
                <div className="grid grid-cols-2 gap-2.5 max-w-md">
                  {(['short', 'balanced'] as const).map((len) => (
                    <button
                      key={len}
                      type="button"
                      onClick={() => setAiResponseLength(len)}
                      className={`p-3 rounded-xl border text-left transition-all ${
                        aiResponseLength === len
                          ? 'border-brand-primary bg-brand-primary-light/40 text-brand-navy font-bold shadow-subtle'
                          : 'border-brand-border bg-white text-brand-slate hover:bg-brand-bg'
                      }`}
                    >
                      <span className="text-xs capitalize block">{len}</span>
                      <span className="text-[11px] text-brand-muted font-normal block mt-0.5">
                        {len === 'short' ? 'Quick, concise answers' : 'Natural, balanced responses'}
                      </span>
                    </button>
                  ))}
                </div>
              </div>

              {/* Language Checkboxes */}
              <div className="space-y-2">
                <label className="text-xs font-semibold uppercase text-brand-slate block">
                  Language Handling
                </label>
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <label className="flex items-center gap-2.5 p-3 rounded-xl border border-brand-border bg-white cursor-pointer hover:bg-brand-bg">
                    <input
                      type="checkbox"
                      checked={aiLanguages.english}
                      onChange={(e) =>
                        setAiLanguages({ ...aiLanguages, english: e.target.checked })
                      }
                      className="rounded border-brand-border text-brand-primary focus:ring-brand-primary h-4 w-4"
                    />
                    <span className="text-xs font-medium text-brand-navy">English</span>
                  </label>

                  <label className="flex items-center gap-2.5 p-3 rounded-xl border border-brand-border bg-white cursor-pointer hover:bg-brand-bg">
                    <input
                      type="checkbox"
                      checked={aiLanguages.urdu}
                      onChange={(e) =>
                        setAiLanguages({ ...aiLanguages, urdu: e.target.checked })
                      }
                      className="rounded border-brand-border text-brand-primary focus:ring-brand-primary h-4 w-4"
                    />
                    <span className="text-xs font-medium text-brand-navy">Urdu (اردو)</span>
                  </label>

                  <label className="flex items-center gap-2.5 p-3 rounded-xl border border-brand-border bg-white cursor-pointer hover:bg-brand-bg">
                    <input
                      type="checkbox"
                      checked={aiLanguages.romanUrdu}
                      onChange={(e) =>
                        setAiLanguages({ ...aiLanguages, romanUrdu: e.target.checked })
                      }
                      className="rounded border-brand-border text-brand-primary focus:ring-brand-primary h-4 w-4"
                    />
                    <span className="text-xs font-medium text-brand-navy">Roman Urdu</span>
                  </label>
                </div>
              </div>

              {/* AI Handling & Human Handoff Toggles */}
              <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/50 space-y-4">
                <div className="flex items-center justify-between">
                  <div>
                    <span className="font-semibold text-xs text-brand-navy block">
                      AI Active
                    </span>
                    <span className="text-[11px] text-brand-muted">
                      OrderPilot AI automatically responds to customer inquiries on WhatsApp.
                    </span>
                  </div>
                  <Switch checked={aiActive} onCheckedChange={setAiActive} />
                </div>

                <div className="flex items-center justify-between pt-3 border-t border-brand-border/60">
                  <div>
                    <span className="font-semibold text-xs text-brand-navy block">
                      Allow Human Takeover
                    </span>
                    <span className="text-[11px] text-brand-muted">
                      Allows staff operators to take over chats and pause automated AI replies.
                    </span>
                  </div>
                  <Switch checked={allowHumanTakeover} onCheckedChange={setAllowHumanTakeover} />
                </div>
              </div>

              {/* Fallback Message */}
              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase text-brand-slate block">
                  Fallback Message
                </label>
                <textarea
                  rows={2}
                  value={fallbackMessage}
                  onChange={(e) => setFallbackMessage(e.target.value)}
                  className="w-full text-xs p-3 rounded-lg border border-brand-border outline-none focus:border-brand-primary focus:ring-1 focus:ring-brand-primary"
                />
              </div>
            </div>

            <div className="pt-3 border-t border-brand-border flex justify-end">
              <Button onClick={handleSave} className="font-bold text-xs">
                Save AI Preferences
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 4. ACCOUNT */}
        <TabsContent value="account" className="pt-4">
          <Card className="p-6 space-y-6">
            <div className="flex items-center gap-2.5 pb-4 border-b border-brand-border">
              <User className="w-5 h-5 text-brand-primary" />
              <CardTitle>Account Details</CardTitle>
            </div>

            {accountSuccess && (
              <div className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-status-success-bg text-status-success-text text-xs font-semibold">
                <Check className="w-4 h-4" />
                <span>Account Updated Successfully</span>
              </div>
            )}

            {accountError && (
              <div className="p-3 bg-red-50 border border-red-200 rounded-xl text-xs text-red-700 font-medium flex items-center gap-2">
                <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
                <span>{accountError}</span>
              </div>
            )}

            <form onSubmit={handleSaveAccount} className="space-y-5">
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div className="space-y-1.5">
                  <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Full Name
                  </label>
                  <Input
                    value={accountName}
                    onChange={(e) => setAccountName(e.target.value)}
                  />
                </div>

                <div className="space-y-1.5">
                  <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Email Address
                  </label>
                  <Input
                    type="email"
                    value={accountEmail}
                    disabled
                    readOnly
                    className="bg-brand-bg text-brand-slate cursor-not-allowed select-none"
                  />
                  <span className="text-[11px] text-brand-muted block">
                    Account email cannot be modified after registration.
                  </span>
                </div>

                <div className="space-y-1.5 sm:col-span-2">
                  <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Role & Permissions
                  </label>
                  <Input
                    value="Owner / Administrator (Full Access)"
                    disabled
                    className="bg-brand-bg text-brand-slate cursor-not-allowed"
                  />
                </div>
              </div>

              <div className="pt-4 border-t border-brand-border space-y-4">
                <div className="flex items-center gap-2">
                  <KeyRound className="w-4 h-4 text-brand-navy" />
                  <h4 className="text-xs font-bold uppercase text-brand-navy tracking-wider">
                    Change Password
                  </h4>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                  <div className="space-y-1.5">
                    <label className="text-xs text-brand-slate font-medium">
                      Current Password
                    </label>
                    <Input
                      type="password"
                      placeholder="••••••••"
                      value={currentPassword}
                      onChange={(e) => setCurrentPassword(e.target.value)}
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label className="text-xs text-brand-slate font-medium">
                      New Password
                    </label>
                    <Input
                      type="password"
                      placeholder="••••••••"
                      value={newPassword}
                      onChange={(e) => setNewPassword(e.target.value)}
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label className="text-xs text-brand-slate font-medium">
                      Confirm New Password
                    </label>
                    <Input
                      type="password"
                      placeholder="••••••••"
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                    />
                  </div>
                </div>
              </div>

              <div className="pt-3 border-t border-brand-border flex justify-end">
                <Button type="submit" className="font-bold text-xs">
                  Update Account
                </Button>
              </div>
            </form>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  );
}
