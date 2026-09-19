import { useState, useEffect } from 'react';
import { useSearchParams } from 'react-router-dom';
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
  Upload,
  Trash2,
} from 'lucide-react';
import { authApi } from '../../api/auth.api';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { useMetaEmbeddedSignup } from '../../hooks/useMetaEmbeddedSignup';
import { format12HourTime } from '../../lib/utils';
import { soundAlertService } from '../../services/soundAlert.service';

export function SettingsPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const activeTab = searchParams.get('tab') || 'profile';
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
    queryKey: ['workspace-settings', currentWorkspace.id],
    queryFn: workspaceApi.getWorkspace,
  });

  const [savedSuccess, setSavedSuccess] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);

  // Logo upload state
  const [isUploadingLogo, setIsUploadingLogo] = useState(false);
  const [logoUploadError, setLogoUploadError] = useState<string | null>(null);
  const [logoUploadSuccess, setLogoUploadSuccess] = useState(false);

  // Manual Meta Connection states
  const [showManualMeta, setShowManualMeta] = useState(false);
  const [manualWabaId, setManualWabaId] = useState('');
  const [manualPhoneId, setManualPhoneId] = useState('');
  const [manualAccessToken, setManualAccessToken] = useState('');

  // Business Profile Form states
  const [businessName, setBusinessName] = useState(settings?.name || currentWorkspace.name);
  const [phone, setPhone] = useState(settings?.phone || currentWorkspace.phone || '');
  const [whatsappPhone, setWhatsappPhone] = useState(settings?.whatsappPhone || currentWorkspace.phone || '');
  const [email, setEmail] = useState(settings?.email || currentWorkspace.email || '');
  const [address, setAddress] = useState(settings?.address || currentWorkspace.address);
  const [area, setArea] = useState(settings?.area || currentWorkspace.area);
  const [city, setCity] = useState(settings?.city || currentWorkspace.city);
  const [description, setDescription] = useState(
    settings?.description || currentWorkspace.description || ''
  );
  const [openingTime, setOpeningTime] = useState(settings?.openingTime || currentWorkspace.openingTime || '');
  const [closingTime, setClosingTime] = useState(settings?.closingTime || currentWorkspace.closingTime || '');
  const [deliveryFee, setDeliveryFee] = useState(settings?.deliveryFee ?? currentWorkspace.deliveryFee ?? null);
  const [minOrder, setMinOrder] = useState(settings?.minOrder ?? currentWorkspace.minOrder ?? null);

  // Payment Settings Form states
  const [codEnabled, setCodEnabled] = useState(settings?.paymentSettings?.cod_enabled ?? currentWorkspace.paymentSettings?.cod_enabled ?? false);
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
    settings?.paymentSettings?.instructions || ''
  );

  // Audio Alerts state
  const [soundAlertsEnabled, setSoundAlertsEnabled] = useState(() => soundAlertService.isEnabled());

  const handleToggleSoundAlerts = (enabled: boolean) => {
    setSoundAlertsEnabled(enabled);
    soundAlertService.setEnabled(enabled);
  };

  const handleLogoUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;

    if (!file.type.startsWith('image/')) {
      setLogoUploadError('Please select a valid image file (PNG, JPG, WEBP, or SVG).');
      return;
    }

    if (file.size > 2 * 1024 * 1024) {
      setLogoUploadError('Logo image size must not exceed 2 MB.');
      return;
    }

    setIsUploadingLogo(true);
    setLogoUploadError(null);
    try {
      const { logoUrl, workspace: updatedWorkspace } = await workspaceApi.uploadLogo(file);
      setWorkspace(updatedWorkspace);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings'] });
      setLogoUploadSuccess(true);
      setTimeout(() => setLogoUploadSuccess(false), 2500);
    } catch (err: any) {
      setLogoUploadError(err.message || 'Failed to upload logo.');
    } finally {
      setIsUploadingLogo(false);
      e.target.value = '';
    }
  };

  const handleRemoveLogo = async () => {
    setIsUploadingLogo(true);
    setLogoUploadError(null);
    try {
      const updated = await workspaceApi.updateWorkspace({ logoUrl: null });
      setWorkspace(updated);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings'] });
      setLogoUploadSuccess(true);
      setTimeout(() => setLogoUploadSuccess(false), 2500);
    } catch (err: any) {
      setLogoUploadError(err.message || 'Failed to remove logo.');
    } finally {
      setIsUploadingLogo(false);
    }
  };

  useEffect(() => {
    if (settings) {
      setBusinessName(settings.name || currentWorkspace.name);
      setPhone(settings.phone || currentWorkspace.phone || '');
      setWhatsappPhone(settings.whatsappPhone || settings.phone || '');
      setEmail(settings.email || currentWorkspace.email || '');
      setAddress(settings.address || currentWorkspace.address);
      setArea(settings.area || currentWorkspace.area);
      setCity(settings.city || currentWorkspace.city);
      setDescription(settings.description || '');
      setOpeningTime(settings.openingTime || '');
      setClosingTime(settings.closingTime || '');
      setDeliveryFee(settings.deliveryFee !== undefined ? settings.deliveryFee : null);
      setMinOrder(settings.minOrder !== undefined ? settings.minOrder : null);

      if (settings.logoUrl !== undefined && settings.logoUrl !== currentWorkspace.logoUrl) {
        setWorkspace({ logoUrl: settings.logoUrl });
      }

      if (settings.paymentSettings) {
        setCodEnabled(settings.paymentSettings.cod_enabled ?? false);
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
      if (settings.aiRequestedActive !== undefined) setAiActive(settings.aiRequestedActive);
      else if (settings.aiActive !== undefined) setAiActive(settings.aiActive);
      if (settings.allowHumanTakeover !== undefined && settings.allowHumanTakeover !== null) {
        setAllowHumanTakeover(settings.allowHumanTakeover);
      }
      if (settings.fallbackMessage !== undefined) setFallbackMessage(settings.fallbackMessage || '');
    }
  }, [settings, currentWorkspace]);

  // Account states
  const [accountName, setAccountName] = useState(currentUser.name || 'Store Admin');
  const [accountEmail, setAccountEmail] = useState(currentUser.email || '');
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
  const [aiActive, setAiActive] = useState(
    settings?.aiRequestedActive ?? settings?.aiActive ?? currentWorkspace.aiRequestedActive ?? currentWorkspace.aiActive ?? false
  );
  const [allowHumanTakeover, setAllowHumanTakeover] = useState(
    settings?.allowHumanTakeover ?? currentWorkspace.allowHumanTakeover ?? true
  );
  const [fallbackMessage, setFallbackMessage] = useState(
    settings?.fallbackMessage || currentWorkspace.fallbackMessage || ''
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

    setSaveError(null);

    const hoursPayload = (openingTime && closingTime)
      ? Array.from({ length: 7 }, (_, day) => ({
          day_of_week: day,
          open_time: openingTime.length === 5 ? `${openingTime}:00` : openingTime,
          close_time: closingTime.length === 5 ? `${closingTime}:00` : closingTime,
          is_closed: false,
        }))
      : undefined;

    const payload = {
      name: businessName,
      phone,
      whatsappPhone,
      email,
      address,
      area,
      city,
      description,
      deliveryFee: deliveryFee !== null && deliveryFee !== undefined && deliveryFee !== ('' as any) ? Number(deliveryFee) : null,
      minOrder: minOrder !== null && minOrder !== undefined && minOrder !== ('' as any) ? Number(minOrder) : null,
      hours: hoursPayload,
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
      queryClient.invalidateQueries({ queryKey: ['workspace-settings', currentWorkspace.id] });
      setSavedSuccess(true);
      setTimeout(() => setSavedSuccess(false), 2500);
    } catch (e: any) {
      setSaveError(e?.message || 'Failed to save settings. Please try again.');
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
          <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
            Settings
          </h1>
          <p className="text-sm text-slate-500 mt-1">
            Manage your store details, WhatsApp connection, and AI preferences.
          </p>
        </div>

        {savedSuccess && (
          <div className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-emerald-50 border border-emerald-200/60 text-[#16A34A] text-xs font-semibold shadow-xs">
            <Check className="w-4 h-4 text-[#16A34A]" />
            <span>Settings Saved</span>
          </div>
        )}
        {saveError && (
          <div className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-red-50 border border-red-200/60 text-red-600 text-xs font-semibold shadow-xs">
            <span>{saveError}</span>
          </div>
        )}
      </div>

      <Tabs value={activeTab} onValueChange={(val) => setSearchParams({ tab: val })} className="w-full">
        <TabsList className="bg-slate-100/90 p-1 rounded-xl inline-flex gap-1 border border-slate-200/60 max-w-full overflow-x-auto">
          <TabsTrigger value="profile">Business Profile</TabsTrigger>
          <TabsTrigger value="whatsapp">WhatsApp</TabsTrigger>
          <TabsTrigger value="payments">Payments</TabsTrigger>
          <TabsTrigger value="ai">AI Preferences</TabsTrigger>
          <TabsTrigger value="account">Account</TabsTrigger>
        </TabsList>

        {/* 1. BUSINESS PROFILE */}
        <TabsContent value="profile" className="pt-4">
          <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-6 bg-white">
            <div className="flex items-center gap-3">
              <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
                <Store className="w-4.5 h-4.5 stroke-[2]" />
              </div>
              <CardTitle className="text-base font-bold text-slate-900">Business Profile</CardTitle>
            </div>

            {/* Business Logo Upload Card */}
            <div className="p-4 sm:p-5 rounded-2xl bg-slate-50/70 border border-slate-200/80 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
              <div className="flex items-center gap-4 min-w-0">
                <div className="relative shrink-0">
                  {currentWorkspace.logoUrl ? (
                    <img
                      src={currentWorkspace.logoUrl}
                      alt={currentWorkspace.name}
                      className="w-16 h-16 rounded-2xl object-cover border border-emerald-200/80 shadow-xs bg-white"
                    />
                  ) : (
                    <div className="w-16 h-16 rounded-2xl bg-emerald-50 border border-emerald-200/80 flex items-center justify-center text-[#16A34A] shadow-xs">
                      <Store className="w-8 h-8 stroke-[1.75]" />
                    </div>
                  )}
                </div>
                <div className="min-w-0">
                  <h4 className="text-sm font-bold text-slate-900">
                    Business Logo
                  </h4>
                  <p className="text-xs text-slate-500 mt-0.5">
                    Displayed in the sidebar, order tickets, and customer communications.
                  </p>
                  <p className="text-[11px] font-medium text-slate-400 mt-0.5 uppercase tracking-wide">
                    PNG, JPG, WEBP OR SVG (MAX 2MB)
                  </p>
                </div>
              </div>

              <div className="flex items-center gap-2 self-stretch sm:self-auto shrink-0">
                <input
                  type="file"
                  id="business-logo-input"
                  accept="image/png,image/jpeg,image/jpg,image/webp,image/svg+xml"
                  className="hidden"
                  onChange={handleLogoUpload}
                  disabled={isUploadingLogo}
                />
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  disabled={isUploadingLogo}
                  onClick={() => document.getElementById('business-logo-input')?.click()}
                  className="text-xs font-semibold gap-2 flex-1 sm:flex-initial border-slate-200 bg-white text-slate-700 hover:bg-slate-50 rounded-xl px-4 py-2 shadow-xs"
                >
                  {isUploadingLogo ? (
                    <>
                      <Loader2 className="w-3.5 h-3.5 animate-spin" />
                      <span>Uploading...</span>
                    </>
                  ) : (
                    <>
                      <Upload className="w-3.5 h-3.5 text-[#16A34A]" />
                      <span>{currentWorkspace.logoUrl ? 'Change Logo' : 'Upload Logo'}</span>
                    </>
                  )}
                </Button>

                {currentWorkspace.logoUrl && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={isUploadingLogo}
                    onClick={handleRemoveLogo}
                    className="text-xs text-rose-600 hover:text-rose-700 hover:bg-rose-50 px-2.5 rounded-xl"
                    title="Remove Logo"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </Button>
                )}
              </div>
            </div>

            {logoUploadError && (
              <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>{logoUploadError}</span>
              </div>
            )}

            {logoUploadSuccess && (
              <div className="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs flex items-center gap-2">
                <CheckCircle2 className="w-4 h-4 shrink-0 text-[#16A34A]" />
                <span>Business logo updated successfully!</span>
              </div>
            )}

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Business Name
                </label>
                <Input
                  value={businessName}
                  onChange={(e) => setBusinessName(e.target.value)}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Phone Number
                </label>
                <Input
                  value={phone}
                  onChange={(e) => setPhone(e.target.value)}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  WhatsApp Number
                </label>
                <Input
                  value={whatsappPhone}
                  onChange={(e) => setWhatsappPhone(e.target.value)}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Email Address
                </label>
                <Input
                  type="email"
                  value={email}
                  disabled
                  readOnly
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-slate-50 text-slate-500 text-sm cursor-not-allowed select-none shadow-xs"
                />
                <span className="text-[11px] text-slate-400 block mt-1">
                  Account email cannot be modified after registration.
                </span>
              </div>

              <div className="space-y-1.5 sm:col-span-2">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Address
                </label>
                <Input
                  value={address}
                  onChange={(e) => setAddress(e.target.value)}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  City
                </label>
                <Input
                  value={city}
                  onChange={(e) => setCity(e.target.value)}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Area / Neighborhood
                </label>
                <Input
                  value={area}
                  onChange={(e) => setArea(e.target.value)}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5 sm:col-span-2">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Description
                </label>
                <textarea
                  rows={2}
                  value={description}
                  onChange={(e) => setDescription(e.target.value)}
                  className="w-full text-xs p-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <div className="flex items-center justify-between">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    Opening Time
                  </label>
                  {openingTime && (
                    <span className="text-[10px] font-bold text-[#16A34A] bg-emerald-50 px-2 py-0.5 rounded-md border border-emerald-200/50">
                      {format12HourTime(openingTime)}
                    </span>
                  )}
                </div>
                <Input
                  type="time"
                  value={openingTime}
                  onChange={(e) => setOpeningTime(e.target.value)}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <div className="flex items-center justify-between">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    Closing Time
                  </label>
                  {closingTime && (
                    <span className="text-[10px] font-bold text-[#16A34A] bg-emerald-50 px-2 py-0.5 rounded-md border border-emerald-200/50">
                      {format12HourTime(closingTime)}
                    </span>
                  )}
                </div>
                <Input
                  type="time"
                  value={closingTime}
                  onChange={(e) => setClosingTime(e.target.value)}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Delivery Fee (PKR)
                </label>
                <Input
                  type="number"
                  value={deliveryFee ?? ''}
                  onChange={(e) => setDeliveryFee(e.target.value === '' ? null : Number(e.target.value))}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Minimum Order Amount (PKR)
                </label>
                <Input
                  type="number"
                  value={minOrder ?? ''}
                  onChange={(e) => setMinOrder(e.target.value === '' ? null : Number(e.target.value))}
                  className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>
            </div>

            {/* Real-Time Audio Voice Alerts */}
            <div className="p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-slate-50/50 space-y-3.5">
              <div className="flex items-center justify-between gap-4">
                <div className="space-y-0.5">
                  <div className="flex items-center gap-2 font-semibold text-xs sm:text-sm text-slate-900">
                    {soundAlertsEnabled ? (
                      <Volume2 className="w-4.5 h-4.5 text-[#16A34A] shrink-0" />
                    ) : (
                      <VolumeX className="w-4.5 h-4.5 text-slate-400 shrink-0" />
                    )}
                    <span>Real-Time Order & Customer Voice Audio Alerts</span>
                  </div>
                  <p className="text-xs text-slate-500">
                    Play spoken voice alerts when new WhatsApp orders arrive ("New order received!") or when a customer requires human assistance ("Customer needs attention!").
                  </p>
                </div>
                <Switch
                  checked={soundAlertsEnabled}
                  onCheckedChange={handleToggleSoundAlerts}
                />
              </div>

              {soundAlertsEnabled && (
                <div className="pt-3 border-t border-slate-200/60 flex flex-wrap items-center gap-2">
                  <span className="text-xs font-medium text-slate-600 mr-1">Preview Voice Sounds:</span>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerNewOrderAlert()}
                    className="px-3 py-1.5 text-xs font-semibold rounded-xl bg-white border border-slate-200 hover:bg-emerald-50 text-slate-800 flex items-center gap-1.5 transition-colors shadow-xs"
                  >
                    <span>🔊 Test "New Order" Sound</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerPaymentVerificationAlert()}
                    className="px-3 py-1.5 text-xs font-semibold rounded-xl bg-white border border-slate-200 hover:bg-amber-50 text-amber-900 flex items-center gap-1.5 transition-colors shadow-xs"
                  >
                    <span>💳 Test "Payment Verification" Sound</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerCustomerAttentionAlert()}
                    className="px-3 py-1.5 text-xs font-semibold rounded-xl bg-white border border-slate-200 hover:bg-amber-50 text-slate-800 flex items-center gap-1.5 transition-colors shadow-xs"
                  >
                    <span>📢 Test "Attention" Sound</span>
                  </button>
                </div>
              )}
            </div>

            {/* Bottom Actions */}
            <div className="pt-4 border-t border-slate-100 flex items-center justify-end gap-3">
              <button
                type="button"
                onClick={() => {
                  if (settings) {
                    setBusinessName(settings.name || currentWorkspace.name);
                    setPhone(settings.phone || currentWorkspace.phone || '');
                    setWhatsappPhone(settings.whatsappPhone || settings.phone || '');
                    setAddress(settings.address || currentWorkspace.address);
                    setArea(settings.area || currentWorkspace.area);
                    setCity(settings.city || currentWorkspace.city);
                  }
                }}
                className="px-5 py-2.5 text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-xl transition-colors"
              >
                Discard
              </button>
              <Button
                onClick={handleSave}
                disabled={isSaving}
                className="px-6 py-2.5 text-xs font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-xs transition-colors flex items-center gap-2"
              >
                {isSaving ? (
                  <>
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    <span>Saving...</span>
                  </>
                ) : (
                  <span>Save Changes</span>
                )}
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 2. WHATSAPP */}
        <TabsContent value="whatsapp" className="pt-4 space-y-6">
          <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-6 bg-white">
            <div className="flex items-center justify-between pb-4 border-b border-slate-100">
              <div className="flex items-center gap-3">
                <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
                  <MessageSquare className="w-4.5 h-4.5 stroke-[2]" />
                </div>
                <CardTitle className="text-base font-bold text-slate-900">WhatsApp Connection & Coexistence</CardTitle>
              </div>
              <span className="text-xs font-semibold px-3 py-1 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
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
                    ? 'border-blue-500 bg-blue-50/40 shadow-xs'
                    : 'border-slate-200/80 bg-white hover:border-blue-400'
                }`}>
                  <div className="space-y-3">
                    <div className="flex items-center justify-between">
                      <div className="flex items-center gap-2.5">
                        <div className="w-8 h-8 rounded-xl bg-blue-600 text-white flex items-center justify-center font-bold text-sm shadow-xs">
                          f
                        </div>
                        <div>
                          <h4 className="text-sm font-bold text-slate-900">Meta Cloud API (Coexistence)</h4>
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
                    <p className="text-xs text-slate-500 leading-relaxed">
                      Connected with <strong>Meta Graph API Coexistence</strong>. Using your physical WhatsApp Business App on your phone while OrderPilot AI handles auto-replies simultaneously.
                    </p>
                  </div>

                  <div className="pt-4 space-y-3">
                    {connection.status !== 'connected' && (
                      <div className="space-y-3">
                        <Button
                          onClick={() => launchMetaSignup()}
                          disabled={isMetaConnecting}
                          className="w-full text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-xs flex items-center justify-center gap-2 py-2.5 rounded-xl"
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
                          <div className="p-4 bg-blue-50/70 border border-blue-200 rounded-2xl space-y-3 text-xs">
                            <div className="space-y-1">
                              <label className="text-[10px] font-bold uppercase tracking-wider text-slate-600 block">
                                Meta WABA ID
                              </label>
                              <Input
                                placeholder="e.g. 1513176547271129"
                                value={manualWabaId}
                                onChange={(e) => setManualWabaId(e.target.value)}
                                className="bg-white text-xs h-10 rounded-xl"
                              />
                            </div>
                            <div className="space-y-1">
                              <label className="text-[10px] font-bold uppercase tracking-wider text-slate-600 block">
                                Phone Number ID
                              </label>
                              <Input
                                placeholder="e.g. 901167139757704"
                                value={manualPhoneId}
                                onChange={(e) => setManualPhoneId(e.target.value)}
                                className="bg-white text-xs h-10 rounded-xl"
                              />
                            </div>
                            <div className="space-y-1">
                              <label className="text-[10px] font-bold uppercase tracking-wider text-slate-600 block">
                                Meta Access Token <span className="normal-case font-normal text-slate-400">(Optional / Permanent User Token)</span>
                              </label>
                              <Input
                                type="password"
                                placeholder="EAA..."
                                value={manualAccessToken}
                                onChange={(e) => setManualAccessToken(e.target.value)}
                                className="bg-white text-xs h-10 font-mono rounded-xl"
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
                              className="w-full text-xs font-bold bg-blue-700 hover:bg-blue-800 text-white py-2.5 shadow-xs rounded-xl"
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
                      <div className="p-3 bg-red-50 border border-red-200 rounded-xl text-xs text-red-700 font-medium">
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
                    ? 'border-[#16A34A] bg-emerald-50/40 shadow-xs'
                    : 'border-slate-200/80 bg-white hover:border-[#16A34A]'
                }`}>
                  <div className="space-y-3">
                    <div className="flex items-center justify-between">
                      <div className="flex items-center gap-2.5">
                        <div className="w-8 h-8 rounded-xl bg-[#16A34A] text-white flex items-center justify-center font-bold text-sm shadow-xs">
                          <QrCode className="w-5 h-5" />
                        </div>
                        <div>
                          <h4 className="text-sm font-bold text-slate-900">Baileys Web Gateway</h4>
                          <span className="text-[10px] font-semibold text-[#16A34A] uppercase tracking-wider block">
                            Direct QR Scan
                          </span>
                        </div>
                      </div>
                      {connection.transport === 'baileys' && connection.status === 'connected' && (
                        <span className="px-2.5 py-0.5 rounded-full bg-emerald-100 text-[#15803D] text-[11px] font-bold">
                          Active Connection
                        </span>
                      )}
                    </div>
                    <p className="text-xs text-slate-500 leading-relaxed">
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
                      className="w-full text-xs font-bold bg-[#16A34A] hover:bg-[#15803D] text-white shadow-xs flex items-center justify-center gap-2 py-2.5 rounded-xl"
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
            <div className="grid grid-cols-1 md:grid-cols-12 gap-6 items-center pt-4 border-t border-slate-100">
              <div className="md:col-span-7 space-y-4">
                <div className={`p-4 rounded-2xl border space-y-1.5 ${
                  connection.status === 'connected'
                    ? 'bg-emerald-50 border-emerald-200/80 text-[#15803D]'
                    : connection.status === 'qr_ready'
                    ? 'bg-blue-50 border-blue-200 text-blue-900'
                    : connection.status === 'connecting' || connection.status === 'reconnecting'
                    ? 'bg-amber-50 border-amber-200 text-amber-900'
                    : 'bg-slate-50 border-slate-200 text-slate-700'
                }`}>
                  <div className="flex items-center gap-2 font-bold text-sm">
                    {connection.status === 'connected' && <CheckCircle2 className="w-4 h-4 text-[#16A34A]" />}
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
                  <div className="p-3.5 bg-red-50 border border-red-200 rounded-xl text-xs text-red-700 font-medium flex items-center gap-2">
                    <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
                    <span>WhatsApp connection error: {errorMessage || metaError}</span>
                  </div>
                )}

                <div className="space-y-2 text-xs text-slate-700">
                  <div className="flex items-center justify-between p-3 rounded-xl border border-slate-200/80 bg-white">
                    <span className="text-slate-500">Active Phone:</span>
                    <span className="font-semibold text-slate-900">
                      {connection.status === 'connected' ? (connection.phone || 'Linked') : 'Not linked'}
                    </span>
                  </div>
                  <div className="flex items-center justify-between p-3 rounded-xl border border-slate-200/80 bg-white">
                    <span className="text-slate-500">Provider Transport:</span>
                    <span className="font-semibold text-slate-900">
                      {connection.transport === 'meta_cloud' ? 'Meta Cloud API Coexistence (v21.0)' : 'Baileys Web Socket Gateway'}
                    </span>
                  </div>
                  {connection.status === 'connected' && connection.metaWabaId && (
                    <div className="flex items-center justify-between p-3 rounded-xl border border-slate-200/80 bg-white">
                      <span className="text-slate-500">Meta WABA ID:</span>
                      <span className="font-mono text-[11px] font-semibold text-slate-900">
                        {connection.metaWabaId}
                      </span>
                    </div>
                  )}
                  {connection.status === 'connected' && connection.metaPhoneNumberId && (
                    <div className="flex items-center justify-between p-3 rounded-xl border border-slate-200/80 bg-white">
                      <span className="text-slate-500">Phone Number ID:</span>
                      <span className="font-mono text-[11px] font-semibold text-slate-900">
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
                      className="text-xs font-semibold border-red-200 text-red-700 hover:bg-red-50 rounded-xl"
                    >
                      {isDisconnecting && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                      Disconnect WhatsApp
                    </Button>
                  </div>
                )}
              </div>

              {/* QR / Status Display Box */}
              <div className="md:col-span-5 flex flex-col items-center justify-center p-6 bg-slate-50/70 rounded-2xl border border-slate-200/80 text-center min-h-[220px]">
                {connection.status === 'connected' ? (
                  <div className="flex flex-col items-center justify-center space-y-2">
                    <div className="w-16 h-16 rounded-2xl bg-emerald-50 border border-emerald-200 flex items-center justify-center text-[#16A34A] shadow-xs">
                      <CheckCircle2 className="w-9 h-9" />
                    </div>
                    <span className="text-sm font-bold text-slate-900">WhatsApp Connected</span>
                    <span className="text-xs text-slate-500">
                      {connection.transport === 'meta_cloud'
                        ? 'Connected via Meta Cloud API Coexistence'
                        : 'Connected via Baileys Web Gateway'}
                    </span>
                  </div>
                ) : connection.status === 'connecting' || connection.status === 'reconnecting' ? (
                  <div className="flex flex-col items-center justify-center space-y-2">
                    <Loader2 className="w-10 h-10 text-[#16A34A] animate-spin" />
                    <span className="text-sm font-bold text-slate-900">Initializing Session...</span>
                    <span className="text-xs text-slate-500">Please wait a moment</span>
                  </div>
                ) : connection.status === 'qr_ready' && connection.qrCode ? (
                  <div className="flex flex-col items-center">
                    <div className="w-48 h-48 bg-white p-3 rounded-2xl border border-slate-200/80 shadow-xs flex items-center justify-center mb-3">
                      <img
                        src={connection.qrCode}
                        alt="WhatsApp QR Code"
                        className="w-full h-full object-contain"
                      />
                    </div>
                    <span className="text-xs font-bold text-slate-900">Scan with WhatsApp</span>
                    <span className="text-[11px] text-slate-500 mt-0.5">
                      Settings &gt; Linked Devices &gt; Link a Device
                    </span>
                  </div>
                ) : (
                  <div className="flex flex-col items-center">
                    <div className="w-32 h-32 bg-white p-3 rounded-2xl border border-slate-200/80 shadow-xs flex items-center justify-center mb-3">
                      <ShieldCheck className="w-full h-full text-blue-500/80" />
                    </div>
                    <span className="text-xs font-bold text-slate-900">Dual Connection Engine</span>
                    <span className="text-[11px] text-slate-500 mt-0.5">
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
          <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-6 bg-white">
            <div className="flex items-center gap-3 pb-4 border-b border-slate-100">
              <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
                <CreditCard className="w-4.5 h-4.5 stroke-[2]" />
              </div>
              <CardTitle className="text-base font-bold text-slate-900">Payment Methods & Configuration</CardTitle>
            </div>

            <p className="text-xs text-slate-500">
              Configure accepted payment methods and account details. The WhatsApp AI bot will only mention enabled payment options to customers when discussing payment and order confirmation.
            </p>

            <div className="space-y-4">
              {/* 1. Cash on Delivery */}
              <div className="p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-slate-50/50 space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-3">
                    <div className="w-9 h-9 rounded-xl bg-emerald-50 text-[#16A34A] flex items-center justify-center font-bold text-xs border border-emerald-200 shadow-xs">
                      <Banknote className="w-4.5 h-4.5" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-slate-900">Cash on Delivery (COD)</h4>
                      <p className="text-[11px] text-slate-500">Accept physical cash payment from customer upon delivery</p>
                    </div>
                  </div>
                  <Switch checked={codEnabled} onCheckedChange={setCodEnabled} />
                </div>
              </div>

              {/* 2. JazzCash */}
              <div className="p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-slate-50/50 space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-3">
                    <div className="w-9 h-9 rounded-xl bg-red-50 text-red-600 flex items-center justify-center font-bold text-xs border border-red-200 shadow-xs">
                      <Smartphone className="w-4.5 h-4.5" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-slate-900">JazzCash</h4>
                      <p className="text-[11px] text-slate-500">Accept mobile wallet payments via JazzCash</p>
                    </div>
                  </div>
                  <Switch checked={jazzCashEnabled} onCheckedChange={setJazzCashEnabled} />
                </div>

                {jazzCashEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3 border-t border-slate-200/60">
                    <div className="space-y-1.5">
                      <label className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                        Account Title
                      </label>
                      <Input
                        placeholder="e.g. Muhammad Ali"
                        value={jazzCashTitle}
                        onChange={(e) => setJazzCashTitle(e.target.value)}
                        className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                        JazzCash Mobile Number
                      </label>
                      <Input
                        placeholder="e.g. 03001234567"
                        value={jazzCashNumber}
                        onChange={(e) => setJazzCashNumber(e.target.value)}
                        className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* 3. EasyPaisa */}
              <div className="p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-slate-50/50 space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-3">
                    <div className="w-9 h-9 rounded-xl bg-green-50 text-green-600 flex items-center justify-center font-bold text-xs border border-green-200 shadow-xs">
                      <Smartphone className="w-4.5 h-4.5" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-slate-900">EasyPaisa</h4>
                      <p className="text-[11px] text-slate-500">Accept mobile wallet payments via EasyPaisa</p>
                    </div>
                  </div>
                  <Switch checked={easyPaisaEnabled} onCheckedChange={setEasyPaisaEnabled} />
                </div>

                {easyPaisaEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3 border-t border-slate-200/60">
                    <div className="space-y-1.5">
                      <label className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                        Account Title
                      </label>
                      <Input
                        placeholder="e.g. Muhammad Ali"
                        value={easyPaisaTitle}
                        onChange={(e) => setEasyPaisaTitle(e.target.value)}
                        className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                        EasyPaisa Mobile Number
                      </label>
                      <Input
                        placeholder="e.g. 03331234567"
                        value={easyPaisaNumber}
                        onChange={(e) => setEasyPaisaNumber(e.target.value)}
                        className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* 4. Bank Transfer */}
              <div className="p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-slate-50/50 space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-3">
                    <div className="w-9 h-9 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center font-bold text-xs border border-blue-200 shadow-xs">
                      <Building2 className="w-4.5 h-4.5" />
                    </div>
                    <div>
                      <h4 className="text-xs font-bold text-slate-900">Bank Account Transfer</h4>
                      <p className="text-[11px] text-slate-500">Direct online IBFT / bank account transfer</p>
                    </div>
                  </div>
                  <Switch checked={bankTransferEnabled} onCheckedChange={setBankTransferEnabled} />
                </div>

                {bankTransferEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3 border-t border-slate-200/60">
                    <div className="space-y-1.5">
                      <label className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                        Bank Name
                      </label>
                      <Input
                        placeholder="e.g. Meezan Bank / HBL"
                        value={bankName}
                        onChange={(e) => setBankName(e.target.value)}
                        className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                        Account Title
                      </label>
                      <Input
                        placeholder="e.g. The Karachi Spice Grill"
                        value={bankTitle}
                        onChange={(e) => setBankTitle(e.target.value)}
                        className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                        Account Number
                      </label>
                      <Input
                        placeholder="e.g. 01010101010101"
                        value={bankNumber}
                        onChange={(e) => setBankNumber(e.target.value)}
                        className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                        IBAN (Optional)
                      </label>
                      <Input
                        placeholder="e.g. PK00MEZN0000000101010101"
                        value={bankIban}
                        onChange={(e) => setBankIban(e.target.value)}
                        className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* General Payment Policies */}
              <div className="pt-2 space-y-4">
                <div className="p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-white space-y-3">
                  <div className="flex items-center justify-between">
                    <div className="space-y-0.5">
                      <div className="flex items-center gap-2 font-bold text-xs sm:text-sm text-slate-900">
                        <Receipt className="w-4 h-4 text-[#16A34A]" />
                        <span>Require Payment Receipt / Screenshot</span>
                      </div>
                      <p className="text-xs text-slate-500">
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
                  <label className="text-[11px] font-bold uppercase text-slate-500 block">
                    Payment Instructions for Customers
                  </label>
                  <textarea
                    rows={2}
                    value={paymentInstructions}
                    onChange={(e) => setPaymentInstructions(e.target.value)}
                    placeholder="e.g. Payment karne ke baad receipt/screenshot WhatsApp par bhej dein."
                    className="w-full text-xs p-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                  />
                  <p className="text-[11px] text-slate-400">
                    This note will be communicated by the bot when providing online payment account details.
                  </p>
                </div>
              </div>
            </div>

            <div className="pt-4 border-t border-slate-100 flex justify-end">
              <Button onClick={handleSave} disabled={isSaving} className="px-6 py-2.5 text-xs font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-xs transition-colors flex items-center gap-2">
                {isSaving && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                Save Payment Settings
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 4. AI PREFERENCES */}
        <TabsContent value="ai" className="pt-4">
          <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-6 bg-white">
            <div className="flex items-center gap-3 pb-4 border-b border-slate-100">
              <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
                <Bot className="w-4.5 h-4.5 stroke-[2]" />
              </div>
              <CardTitle className="text-base font-bold text-slate-900">AI Preferences</CardTitle>
            </div>

            <div className="space-y-5">
              {/* Reply Style */}
              <div className="space-y-2">
                <label className="text-[11px] font-bold uppercase text-slate-500 block">
                  Reply Style
                </label>
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                  {(['professional', 'friendly', 'casual', 'enthusiastic'] as const).map((style) => (
                    <button
                      key={style}
                      type="button"
                      onClick={() => setAiReplyStyle(style)}
                      className={`p-3.5 rounded-xl border text-left transition-all ${
                        aiReplyStyle === style
                          ? 'border-[#16A34A] bg-emerald-50 text-slate-900 font-bold shadow-xs ring-1 ring-[#16A34A]'
                          : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                      }`}
                    >
                      <span className="text-xs capitalize block">{style}</span>
                    </button>
                  ))}
                </div>
              </div>

              {/* Response Length */}
              <div className="space-y-2">
                <label className="text-[11px] font-bold uppercase text-slate-500 block">
                  Response Length
                </label>
                <div className="grid grid-cols-2 gap-3 max-w-md">
                  {(['short', 'balanced'] as const).map((len) => (
                    <button
                      key={len}
                      type="button"
                      onClick={() => setAiResponseLength(len)}
                      className={`p-3.5 rounded-xl border text-left transition-all ${
                        aiResponseLength === len
                          ? 'border-[#16A34A] bg-emerald-50 text-slate-900 font-bold shadow-xs ring-1 ring-[#16A34A]'
                          : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                      }`}
                    >
                      <span className="text-xs capitalize block">{len}</span>
                      <span className="text-[11px] text-slate-500 font-normal block mt-0.5">
                        {len === 'short' ? 'Quick, concise answers' : 'Natural, balanced responses'}
                      </span>
                    </button>
                  ))}
                </div>
              </div>

              {/* Language Checkboxes */}
              <div className="space-y-2">
                <label className="text-[11px] font-bold uppercase text-slate-500 block">
                  Language Handling
                </label>
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <label className="flex items-center gap-3 p-3.5 rounded-xl border border-slate-200 bg-white cursor-pointer hover:bg-slate-50">
                    <input
                      type="checkbox"
                      checked={aiLanguages.english}
                      onChange={(e) =>
                        setAiLanguages({ ...aiLanguages, english: e.target.checked })
                      }
                      className="rounded border-slate-300 text-[#16A34A] focus:ring-[#16A34A] h-4 w-4"
                    />
                    <span className="text-xs font-semibold text-slate-900">English</span>
                  </label>

                  <label className="flex items-center gap-3 p-3.5 rounded-xl border border-slate-200 bg-white cursor-pointer hover:bg-slate-50">
                    <input
                      type="checkbox"
                      checked={aiLanguages.urdu}
                      onChange={(e) =>
                        setAiLanguages({ ...aiLanguages, urdu: e.target.checked })
                      }
                      className="rounded border-slate-300 text-[#16A34A] focus:ring-[#16A34A] h-4 w-4"
                    />
                    <span className="text-xs font-semibold text-slate-900">Urdu (اردو)</span>
                  </label>

                  <label className="flex items-center gap-3 p-3.5 rounded-xl border border-slate-200 bg-white cursor-pointer hover:bg-slate-50">
                    <input
                      type="checkbox"
                      checked={aiLanguages.romanUrdu}
                      onChange={(e) =>
                        setAiLanguages({ ...aiLanguages, romanUrdu: e.target.checked })
                      }
                      className="rounded border-slate-300 text-[#16A34A] focus:ring-[#16A34A] h-4 w-4"
                    />
                    <span className="text-xs font-semibold text-slate-900">Roman Urdu</span>
                  </label>
                </div>
              </div>

              {/* AI Handling & Human Handoff Toggles */}
              <div className="p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-slate-50/50 space-y-4">
                <div className="flex items-center justify-between">
                  <div className="space-y-1">
                    <div className="flex items-center gap-2">
                      <span className="font-semibold text-xs sm:text-sm text-slate-900 block">
                        AI Automation (Requested)
                      </span>
                      {(settings?.aiEffectiveEnabled ?? currentWorkspace.aiEffectiveEnabled) ? (
                        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800">
                          AI Active &amp; Running
                        </span>
                      ) : (
                        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800">
                          {!(settings?.plan ?? currentWorkspace.plan) ? 'Unavailable — Plan not configured' :
                           !(settings?.aiEntitled ?? currentWorkspace.aiEntitled) ? 'Unavailable — Feature not entitled' :
                           !aiActive ? 'Turned Off' :
                           (settings?.aiDisabledReason ?? currentWorkspace.aiDisabledReason) === 'ADMIN_OVERRIDE_DISABLED' ? 'Disabled by Admin Override' :
                           'Unavailable'}
                        </span>
                      )}
                    </div>
                    <span className="text-xs text-slate-500 block">
                      OrderPilot AI automatically responds to customer inquiries on WhatsApp when enabled and entitled by plan.
                    </span>
                  </div>
                  <Switch checked={aiActive} onCheckedChange={setAiActive} />
                </div>

                <div className="flex items-center justify-between pt-3 border-t border-slate-200/60">
                  <div>
                    <span className="font-semibold text-xs sm:text-sm text-slate-900 block">
                      Allow Human Takeover
                    </span>
                    <span className="text-xs text-slate-500">
                      Allows staff operators to take over chats and pause automated AI replies.
                    </span>
                  </div>
                  <Switch checked={allowHumanTakeover} onCheckedChange={setAllowHumanTakeover} />
                </div>
              </div>

              {/* Fallback Message */}
              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase text-slate-500 block">
                  Fallback Message
                </label>
                <textarea
                  rows={2}
                  value={fallbackMessage}
                  onChange={(e) => setFallbackMessage(e.target.value)}
                  className="w-full text-xs p-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                />
              </div>
            </div>

            <div className="pt-4 border-t border-slate-100 flex justify-end">
              <Button onClick={handleSave} className="px-6 py-2.5 text-xs font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-xs transition-colors flex items-center gap-2">
                Save AI Preferences
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 5. ACCOUNT */}
        <TabsContent value="account" className="pt-4">
          <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-6 bg-white">
            <div className="flex items-center gap-3 pb-4 border-b border-slate-100">
              <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
                <User className="w-4.5 h-4.5 stroke-[2]" />
              </div>
              <CardTitle className="text-base font-bold text-slate-900">Account Details</CardTitle>
            </div>

            {accountSuccess && (
              <div className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-emerald-50 border border-emerald-200/60 text-[#16A34A] text-xs font-semibold shadow-xs">
                <Check className="w-4 h-4 text-[#16A34A]" />
                <span>Account Updated Successfully</span>
              </div>
            )}

            {accountError && (
              <div className="p-3.5 bg-red-50 border border-red-200 rounded-xl text-xs text-red-700 font-medium flex items-center gap-2">
                <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
                <span>{accountError}</span>
              </div>
            )}

            <form onSubmit={handleSaveAccount} className="space-y-5">
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                <div className="space-y-1.5">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    Full Name
                  </label>
                  <Input
                    value={accountName}
                    onChange={(e) => setAccountName(e.target.value)}
                    className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                  />
                </div>

                <div className="space-y-1.5">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    Email Address
                  </label>
                  <Input
                    type="email"
                    value={accountEmail}
                    disabled
                    readOnly
                    className="h-11 px-3.5 rounded-xl border border-slate-200 bg-slate-50 text-slate-500 text-sm cursor-not-allowed select-none shadow-xs"
                  />
                  <span className="text-[11px] text-slate-400 block mt-1">
                    Account email cannot be modified after registration.
                  </span>
                </div>

                <div className="space-y-1.5 sm:col-span-2">
                  <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                    Role & Permissions
                  </label>
                  <Input
                    value="Owner / Administrator (Full Access)"
                    disabled
                    className="h-11 px-3.5 rounded-xl border border-slate-200 bg-slate-50 text-slate-500 text-sm cursor-not-allowed shadow-xs"
                  />
                </div>
              </div>

              <div className="pt-4 border-t border-slate-100 space-y-4">
                <div className="flex items-center gap-2">
                  <KeyRound className="w-4 h-4 text-slate-700" />
                  <h4 className="text-xs font-bold uppercase text-slate-900 tracking-wider">
                    Change Password
                  </h4>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                  <div className="space-y-1.5">
                    <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                      Current Password
                    </label>
                    <Input
                      type="password"
                      placeholder="••••••••"
                      value={currentPassword}
                      onChange={(e) => setCurrentPassword(e.target.value)}
                      className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                      New Password
                    </label>
                    <Input
                      type="password"
                      placeholder="••••••••"
                      value={newPassword}
                      onChange={(e) => setNewPassword(e.target.value)}
                      className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                      Confirm New Password
                    </label>
                    <Input
                      type="password"
                      placeholder="••••••••"
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                      className="h-11 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-sm focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs"
                    />
                  </div>
                </div>
              </div>

              <div className="pt-4 border-t border-slate-100 flex justify-end">
                <Button type="submit" className="px-6 py-2.5 text-xs font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-xs transition-colors flex items-center gap-2">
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


