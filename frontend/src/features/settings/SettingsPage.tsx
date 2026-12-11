import { useState, useEffect, useRef, useCallback } from 'react';
import { ModuleLockNotice } from '../../components/shared/ModuleLockNotice';
import { Navigate, useSearchParams } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { workspaceApi } from '../../api/workspace.api';
import { validatePassword } from '../../lib/validations';
import { roleLabel } from '../../lib/roleAccess';
import { selectCurrentAccess, useWorkspaceStore } from '../../store/workspace.store';
import { useInAppShell } from '../../components/layout/appShellContext';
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
  Upload,
  Trash2,
  Lock,
  Sparkles,
  Globe2,
  Unlink,
  ArrowLeft,
  Search,
  Wallet,
  Briefcase,
  Smile,
  MessageCircle,
  Zap,
  AlignLeft,
  SlidersHorizontal,
  Languages,
  UserCheck,
  Clock,
  MessageSquareText,
  Mic,
} from 'lucide-react';
import { ConfirmModal } from '../../components/ui/confirm-modal';
import { filterSettingsSections } from './settingsSearch';
import { cn } from '../../lib/utils';
import { authApi } from '../../api/auth.api';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { useMetaEmbeddedSignup } from '../../hooks/useMetaEmbeddedSignup';
import { BusinessLogoImage } from '../../components/shared/BusinessLogoImage';
import { EmailPreferencesCard } from './EmailPreferencesCard';
import { PasswordInput } from '../../components/ui/password-input';
import { WeeklyHoursEditor } from '../../components/shared/WeeklyHoursEditor';
import { buildWeek, weekProblem } from '../../lib/businessHours';
import { soundAlertService } from '../../services/soundAlert.service';
import { BillingModeSwitch } from './components/BillingModeSwitch';
import { AiUsageIndicator } from '../billing/subscription/AiUsageIndicator';
import { isMonthlyAccess, monthlyAiStatusLabel } from '../../lib/monthlyShell';
import { DeliveryZonesManager } from './components/DeliveryZonesManager';
import { PaymentMethodIcon } from './components/PaymentMethodIcon';
import { readWebOnlinePayments, webMenuSummary, writeWebOnlinePayments } from './webPayments';

/**
 * The AI status badge text, from the reason Laravel reported (Phase 6). A PAYG restaurant has no plan: its AI is a core feature,
 * and after the trial only the wallet pauses new paid AI orders, which is said as such (never "plan not configured").
 */
export function aiStatusLabel(reason: string | null, hasPlan: boolean, entitled: boolean, requestedOn: boolean): string {
  if (reason === 'PREPAID_TOP_UP_REQUIRED') return 'Paused — Top up your wallet to resume new AI orders';
  if (reason === 'PRICING_UNAVAILABLE') return 'Paused — Commission terms unavailable, contact OrderPilot support';
  if (reason === 'ADMIN_OVERRIDE_DISABLED') return 'Disabled by Admin Override';
  if (reason === 'ACCOUNT_NOT_OPERATIONAL') return 'Unavailable — Account not active';
  if (reason === 'PLAN_NOT_CONFIGURED' || (!reason && !hasPlan && !entitled)) return 'Unavailable — Plan not configured';
  if (reason === 'FEATURE_NOT_ENTITLED' || !entitled) return 'Unavailable — Feature not entitled';
  if (!requestedOn || reason === 'AI_REQUESTED_DISABLED') return 'Turned Off';
  return 'Unavailable';
}

export function SettingsPage() {
  const inAppShell = useInAppShell();
  const [searchParams, setSearchParams] = useSearchParams();
  const { currentWorkspace, setWorkspace, currentUser, setUser } = useWorkspaceStore();
  const currentAccess = useWorkspaceStore(selectCurrentAccess);
  const requestedTab = searchParams.get('tab') || 'profile';
  const canViewCommercialBilling = ['owner', 'manager'].includes(String(currentUser?.role || '').toLowerCase());
  // The old link target ?tab=billing is the billing tab (billing_usage); anyone who cannot see billing lands on the profile.
  const normalizedTab = requestedTab === 'billing' ? 'billing_usage' : requestedTab;
  // Restaurants have Wallet & Billing as their own page (/billing); the Settings tab remains only for the other business types.
  const billingHasOwnPage = currentWorkspace.vertical === 'restaurant';
  const activeTab = requestedTab === 'usage_api' || (normalizedTab === 'billing_usage' && (!canViewCommercialBilling || billingHasOwnPage)) ? 'profile' : normalizedTab;
  const queryClient = useQueryClient();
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
    cancelSignup: cancelMetaSignup,
    switchToBaileys,
    transferOffer: metaTransferOffer,
    confirmTransfer: confirmMetaTransfer,
    dismissTransfer: dismissMetaTransfer,
  } = useMetaEmbeddedSignup();

  const { data: settings } = useQuery({
    queryKey: ['workspace-settings', currentWorkspace.id],
    queryFn: workspaceApi.getWorkspace,
  });

  // The official Meta connection is the default for every restaurant. Direct QR pairing (WhatsApp Web) is an opt-in option: it is
  // shown only when a SuperAdmin switched it on for this restaurant, and never otherwise (the server decides; no env flag).
  const isBaileysFeatureEnabled =
    connection.features?.baileys_gateway ?? settings?.features?.baileys_gateway ?? currentWorkspace?.features?.baileys_gateway ?? false;
  const isMetaCloudFeatureEnabled = connection.features?.meta_cloud_api ?? settings?.features?.meta_cloud_api ?? currentWorkspace?.features?.meta_cloud_api ?? true;
  const isAnyWhatsAppTransportEnabled = isBaileysFeatureEnabled || isMetaCloudFeatureEnabled;

  const [savedSuccess, setSavedSuccess] = useState(false);
  // Destructive actions ask first.
  const [confirmDisconnectOpen, setConfirmDisconnectOpen] = useState(false);
  const [confirmRemoveLogoOpen, setConfirmRemoveLogoOpen] = useState(false);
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
  // The weekly schedule: every day open or closed with its own times. It is sent to the server only after the
  // owner changes it, so merely saving the profile never invents opening hours for a restaurant that has none.
  const savedHours = settings?.hours ?? currentWorkspace.hours;
  const hoursConfigured = (savedHours?.length ?? 0) > 0 || Boolean(settings?.openingTime24h || currentWorkspace.openingTime24h);
  const hoursAreDefault = Boolean(settings?.hoursAreDefault ?? currentWorkspace.hoursAreDefault);
  const [hours, setHours] = useState(() => buildWeek(savedHours, {
    open: settings?.openingTime24h || currentWorkspace.openingTime24h,
    close: settings?.closingTime24h || currentWorkspace.closingTime24h,
  }));
  const [hoursChanged, setHoursChanged] = useState(false);
  const [deliveryFee, setDeliveryFee] = useState(settings?.deliveryFee ?? currentWorkspace.deliveryFee ?? null);
  const [minOrder, setMinOrder] = useState(settings?.minOrder ?? currentWorkspace.minOrder ?? null);
  const [prepTimeMinutes, setPrepTimeMinutes] = useState<number>(settings?.prepTimeMinutes ?? currentWorkspace.prepTimeMinutes ?? 20);
  const [deliveryEnabled, setDeliveryEnabled] = useState<boolean>(settings?.deliveryEnabled ?? currentWorkspace.deliveryEnabled ?? true);
  const [takeawayEnabled, setTakeawayEnabled] = useState<boolean>(settings?.takeawayEnabled ?? currentWorkspace.takeawayEnabled ?? true);
  const [dineInEnabled, setDineInEnabled] = useState<boolean>(settings?.dineInEnabled ?? currentWorkspace.dineInEnabled ?? true);
  const [timezone, setTimezone] = useState<string>(settings?.timezone || currentWorkspace.timezone || 'Asia/Karachi');
  const [currency, setCurrency] = useState<string>(settings?.currency || currentWorkspace.currency || 'PKR');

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

  const [paymentInstructions, setPaymentInstructions] = useState(
    settings?.paymentSettings?.instructions || ''
  );
  const [webOnlinePayments, setWebOnlinePayments] = useState(
    readWebOnlinePayments(settings?.paymentSettings ?? currentWorkspace.paymentSettings)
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
      queryClient.setQueryData(['workspace-settings', currentWorkspace.id], updatedWorkspace);
      setWorkspace(updatedWorkspace);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings', currentWorkspace.id] });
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
      queryClient.setQueryData(['workspace-settings', currentWorkspace.id], updated);
      setWorkspace(updated);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings', currentWorkspace.id] });
      setLogoUploadSuccess(true);
      setTimeout(() => setLogoUploadSuccess(false), 2500);
    } catch (err: any) {
      setLogoUploadError(err.message || 'Failed to remove logo.');
    } finally {
      setIsUploadingLogo(false);
    }
  };

  const [isProfileDirty, setIsProfileDirty] = useState(false);
  const [isPaymentsDirty, setIsPaymentsDirty] = useState(false);
  const [isAiDirty, setIsAiDirty] = useState(false);

  const lastWorkspaceIdRef = useRef<string | null>(null);
  const justSavedSectionRef = useRef<'profile' | 'payments' | 'ai' | null>(null);

  const syncProfileState = useCallback((srcSettings: any, srcWorkspace: any) => {
    const src = srcSettings || srcWorkspace;
    setBusinessName(src?.name || srcWorkspace.name);
    setPhone(src?.phone || srcWorkspace.phone || '');
    setWhatsappPhone(src?.whatsappPhone || src?.phone || srcWorkspace.phone || '');
    setEmail(src?.email || srcWorkspace.email || '');
    setAddress(src?.address || srcWorkspace.address);
    setArea(src?.area || srcWorkspace.area);
    setCity(src?.city || srcWorkspace.city);
    setDescription(src?.description !== undefined ? src.description : (srcWorkspace.description || ''));
    setHours(buildWeek(src?.hours ?? srcWorkspace.hours, {
      open: src?.openingTime24h !== undefined ? src.openingTime24h : srcWorkspace.openingTime24h,
      close: src?.closingTime24h !== undefined ? src.closingTime24h : srcWorkspace.closingTime24h,
    }));
    setHoursChanged(false);
    setDeliveryFee(src?.deliveryFee !== undefined ? src.deliveryFee : (srcWorkspace.deliveryFee ?? null));
    setMinOrder(src?.minOrder !== undefined ? src.minOrder : (srcWorkspace.minOrder ?? null));
    setPrepTimeMinutes(src?.prepTimeMinutes !== undefined ? Number(src.prepTimeMinutes) : (srcWorkspace.prepTimeMinutes ?? 20));
    setDeliveryEnabled(src?.deliveryEnabled !== undefined ? Boolean(src.deliveryEnabled) : (srcWorkspace.deliveryEnabled ?? true));
    setTakeawayEnabled(src?.takeawayEnabled !== undefined ? Boolean(src.takeawayEnabled) : (srcWorkspace.takeawayEnabled ?? true));
    setDineInEnabled(src?.dineInEnabled !== undefined ? Boolean(src.dineInEnabled) : (srcWorkspace.dineInEnabled ?? true));
    setTimezone(src?.timezone || srcWorkspace.timezone || 'Asia/Karachi');
    setCurrency(src?.currency || srcWorkspace.currency || 'PKR');
  }, []);

  const syncPaymentsState = useCallback((srcSettings: any, srcWorkspace: any) => {
    const ps = srcSettings?.paymentSettings || srcWorkspace?.paymentSettings;
    if (ps) {
      setCodEnabled(ps.cod_enabled ?? false);
      setJazzCashEnabled(ps.jazzcash?.enabled ?? false);
      setJazzCashTitle(ps.jazzcash?.account_title || '');
      setJazzCashNumber(ps.jazzcash?.account_number || '');

      setEasyPaisaEnabled(ps.easypaisa?.enabled ?? false);
      setEasyPaisaTitle(ps.easypaisa?.account_title || '');
      setEasyPaisaNumber(ps.easypaisa?.account_number || '');

      setBankTransferEnabled(ps.bank_transfer?.enabled ?? false);
      setBankName(ps.bank_transfer?.bank_name || '');
      setBankTitle(ps.bank_transfer?.account_title || '');
      setBankNumber(ps.bank_transfer?.account_number || '');
      setBankIban(ps.bank_transfer?.iban || '');

      if (ps.instructions !== undefined) {
        setPaymentInstructions(ps.instructions || '');
      }
      setWebOnlinePayments(readWebOnlinePayments(ps));
    }
  }, []);

  const syncAiState = useCallback((srcSettings: any, srcWorkspace: any) => {
    const src = srcSettings || srcWorkspace;
    if (src) {
      if (src.aiReplyStyle) setAiReplyStyle(src.aiReplyStyle);
      if (src.aiResponseLength) setAiResponseLength(src.aiResponseLength);
      if (src.aiLanguages) {
        setAiLanguages({
          english: Boolean(src.aiLanguages.english),
          urdu: Boolean(src.aiLanguages.urdu),
          romanUrdu: Boolean(src.aiLanguages.romanUrdu),
          sindhi: src.aiLanguages.sindhi !== undefined ? Boolean(src.aiLanguages.sindhi) : true,
        });
      }
      if (src.aiRequestedActive !== undefined) setAiActive(src.aiRequestedActive);
      else if (src.aiActive !== undefined) setAiActive(src.aiActive);
      if (src.allowHumanTakeover !== undefined && src.allowHumanTakeover !== null) {
        setAllowHumanTakeover(src.allowHumanTakeover);
      }
      if (src.fallbackMessage !== undefined) setFallbackMessage(src.fallbackMessage || '');
      if (src.aiOnlyDuringOpenHours !== undefined) setAiOnlyDuringOpenHours(Boolean(src.aiOnlyDuringOpenHours));
      if (src.voiceNoteMessage !== undefined) setVoiceNoteMessage(src.voiceNoteMessage || '');
    }
  }, []);

  const handleDiscardProfile = () => {
    syncProfileState(settings, currentWorkspace);
    setIsProfileDirty(false);
  };

  const handleDiscardPayments = () => {
    syncPaymentsState(settings, currentWorkspace);
    setIsPaymentsDirty(false);
  };

  const handleDiscardAi = () => {
    syncAiState(settings, currentWorkspace);
    setIsAiDirty(false);
  };

  useEffect(() => {
    const isWorkspaceSwitch = lastWorkspaceIdRef.current !== currentWorkspace.id;
    if (isWorkspaceSwitch) {
      lastWorkspaceIdRef.current = currentWorkspace.id;
      syncProfileState(settings, currentWorkspace);
      syncPaymentsState(settings, currentWorkspace);
      syncAiState(settings, currentWorkspace);
      setIsProfileDirty(false);
      setIsPaymentsDirty(false);
      setIsAiDirty(false);
      justSavedSectionRef.current = null;
      return;
    }

    const activeSrc = justSavedSectionRef.current ? currentWorkspace : (settings || currentWorkspace);

    if (activeSrc) {
      if (settings?.logoUrl !== undefined && settings.logoUrl !== currentWorkspace.logoUrl) {
        setWorkspace({ logoUrl: settings.logoUrl });
      }

      if (!isProfileDirty || justSavedSectionRef.current === 'profile') {
        syncProfileState(activeSrc, currentWorkspace);
        setIsProfileDirty(false);
      }

      if (!isPaymentsDirty || justSavedSectionRef.current === 'payments') {
        syncPaymentsState(activeSrc, currentWorkspace);
        setIsPaymentsDirty(false);
      }

      if (!isAiDirty || justSavedSectionRef.current === 'ai') {
        syncAiState(activeSrc, currentWorkspace);
        setIsAiDirty(false);
      }

      justSavedSectionRef.current = null;
    }
  }, [settings, currentWorkspace, isProfileDirty, isPaymentsDirty, isAiDirty, syncProfileState, syncPaymentsState, syncAiState]);

  // Account states
  const [accountName, setAccountName] = useState(currentUser.name || 'Store Admin');
  const accountRoleText = String(currentUser.role || '').toLowerCase() === 'owner' ? 'Owner / Administrator (Full Access)' : roleLabel(currentUser.role, Boolean(currentUser.is_superadmin));
  const [accountEmail, setAccountEmail] = useState(currentUser.email || '');
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [accountSuccess, setAccountSuccess] = useState(false);
  const [accountError, setAccountError] = useState<string | null>(null);

  useEffect(() => {
    setAccountName(currentUser.name || 'Store Admin');
    setAccountEmail(currentUser.email || '');
  }, [currentUser.name, currentUser.email]);

  // AI Preferences states
  const [aiReplyStyle, setAiReplyStyle] = useState<'professional' | 'friendly' | 'casual' | 'enthusiastic'>('friendly');
  const [aiResponseLength, setAiResponseLength] = useState<'short' | 'balanced'>('balanced');
  const [aiLanguages, setAiLanguages] = useState({
    english: true,
    urdu: false,
    romanUrdu: true,
    sindhi: true,
  });
  const [aiActive, setAiActive] = useState(
    settings?.aiRequestedActive ?? settings?.aiActive ?? currentWorkspace.aiRequestedActive ?? currentWorkspace.aiActive ?? false
  );
  const [allowHumanTakeover, setAllowHumanTakeover] = useState(
    settings?.allowHumanTakeover ?? currentWorkspace.allowHumanTakeover ?? true
  );
  const [aiOnlyDuringOpenHours, setAiOnlyDuringOpenHours] = useState<boolean>(
    Boolean(settings?.aiOnlyDuringOpenHours ?? currentWorkspace.aiOnlyDuringOpenHours ?? false)
  );
  const [voiceNoteMessage, setVoiceNoteMessage] = useState<string>(
    settings?.voiceNoteMessage || currentWorkspace.voiceNoteMessage || ''
  );
  const [fallbackMessage, setFallbackMessage] = useState(
    settings?.fallbackMessage || currentWorkspace.fallbackMessage || ''
  );

  const handleSaveProfile = async () => {
    setIsSaving(true);
    setSaveError(null);

    const isOwner = String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin);

    const hoursProblem = hoursChanged ? weekProblem(hours) : null;
    if (hoursProblem) {
      setSaveError(hoursProblem);
      toast.error(hoursProblem);
      setIsSaving(false);

      return;
    }

    const payload: Record<string, any> = {
      phone,
      whatsappPhone,
      address,
      area,
      city,
      description,
      deliveryFee: deliveryFee !== null && deliveryFee !== undefined && deliveryFee !== ('' as any) ? Number(deliveryFee) : null,
      minOrder: minOrder !== null && minOrder !== undefined && minOrder !== ('' as any) ? Number(minOrder) : null,
      prepTimeMinutes: Number(prepTimeMinutes),
      deliveryEnabled,
      takeawayEnabled,
      dineInEnabled,
    };

    if (hoursChanged) {
      payload.hours = hours;
    }

    if (isOwner) {
      payload.name = businessName;
      payload.currency = currency;
      payload.timezone = timezone;
    }

    try {
      const updated = await workspaceApi.updateWorkspace(payload);
      justSavedSectionRef.current = 'profile';
      setIsProfileDirty(false);
      queryClient.setQueryData(['workspace-settings', currentWorkspace.id], updated);
      setWorkspace(updated);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings', currentWorkspace.id] });
      toast.success('Business profile updated successfully.');
      setSavedSuccess(true);
      setTimeout(() => setSavedSuccess(false), 2500);
    } catch (e: any) {
      const errorMsg = e?.response?.data?.message || e?.message || 'Failed to save profile settings. Please try again.';
      setSaveError(errorMsg);
      toast.error(errorMsg);
    } finally {
      setIsSaving(false);
    }
  };

  // Cash on delivery is always available while the restaurant offers home delivery (customers must always have a way to pay).
  const isCodOn = codEnabled || deliveryEnabled;

  // An online method counts as offered only when it is on AND has account details (same rule as the default-method check).
  const jazzCashReady = jazzCashEnabled && !!(jazzCashTitle.trim() || jazzCashNumber.trim());
  const easyPaisaReady = easyPaisaEnabled && !!(easyPaisaTitle.trim() || easyPaisaNumber.trim());
  const bankReady = bankTransferEnabled && !!bankName.trim() && !!(bankNumber.trim() || bankIban.trim());
  const anyOnlineMethodReady = jazzCashReady || easyPaisaReady || bankReady;

  const handleSavePayments = async () => {
    setIsSaving(true);
    setSaveError(null);

    const existingDefault = settings?.paymentSettings?.default_payment_method ?? currentWorkspace?.paymentSettings?.default_payment_method ?? null;

    let targetDefault = existingDefault;
    if (targetDefault === 'cod' && !isCodOn) targetDefault = null;
    if (targetDefault === 'jazzcash' && (!jazzCashEnabled || (!jazzCashTitle.trim() && !jazzCashNumber.trim()))) targetDefault = null;
    if (targetDefault === 'easypaisa' && (!easyPaisaEnabled || (!easyPaisaTitle.trim() && !easyPaisaNumber.trim()))) targetDefault = null;
    if (targetDefault === 'bank_transfer' && (!bankTransferEnabled || (!bankName.trim() || (!bankNumber.trim() && !bankIban.trim())))) targetDefault = null;

    const paymentSettings = {
      cod_enabled: isCodOn,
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
      instructions: paymentInstructions,
      default_payment_method: targetDefault,
      ...writeWebOnlinePayments(webOnlinePayments),
    };

    try {
      const updated = await workspaceApi.updateWorkspace({ paymentSettings });
      justSavedSectionRef.current = 'payments';
      setIsPaymentsDirty(false);
      queryClient.setQueryData(['workspace-settings', currentWorkspace.id], updated);
      setWorkspace(updated);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings', currentWorkspace.id] });
      toast.success('Payment settings saved successfully.');
      setSavedSuccess(true);
      setTimeout(() => setSavedSuccess(false), 2500);
    } catch (e: any) {
      const errorMsg = e?.response?.data?.message || e?.message || 'Failed to save payment settings. Please try again.';
      setSaveError(errorMsg);
      toast.error(errorMsg);
    } finally {
      setIsSaving(false);
    }
  };

  const handleSaveAi = async () => {
    setIsSaving(true);
    setSaveError(null);

    if (!aiLanguages.english && !aiLanguages.urdu && !aiLanguages.romanUrdu && !aiLanguages.sindhi) {
      const errorMsg = 'At least one communication language must be enabled.';
      setSaveError(errorMsg);
      toast.error(errorMsg);
      setIsSaving(false);
      return;
    }

    const payload = {
      aiReplyStyle,
      aiResponseLength,
      aiLanguages,
      aiActive,
      allowHumanTakeover,
      aiOnlyDuringOpenHours,
      voiceNoteMessage: voiceNoteMessage.trim() || null,
      fallbackMessage,
    };

    try {
      const updated = await workspaceApi.updateWorkspace(payload);
      justSavedSectionRef.current = 'ai';
      setIsAiDirty(false);
      queryClient.setQueryData(['workspace-settings', currentWorkspace.id], updated);
      setWorkspace(updated);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings', currentWorkspace.id] });
      toast.success('AI preferences updated successfully.');
      setSavedSuccess(true);
      setTimeout(() => setSavedSuccess(false), 2500);
    } catch (e: any) {
      const errorMsg = e?.response?.data?.message || e?.message || 'Failed to save AI preferences. Please try again.';
      setSaveError(errorMsg);
      toast.error(errorMsg);
    } finally {
      setIsSaving(false);
    }
  };

  const handleSaveAccount = async (e: React.FormEvent) => {
    e.preventDefault();
    setAccountError(null);
    if (newPassword) {
      if (newPassword !== confirmPassword) {
        setAccountError('New passwords do not match');
        return;
      }
      const passError = validatePassword(newPassword);
      if (passError) {
        setAccountError(passError);
        return;
      }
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

  // On phones Settings is a list, then one section with a Back button. A link with ?tab= opens that section directly.
  const sectionChosen = searchParams.has('tab');
  const [settingsQuery, setSettingsQuery] = useState('');
  const sections: Array<{ value: string; label: string; hint: string; keywords: string; icon: any; show: boolean }> = [
    { value: 'profile', label: 'Business profile', hint: 'Name, address, hours, delivery and order types', keywords: 'logo opening hours phone city fee minimum order takeaway pickup dine-in', icon: Store, show: true },
    { value: 'whatsapp', label: 'WhatsApp', hint: 'The number customers message and order on', keywords: 'connect reconnect meta facebook business number disconnect', icon: MessageSquare, show: true },
    { value: 'payments', label: 'Payments', hint: 'How customers can pay you', keywords: 'cash easypaisa jazzcash bank transfer receipt account title web menu online payments screenshot', icon: CreditCard, show: true },
    { value: 'ai', label: 'AI preferences', hint: 'How the assistant replies, and when', keywords: 'assistant bot language urdu english tone style voice note fallback message', icon: Sparkles, show: true },
    { value: 'account', label: 'Account', hint: 'Your name, email and password', keywords: 'login sign out profile change password', icon: User, show: true },
    { value: 'billing_usage', label: 'OrderPilot billing', hint: 'Your OrderPilot plan and usage', keywords: 'wallet plan invoice commission top up usage', icon: Wallet, show: canViewCommercialBilling && !billingHasOwnPage },
  ];
  const visibleSections = sections.filter((section) => section.show);
  const matchingSections = filterSettingsSections(visibleSections, settingsQuery);
  const showSectionList = () => {
    const next = new URLSearchParams(searchParams);
    next.delete('tab');
    setSearchParams(next);
  };
  const openSection = (val: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('tab', val);
    setSearchParams(next);
    // A "saved" or "failed" line belongs to the section it was shown in.
    setSavedSuccess(false);
    setSaveError(null);
  };

  // Redirect legacy links cleanly to their dedicated sidebar pages.
  if (requestedTab === 'table_ordering') {
    return <Navigate to="/tables" replace />;
  }
  if (requestedTab === 'kitchen_displays') {
    return <Navigate to="/kitchen?tab=displays" replace />;
  }

  return (
    <div className={inAppShell ? 'max-w-6xl space-y-4' : 'max-w-6xl space-y-6'}>
      {!inAppShell && (
        <div>
          <h1 className="text-2xl font-bold text-ink sm:text-3xl">Settings</h1>
          <p className="mt-1 text-sm text-ink-muted">Your store details, WhatsApp connection and assistant preferences.</p>
        </div>
      )}

      <Tabs
        value={activeTab}
        orientation="vertical"
        onValueChange={openSection}
        className="w-full lg:grid lg:grid-cols-[15rem_minmax(0,1fr)] lg:items-start lg:gap-8"
      >
        <div className={cn('space-y-3 lg:sticky', inAppShell ? 'lg:top-[4.5rem]' : 'lg:top-4', sectionChosen && 'max-lg:hidden')}>
          <div className="relative">
            <label htmlFor="settings-search" className="sr-only">Search settings</label>
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
            <Input
              id="settings-search"
              type="search"
              value={settingsQuery}
              onChange={(event) => setSettingsQuery(event.target.value)}
              placeholder="Search settings, for example password"
              className="pl-9 [&::-webkit-search-cancel-button]:appearance-none"
              autoComplete="off"
              data-testid="settings-search"
            />
          </div>
          {matchingSections.length === 0 && (
            <p className="rounded-xl border border-line bg-paper p-4 text-sm text-ink-muted" role="status" data-testid="settings-search-empty">
              No setting matches “{settingsQuery.trim()}”. Try a shorter word, like “hours” or “password”.
            </p>
          )}
          <TabsList
            aria-label="Settings sections"
            data-testid="settings-sections"
            className={cn(
              'flex h-auto w-full flex-col items-stretch gap-0 divide-y divide-line overflow-hidden rounded-xl border border-line bg-paper p-0 lg:gap-1 lg:divide-y-0 lg:border-0 lg:bg-transparent',
              matchingSections.length === 0 && 'hidden',
              sectionChosen && 'max-lg:hidden',
            )}
          >
            {matchingSections.map((section) => {
              const Icon = section.icon;
              return (
                <TabsTrigger
                  key={section.value}
                  value={section.value}
                  aria-label={section.label}
                  onClick={() => openSection(section.value)}
                  className="group flex min-h-14 w-full flex-col items-start justify-center gap-0.5 whitespace-normal rounded-none px-4 py-3 text-left text-ink data-[state=active]:bg-counter data-[state=active]:shadow-none lg:min-h-11 lg:rounded-lg lg:px-3 lg:py-2 lg:data-[state=active]:bg-accent-soft lg:data-[state=active]:text-accent-strong"
                >
                  <span className="flex items-center gap-2.5 text-base font-medium lg:text-sm">
                    <Icon className="h-4 w-4 shrink-0 stroke-[1.75] text-ink-subtle group-data-[state=active]:text-accent-strong" aria-hidden="true" />
                    <span>{section.label}</span>
                  </span>
                  <span className="pl-6.5 text-sm font-normal text-ink-muted lg:hidden">{section.hint}</span>
                </TabsTrigger>
              );
            })}
          </TabsList>
        </div>

        <div className={cn('min-w-0', !sectionChosen && 'max-lg:hidden')} data-testid="settings-detail">
          <button
            type="button"
            onClick={showSectionList}
            className="mb-3 inline-flex min-h-11 items-center gap-1.5 rounded-lg px-1 text-sm font-semibold text-accent hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent lg:hidden"
            data-testid="settings-back"
          >
            <ArrowLeft className="h-4 w-4" aria-hidden="true" />
            All settings
          </button>

        {/* 1. BUSINESS PROFILE */}
        <TabsContent value="profile" className="mt-0">
          <Card className="p-6 sm:p-8 rounded-xl border border-line space-y-6 bg-paper">
            <div className="flex items-center gap-3">
              <CardTitle className="text-base font-bold text-ink">Business profile</CardTitle>
            </div>

            {/* Business logo Upload Card */}
            <div className="p-4 sm:p-5 rounded-xl bg-counter border border-line flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
              <div className="flex items-center gap-4 min-w-0">
                <div className="relative shrink-0">
                  <BusinessLogoImage
                    src={currentWorkspace.logoUrl}
                    alt={currentWorkspace.name}
                    className="w-16 h-16 rounded-xl object-cover border border-accent/30 bg-paper"
                    fallback={
                      <div className="w-16 h-16 rounded-xl bg-accent-soft border border-accent/30 flex items-center justify-center text-accent">
                        <Store className="w-8 h-8 stroke-[1.75]" />
                      </div>
                    }
                  />
                </div>
                <div className="min-w-0">
                  <h4 className="text-sm font-bold text-ink">
                    Business logo
                  </h4>
                  <p className="text-sm text-ink-muted mt-0.5">
                    Displayed in the sidebar, order tickets, and customer communications.
                  </p>
                  <p className="text-sm font-medium text-ink-subtle mt-0.5">
                    PNG, JPG, WebP or SVG, up to 2 MB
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
                  className="text-sm font-semibold gap-2 flex-1 sm:flex-initial border-line bg-paper text-ink hover:bg-counter rounded-lg px-4 py-2"
                >
                  {isUploadingLogo ? (
                    <>
                      <Loader2 className="w-3.5 h-3.5 animate-spin" />
                      <span>Uploading...</span>
                    </>
                  ) : (
                    <>
                      <Upload className="w-3.5 h-3.5 text-accent" />
                      <span>{currentWorkspace.logoUrl ? 'Change logo' : 'Upload logo'}</span>
                    </>
                  )}
                </Button>

                {currentWorkspace.logoUrl && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={isUploadingLogo}
                    onClick={() => setConfirmRemoveLogoOpen(true)}
                    aria-label="Remove logo"
                    className="text-sm text-danger hover:text-danger hover:bg-danger-soft px-2.5 rounded-lg"
                    title="Remove Logo"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </Button>
                )}
              </div>
            </div>

            {logoUploadError && (
              <div className="p-3.5 rounded-xl bg-danger-soft border border-danger/30 text-danger text-sm flex items-center gap-2">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>{logoUploadError}</span>
              </div>
            )}

            {logoUploadSuccess && (
              <div className="p-3.5 rounded-xl bg-accent-soft border border-accent/30 text-accent-strong text-sm flex items-center gap-2">
                <CheckCircle2 className="w-4 h-4 shrink-0 text-accent" />
                <span>Business logo updated successfully!</span>
              </div>
            )}

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
              <div className="space-y-1.5">
                <div className="flex items-center gap-1.5">
                  <label htmlFor="settings-business-name" className="text-sm font-medium text-ink-muted block">
                    Business name
                  </label>
                  {!(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin)) && (
                    <span title="Owner permissions required"><Lock className="w-3 h-3 text-ink-subtle" /></span>
                  )}
                </div>
                <Input
                  id="settings-business-name"
                  maxLength={255}
                  value={businessName}
                  disabled={!(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin))}
                  onChange={(e) => { setBusinessName(e.target.value); setIsProfileDirty(true); }}
                  className={`h-11 px-3.5 rounded-xl border border-line text-sm focus:border-accent focus:ring-1 focus:ring-accent ${
                    !(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin))
                      ? 'bg-counter text-ink-muted cursor-not-allowed'
                      : 'bg-paper text-ink'
                  }`}
                />
              </div>

              <div className="space-y-1.5">
                <label htmlFor="settings-phone-number" className="text-sm font-medium text-ink-muted block">
                  Phone number
                </label>
                <Input id="settings-phone-number"
                  type="tel"
                  maxLength={30}
                  value={phone}
                  onChange={(e) => { setPhone(e.target.value); setIsProfileDirty(true); }}
                  className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-1.5">
                <label htmlFor="settings-whatsapp-number" className="text-sm font-medium text-ink-muted block">
                  WhatsApp number
                </label>
                <Input id="settings-whatsapp-number"
                  type="tel"
                  maxLength={30}
                  value={whatsappPhone}
                  onChange={(e) => { setWhatsappPhone(e.target.value); setIsProfileDirty(true); }}
                  className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-1.5">
                <label htmlFor="settings-email-address" className="text-sm font-medium text-ink-muted block">
                  Email address
                </label>
                <Input id="settings-email-address"
                  type="email"
                  value={email}
                  disabled
                  readOnly
                  className="h-11 px-3.5 rounded-xl border border-line bg-counter text-ink-muted text-sm cursor-not-allowed select-none"
                />
                <span className="text-sm text-ink-subtle block mt-1">
                  Account email cannot be modified after registration.
                </span>
              </div>

              <div className="space-y-1.5 sm:col-span-2">
                <label htmlFor="settings-address" className="text-sm font-medium text-ink-muted block">
                  Address
                </label>
                <Input id="settings-address"
                  value={address}
                  onChange={(e) => { setAddress(e.target.value); setIsProfileDirty(true); }}
                  className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-1.5">
                <label htmlFor="settings-city" className="text-sm font-medium text-ink-muted block">
                  City
                </label>
                <Input id="settings-city"
                  value={city}
                  onChange={(e) => { setCity(e.target.value); setIsProfileDirty(true); }}
                  className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-1.5">
                <label htmlFor="settings-area-neighborhood" className="text-sm font-medium text-ink-muted block">
                  Area / neighborhood
                </label>
                <Input id="settings-area-neighborhood"
                  value={area}
                  onChange={(e) => { setArea(e.target.value); setIsProfileDirty(true); }}
                  className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-1.5 sm:col-span-2">
                <label htmlFor="settings-description" className="text-sm font-medium text-ink-muted block">
                  Description
                </label>
                <textarea id="settings-description"
                  rows={2}
                  value={description}
                  onChange={(e) => { setDescription(e.target.value); setIsProfileDirty(true); }}
                  className="w-full text-sm p-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-2 sm:col-span-2">
                <label className="text-sm font-medium text-ink-muted block">
                  Opening hours
                </label>
                <p className="text-sm leading-snug text-ink-muted">
                  Your assistant tells customers whether you are open from this schedule, and orders are refused while you are closed.
                </p>
                {hoursAreDefault && !hoursChanged && (
                  <p className="rounded-lg border border-warning/30 bg-warning-soft px-3 py-2 text-sm text-warning">
                    These are the starting hours (12:00 PM to 12:00 AM, every day). Set your real opening hours below so your
                    assistant and your orders follow them.
                  </p>
                )}
                {!hoursConfigured && !hoursChanged && (
                  <p className="rounded-lg border border-warning/30 bg-warning-soft px-3 py-2 text-sm text-warning">
                    Opening hours are not set yet. Until you save them, customers cannot place new orders.
                  </p>
                )}
                <WeeklyHoursEditor
                  value={hours}
                  onChange={(week) => { setHours(week); setHoursChanged(true); setIsProfileDirty(true); }}
                />
              </div>

              <div className="space-y-1.5">
                <label htmlFor="settings-delivery-fee-pkr" className="text-sm font-medium text-ink-muted block">
                  Delivery fee (PKR)
                </label>
                <Input id="settings-delivery-fee-pkr"
                  type="number"
                  value={deliveryFee ?? ''}
                  onChange={(e) => { setDeliveryFee(e.target.value === '' ? null : Number(e.target.value)); setIsProfileDirty(true); }}
                  className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-1.5">
                <label htmlFor="settings-minimum-order-amount-pkr" className="text-sm font-medium text-ink-muted block">
                  Minimum order amount (PKR)
                </label>
                <Input id="settings-minimum-order-amount-pkr"
                  type="number"
                  value={minOrder ?? ''}
                  onChange={(e) => { setMinOrder(e.target.value === '' ? null : Number(e.target.value)); setIsProfileDirty(true); }}
                  className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              <div className="space-y-1.5">
                <label htmlFor="settings-average-preparation-time" className="text-sm font-medium text-ink-muted block">
                  Average preparation time
                </label>
                <select id="settings-average-preparation-time"
                  value={prepTimeMinutes}
                  onChange={(e) => { setPrepTimeMinutes(Number(e.target.value)); setIsProfileDirty(true); }}
                  className="w-full h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent outline-none"
                >
                  {Array.from(new Set([15, 20, 30, 45, Number(prepTimeMinutes)])).sort((a, b) => a - b).map((mins) => (
                    <option key={mins} value={mins}>
                      {mins} minutes
                    </option>
                  ))}
                </select>
              </div>

              <div className="space-y-1.5">
                <div className="flex items-center gap-1.5">
                  <label className="text-sm font-medium text-ink-muted block">
                    Timezone
                  </label>
                  {!(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin)) && (
                    <span title="Owner permissions required"><Lock className="w-3 h-3 text-ink-subtle" /></span>
                  )}
                </div>
                <select
                  value={timezone}
                  disabled={!(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin))}
                  onChange={(e) => { setTimezone(e.target.value); setIsProfileDirty(true); }}
                  className={`w-full h-11 px-3.5 rounded-xl border border-line text-sm focus:border-accent focus:ring-1 focus:ring-accent outline-none ${
                    !(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin))
                      ? 'bg-counter text-ink-muted cursor-not-allowed'
                      : 'bg-paper text-ink'
                  }`}
                >
                  {Array.from(new Set(['Asia/Karachi', 'Asia/Dubai', 'UTC', timezone])).map((tz) => (
                    <option key={tz} value={tz}>
                      {tz}
                    </option>
                  ))}
                </select>
                {!(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin)) && (
                  <span className="text-sm text-ink-subtle block mt-1">
                    Only business owners can change timezone settings.
                  </span>
                )}
              </div>

              <div className="space-y-1.5">
                <div className="flex items-center gap-1.5">
                  <label className="text-sm font-medium text-ink-muted block">
                    Currency
                  </label>
                  {!(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin)) && (
                    <span title="Owner permissions required"><Lock className="w-3 h-3 text-ink-subtle" /></span>
                  )}
                </div>
                <select
                  value={currency}
                  disabled={!(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin))}
                  onChange={(e) => { setCurrency(e.target.value); setIsProfileDirty(true); }}
                  className={`w-full h-11 px-3.5 rounded-xl border border-line text-sm focus:border-accent focus:ring-1 focus:ring-accent outline-none ${
                    !(String(currentUser?.role || '').toLowerCase() === 'owner' || Boolean(currentUser?.is_superadmin))
                      ? 'bg-counter text-ink-muted cursor-not-allowed'
                      : 'bg-paper text-ink'
                  }`}
                >
                  {Array.from(new Set(['PKR', 'AED', 'USD', currency])).map((cur) => (
                    <option key={cur} value={cur}>
                      {cur}
                    </option>
                  ))}
                </select>
                <span className="text-sm text-ink-subtle block mt-1">
                  Note: Changing currency updates display formatting only. Existing prices and amounts are not automatically converted.
                </span>
              </div>

              <div className="space-y-2.5 sm:col-span-2 pt-2 border-t border-line">
                <label className="text-sm font-medium text-ink-muted block">
                  Fulfillment service channels
                </label>
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <div className="flex items-center justify-between p-3 rounded-xl border border-line bg-paper">
                    <div>
                      <span className="text-sm font-semibold text-ink block">Delivery</span>
                      <span className="text-sm text-ink-muted block">Accept delivery orders</span>
                    </div>
                    <Switch
                      aria-label="Accept delivery orders"
                      checked={deliveryEnabled}
                      onCheckedChange={(checked) => { setDeliveryEnabled(checked); setIsProfileDirty(true); }}
                    />
                  </div>

                  <div className="flex items-center justify-between p-3 rounded-xl border border-line bg-paper">
                    <div>
                      <span className="text-sm font-semibold text-ink block">Takeaway</span>
                      <span className="text-sm text-ink-muted block">Accept pickup orders</span>
                    </div>
                    <Switch
                      aria-label="Accept pickup orders"
                      checked={takeawayEnabled}
                      onCheckedChange={(checked) => { setTakeawayEnabled(checked); setIsProfileDirty(true); }}
                    />
                  </div>

                  <div className="flex items-center justify-between p-3 rounded-xl border border-line bg-paper">
                    <div>
                      <span className="text-sm font-semibold text-ink block">Dine-In</span>
                      <span className="text-sm text-ink-muted block">Accept table orders</span>
                    </div>
                    <Switch
                      aria-label="Accept table orders"
                      checked={dineInEnabled}
                      onCheckedChange={(checked) => { setDineInEnabled(checked); setIsProfileDirty(true); }}
                    />
                  </div>
                </div>
              </div>
            </div>

            {/* Real-Time Audio Voice Alerts */}
            <div className="p-4 sm:p-5 rounded-xl border border-line bg-counter space-y-3.5">
              <div className="flex items-center justify-between gap-4">
                <div className="space-y-0.5">
                  <div className="flex items-center gap-2 font-semibold text-sm sm:text-sm text-ink">
                    {soundAlertsEnabled ? (
                      <Volume2 className="w-[18px] h-[18px] text-accent shrink-0" />
                    ) : (
                      <VolumeX className="w-[18px] h-[18px] text-ink-subtle shrink-0" />
                    )}
                    <span>Real-Time Order & Customer Voice Audio Alerts</span>
                  </div>
                  <p className="text-sm text-ink-muted">
                    Play spoken voice alerts when new WhatsApp orders arrive ("New order received!") or when a customer requires human assistance ("Customer needs attention!").
                  </p>
                </div>
                <Switch
                  aria-label="Spoken order and customer alerts"
                  checked={soundAlertsEnabled}
                  onCheckedChange={handleToggleSoundAlerts}
                />
              </div>

              {soundAlertsEnabled && (
                <div className="pt-3 border-t border-line flex flex-wrap items-center gap-2">
                  <span className="text-sm font-medium text-ink-muted mr-1">Preview voice sounds:</span>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerNewOrderAlert()}
                    className="px-3 py-1.5 text-sm font-semibold rounded-lg bg-paper border border-line hover:bg-accent-soft text-ink flex items-center gap-1.5 transition-colors"
                  >
                    <span>Play “New order”</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerDineInOrderAlert('5')}
                    className="px-3 py-1.5 text-sm font-semibold rounded-lg bg-paper border border-line hover:bg-accent-soft text-ink flex items-center gap-1.5 transition-colors"
                  >
                    <span>Play “Dine-in order”</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerPaymentVerificationAlert()}
                    className="px-3 py-1.5 text-sm font-semibold rounded-lg bg-paper border border-line hover:bg-warning-soft text-warning flex items-center gap-1.5 transition-colors"
                  >
                    <span>Play “Payment to verify”</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => soundAlertService.triggerCustomerAttentionAlert()}
                    className="px-3 py-1.5 text-sm font-semibold rounded-lg bg-paper border border-line hover:bg-warning-soft text-ink flex items-center gap-1.5 transition-colors"
                  >
                    <span>Play “Needs attention”</span>
                  </button>
                </div>
              )}
            </div>

            {/* Bottom Actions */}
            <div className="sticky bottom-0 z-10 -mx-6 -mb-6 flex flex-wrap items-center justify-end gap-3 border-t border-line bg-paper px-6 py-3 sm:-mx-8 sm:-mb-8 sm:px-8" data-testid="settings-save-bar">
              <SaveStatus saved={savedSuccess} error={saveError} />
              <button
                type="button"
                onClick={handleDiscardProfile}
                className="px-5 py-2.5 text-sm font-semibold text-ink-muted hover:text-ink hover:bg-counter rounded-lg transition-colors"
              >
                Discard
              </button>
              <Button
                onClick={handleSaveProfile}
                disabled={isSaving}
                className="px-4 text-sm font-semibold bg-accent hover:bg-accent-strong text-white rounded-lg transition-colors flex items-center gap-2"
              >
                {isSaving ? (
                  <>
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    <span>Saving...</span>
                  </>
                ) : (
                  <span>Save changes</span>
                )}
              </Button>
            </div>
          </Card>
          {/* Delivery areas and rates are operational configuration: always editable here, whatever the plan or wallet state. */}
          <div className="mt-6">
            <DeliveryZonesManager />
          </div>
        </TabsContent>

        {/* 2. WHATSAPP */}
        <TabsContent value="whatsapp" className="mt-0 space-y-6">
          <ModuleLockNotice feature="meta_cloud_api" />
          <Card className="p-6 sm:p-8 rounded-xl border border-line space-y-6 bg-paper">
            <div className="flex items-center justify-between pb-4 border-b border-line">
              <div className="flex items-center gap-3">
                <CardTitle className="text-base font-bold text-ink">WhatsApp connection</CardTitle>
              </div>
              {!isAnyWhatsAppTransportEnabled && (
                <span className="text-sm font-semibold px-3 py-1 rounded-full border bg-warning-soft text-warning border-warning/30">
                  Gateway disabled by admin
                </span>
              )}
            </div>

            {/* When neither transport is enabled by policy */}
            {!isAnyWhatsAppTransportEnabled ? (
              <div className="p-5 rounded-xl border border-warning/30 bg-warning-soft/70 text-warning space-y-2">
                <div className="flex items-center gap-2.5 font-bold text-sm text-warning">
                  <AlertCircle className="w-5 h-5 text-warning shrink-0" />
                  <span>WhatsApp Gateway Access Disabled</span>
                </div>
                <p className="text-sm text-warning leading-relaxed">
                  WhatsApp connection has been disabled for this workspace by administrator policy. Automated order notifications and chat auto-replies are temporarily unavailable. Please contact support or your administrator to restore access.
                </p>
              </div>
            ) : (
              /* Transport Options Grid */
              <div className={`grid gap-4 ${
                connection.status === 'connected' || !isBaileysFeatureEnabled || !isMetaCloudFeatureEnabled
                  ? 'grid-cols-1'
                  : 'grid-cols-1 md:grid-cols-2'
              }`}>
                {/* Option 1: Official Meta Business Connection */}
                {isMetaCloudFeatureEnabled && (connection.status !== 'connected' || connection.transport === 'meta_cloud') && (
                  <div className={`p-5 rounded-xl border-2 transition-colors flex flex-col justify-between ${
                    connection.transport === 'meta_cloud' && connection.status === 'connected'
                      ? 'border-accent bg-counter'
                      : 'border-line bg-paper hover:border-accent'
                  }`}>
                    <div className="space-y-3">
                      <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2.5">
                          <div className="w-8 h-8 rounded-xl bg-accent text-white flex items-center justify-center font-bold text-sm">
                            <ShieldCheck className="w-5 h-5" />
                          </div>
                          <div>
                            <h4 className="text-sm font-bold text-ink">Official Meta Business</h4>
                            <span className="text-sm font-semibold text-ink-muted block">
                              Official Meta onboarding
                            </span>
                          </div>
                        </div>
                        {connection.transport === 'meta_cloud' && connection.status === 'connected' && (
                          <span className="px-2.5 py-0.5 rounded-full bg-counter text-ink text-xs font-bold">
                            Active connection
                          </span>
                        )}
                      </div>
                      <p className="text-sm text-ink-muted leading-relaxed">
                        Connect using your official Meta WhatsApp Business account. Perfect for established restaurants with high customer message volume.
                      </p>
                    </div>

                    <div className="pt-4 space-y-3">
                      {connection.status !== 'connected' && (
                        <div className="space-y-3">
                          <Button
                            onClick={() => launchMetaSignup()}
                            disabled={isMetaConnecting}
                            className="w-full text-sm font-bold bg-accent hover:bg-accent text-white flex items-center justify-center gap-2 py-2.5 rounded-lg"
                          >
                            {isMetaConnecting ? (
                              <Loader2 className="w-4 h-4 animate-spin" />
                            ) : (
                              <ShieldCheck className="w-4 h-4" />
                            )}
                            <span>Connect Meta Account</span>
                          </Button>

                          {isMetaConnecting && (
                            <div className="rounded-xl border border-line bg-counter px-3 py-2.5 text-center" data-testid="meta-waiting-note">
                              <p className="text-sm leading-snug text-ink">
                                Finish all the steps in the Meta window. Take as long as you need; there is no time limit.
                              </p>
                              <button
                                type="button"
                                onClick={() => cancelMetaSignup()}
                                className="mt-1 text-sm font-semibold text-ink-muted hover:underline"
                              >
                                Cancel and start again
                              </button>
                            </div>
                          )}

                          <div className="text-center pt-0.5">
                            <button
                              type="button"
                              onClick={() => setShowManualMeta(!showManualMeta)}
                              className="text-sm font-semibold text-ink-muted hover:underline inline-flex items-center gap-1"
                            >
                              <span>{showManualMeta ? 'Hide manual credentials' : '⚙️ Enter WABA & Phone ID manually'}</span>
                            </button>
                          </div>

                          {showManualMeta && (
                            <div className="p-4 bg-counter border border-line rounded-xl space-y-3 text-sm">
                              <div className="space-y-1">
                                <label htmlFor="settings-meta-waba-id" className="text-sm font-medium text-ink-muted block">
                                  Meta WABA ID
                                </label>
                                <Input id="settings-meta-waba-id"
                                  placeholder="e.g. 123456789012345"
                                  value={manualWabaId}
                                  onChange={(e) => setManualWabaId(e.target.value)}
                                  className="bg-paper text-sm h-10 rounded-xl"
                                />
                              </div>
                              <div className="space-y-1">
                                <label htmlFor="settings-phone-number-id" className="text-sm font-medium text-ink-muted block">
                                  Phone number ID
                                </label>
                                <Input id="settings-phone-number-id"
                                  placeholder="e.g. 901167139757704"
                                  value={manualPhoneId}
                                  onChange={(e) => setManualPhoneId(e.target.value)}
                                  className="bg-paper text-sm h-10 rounded-xl"
                                />
                              </div>
                              <div className="space-y-1">
                                <label className="text-sm font-medium text-ink-muted block">
                                  Meta access token <span className="normal-case font-normal text-ink-subtle">(Optional / Permanent Token)</span>
                                </label>
                                <Input
                                  type="password"
                                  placeholder="EAA..."
                                  value={manualAccessToken}
                                  onChange={(e) => setManualAccessToken(e.target.value)}
                                  className="bg-paper text-sm h-10 font-mono rounded-xl"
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
                                className="w-full text-sm font-bold bg-accent hover:bg-accent-strong text-white py-2.5 rounded-lg"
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
                        <div className="p-3 bg-danger-soft border border-danger/30 rounded-xl text-sm text-danger font-medium">
                          ⚠️ {metaError}
                        </div>
                      )}
                    </div>
                  </div>
                )}

                {/* Option 2: Instant Phone QR Code Scan */}
                {isBaileysFeatureEnabled && (connection.status !== 'connected' || connection.transport === 'baileys') && (
                  <div className={`p-5 rounded-xl border-2 transition-colors flex flex-col justify-between ${
                    connection.transport === 'baileys' && connection.status === 'connected'
                      ? 'border-accent bg-accent-soft/40'
                      : 'border-line bg-paper hover:border-accent'
                  }`}>
                    <div className="space-y-3">
                      <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2.5">
                          <div className="w-8 h-8 rounded-xl bg-accent text-white flex items-center justify-center font-bold text-sm">
                            <QrCode className="w-5 h-5" />
                          </div>
                          <div>
                            <h4 className="text-sm font-bold text-ink">Direct QR scan pairing</h4>
                            <span className="text-sm font-semibold text-accent block">
                              Instant mobile QR scan
                            </span>
                          </div>
                        </div>
                        {connection.transport === 'baileys' && connection.status === 'connected' && (
                          <span className="px-2.5 py-0.5 rounded-full bg-accent-soft text-accent-strong text-xs font-bold">
                            Active connection
                          </span>
                        )}
                      </div>
                      <p className="text-sm text-ink-muted leading-relaxed">
                        Connect instantly by scanning a QR code with WhatsApp on your mobile phone. Quick and simple setup for any mobile phone number.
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
                        className="w-full text-sm font-bold bg-accent hover:bg-accent-strong text-white flex items-center justify-center gap-2 py-2.5 rounded-lg"
                      >
                        {isConnecting ? (
                          <Loader2 className="w-4 h-4 animate-spin" />
                        ) : (
                          <QrCode className="w-4 h-4" />
                        )}
                        <span>
                          {connection.status === 'qr_ready' ? 'Refresh QR Code' : 'Connect via QR Code Scan'}
                        </span>
                      </Button>
                    </div>
                  </div>
                )}
              </div>
            )}

            {/* Active Status Display Box */}
            <div className="grid grid-cols-1 md:grid-cols-12 gap-6 items-center pt-4 border-t border-line">
              <div className="md:col-span-7 space-y-4">
                <div className={`p-4 rounded-xl border space-y-1.5 ${
                  connection.status === 'connected'
                    ? 'bg-accent-soft border-accent/30 text-accent-strong'
                    : connection.status === 'qr_ready'
                    ? 'bg-counter border-line text-ink'
                    : connection.status === 'connecting' || connection.status === 'reconnecting'
                    ? 'bg-warning-soft border-warning/30 text-warning'
                    : 'bg-counter border-line text-ink'
                }`}>
                  <div className="flex items-center gap-2 font-bold text-sm">
                    {connection.status === 'connected' && <CheckCircle2 className="w-4 h-4 text-accent" />}
                    {(connection.status === 'connecting' || connection.status === 'reconnecting') && (
                      <Loader2 className="w-4 h-4 animate-spin text-warning" />
                    )}
                    {connection.status === 'qr_ready' && <QrCode className="w-4 h-4 text-ink-muted" />}
                    {(connection.status === 'failed' || connection.status === 'logged_out') && (
                      <AlertCircle className="w-4 h-4 text-danger" />
                    )}
                    <span>
                      Status:{' '}
                      {!isAnyWhatsAppTransportEnabled && connection.status !== 'connected'
                        ? 'Disabled by Policy'
                        : connection.status === 'connected'
                        ? 'Connected'
                        : connection.status === 'connecting'
                        ? 'Connecting...'
                        : connection.status === 'qr_ready'
                        ? 'Ready to Scan QR'
                        : connection.status === 'reconnecting'
                        ? 'Reconnecting...'
                        : connection.status === 'disconnected'
                        ? 'Not Connected'
                        : 'Disconnected / Expired'}
                    </span>
                  </div>
                  <p className="text-sm opacity-90">
                    {!isAnyWhatsAppTransportEnabled && connection.status !== 'connected'
                      ? 'WhatsApp gateway transport has been turned off by administrator.'
                      : connection.status === 'connected'
                      ? `Linked phone: ${connection.phone || 'Connected'}. Receiving customer orders and inquiries.`
                      : connection.status === 'qr_ready'
                      ? 'Scan the QR code with WhatsApp on your mobile device to link your account.'
                      : connection.status === 'connecting'
                      ? 'Connecting to WhatsApp gateway and preparing session...'
                      : connection.status === 'reconnecting'
                      ? `Attempting to restore existing WhatsApp session...${connection.lastError ? ` ${connection.lastError}` : ''}`
                      : connection.status === 'failed' || connection.status === 'logged_out'
                      ? connection.lastError || 'Session expired. Please reconnect your WhatsApp account.'
                      : 'WhatsApp is currently not connected to OrderPilot.'}
                  </p>
                </div>

                {(errorMessage || metaError) && (
                  <div className="p-3.5 bg-danger-soft border border-danger/30 rounded-xl text-sm text-danger font-medium flex items-center gap-2">
                    <AlertCircle className="w-4 h-4 text-danger shrink-0" />
                    <span>WhatsApp connection error: {errorMessage || metaError}</span>
                  </div>
                )}

                <div className="space-y-2 text-sm text-ink">
                  <div className="flex items-center justify-between p-3 rounded-xl border border-line bg-paper">
                    <span className="text-ink-muted">Active Phone:</span>
                    <span className="font-semibold text-ink">
                      {connection.status === 'connected' ? (connection.phone || 'Linked') : 'Not linked'}
                    </span>
                  </div>
                  <div className="flex items-center justify-between p-3 rounded-xl border border-line bg-paper">
                    <span className="text-ink-muted">Connection Method:</span>
                    <span className="font-semibold text-ink">
                      {!isAnyWhatsAppTransportEnabled && connection.status !== 'connected'
                        ? 'Disabled by Policy'
                        : connection.transport === 'meta_cloud'
                        ? 'Official Meta Business'
                        : 'Direct Phone QR Scan'}
                    </span>
                  </div>
                  {connection.status === 'connected' && connection.metaWabaId && (
                    <div className="flex items-center justify-between p-3 rounded-xl border border-line bg-paper">
                      <span className="text-ink-muted">Meta WABA ID:</span>
                      <span className="font-mono text-xs font-semibold text-ink">
                        {connection.metaWabaId}
                      </span>
                    </div>
                  )}
                  {connection.status === 'connected' && connection.metaPhoneNumberId && (
                    <div className="flex items-center justify-between p-3 rounded-xl border border-line bg-paper">
                      <span className="text-ink-muted">Phone Number ID:</span>
                      <span className="font-mono text-xs font-semibold text-ink">
                        {connection.metaPhoneNumberId}
                      </span>
                    </div>
                  )}
                </div>

                {connection.status === 'connected' && (
                  <div className="pt-2 flex flex-wrap gap-2">
                    <Button
                      variant="outline"
                      onClick={() => setConfirmDisconnectOpen(true)}
                      disabled={isDisconnecting}
                      className="text-sm font-semibold border-danger/30 text-danger hover:bg-danger-soft rounded-lg"
                    >
                      {isDisconnecting && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                      Disconnect WhatsApp
                    </Button>
                  </div>
                )}
              </div>

              {/* QR / Status Display Box */}
              <div className="md:col-span-5 flex flex-col items-center justify-center p-6 bg-counter rounded-xl border border-line text-center min-h-[220px]">
                {connection.status === 'connected' ? (
                  <div className="flex flex-col items-center justify-center space-y-2">
                    <div className="w-16 h-16 rounded-xl bg-accent-soft border border-accent/30 flex items-center justify-center text-accent">
                      <CheckCircle2 className="w-9 h-9" />
                    </div>
                    <span className="text-sm font-bold text-ink">WhatsApp connected</span>
                    <span className="text-sm text-ink-muted">
                      {connection.transport === 'meta_cloud'
                        ? 'Connected via Official Meta Business'
                        : 'Connected via Mobile QR Code Scan'}
                    </span>
                  </div>
                ) : !isAnyWhatsAppTransportEnabled ? (
                  <div className="flex flex-col items-center">
                    <div className="w-20 h-20 bg-warning-soft/70 text-warning rounded-xl border border-warning/30 flex items-center justify-center mb-3">
                      <Lock className="w-9 h-9" />
                    </div>
                    <span className="text-sm font-bold text-ink">Gateway disabled by admin</span>
                    <span className="text-sm text-ink-muted mt-0.5 max-w-[220px]">
                      WhatsApp connection options are locked for this workspace
                    </span>
                  </div>
                ) : connection.status === 'connecting' || connection.status === 'reconnecting' ? (
                  <div className="flex flex-col items-center justify-center space-y-2">
                    <Loader2 className="w-10 h-10 text-accent animate-spin" />
                    <span className="text-sm font-bold text-ink">Initializing Connection...</span>
                    <span className="text-sm text-ink-muted">Please wait a moment</span>
                  </div>
                ) : isBaileysFeatureEnabled && connection.status === 'qr_ready' && connection.qrCode ? (
                  <div className="flex flex-col items-center">
                    <div className="w-48 h-48 bg-paper p-3 rounded-xl border border-line flex items-center justify-center mb-3">
                      <img
                        src={connection.qrCode}
                        alt="WhatsApp QR Code"
                        className="w-full h-full object-contain"
                      />
                    </div>
                    <span className="text-sm font-bold text-ink">Scan with WhatsApp</span>
                    <span className="text-sm text-ink-muted mt-0.5">
                      Settings &gt; Linked Devices &gt; Link a Device
                    </span>
                  </div>
                ) : (
                  <div className="flex flex-col items-center">
                    <div className="w-32 h-32 bg-paper p-3 rounded-xl border border-line flex items-center justify-center mb-3">
                      <ShieldCheck className="w-full h-full text-ink-muted" />
                    </div>
                    <span className="text-sm font-bold text-ink">
                      {!isAnyWhatsAppTransportEnabled
                        ? 'Transport Unavailable'
                        : isBaileysFeatureEnabled && isMetaCloudFeatureEnabled
                        ? 'Ready to Connect'
                        : isMetaCloudFeatureEnabled
                        ? 'Official Meta Business'
                        : 'Direct QR Code Scan'}
                    </span>
                    <span className="text-sm text-ink-muted mt-0.5">
                      {!isAnyWhatsAppTransportEnabled
                        ? 'WhatsApp features disabled by administrator'
                        : isBaileysFeatureEnabled && isMetaCloudFeatureEnabled
                        ? 'Select Meta Business Signup or Phone QR scan above'
                        : isMetaCloudFeatureEnabled
                        ? 'Connect via Meta Business Signup above'
                        : 'Connect via QR Code scan above'}
                    </span>
                  </div>
                )}
              </div>
            </div>
          </Card>
        </TabsContent>

        {/* 3. PAYMENTS */}
        <TabsContent value="payments" className="mt-0">
          <Card className="p-6 sm:p-8 rounded-xl border border-line space-y-6 bg-paper">
            <div className="flex items-center gap-3 pb-4 border-b border-line">
              <CardTitle className="text-base font-bold text-ink">Payment methods</CardTitle>
            </div>

            <p className="text-sm text-ink-muted">
              Configure accepted payment methods and account details. The WhatsApp AI bot will only mention enabled payment options to customers when discussing payment and order confirmation.
            </p>

            <p className="text-sm font-semibold text-ink" data-testid="web-menu-summary">
              {webMenuSummary(webOnlinePayments, { jazzcash: jazzCashReady, easypaisa: easyPaisaReady, bank: bankReady })}
            </p>

            <div className="space-y-4">
              {/* 1. Cash on Delivery */}
              <div className="p-4 sm:p-5 rounded-xl border border-line bg-counter space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-3">
                    <PaymentMethodIcon method="cod" />
                    <div>
                      <h4 className="text-sm font-bold text-ink">Cash on delivery (COD)</h4>
                      <p className="text-sm text-ink-muted">Accept physical cash payment from customer upon delivery</p>
                      {deliveryEnabled && (
                        <p className="mt-0.5 text-sm font-medium text-accent-strong" data-testid="cod-always-on-note">
                          Always on while Home Delivery is on.
                        </p>
                      )}
                    </div>
                  </div>
                  <Switch
                    aria-label="Cash on Delivery"
                    checked={isCodOn}
                    disabled={deliveryEnabled}
                    onCheckedChange={(val) => { setCodEnabled(val); setIsPaymentsDirty(true); }}
                  />
                </div>
              </div>

              {/* 2. JazzCash */}
              <div className="p-4 sm:p-5 rounded-xl border border-line bg-counter space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-3">
                    <PaymentMethodIcon method="jazzcash" />
                    <div>
                      <h4 className="text-sm font-bold text-ink">JazzCash</h4>
                      <p className="text-sm text-ink-muted">Accept mobile wallet payments via JazzCash</p>
                    </div>
                  </div>
                  <Switch aria-label="JazzCash" checked={jazzCashEnabled} onCheckedChange={(val) => { setJazzCashEnabled(val); setIsPaymentsDirty(true); }} />
                </div>

                {jazzCashEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3 border-t border-line">
                    <div className="space-y-1.5">
                      <label htmlFor="settings-account-title" className="text-sm font-medium text-ink-muted block">
                        Account title
                      </label>
                      <Input id="settings-account-title"
                        placeholder="e.g. Muhammad Ali"
                        value={jazzCashTitle}
                        onChange={(e) => { setJazzCashTitle(e.target.value); setIsPaymentsDirty(true); }}
                        className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label htmlFor="settings-jazzcash-mobile-number" className="text-sm font-medium text-ink-muted block">
                        JazzCash mobile number
                      </label>
                      <Input id="settings-jazzcash-mobile-number"
                        placeholder="e.g. 03001234567"
                        value={jazzCashNumber}
                        onChange={(e) => { setJazzCashNumber(e.target.value); setIsPaymentsDirty(true); }}
                        className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* 3. EasyPaisa */}
              <div className="p-4 sm:p-5 rounded-xl border border-line bg-counter space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-3">
                    <PaymentMethodIcon method="easypaisa" />
                    <div>
                      <h4 className="text-sm font-bold text-ink">EasyPaisa</h4>
                      <p className="text-sm text-ink-muted">Accept mobile wallet payments via EasyPaisa</p>
                    </div>
                  </div>
                  <Switch aria-label="EasyPaisa" checked={easyPaisaEnabled} onCheckedChange={(val) => { setEasyPaisaEnabled(val); setIsPaymentsDirty(true); }} />
                </div>

                {easyPaisaEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3 border-t border-line">
                    <div className="space-y-1.5">
                      <label htmlFor="settings-account-title-2" className="text-sm font-medium text-ink-muted block">
                        Account title
                      </label>
                      <Input id="settings-account-title-2"
                        placeholder="e.g. Muhammad Ali"
                        value={easyPaisaTitle}
                        onChange={(e) => { setEasyPaisaTitle(e.target.value); setIsPaymentsDirty(true); }}
                        className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label htmlFor="settings-easypaisa-mobile-number" className="text-sm font-medium text-ink-muted block">
                        EasyPaisa mobile number
                      </label>
                      <Input id="settings-easypaisa-mobile-number"
                        placeholder="e.g. 03331234567"
                        value={easyPaisaNumber}
                        onChange={(e) => { setEasyPaisaNumber(e.target.value); setIsPaymentsDirty(true); }}
                        className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* 4. Bank Transfer */}
              <div className="p-4 sm:p-5 rounded-xl border border-line bg-counter space-y-3">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-3">
                    <PaymentMethodIcon method="bank" />
                    <div>
                      <h4 className="text-sm font-bold text-ink">Bank account transfer</h4>
                      <p className="text-sm text-ink-muted">Direct online IBFT / bank account transfer</p>
                    </div>
                  </div>
                  <Switch aria-label="Bank account transfer" checked={bankTransferEnabled} onCheckedChange={(val) => { setBankTransferEnabled(val); setIsPaymentsDirty(true); }} />
                </div>

                {bankTransferEnabled && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3 border-t border-line">
                    <div className="space-y-1.5">
                      <label htmlFor="settings-bank-name" className="text-sm font-medium text-ink-muted block">
                        Bank name
                      </label>
                      <Input id="settings-bank-name"
                        placeholder="e.g. Meezan Bank / HBL"
                        value={bankName}
                        onChange={(e) => { setBankName(e.target.value); setIsPaymentsDirty(true); }}
                        className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label htmlFor="settings-account-title-3" className="text-sm font-medium text-ink-muted block">
                        Account title
                      </label>
                      <Input id="settings-account-title-3"
                        placeholder="e.g. The Karachi Spice Grill"
                        value={bankTitle}
                        onChange={(e) => { setBankTitle(e.target.value); setIsPaymentsDirty(true); }}
                        className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label htmlFor="settings-account-number" className="text-sm font-medium text-ink-muted block">
                        Account number
                      </label>
                      <Input id="settings-account-number"
                        placeholder="e.g. 01010101010101"
                        value={bankNumber}
                        onChange={(e) => { setBankNumber(e.target.value); setIsPaymentsDirty(true); }}
                        className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                      />
                    </div>
                    <div className="space-y-1.5">
                      <label htmlFor="settings-iban-optional" className="text-sm font-medium text-ink-muted block">
                        IBAN (optional)
                      </label>
                      <Input id="settings-iban-optional"
                        placeholder="e.g. PK00MEZN0000000101010101"
                        value={bankIban}
                        onChange={(e) => { setBankIban(e.target.value); setIsPaymentsDirty(true); }}
                        className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                      />
                    </div>
                  </div>
                )}
              </div>

              {/* Web menu switch */}
              {anyOnlineMethodReady && (
                <div className="p-4 sm:p-5 rounded-xl border border-line bg-counter" data-testid="web-online-payments-card">
                  <div className="flex items-center justify-between gap-4">
                    <div>
                      <h4 className="text-sm font-bold text-ink">Offer these on my web menu</h4>
                      <p className="text-sm text-ink-muted">
                        When on, customers who order on your web menu can choose JazzCash, EasyPaisa or bank transfer and send you a payment screenshot to verify. When off, your web menu offers cash only. WhatsApp orders are not affected.
                      </p>
                    </div>
                    <Switch
                      aria-label="Offer these on my web menu"
                      checked={webOnlinePayments}
                      onCheckedChange={(val) => { setWebOnlinePayments(val); setIsPaymentsDirty(true); }}
                    />
                  </div>
                </div>
              )}

              {/* General Payment Policies */}
              <div className="pt-2 space-y-4">
                <div className="space-y-1.5">
                  <label htmlFor="settings-payment-instructions-for-customers" className="text-sm font-medium text-ink-muted block">
                    Payment instructions for customers
                  </label>
                  <textarea id="settings-payment-instructions-for-customers"
                    rows={2}
                    value={paymentInstructions}
                    onChange={(e) => { setPaymentInstructions(e.target.value); setIsPaymentsDirty(true); }}
                    placeholder="e.g. Payment karne ke baad receipt/screenshot WhatsApp par bhej dein."
                    className="w-full text-sm p-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                  />
                  <p className="text-sm text-ink-subtle">
                    This note will be communicated by the bot when providing online payment account details.
                  </p>
                </div>
              </div>
            </div>

            <div className="sticky bottom-0 z-10 -mx-6 -mb-6 flex flex-wrap items-center justify-end gap-3 border-t border-line bg-paper px-6 py-3 sm:-mx-8 sm:-mb-8 sm:px-8" data-testid="settings-save-bar">
              <SaveStatus saved={savedSuccess} error={saveError} />
              <button
                type="button"
                onClick={handleDiscardPayments}
                className="px-5 py-2.5 text-sm font-semibold text-ink-muted hover:text-ink hover:bg-counter rounded-lg transition-colors"
              >
                Discard
              </button>
              <Button onClick={handleSavePayments} disabled={isSaving} className="px-4 text-sm font-semibold bg-accent hover:bg-accent-strong text-white rounded-lg transition-colors flex items-center gap-2">
                {isSaving && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                Save payment settings
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 4. AI PREFERENCES */}
        <TabsContent value="ai" className="mt-0">
          <Card className="p-6 sm:p-8 rounded-xl border border-line space-y-6 bg-paper">
            <div className="flex items-center gap-3 pb-4 border-b border-line">
              <CardTitle className="text-base font-bold text-ink">AI preferences</CardTitle>
            </div>

            <div className="space-y-5">
              {/* Reply Style */}
              <div className="space-y-2">
                <label className="flex items-center gap-2 text-sm font-medium text-ink-muted">
                  <Sparkles className="h-4 w-4 stroke-[1.75] text-ink-subtle" aria-hidden="true" />
                  <span>Reply style</span>
                </label>
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                  {([
                    { id: 'professional', icon: Briefcase },
                    { id: 'friendly', icon: Smile },
                    { id: 'casual', icon: MessageCircle },
                    { id: 'enthusiastic', icon: Zap },
                  ] as const).map(({ id: style, icon: StyleIcon }) => (
                    <button
                      key={style}
                      type="button"
                      onClick={() => { setAiReplyStyle(style); setIsAiDirty(true); }}
                      className={`p-3.5 rounded-xl border text-left transition-colors flex items-center gap-2.5 ${
                        aiReplyStyle === style
                          ? 'border-accent bg-accent-soft text-ink font-bold ring-1 ring-accent'
                          : 'border-line bg-paper text-ink hover:bg-counter'
                      }`}
                    >
                      <StyleIcon
                        className={`h-4 w-4 shrink-0 stroke-[1.75] ${aiReplyStyle === style ? 'text-accent-strong' : 'text-ink-subtle'}`}
                        aria-hidden="true"
                      />
                      <span className="text-sm capitalize block">{style}</span>
                    </button>
                  ))}
                </div>
              </div>

              {/* Response Length */}
              <div className="space-y-2">
                <label className="flex items-center gap-2 text-sm font-medium text-ink-muted">
                  <AlignLeft className="h-4 w-4 stroke-[1.75] text-ink-subtle" aria-hidden="true" />
                  <span>Response length</span>
                </label>
                <div className="grid grid-cols-2 gap-3 max-w-md">
                  {([
                    { id: 'short', icon: Zap, desc: 'Quick, concise answers' },
                    { id: 'balanced', icon: SlidersHorizontal, desc: 'Natural, balanced responses' },
                  ] as const).map(({ id: len, icon: LenIcon, desc }) => (
                    <button
                      key={len}
                      type="button"
                      onClick={() => { setAiResponseLength(len); setIsAiDirty(true); }}
                      className={`p-3.5 rounded-xl border text-left transition-colors flex items-start gap-2.5 ${
                        aiResponseLength === len
                          ? 'border-accent bg-accent-soft text-ink font-bold ring-1 ring-accent'
                          : 'border-line bg-paper text-ink hover:bg-counter'
                      }`}
                    >
                      <LenIcon
                        className={`mt-0.5 h-4 w-4 shrink-0 stroke-[1.75] ${aiResponseLength === len ? 'text-accent-strong' : 'text-ink-subtle'}`}
                        aria-hidden="true"
                      />
                      <div>
                        <span className="text-sm capitalize block">{len}</span>
                        <span className="text-sm text-ink-muted font-normal block mt-0.5">{desc}</span>
                      </div>
                    </button>
                  ))}
                </div>
              </div>

              {/* Language Checkboxes */}
              <div className="space-y-2">
                <label className="flex items-center gap-2 text-sm font-medium text-ink-muted">
                  <Languages className="h-4 w-4 stroke-[1.75] text-ink-subtle" aria-hidden="true" />
                  <span>Language handling</span>
                </label>
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                  <label className="flex items-center gap-3 p-3.5 rounded-xl border border-line bg-paper cursor-pointer hover:bg-counter">
                    <input
                      type="checkbox"
                      checked={aiLanguages.english}
                      onChange={(e) => {
                        setAiLanguages({ ...aiLanguages, english: e.target.checked });
                        setIsAiDirty(true);
                      }}
                      className="rounded border-line-strong text-accent focus:ring-accent h-4 w-4"
                    />
                    <span className="text-sm font-semibold text-ink">English</span>
                  </label>

                  <label className="flex items-center gap-3 p-3.5 rounded-xl border border-line bg-paper cursor-pointer hover:bg-counter">
                    <input
                      type="checkbox"
                      checked={aiLanguages.urdu}
                      onChange={(e) => {
                        setAiLanguages({ ...aiLanguages, urdu: e.target.checked });
                        setIsAiDirty(true);
                      }}
                      className="rounded border-line-strong text-accent focus:ring-accent h-4 w-4"
                    />
                    <span className="text-sm font-semibold text-ink">Urdu (اردو)</span>
                  </label>

                  <label className="flex items-center gap-3 p-3.5 rounded-xl border border-line bg-paper cursor-pointer hover:bg-counter">
                    <input
                      type="checkbox"
                      checked={aiLanguages.romanUrdu}
                      onChange={(e) => {
                        setAiLanguages({ ...aiLanguages, romanUrdu: e.target.checked });
                        setIsAiDirty(true);
                      }}
                      className="rounded border-line-strong text-accent focus:ring-accent h-4 w-4"
                    />
                    <span className="text-sm font-semibold text-ink">Roman urdu</span>
                  </label>

                  <label className="flex items-center gap-3 p-3.5 rounded-xl border border-line bg-paper cursor-pointer hover:bg-counter">
                    <input
                      type="checkbox"
                      checked={aiLanguages.sindhi}
                      onChange={(e) => {
                        setAiLanguages({ ...aiLanguages, sindhi: e.target.checked });
                        setIsAiDirty(true);
                      }}
                      className="rounded border-line-strong text-accent focus:ring-accent h-4 w-4"
                    />
                    <span className="text-sm font-semibold text-ink">Sindhi (سنڌي)</span>
                  </label>
                </div>
              </div>

              {/* AI Handling & Human Handoff Toggles */}
              <div className="p-4 sm:p-5 rounded-xl border border-line bg-counter space-y-4">
                <div className="flex items-center justify-between gap-4">
                  <div className="flex items-start gap-3">
                    <div className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-paper border border-line text-accent">
                      <Bot className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
                    </div>
                    <div className="space-y-1">
                      <div className="flex items-center gap-2 flex-wrap">
                        <span className="font-semibold text-sm sm:text-sm text-ink block">
                          AI automation (requested)
                        </span>
                        {(settings?.aiEffectiveEnabled ?? currentWorkspace.aiEffectiveEnabled) ? (
                          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-accent-soft text-accent-strong">
                            AI Active &amp; Running
                          </span>
                        ) : (
                          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-warning-soft text-warning">
                            {isMonthlyAccess(currentAccess)
                              ? monthlyAiStatusLabel(
                                settings?.aiDisabledReason ?? currentWorkspace.aiDisabledReason ?? null,
                                Boolean(settings?.aiEntitled ?? currentWorkspace.aiEntitled),
                                aiActive,
                              )
                              : aiStatusLabel(
                                settings?.aiDisabledReason ?? currentWorkspace.aiDisabledReason ?? null,
                                Boolean(settings?.plan ?? currentWorkspace.plan),
                                Boolean(settings?.aiEntitled ?? currentWorkspace.aiEntitled),
                                aiActive,
                              )}
                          </span>
                        )}
                      </div>
                      <span className="text-sm text-ink-muted block">
                        OrderPilot AI automatically responds to customer inquiries on WhatsApp when enabled and entitled by plan.
                      </span>
                    </div>
                  </div>
                  <Switch aria-label="WhatsApp assistant on" checked={aiActive} onCheckedChange={(val) => { setAiActive(val); setIsAiDirty(true); }} />
                </div>

                <ModuleLockNotice feature="ai_bot" />
                <ModuleLockNotice feature="order_placement" />
                <AiUsageIndicator />

                <div className="flex items-center justify-between gap-4 pt-3 border-t border-line">
                  <div className="flex items-start gap-3">
                    <div className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-paper border border-line text-ink-muted">
                      <UserCheck className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
                    </div>
                    <div>
                      <span className="font-semibold text-sm sm:text-sm text-ink block">
                        Allow human takeover
                      </span>
                      <span className="text-sm text-ink-muted">
                        Allows staff operators to take over chats and pause automated AI replies.
                      </span>
                    </div>
                  </div>
                  <Switch aria-label="Let staff take over chats" checked={allowHumanTakeover} onCheckedChange={(val) => { setAllowHumanTakeover(val); setIsAiDirty(true); }} />
                </div>

                <div className="flex items-center justify-between gap-4 pt-3 border-t border-line">
                  <div className="flex items-start gap-3">
                    <div className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-paper border border-line text-ink-muted">
                      <Clock className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
                    </div>
                    <div>
                      <span className="font-semibold text-sm sm:text-sm text-ink block">
                        Reply only during opening hours
                      </span>
                      <span className="text-sm text-ink-muted">
                        When your business is closed, the AI stays quiet and customers get the Fallback Message below (once an hour per chat). Off by default; needs opening and closing times in Business Profile.
                      </span>
                    </div>
                  </div>
                  <Switch
                    aria-label="Reply only during opening hours"
                    checked={aiOnlyDuringOpenHours}
                    onCheckedChange={(val) => { setAiOnlyDuringOpenHours(val); setIsAiDirty(true); }}
                  />
                </div>
              </div>

              {/* Fallback Message */}
              <div className="space-y-1.5">
                <label htmlFor="settings-fallback-message" className="flex items-center gap-2 text-sm font-medium text-ink-muted">
                  <MessageSquareText className="h-4 w-4 stroke-[1.75] text-ink-subtle" aria-hidden="true" />
                  <span>Fallback message</span>
                </label>
                <textarea id="settings-fallback-message"
                  rows={2}
                  value={fallbackMessage}
                  onChange={(e) => { setFallbackMessage(e.target.value); setIsAiDirty(true); }}
                  className="w-full text-sm p-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
              </div>

              {/* Voice note reply */}
              <div className="space-y-1.5">
                <label htmlFor="voice-note-message" className="flex items-center gap-2 text-sm font-medium text-ink-muted">
                  <Mic className="h-4 w-4 stroke-[1.75] text-ink-subtle" aria-hidden="true" />
                  <span>Voice note reply</span>
                </label>
                <textarea
                  id="voice-note-message"
                  rows={2}
                  maxLength={500}
                  value={voiceNoteMessage}
                  placeholder="Leave empty to use the built-in reply (asks the customer to type instead)."
                  onChange={(e) => { setVoiceNoteMessage(e.target.value); setIsAiDirty(true); }}
                  className="w-full text-sm p-3.5 rounded-xl border border-line bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                />
                <span className="text-sm text-ink-muted block">
                  Sent when a customer sends a voice note. The AI cannot listen to voice notes yet.
                </span>
              </div>
            </div>

            <div className="sticky bottom-0 z-10 -mx-6 -mb-6 flex flex-wrap items-center justify-end gap-3 border-t border-line bg-paper px-6 py-3 sm:-mx-8 sm:-mb-8 sm:px-8" data-testid="settings-save-bar">
              <SaveStatus saved={savedSuccess} error={saveError} />
              <button
                type="button"
                onClick={handleDiscardAi}
                className="px-5 py-2.5 text-sm font-semibold text-ink-muted hover:text-ink hover:bg-counter rounded-lg transition-colors"
              >
                Discard
              </button>
              <Button onClick={handleSaveAi} disabled={isSaving} className="px-4 text-sm font-semibold bg-accent hover:bg-accent-strong text-white rounded-lg transition-colors flex items-center gap-2">
                {isSaving && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                Save AI preferences
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 5. ACCOUNT */}
        <TabsContent value="account" className="mt-0">
          <Card className="p-6 sm:p-8 rounded-xl border border-line space-y-6 bg-paper">
            <div className="flex items-center gap-3 pb-4 border-b border-line">
              <CardTitle className="text-base font-bold text-ink">Account details</CardTitle>
            </div>

            <form onSubmit={handleSaveAccount} className="space-y-5">
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                <div className="space-y-1.5">
                  <label htmlFor="settings-full-name" className="text-sm font-medium text-ink-muted block">
                    Full name
                  </label>
                  <Input id="settings-full-name"
                    maxLength={255}
                    value={accountName}
                    onChange={(e) => setAccountName(e.target.value)}
                    className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                  />
                </div>

                <div className="space-y-1.5">
                  <label htmlFor="settings-email-address-2" className="text-sm font-medium text-ink-muted block">
                    Email address
                  </label>
                  <Input id="settings-email-address-2"
                    type="email"
                    value={accountEmail}
                    disabled
                    readOnly
                    className="h-11 px-3.5 rounded-xl border border-line bg-counter text-ink-muted text-sm cursor-not-allowed select-none"
                  />
                  <span className="text-sm text-ink-subtle block mt-1">
                    Account email cannot be modified after registration.
                  </span>
                </div>

                <div className="space-y-1.5 sm:col-span-2">
                  <label htmlFor="settings-role-permissions" className="text-sm font-medium text-ink-muted block">
                    Role & permissions
                  </label>
                  <Input id="settings-role-permissions"
                    value={accountRoleText}
                    disabled
                    className="h-11 px-3.5 rounded-xl border border-line bg-counter text-ink-muted text-sm cursor-not-allowed"
                  />
                </div>
              </div>

              <div className="pt-4 border-t border-line space-y-4">
                <div className="flex items-center gap-2">
                  <KeyRound className="w-4 h-4 text-ink" />
                  <h4 className="text-sm font-bold text-ink">
                    Change password
                  </h4>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                  <div className="space-y-1.5">
                    <label htmlFor="settings-current-password" className="text-sm font-medium text-ink-muted block">
                      Current password
                    </label>
                    <PasswordInput id="settings-current-password"
                      autoComplete="current-password"
                      placeholder="••••••••"
                      value={currentPassword}
                      onChange={(e) => setCurrentPassword(e.target.value)}
                      className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label htmlFor="settings-new-password" className="text-sm font-medium text-ink-muted block">
                      New password
                    </label>
                    <PasswordInput id="settings-new-password"
                      autoComplete="new-password"
                      placeholder="••••••••"
                      value={newPassword}
                      onChange={(e) => setNewPassword(e.target.value)}
                      className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label htmlFor="settings-confirm-new-password" className="text-sm font-medium text-ink-muted block">
                      Confirm new password
                    </label>
                    <PasswordInput id="settings-confirm-new-password"
                      autoComplete="new-password"
                      placeholder="••••••••"
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                      className="h-11 px-3.5 rounded-xl border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent"
                    />
                  </div>
                </div>
              </div>

              <div className="sticky bottom-0 z-10 -mx-6 -mb-6 flex flex-wrap items-center justify-end gap-3 border-t border-line bg-paper px-6 py-3 sm:-mx-8 sm:-mb-8 sm:px-8" data-testid="settings-save-bar">
                <SaveStatus saved={accountSuccess} error={accountError} />
                <Button type="submit" className="px-4 text-sm font-semibold bg-accent hover:bg-accent-strong text-white rounded-lg transition-colors flex items-center gap-2">
                  Update account
                </Button>
              </div>
            </form>
          </Card>
          <EmailPreferencesCard />
        </TabsContent>

        {!billingHasOwnPage && (
          <TabsContent value="billing_usage" className="mt-0">
            <BillingModeSwitch />
          </TabsContent>
        )}
        </div>
      </Tabs>
      <ConfirmModal
        isOpen={confirmDisconnectOpen}
        onClose={() => setConfirmDisconnectOpen(false)}
        onConfirm={async () => {
          // Never revoke the Facebook session here: that removes the app for the signed-in Facebook user and
          // used to invalidate tokens that other restaurants were still using.
          setConfirmDisconnectOpen(false);
          await handleDisconnectWhatsApp();
        }}
        title="Disconnect WhatsApp?"
        description="Customers will not reach you or the assistant on WhatsApp, and WhatsApp orders stop, until you connect the number again."
        confirmText="Disconnect WhatsApp"
        variant="danger"
        isLoading={isDisconnecting}
        loadingText="Disconnecting"
      />
      <ConfirmModal
        isOpen={metaTransferOffer}
        onClose={dismissMetaTransfer}
        onConfirm={confirmMetaTransfer}
        title="Move this WhatsApp number here?"
        description="This WhatsApp number is already connected to another OrderPilot restaurant (it may be an old test restaurant of yours). If you move it, that restaurant stops receiving WhatsApp messages and this one starts. Meta's window will open once more to confirm that the number is yours."
        confirmText="Move the number here"
        cancelText="Keep it where it is"
        variant="warning"
      />
      <ConfirmModal
        isOpen={confirmRemoveLogoOpen}
        onClose={() => setConfirmRemoveLogoOpen(false)}
        onConfirm={async () => {
          setConfirmRemoveLogoOpen(false);
          await handleRemoveLogo();
        }}
        title="Remove your logo?"
        description="Your sidebar, order tickets and web menu will show the default icon until you upload a logo again."
        confirmText="Remove logo"
        variant="danger"
      />
    </div>
  );
}

/** The section's own result line next to its Save button: "Saved" for a moment after success, the reason after a failure. */
function SaveStatus({ saved, error }: { saved: boolean; error: string | null }) {
  if (error) {
    return (
      <p role="alert" className="mr-auto text-sm text-danger" data-testid="settings-save-error">
        {error}
      </p>
    );
  }
  if (saved) {
    return (
      <p role="status" className="mr-auto inline-flex items-center gap-1.5 text-sm font-medium text-success" data-testid="settings-saved">
        <Check className="h-4 w-4" aria-hidden="true" />
        Saved
      </p>
    );
  }
  return null;
}
