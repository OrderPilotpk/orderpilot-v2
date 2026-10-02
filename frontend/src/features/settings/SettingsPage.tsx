import { useState, useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { workspaceApi } from '../../api/workspace.api';
import { validatePassword } from '../../lib/validations';
import { isValidTableIdentifier, TABLE_IDENTIFIER_ERROR } from '../../lib/tableIdentifier';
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
  RotateCcw,
  Volume2,
  VolumeX,
  CreditCard,
  Banknote,
  Smartphone,
  Building2,
  Receipt,
  Upload,
  Trash2,
  Utensils,
  Copy,
  ExternalLink,
  Download,
  Printer,
  Plus,
  Lock,
  Sparkles,
  Globe2,
  Unlink,
} from 'lucide-react';
import { ConfirmModal } from '../../components/ui/confirm-modal';
import { authApi } from '../../api/auth.api';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { useMetaEmbeddedSignup } from '../../hooks/useMetaEmbeddedSignup';
import { createTableQrDataUrl } from '../../lib/tableQr';
import {
  activeTableQrCredentials,
  isPersistedActiveTable,
  normalizeTableOrderingResponse,
  type TableQrCredential,
} from '../../lib/tableOrderingState';
import { MAX_CONFIGURED_TABLES } from '../../lib/tableOrderingLimits';
import { format12HourTime } from '../../lib/utils';
import { soundAlertService } from '../../services/soundAlert.service';
import { BillingUsageSettings } from './components/BillingUsageSettings';

export function SettingsPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const { currentWorkspace, setWorkspace, currentUser, setUser } = useWorkspaceStore();
  const requestedTab = searchParams.get('tab') || 'profile';
  const canViewCommercialBilling = ['owner', 'manager'].includes(String(currentUser?.role || '').toLowerCase());
  const activeTab = requestedTab === 'usage_api' || requestedTab === 'billing' || (requestedTab === 'billing_usage' && !canViewCommercialBilling) ? 'profile' : requestedTab;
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
    switchToBaileys,
    revokeMetaSession,
  } = useMetaEmbeddedSignup();

  const { data: settings } = useQuery({
    queryKey: ['workspace-settings', currentWorkspace.id],
    queryFn: workspaceApi.getWorkspace,
  });

  const isBaileysFeatureEnabled = connection.features?.baileys_gateway ?? settings?.features?.baileys_gateway ?? currentWorkspace?.features?.baileys_gateway ?? true;
  const isMetaCloudFeatureEnabled = connection.features?.meta_cloud_api ?? settings?.features?.meta_cloud_api ?? currentWorkspace?.features?.meta_cloud_api ?? true;
  const isAnyWhatsAppTransportEnabled = isBaileysFeatureEnabled || isMetaCloudFeatureEnabled;

  // Table Self-Ordering State & Query
  const { data: tableSettingsData, refetch: refetchTableSettings } = useQuery({
    queryKey: ['table-ordering-settings', currentWorkspace.id, currentUser.id, currentUser.role],
    queryFn: workspaceApi.getTableOrderingSettings,
  });

  const { data: storefrontDomainData, refetch: refetchStorefrontDomain } = useQuery({
    queryKey: ['table-ordering-storefront-domain', currentWorkspace.id],
    queryFn: workspaceApi.getStorefrontDomain,
  });

  const [tableOrderingEnabled, setTableOrderingEnabled] = useState(false);
  const [tablesList, setTablesList] = useState<string[]>([]);
  const [newTableName, setNewTableName] = useState('');
  const [tableQrList, setTableQrList] = useState<TableQrCredential[]>([]);
  const [canManageTableCredentials, setCanManageTableCredentials] = useState(false);
  const credentialScopeRef = useRef<string | null>(null);
  const [isSavingTableOrdering, setIsSavingTableOrdering] = useState(false);
  const [tableSaveSuccess, setTableSaveSuccess] = useState(false);
  const [tableSaveError, setTableSaveError] = useState<string | null>(null);
  const [rotatingTable, setRotatingTable] = useState<string | null>(null);
  const [customDomain, setCustomDomain] = useState('');
  const [isSavingCustomDomain, setIsSavingCustomDomain] = useState(false);
  const [isDisconnectModalOpen, setIsDisconnectModalOpen] = useState(false);
  const [isDisconnectingDomain, setIsDisconnectingDomain] = useState(false);
  const [domainMessage, setDomainMessage] = useState<string | null>(null);
  const [domainError, setDomainError] = useState<string | null>(null);
  const [domainDiagnostics, setDomainDiagnostics] = useState<any>(null);

  useEffect(() => {
    if (storefrontDomainData) {
      setCustomDomain(storefrontDomainData.hostname || '');
      if (storefrontDomainData.diagnostics) {
        setDomainDiagnostics(storefrontDomainData.diagnostics);
      }
    }
  }, [storefrontDomainData]);

  useEffect(() => {
    if (!domainMessage) return;
    const timeout = window.setTimeout(() => setDomainMessage(null), 4000);
    return () => window.clearTimeout(timeout);
  }, [domainMessage]);

  useEffect(() => {
    if (!domainError) return;
    const timeout = window.setTimeout(() => setDomainError(null), 6000);
    return () => window.clearTimeout(timeout);
  }, [domainError]);

  const handleSaveCustomDomain = async () => {
    setIsSavingCustomDomain(true);
    setDomainMessage(null);
    setDomainError(null);
    setDomainDiagnostics(null);
    try {
      await workspaceApi.updateStorefrontDomain(customDomain.trim() || null);
      await refetchStorefrontDomain();
      await refetchTableSettings();
      setDomainMessage(customDomain.trim() ? 'Domain saved. Configure your DNS CNAME record, then verify it.' : 'Custom domain removed. New QR codes will use the default URL.');
    } catch (err: any) {
      setDomainError(err.message || 'Unable to save the custom domain.');
    } finally {
      setIsSavingCustomDomain(false);
    }
  };

  const handleDisconnectCustomDomain = async () => {
    setIsDisconnectingDomain(true);
    setDomainMessage(null);
    setDomainError(null);
    setDomainDiagnostics(null);
    try {
      await workspaceApi.updateStorefrontDomain('');
      await refetchStorefrontDomain();
      await refetchTableSettings();
      setIsDisconnectModalOpen(false);
      setCustomDomain('');
      setDomainMessage('Custom domain disconnected. OrderPilot is safely cleaning up its dedicated infrastructure in the background. You can now remove the old custom-domain CNAME records from your DNS provider.');
    } catch (err: any) {
      setDomainError(err.message || 'Unable to disconnect the custom domain.');
      setIsDisconnectModalOpen(false);
    } finally {
      setIsDisconnectingDomain(false);
    }
  };

  const handleVerifyCustomDomain = async () => {
    setIsSavingCustomDomain(true);
    setDomainMessage(null);
    setDomainError(null);
    try {
      const res = await workspaceApi.verifyStorefrontDomain();
      await refetchStorefrontDomain();
      await refetchTableSettings();
      if (res?.diagnostics) {
        setDomainDiagnostics(res.diagnostics);
      }
      if (res?.status === 'active') {
        setDomainMessage('Domain verified and activated. New QR codes will embed it.');
      } else if (res?.status === 'pending_certificate' || res?.status === 'pending_deployment') {
        setDomainMessage('DNS verified! SSL certificate and edge provisioning in progress. Check back shortly.');
      } else {
        setDomainMessage(res?.action_required || 'Verification updated.');
      }
    } catch (err: any) {
      if (err.details && typeof err.details === 'object') {
        setDomainDiagnostics(err.details);
      }
      setDomainError(err.message || 'DNS verification incomplete.');
      await refetchStorefrontDomain();
    } finally {
      setIsSavingCustomDomain(false);
    }
  };

  const handleCopyText = async (text: string, label: string) => {
    if (!text) return;
    try {
      await navigator.clipboard.writeText(text);
      setDomainMessage(`${label} copied to clipboard.`);
    } catch {
      setDomainError(`Unable to copy ${label.toLowerCase()}.`);
    }
  };

  const handleCopyDnsTarget = async () => {
    const target = storefrontDomainData?.dns_target;
    if (!target) return;
    await handleCopyText(target, 'DNS target');
  };

  useEffect(() => {
    if (tableSettingsData) {
      const snapshot = normalizeTableOrderingResponse(tableSettingsData);
      setTableOrderingEnabled(snapshot.enabled);
      setTableQrList(snapshot.qrCredentials);
      setCanManageTableCredentials(snapshot.canManageCredentials);
      setTablesList(snapshot.tableNumbers);
    }
  }, [tableSettingsData]);

  useEffect(() => {
    const scope = `${currentWorkspace.id}:${currentUser.id}:${currentUser.role}`;
    if (credentialScopeRef.current === null) {
      credentialScopeRef.current = scope;
      return;
    }
    if (credentialScopeRef.current === scope) return;
    credentialScopeRef.current = scope;
    setTableQrList([]);
    setCanManageTableCredentials(false);
  }, [currentWorkspace.id, currentUser.id, currentUser.role]);

  const handleAddSingleTable = () => {
    const trimmed = newTableName.trim();
    if (!trimmed) return;
    if (!isValidTableIdentifier(trimmed)) {
      setTableSaveError(TABLE_IDENTIFIER_ERROR);
      return;
    }
    if (tablesList.includes(trimmed)) {
      setTableSaveError(`Table "${trimmed}" already exists.`);
      return;
    }
    if (tablesList.length >= MAX_CONFIGURED_TABLES) {
      setTableSaveError(`You can configure up to ${MAX_CONFIGURED_TABLES} tables.`);
      return;
    }
    setTablesList((prev) => [...prev, trimmed]);
    setNewTableName('');
    setTableSaveError(null);
  };

  const handleRemoveTableCard = (index: number) => {
    setTablesList((prev) => prev.filter((_, i) => i !== index));
  };

  const handleAddPresetTables = (count: number) => {
    if (tablesList.length + count > MAX_CONFIGURED_TABLES) {
      setTableSaveError(`You can configure up to ${MAX_CONFIGURED_TABLES} tables.`);
      return;
    }
    const nextList = [...tablesList];
    let numericMax = 0;
    tablesList.forEach((t) => {
      const num = parseInt(t, 10);
      if (!isNaN(num) && num > numericMax) numericMax = num;
    });

    for (let i = 1; i <= count; i++) {
      const nextNum = String(numericMax + i);
      if (!nextList.includes(nextNum)) {
        nextList.push(nextNum);
      }
    }
    setTablesList(nextList);
  };

  // QR URLs are authoritative backend values. Never reconstruct them from the dashboard host.
  const displayQrList = canManageTableCredentials
    ? activeTableQrCredentials(tableQrList, tablesList, tableOrderingEnabled)
    : [];

  const TableQrPreview = ({ url, number }: { url: string; number: string }) => {
    const [dataUrl, setDataUrl] = useState<string | null>(null);

    useEffect(() => {
      let active = true;
      setDataUrl(null);
      void createTableQrDataUrl(url).then((value) => {
        if (active) setDataUrl(value);
      });
      return () => {
        active = false;
      };
    }, [url]);

    if (!dataUrl) {
      return <div className="w-36 h-36 flex items-center justify-center text-xs text-slate-400">Preparing QR…</div>;
    }

    return <img src={dataUrl} alt={`QR for Table ${number}`} className="w-36 h-36 object-contain" />;
  };

  const TableQrDownload = ({ url, number }: { url: string; number: string }) => {
    const [dataUrl, setDataUrl] = useState<string | null>(null);

    useEffect(() => {
      let active = true;
      void createTableQrDataUrl(url).then((value) => {
        if (active) setDataUrl(value);
      });
      return () => {
        active = false;
      };
    }, [url]);

    return (
      <a
        href={dataUrl ?? undefined}
        download={`table-${number}-qr.png`}
        aria-disabled={!dataUrl}
        className={`inline-flex items-center justify-center gap-1 px-1 py-1.5 rounded-lg text-xs font-medium transition-colors ${
          dataUrl
            ? 'text-[#16A34A] hover:bg-emerald-50'
            : 'text-slate-400 pointer-events-none'
        }`}
        title="Download Standee QR"
      >
        <Download className="w-3.5 h-3.5" />
        <span>{dataUrl ? 'PNG' : 'Preparing…'}</span>
      </a>
    );
  };

  const handleSaveTableOrdering = async () => {
    setIsSavingTableOrdering(true);
    setTableSaveError(null);
    const invalidTable = tablesList.find((table) => !isValidTableIdentifier(table.trim()));
    const normalizedTables = tablesList.map((table) => table.trim());
    if (normalizedTables.length > MAX_CONFIGURED_TABLES) {
      setTableSaveError(`You can configure up to ${MAX_CONFIGURED_TABLES} tables.`);
      setIsSavingTableOrdering(false);
      return;
    }
    if (invalidTable || normalizedTables.length !== new Set(normalizedTables).size) {
      setTableSaveError(invalidTable ? TABLE_IDENTIFIER_ERROR : 'Table identifiers must be unique.');
      setIsSavingTableOrdering(false);
      return;
    }
    try {
      const res = await workspaceApi.updateTableOrderingSettings({
        enabled: tableOrderingEnabled,
        tables: normalizedTables,
      });

      const snapshot = normalizeTableOrderingResponse(res);
      setTableQrList(snapshot.qrCredentials);
      setTablesList(snapshot.tableNumbers);
      setTableOrderingEnabled(snapshot.enabled);
      await refetchTableSettings();
      setTableSaveSuccess(true);
      setTimeout(() => setTableSaveSuccess(false), 2500);
    } catch (err: any) {
      setTableSaveError(err.message || 'Failed to save table ordering settings');
    } finally {
      setIsSavingTableOrdering(false);
    }
  };

  const handleRotateTableQr = async (tableNumber: string) => {
    if (!canManageTableCredentials || !tableOrderingEnabled || !isPersistedActiveTable(tableNumber, tableQrList, tableOrderingEnabled)) {
      return;
    }

    const confirmed = window.confirm(`Existing printed QR for Table ${tableNumber} will stop working.`);
    if (!confirmed || rotatingTable) return;

    setTableSaveError(null);
    setRotatingTable(tableNumber);
    try {
      const rotated = await workspaceApi.rotateTableQr(tableNumber);
      setTableQrList((current) => [
        ...current.filter((credential) => credential.number !== rotated.number),
        {
          number: String(rotated.number),
          tableToken: String(rotated.tableToken),
          url: String(rotated.url),
        },
      ]);
      setTableSaveSuccess(true);
      setTimeout(() => setTableSaveSuccess(false), 2500);
    } catch (err: any) {
      setTableSaveError(err.message || `Failed to rotate QR for Table ${tableNumber}.`);
    } finally {
      setRotatingTable(null);
    }
  };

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
          <TabsTrigger value="table_ordering">Table QR Ordering</TabsTrigger>
          <TabsTrigger value="whatsapp">WhatsApp</TabsTrigger>
          <TabsTrigger value="payments">Payments</TabsTrigger>
          <TabsTrigger value="ai">AI Preferences</TabsTrigger>
          <TabsTrigger value="account">Account</TabsTrigger>
          {canViewCommercialBilling && <TabsTrigger value="billing_usage">Billing &amp; Usage</TabsTrigger>}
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
                    onClick={() => soundAlertService.triggerDineInOrderAlert('5')}
                    className="px-3 py-1.5 text-xs font-semibold rounded-xl bg-white border border-slate-200 hover:bg-emerald-50 text-slate-800 flex items-center gap-1.5 transition-colors shadow-xs"
                  >
                    <span>🪑 Test "Dine-In Order" Sound</span>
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

        {/* TABLE SELF-ORDERING */}
        <TabsContent value="table_ordering" className="pt-4 space-y-6">
          <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-6 bg-white">
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <div className="w-9 h-9 rounded-xl bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0 shadow-2xs">
                  <QrCode className="w-5 h-5 stroke-[2]" />
                </div>
                <div>
                  <div className="flex items-center gap-2">
                    <CardTitle className="text-base font-bold text-slate-900">Table Self-Ordering (QR Menu)</CardTitle>
                    <span className="px-2.5 py-0.5 rounded-full bg-emerald-100 text-[#16A34A] text-[10px] font-bold uppercase tracking-wider">
                      Live
                    </span>
                  </div>
                  <p className="text-xs text-slate-500 mt-0.5">
                    Allow sitting customers to scan table QR codes and place orders directly from their smartphone.
                  </p>
                </div>
              </div>
              <div className="flex items-center gap-2">
                {displayQrList[0]?.url && (
                  <a href={displayQrList[0].url} target="_blank" rel="noopener noreferrer" className="hidden sm:inline-flex items-center justify-center gap-1.5 px-4 py-2.5 rounded-xl bg-slate-50 border border-slate-200 text-slate-700 text-xs font-semibold hover:bg-slate-100 transition-colors">
                    <ExternalLink className="w-3.5 h-3.5" />
                    <span>Test Customer View</span>
                  </a>
                )}
                {tableSaveSuccess && (
                  <div className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-emerald-50 border border-emerald-200/60 text-[#16A34A] text-xs font-semibold shadow-2xs">
                    <Check className="w-4 h-4 text-[#16A34A]" />
                    <span>Table Setup Saved</span>
                  </div>
                )}
              </div>
            </div>

            {tableSaveError && (
              <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>{tableSaveError}</span>
              </div>
            )}

            {/* 1. Enable/Disable Switch */}
            <div className="p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-slate-50/50 flex items-center justify-between gap-4">
              <div className="space-y-0.5">
                <div className="flex items-center gap-2 font-semibold text-xs sm:text-sm text-slate-900">
                  <Utensils className="w-4.5 h-4.5 text-[#16A34A] shrink-0" />
                  <span>Enable Table QR Ordering System</span>
                </div>
                <p className="text-xs text-slate-500">
                  When active, table QR codes route customers directly to your storefront menu pre-loaded with their table number.
                </p>
              </div>
              <Switch
                checked={tableOrderingEnabled}
                onCheckedChange={setTableOrderingEnabled}
              />
            </div>

            {/* 2. Visual Table Layout & Management */}
            <div className="space-y-4 pt-4 border-t border-slate-100">
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                  <h4 className="text-xs font-bold uppercase tracking-wider text-slate-900 flex items-center gap-2">
                    <span>Table Layout & Management</span>
                    <span className="text-[11px] font-bold text-slate-600 bg-slate-100 px-2 py-0.5 rounded-md">
                      {tablesList.length} Tables Configured
                    </span>
                  </h4>
                  <p className="text-xs text-slate-500 mt-0.5">
                    Add, rename, or delete table numbers. Changes take effect when you save setup.
                  </p>
                </div>

                {/* Presets & Save */}
                <div className="flex flex-wrap items-center gap-2">
                  <span className="text-[11px] font-semibold text-slate-400">Quick Add:</span>
                  <button
                    type="button"
                    onClick={() => handleAddPresetTables(5)}
                    className="px-2.5 py-1 text-xs font-semibold rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 transition-colors"
                  >
                    +5 Tables
                  </button>
                  <button
                    type="button"
                    onClick={() => handleAddPresetTables(10)}
                    className="px-2.5 py-1 text-xs font-semibold rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 transition-colors"
                  >
                    +10 Tables
                  </button>
                  <button
                    type="button"
                    onClick={() => setTablesList([])}
                    className="px-2.5 py-1 text-xs font-semibold rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 transition-colors"
                  >
                    Clear All
                  </button>
                </div>
              </div>

              {/* Add Single Table Input Bar */}
              <div className="flex items-center gap-2 max-w-md">
                <Input
                  value={newTableName}
                  onChange={(e) => setNewTableName(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                      e.preventDefault();
                      handleAddSingleTable();
                    }
                  }}
                  placeholder="Enter table identifier (e.g. 11 or VIP-1)..."
                  className="h-10 px-3.5 rounded-xl border border-slate-200 bg-white text-slate-900 text-xs focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs flex-1"
                />
                <Button
                  type="button"
                  onClick={handleAddSingleTable}
                  className="h-10 px-4 text-xs font-semibold bg-slate-900 hover:bg-slate-800 text-white rounded-xl shadow-xs shrink-0 flex items-center gap-1.5"
                >
                  <Plus className="w-3.5 h-3.5" />
                  <span>Add Table</span>
                </Button>
              </div>

              {/* Visual Table Cards Grid */}
              <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-3 pt-2">
                {tablesList.map((tableName, index) => (
                  <div
                    key={`${tableName}-${index}`}
                    className="group relative p-3.5 rounded-2xl border border-slate-200/90 bg-slate-50/60 hover:bg-white hover:border-emerald-300 hover:shadow-md transition-all flex flex-col items-center justify-between text-center gap-2"
                  >
                    {/* Delete button on hover */}
                    <button
                      type="button"
                      onClick={() => handleRemoveTableCard(index)}
                      className="absolute top-2 right-2 p-1 rounded-lg bg-slate-200/60 hover:bg-rose-100 text-slate-500 hover:text-rose-600 opacity-0 group-hover:opacity-100 transition-opacity"
                      title="Remove Table"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                    </button>

                    <DiningTableSvg className="w-10 h-10 text-emerald-600 group-hover:scale-105 transition-transform" />

                      <div>
                        <span className="font-bold text-xs sm:text-sm text-slate-900 block truncate max-w-[120px]">
                          Table {tableName}
                        </span>
                           <span className={`text-[10px] font-semibold px-2 py-0.5 rounded-full inline-block mt-0.5 ${
                          isPersistedActiveTable(tableName, tableQrList, tableOrderingEnabled)
                            ? 'text-emerald-700 bg-emerald-50'
                            : 'text-amber-700 bg-amber-50'
                        }`}>
                          {isPersistedActiveTable(tableName, tableQrList, tableOrderingEnabled) ? 'Active QR' : 'Unsaved / Preview'}
                        </span>
                      </div>
                  </div>
                ))}
              </div>
              {tablesList.length === 0 && (
                <div className="rounded-2xl border border-dashed border-slate-300 bg-slate-50/60 px-5 py-8 text-center">
                  <p className="text-sm font-semibold text-slate-700">No tables configured yet.</p>
                  <p className="mt-1 text-xs text-slate-500">Add a table above, then save the setup to issue its secure QR credential.</p>
                </div>
              )}

              {/* Save Tables Button Bar */}
              <div className="pt-2 flex justify-end">
                <Button
                  onClick={handleSaveTableOrdering}
                  disabled={isSavingTableOrdering}
                  className="px-6 py-2.5 text-xs font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-xs transition-colors flex items-center gap-2"
                >
                  {isSavingTableOrdering ? (
                    <>
                      <Loader2 className="w-3.5 h-3.5 animate-spin" />
                      <span>Saving Setup...</span>
                    </>
                  ) : (
                    <>
                      <RefreshCw className="w-3.5 h-3.5" />
                      <span>Save & Update Table Setup</span>
                    </>
                  )}
                </Button>
              </div>
            </div>

            {/* 3. Printable QR Standees Grid */}
            {displayQrList.length > 0 && (
              <div className="space-y-4 pt-6 border-t border-slate-100">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                  <div>
                    <h4 className="text-xs font-bold uppercase tracking-wider text-slate-900 flex items-center gap-2">
                      <span>Printable Table QR Standees</span>
                      <span className="text-[11px] font-bold text-emerald-700 bg-emerald-50 px-2.5 py-0.5 rounded-full">
                        {displayQrList.length} Ready
                      </span>
                    </h4>
                    <p className="text-xs text-slate-500 mt-0.5">
                      Realistic acrylic standee previews with HMAC security tokens. Print or copy links for each table.
                    </p>
                  </div>

                  <Button
                    type="button"
                  onClick={async () => {
                    let qrDataUrls: string[];
                    try {
                      qrDataUrls = await Promise.all(displayQrList.map((table: any) => createTableQrDataUrl(table.url)));
                    } catch {
                      alert('Unable to prepare the table QR codes locally. Please try again.');
                      return;
                    }

                    const printWin = window.open('', '_blank');
                    if (!printWin) return;
                      const html = `
                        <!DOCTYPE html>
                        <html>
                          <head>
                            <title>Table QR Standees - OrderPilot</title>
                            <style>
                              @page { size: A4 portrait; margin: 10mm; }
                              * { box-sizing: border-box; }
                              body { font-family: system-ui, -apple-system, sans-serif; padding: 0; margin: 0; background: #fff; }
                              .grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 16px; width: 100%; }
                              .standee {
                                break-inside: avoid !important;
                                page-break-inside: avoid !important;
                                -webkit-column-break-inside: avoid !important;
                                border: 2px solid #e2e8f0;
                                border-radius: 16px;
                                padding: 18px 14px;
                                text-align: center;
                                background: #fff;
                                display: flex;
                                flex-direction: column;
                                items-center: center;
                                justify-content: space-between;
                              }
                              .brand-logo { height: 38px; width: auto; margin: 0 auto 6px; display: block; object-fit: contain; }
                              .table-title { font-size: 22px; font-weight: 800; margin: 6px 0 2px; color: #0f172a; letter-spacing: -0.5px; }
                              .subtitle { font-size: 11px; color: #64748b; font-weight: 600; margin-bottom: 10px; }
                              .qr { width: 180px; height: 180px; margin: 0 auto 8px; display: block; }
                              .url { font-size: 9px; font-family: monospace; color: #94a3b8; word-break: break-all; }
                              @media print {
                                body { padding: 0; margin: 0; }
                                .standee { break-inside: avoid !important; page-break-inside: avoid !important; }
                              }
                            </style>
                          </head>
                          <body>
                            <div class="grid">
                              ${displayQrList.map((t: any, index: number) => `
                                <div class="standee">
                                  <div>
                                    <img class="brand-logo" src="${window.location.origin}/brand/logo.png" alt="OrderPilot" />
                                    <div class="subtitle">Scan to View Menu & Place Order</div>
                                  </div>
                                  <img class="qr" src="${qrDataUrls[index]}" />
                                  <div>
                                    <div class="table-title">TABLE ${t.number}</div>
                                    <div class="url">Secure HMAC Token Verified</div>
                                  </div>
                                </div>
                              `).join('')}
                            </div>
                            <script>window.onload = function() { window.print(); }</script>
                          </body>
                        </html>
                      `;
                      printWin.document.write(html);
                      printWin.document.close();
                    }}
                    className="px-4 py-2 text-xs font-semibold bg-slate-900 hover:bg-slate-800 text-white rounded-xl shadow-xs flex items-center gap-2 self-start sm:self-auto"
                  >
                    <Printer className="w-4 h-4 text-emerald-400" />
                    <span>Print All Standees</span>
                  </Button>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
                  {displayQrList.map((table: any) => {
                    return (
                      <div
                        key={table.number}
                        className="p-5 rounded-3xl border-2 border-slate-200/90 bg-gradient-to-b from-white to-slate-50/80 flex flex-col items-center justify-between text-center gap-4 hover:border-emerald-400 transition-all shadow-sm hover:shadow-md"
                      >
                        {/* Acrylic Header */}
                        <div className="w-full flex items-center justify-between border-b border-slate-200/60 pb-3">
                          <div className="flex items-center gap-2">
                            <DiningTableSvg className="w-5 h-5 text-emerald-600" />
                            <span className="font-extrabold text-sm text-slate-900">
                              Table {table.number}
                            </span>
                          </div>
                          <span className="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-[10px] font-bold border border-emerald-200/70 flex items-center gap-1">
                            <ShieldCheck className="w-3 h-3 text-emerald-600" />
                            HMAC
                          </span>
                        </div>

                        {/* Standee Acrylic Frame */}
                        <div className="w-full p-4 rounded-2xl bg-white border border-slate-200/80 shadow-inner flex flex-col items-center justify-center gap-2">
                          <img
                            src="/brand/logo.png"
                            alt="OrderPilot"
                            className="h-6 w-auto object-contain mx-auto mb-0.5"
                          />
                          <div className="p-2 bg-white rounded-xl border border-slate-100 shadow-2xs">
                             <TableQrPreview url={table.url} number={table.number} />
                          </div>
                          <span className="text-[10px] font-medium text-slate-400">
                            Scan with Phone Camera to Order
                          </span>
                        </div>

                        {/* Action Buttons */}
                        <div className="w-full grid grid-cols-4 items-center gap-1 pt-3 border-t border-slate-100">
                          <a
                            href={table.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center justify-center gap-1 px-1 py-1.5 rounded-lg text-slate-600 hover:bg-slate-50 text-xs font-medium transition-colors"
                            title="Test Order Page"
                          >
                            <ExternalLink className="w-3.5 h-3.5" />
                            <span>Test</span>
                          </a>
                          <button
                            type="button"
                            onClick={() => {
                              navigator.clipboard.writeText(table.url);
                              alert(`Copied URL for Table ${table.number}`);
                            }}
                            className="inline-flex items-center justify-center gap-1 px-1 py-1.5 rounded-lg text-slate-600 hover:bg-slate-50 text-xs font-medium transition-colors"
                            title="Copy URL"
                          >
                            <Copy className="w-3.5 h-3.5" />
                            <span>Copy</span>
                          </button>
                          <TableQrDownload url={table.url} number={table.number} />
                          {isPersistedActiveTable(table.number, tableQrList, tableOrderingEnabled) && (
                            <button
                              type="button"
                              onClick={() => void handleRotateTableQr(table.number)}
                              disabled={rotatingTable !== null}
                              className="inline-flex items-center justify-center gap-1 px-1 py-1.5 rounded-lg text-amber-600 hover:bg-amber-50 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                              title={`Rotate QR for Table ${table.number}`}
                            >
                              <RotateCcw className={`w-3.5 h-3.5 ${rotatingTable === table.number ? 'animate-spin' : ''}`} />
                              <span>{rotatingTable === table.number ? 'Rotating...' : 'Rotate QR'}</span>
                            </button>
                          )}
                        </div>
                      </div>
                    );
                  })}
                </div>
              </div>
            )}

            {/* 4. Storefront domain used by new Table QR codes */}
            {storefrontDomainData?.can_manage && (() => {
              const currentHost = storefrontDomainData?.hostname || '';
              const hostParts = currentHost.split('.').filter(Boolean);
              const hostPrefix = hostParts.length > 2 ? hostParts[0] : (currentHost || 'order');
              const isApex = currentHost.length > 0 && hostParts.length <= 2;
              const currentStatus = storefrontDomainData?.status || (storefrontDomainData?.is_active ? 'active' : 'pending_dns');
              const diagnostics = domainDiagnostics || storefrontDomainData?.diagnostics;
              const isCleanupInProgress = currentStatus === 'pending_deactivation' || currentStatus === 'pending_deletion';

              return (
                <div className="space-y-5 pt-7 border-t border-slate-100">
                  <div className="flex items-start justify-between gap-3">
                    <div className="flex items-start gap-3">
                      <div className="w-9 h-9 rounded-xl bg-blue-50 border border-blue-100 flex items-center justify-center text-blue-600 shrink-0">
                        <Globe2 className="w-4.5 h-4.5" />
                      </div>
                      <div>
                        <div className="flex items-center gap-2">
                          <h4 className="text-sm font-bold tracking-wide text-slate-900 uppercase">Storefront & QR Domain</h4>
                          {currentHost && (
                            <span className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${
                              currentStatus === 'active'
                                ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                                : isCleanupInProgress
                                  ? 'bg-amber-50 text-amber-700 border border-amber-200'
                                  : currentStatus === 'pending_certificate' || currentStatus === 'pending_deployment'
                                    ? 'bg-blue-50 text-blue-700 border border-blue-200'
                                    : currentStatus === 'failed'
                                      ? 'bg-rose-50 text-rose-700 border border-rose-200'
                                      : 'bg-amber-50 text-amber-700 border border-amber-200'
                            }`}>
                              {currentStatus === 'active' && <CheckCircle2 className="w-3 h-3 text-emerald-600" />}
                              {(isCleanupInProgress || currentStatus === 'pending_certificate' || currentStatus === 'pending_deployment') && <RefreshCw className="w-3 h-3 text-blue-600 animate-spin" />}
                              {currentStatus === 'pending_dns' && <AlertCircle className="w-3 h-3 text-amber-600" />}
                              {currentStatus === 'failed' && <AlertCircle className="w-3 h-3 text-rose-600" />}
                              {currentStatus === 'active' ? 'Active & Secured (HTTPS Ready)'
                                : isCleanupInProgress ? 'Disconnecting / Cleanup in progress'
                                : currentStatus === 'pending_certificate' ? 'Validating SSL Certificate'
                                : currentStatus === 'pending_deployment' ? 'Deploying Edge Distribution'
                                : currentStatus === 'failed' ? 'Setup Failed'
                                : 'DNS Setup Required'}
                            </span>
                          )}
                        </div>
                        <p className="mt-1 text-xs text-slate-500">Newly generated table QR codes will embed this verified custom domain. Existing printed QR codes will remain intact.</p>
                      </div>
                    </div>
                  </div>

                  {currentHost && !storefrontDomainData?.is_active && (
                    <div className={`flex flex-col gap-3 rounded-2xl border px-4 py-3.5 ${
                      isCleanupInProgress
                        ? 'border-amber-200 bg-amber-50/70 text-amber-800'
                        : currentStatus === 'pending_certificate' || currentStatus === 'pending_deployment'
                          ? 'border-blue-200 bg-blue-50/70 text-blue-800'
                          : currentStatus === 'failed'
                            ? 'border-rose-200 bg-rose-50/70 text-rose-800'
                            : 'border-amber-200 bg-amber-50/70 text-amber-800'
                    }`}>
                      <div className="flex items-start justify-between gap-4">
                        <div className="flex min-w-0 items-start gap-3">
                          <div className={`mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full ${
                            isCleanupInProgress
                              ? 'bg-amber-100 text-amber-600'
                              : currentStatus === 'pending_certificate' || currentStatus === 'pending_deployment'
                                ? 'bg-blue-100 text-blue-600'
                                : currentStatus === 'failed'
                                  ? 'bg-rose-100 text-rose-600'
                                  : 'bg-amber-100 text-amber-600'
                          }`}>
                            {isCleanupInProgress ? <RefreshCw className="w-4 h-4 animate-spin text-amber-600" /> : <AlertCircle className="w-4 h-4" />}
                          </div>
                          <div className="min-w-0 text-xs">
                            <p className="font-bold">
                              {isCleanupInProgress
                                ? `Disconnecting & Infrastructure Cleanup in Progress for ${currentHost}`
                                : currentStatus === 'pending_certificate'
                                  ? `SSL Certificate Pending for ${currentHost}`
                                  : currentStatus === 'pending_deployment'
                                    ? `Edge Distribution Deploying for ${currentHost}`
                                    : currentStatus === 'failed'
                                      ? `Setup Issue Detected for ${currentHost}`
                                      : `DNS Verification Pending for ${currentHost}`}
                            </p>
                            <p className="mt-1 text-slate-700">
                              {isCleanupInProgress
                                ? 'OrderPilot is safely disabling and cleaning up the dedicated CloudFront distribution and SSL certificate in the background. Your default OrderPilot storefront URL remains active.'
                                : diagnostics?.action_required || domainError || storefrontDomainData?.last_error || 'CNAME record was not found yet. Point this hostname to the OrderPilot target and try again.'}
                            </p>
                          </div>
                        </div>
                        {!isCleanupInProgress && (
                          <button
                            type="button"
                            onClick={handleVerifyCustomDomain}
                            disabled={isSavingCustomDomain || isDisconnectingDomain}
                            className="shrink-0 text-xs font-semibold underline underline-offset-2 hover:opacity-80 disabled:opacity-50"
                          >
                            {isSavingCustomDomain ? 'Checking...' : 'Run Diagnostics'}
                          </button>
                        )}
                      </div>

                      {/* Structured Diagnostics Data */}
                      {diagnostics && (
                        <div className="mt-1 grid grid-cols-2 gap-2 rounded-xl border border-slate-200/80 bg-white/90 p-3 text-[11px] text-slate-600 sm:grid-cols-4">
                          <div>
                            <span className="block text-[9px] uppercase tracking-wide text-slate-400">DNS Target</span>
                            <span className="font-mono font-medium text-slate-800">{diagnostics.expected_dns_target || '—'}</span>
                          </div>
                          <div>
                            <span className="block text-[9px] uppercase tracking-wide text-slate-400">DNS Matches</span>
                            <span className={`font-semibold ${diagnostics.dns_matches ? 'text-emerald-700' : 'text-rose-600'}`}>
                              {diagnostics.dns_matches ? 'Yes (Verified)' : 'No'}
                            </span>
                          </div>
                          <div>
                            <span className="block text-[9px] uppercase tracking-wide text-slate-400">SSL Certificate</span>
                            <span className="capitalize text-slate-800">{diagnostics.certificate_status || 'Pending'}</span>
                          </div>
                          <div>
                            <span className="block text-[9px] uppercase tracking-wide text-slate-400">HTTPS Ready</span>
                            <span className={`font-semibold ${diagnostics.https_ready ? 'text-emerald-700' : 'text-amber-600'}`}>
                              {diagnostics.https_ready ? 'Ready' : 'Pending'}
                            </span>
                          </div>
                        </div>
                      )}
                    </div>
                  )}

                  {domainMessage && <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-3 text-xs text-emerald-700">{domainMessage}</div>}
                  {domainError && <div className="rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-3 text-xs text-rose-700">{domainError}</div>}
                  <div>
                    <label className="text-xs font-semibold text-slate-700">Custom Domain Hostname</label>
                    <div className="mt-2 grid gap-2.5 lg:grid-cols-[minmax(0,1fr)_auto] items-start">
                      <div className="flex h-11 min-w-0 overflow-hidden rounded-[13px] border border-slate-300 bg-white focus-within:border-blue-500 focus-within:ring-2 focus-within:ring-blue-100">
                        <span className="inline-flex items-center px-4 text-sm text-slate-400 bg-slate-50/70 border-r border-slate-200 font-mono">https://</span>
                        <Input value={customDomain} onChange={(e) => setCustomDomain(e.target.value)} placeholder="order.pizza.com" className="h-full min-w-0 border-0 rounded-none px-3 text-sm font-medium text-slate-800 focus:ring-0" disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress} />
                      </div>
                      <div className="flex h-11 gap-2 flex-wrap sm:flex-nowrap">
                        <Button type="button" onClick={handleSaveCustomDomain} disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress} className="h-11 rounded-[13px] bg-slate-950 px-5 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50">{isSavingCustomDomain ? <Loader2 className="w-4 h-4 animate-spin" /> : 'Save Domain'}</Button>
                        <Button type="button" onClick={handleVerifyCustomDomain} disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress || !storefrontDomainData?.hostname} className="h-11 rounded-[13px] bg-blue-600 px-5 text-xs font-semibold text-white hover:bg-blue-700 disabled:opacity-50"><CheckCircle2 className="mr-1.5 w-3.5 h-3.5" />Verify DNS</Button>
                        {Boolean(currentHost && storefrontDomainData?.can_manage) && (
                          <Button
                            type="button"
                            variant="outline"
                            onClick={() => setIsDisconnectModalOpen(true)}
                            disabled={isSavingCustomDomain || isDisconnectingDomain || isCleanupInProgress}
                            className="h-11 rounded-[13px] border-rose-200 px-4 text-xs font-semibold text-rose-600 hover:bg-rose-50 hover:text-rose-700 hover:border-rose-300 transition-colors disabled:opacity-50"
                          >
                            {isDisconnectingDomain ? (
                              <>
                                <Loader2 className="mr-1.5 w-3.5 h-3.5 animate-spin" />
                                Disconnecting...
                              </>
                            ) : (
                              <>
                                <Unlink className="mr-1.5 w-3.5 h-3.5" />
                                Disconnect Domain
                              </>
                            )}
                          </Button>
                        )}
                      </div>
                    </div>
                    <p className="mt-2 text-[11px] text-slate-400">Enter pure hostname only — omit prefixes like <code className="font-mono text-slate-500">https://</code> or trailing slashes.</p>
                  </div>

                  {Boolean(currentHost && storefrontDomainData?.can_manage) && (
                    <ConfirmModal
                      isOpen={isDisconnectModalOpen}
                      onClose={() => !isDisconnectingDomain && setIsDisconnectModalOpen(false)}
                      onConfirm={handleDisconnectCustomDomain}
                      title="Disconnect custom domain?"
                      description={`This will stop using ${currentHost} as the restaurant storefront domain. OrderPilot will safely remove the associated custom-domain infrastructure in the background. Your default OrderPilot storefront URL will remain available.`}
                      confirmText="Disconnect Domain"
                      cancelText="Cancel"
                      variant="danger"
                      isLoading={isDisconnectingDomain}
                      loadingText="Disconnecting..."
                    />
                  )}

                  {isApex && (
                    <div className="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50/80 p-3 text-xs text-amber-800">
                      <AlertCircle className="w-4 h-4 shrink-0 text-amber-600 mt-0.5" />
                      <div>
                        <strong>Apex / Root Domain Notice:</strong> Apex hostnames (e.g. <code>{currentHost}</code>) do not support standard CNAME records in most DNS providers without special ALIAS/ANAME support. We strongly recommend configuring a subdomain such as <code>menu.{currentHost}</code> or <code>order.{currentHost}</code>.
                      </div>
                    </div>
                  )}

                  {/* TWO-STEP DNS SETUP FLOW */}
                  {currentHost && (() => {
                    const certValidationRecord = storefrontDomainData?.certificate_validation_record || diagnostics?.certificate_validation_record;
                    const isCertIssued = storefrontDomainData?.certificate_status === 'issued' || diagnostics?.certificate_status === 'issued';
                    const hasDedicatedTarget = Boolean(storefrontDomainData?.dns_target);

                    return (
                      <div className="space-y-4">
                        {/* STAGE 1: Verify Domain Ownership */}
                        <div className="rounded-[14px] border border-slate-200 bg-slate-50/70 p-4 space-y-3">
                          <div className="flex items-center justify-between gap-3">
                            <div className="flex items-center gap-2 text-xs font-bold text-slate-800">
                              {isCertIssued ? (
                                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                              ) : (
                                <RefreshCw className="w-4 h-4 text-blue-600 animate-spin" />
                              )}
                              Stage 1: Verify Domain Ownership (SSL Certificate)
                            </div>
                            <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${
                              isCertIssued ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-blue-50 text-blue-700 border border-blue-200'
                            }`}>
                              {isCertIssued ? 'Ownership Verified (Issued)' : 'Validation Required'}
                            </span>
                          </div>

                          {certValidationRecord ? (
                            <div className="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-white p-3 sm:grid-cols-[0.7fr_1.3fr_1.5fr_auto] sm:items-center">
                              <div>
                                <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Record Type</span>
                                <strong className="mt-1 block font-mono text-xs text-slate-800">{certValidationRecord.type || 'CNAME'}</strong>
                              </div>
                              <div>
                                <div className="flex items-center justify-between gap-1">
                                  <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Name / Host</span>
                                  <button type="button" onClick={() => void handleCopyText(certValidationRecord.name, 'Validation Host')} className="text-slate-400 hover:text-slate-700" title="Copy validation host"><Copy className="w-3 h-3" /></button>
                                </div>
                                <strong className="mt-1 block break-all font-mono text-xs text-slate-800">{certValidationRecord.name}</strong>
                              </div>
                              <div>
                                <div className="flex items-center justify-between gap-1">
                                  <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Value / Target</span>
                                  <button type="button" onClick={() => void handleCopyText(certValidationRecord.value, 'Validation Target')} className="text-slate-400 hover:text-slate-700" title="Copy validation target"><Copy className="w-3 h-3" /></button>
                                </div>
                                <strong className="mt-1 block break-all font-mono text-xs text-blue-700">{certValidationRecord.value}</strong>
                              </div>
                              <div className="sm:text-right">
                                <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Status</span>
                                <span className={`inline-block mt-1 text-[11px] font-medium capitalize ${
                                  isCertIssued ? 'text-emerald-700' : 'text-blue-600'
                                }`}>{certValidationRecord.status || (isCertIssued ? 'Issued' : 'Pending')}</span>
                              </div>
                            </div>
                          ) : (
                            <div className="p-3 rounded-xl border border-blue-100 bg-blue-50/50 text-xs text-blue-800">
                              Certificate request submitted. Click <strong>Verify DNS</strong> to check validation status and fetch your DNS ownership record.
                            </div>
                          )}

                          <p className="text-[11px] text-slate-500">
                            <strong>Note:</strong> Keep this validation record in DNS. AWS uses it to renew the certificate automatically.
                          </p>
                        </div>

                        {/* STAGE 2: Route Your Storefront */}
                        <div className={`rounded-[14px] border p-4 space-y-3 ${
                          isCertIssued ? 'border-slate-200 bg-slate-50/70' : 'border-slate-200/60 bg-slate-50/30 opacity-75'
                        }`}>
                          <div className="flex items-center justify-between gap-3">
                            <div className="flex items-center gap-2 text-xs font-bold text-slate-800">
                              {currentStatus === 'active' ? (
                                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                              ) : (
                                <Globe2 className="w-4 h-4 text-slate-500" />
                              )}
                              Stage 2: Route Your Storefront (Traffic CNAME)
                            </div>
                            <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${
                              currentStatus === 'active'
                                ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                                : isCertIssued
                                ? 'bg-amber-50 text-amber-700 border border-amber-200'
                                : 'bg-slate-100 text-slate-500 border border-slate-200'
                            }`}>
                              {currentStatus === 'active' ? 'Routing Active' : isCertIssued ? 'Action Required' : 'Awaiting Stage 1'}
                            </span>
                          </div>

                          {isCertIssued && hasDedicatedTarget ? (
                            <div className="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-white p-3 sm:grid-cols-[0.7fr_1.3fr_1.5fr_auto] sm:items-center">
                              <div>
                                <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Record Type</span>
                                <strong className="mt-1 block font-mono text-xs text-slate-800">CNAME</strong>
                              </div>
                              <div>
                                <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Name / Host</span>
                                <strong className="mt-1 block break-all font-mono text-xs text-slate-800">
                                  {hostPrefix} <span className="text-[10px] text-slate-400 font-normal">({currentHost})</span>
                                </strong>
                                <span className="mt-0.5 block text-[10px] text-slate-400">Enter host label &quot;{hostPrefix}&quot; in most DNS managers</span>
                              </div>
                              <div>
                                <span className="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">Value / Target</span>
                                <strong className="mt-1 block truncate font-mono text-xs text-emerald-700">{storefrontDomainData?.dns_target}</strong>
                              </div>
                              <button type="button" onClick={() => void handleCopyDnsTarget()} className="justify-self-start rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-800 sm:justify-self-end" title="Copy DNS target">
                                <Copy className="w-3.5 h-3.5" />
                              </button>
                            </div>
                          ) : (
                            <div className="p-3 rounded-xl border border-slate-200 bg-white/70 text-xs text-slate-600">
                              {isCertIssued
                                ? 'SSL Certificate is issued. Dedicated edge distribution is deploying...'
                                : 'Your dedicated CloudFront routing target will appear here once domain ownership is verified in Stage 1.'}
                            </div>
                          )}

                          <p className="text-[11px] text-slate-500">
                            <strong>Cloudflare note:</strong> If you use Cloudflare DNS, set the proxy status to <em>&quot;DNS only&quot;</em> (grey cloud) during setup so SSL validation and CDN routing can complete.
                          </p>
                        </div>
                      </div>
                    );
                  })()}

                  <div className="pt-2 border-t border-slate-200/60 text-xs text-slate-500">Default URL: <code className="font-mono text-emerald-700">{storefrontDomainData?.default_url || '—'}</code></div>
                </div>
              );
            })()}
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
                <CardTitle className="text-base font-bold text-slate-900">WhatsApp Connection Methods</CardTitle>
              </div>
              <span className={`text-xs font-semibold px-3 py-1 rounded-full border ${
                !isAnyWhatsAppTransportEnabled
                  ? 'bg-amber-50 text-amber-800 border-amber-200'
                  : isBaileysFeatureEnabled && isMetaCloudFeatureEnabled
                  ? 'bg-emerald-50 text-[#16A34A] border-emerald-200/60'
                  : isMetaCloudFeatureEnabled
                  ? 'bg-blue-50 text-blue-800 border-blue-200'
                  : 'bg-emerald-50 text-[#16A34A] border-emerald-200/60'
              }`}>
                {!isAnyWhatsAppTransportEnabled
                  ? 'Gateway Disabled by Admin'
                  : isBaileysFeatureEnabled && isMetaCloudFeatureEnabled
                  ? '2 Connection Methods Available'
                  : isMetaCloudFeatureEnabled
                  ? 'Meta Official Account'
                  : 'Instant QR Scan'}
              </span>
            </div>

            {/* When neither transport is enabled by policy */}
            {!isAnyWhatsAppTransportEnabled ? (
              <div className="p-5 rounded-2xl border border-amber-200 bg-amber-50/70 text-amber-900 space-y-2">
                <div className="flex items-center gap-2.5 font-bold text-sm text-amber-950">
                  <AlertCircle className="w-5 h-5 text-amber-600 shrink-0" />
                  <span>WhatsApp Gateway Access Disabled</span>
                </div>
                <p className="text-xs text-amber-800 leading-relaxed">
                  Both WhatsApp connection options (Meta Official and QR Scan) have been disabled for this workspace by administrator policy. Automated order notifications and chat auto-replies are temporarily unavailable. Please contact support or your administrator to restore access.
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
                  <div className={`p-5 rounded-2xl border-2 transition-all flex flex-col justify-between ${
                    connection.transport === 'meta_cloud' && connection.status === 'connected'
                      ? 'border-blue-500 bg-blue-50/40 shadow-xs'
                      : 'border-slate-200/80 bg-white hover:border-blue-400'
                  }`}>
                    <div className="space-y-3">
                      <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2.5">
                          <div className="w-8 h-8 rounded-xl bg-blue-600 text-white flex items-center justify-center font-bold text-sm shadow-xs">
                            <ShieldCheck className="w-5 h-5" />
                          </div>
                          <div>
                            <h4 className="text-sm font-bold text-slate-900">Official Meta Business</h4>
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
                        Connect using your official Meta WhatsApp Business account. Perfect for established restaurants with high customer message volume.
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
                            <span>Connect Meta Account</span>
                          </Button>

                          <div className="text-center pt-0.5">
                            <button
                              type="button"
                              onClick={() => setShowManualMeta(!showManualMeta)}
                              className="text-[11px] font-semibold text-blue-600 hover:underline inline-flex items-center gap-1"
                            >
                              <span>{showManualMeta ? 'Hide manual credentials' : '⚙️ Enter WABA & Phone ID manually'}</span>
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
                                  Meta Access Token <span className="normal-case font-normal text-slate-400">(Optional / Permanent Token)</span>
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

                {/* Option 2: Instant Phone QR Code Scan */}
                {isBaileysFeatureEnabled && (connection.status !== 'connected' || connection.transport === 'baileys') && (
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
                            <h4 className="text-sm font-bold text-slate-900">Direct QR Scan Pairing</h4>
                            <span className="text-[10px] font-semibold text-[#16A34A] uppercase tracking-wider block">
                              Instant Mobile QR Scan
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
                        className="w-full text-xs font-bold bg-[#16A34A] hover:bg-[#15803D] text-white shadow-xs flex items-center justify-center gap-2 py-2.5 rounded-xl"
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
                  <p className="text-xs opacity-90">
                    {!isAnyWhatsAppTransportEnabled && connection.status !== 'connected'
                      ? 'WhatsApp gateway transport has been turned off by administrator.'
                      : connection.status === 'connected'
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
                    <span className="text-slate-500">Connection Method:</span>
                    <span className="font-semibold text-slate-900">
                      {!isAnyWhatsAppTransportEnabled && connection.status !== 'connected'
                        ? 'Disabled by Policy'
                        : connection.transport === 'meta_cloud'
                        ? 'Official Meta Business'
                        : 'Direct Phone QR Scan'}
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
                      onClick={() => {
                        if (connection.transport === 'meta_cloud') {
                          revokeMetaSession();
                        }
                        handleDisconnectWhatsApp();
                      }}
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
                        ? 'Connected via Official Meta Business'
                        : 'Connected via Mobile QR Code Scan'}
                    </span>
                  </div>
                ) : !isAnyWhatsAppTransportEnabled ? (
                  <div className="flex flex-col items-center">
                    <div className="w-20 h-20 bg-amber-100/70 text-amber-700 rounded-2xl border border-amber-200 flex items-center justify-center mb-3 shadow-xs">
                      <Lock className="w-9 h-9" />
                    </div>
                    <span className="text-xs font-bold text-slate-900">Gateway Disabled by Admin</span>
                    <span className="text-[11px] text-slate-500 mt-0.5 max-w-[220px]">
                      WhatsApp connection options are locked for this workspace
                    </span>
                  </div>
                ) : connection.status === 'connecting' || connection.status === 'reconnecting' ? (
                  <div className="flex flex-col items-center justify-center space-y-2">
                    <Loader2 className="w-10 h-10 text-[#16A34A] animate-spin" />
                    <span className="text-sm font-bold text-slate-900">Initializing Connection...</span>
                    <span className="text-xs text-slate-500">Please wait a moment</span>
                  </div>
                ) : isBaileysFeatureEnabled && connection.status === 'qr_ready' && connection.qrCode ? (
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
                    <span className="text-xs font-bold text-slate-900">
                      {!isAnyWhatsAppTransportEnabled
                        ? 'Transport Unavailable'
                        : isBaileysFeatureEnabled && isMetaCloudFeatureEnabled
                        ? 'Ready to Connect'
                        : isMetaCloudFeatureEnabled
                        ? 'Official Meta Business'
                        : 'Direct QR Code Scan'}
                    </span>
                    <span className="text-[11px] text-slate-500 mt-0.5">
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

        <TabsContent value="billing_usage" className="pt-4">
          <BillingUsageSettings />
        </TabsContent>
      </Tabs>
    </div>
  );
}

function DiningTableSvg({ className = 'w-10 h-10' }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
      <rect x="12" y="24" width="40" height="8" rx="2" fill="#16A34A" />
      <rect x="16" y="32" width="4" height="20" rx="1" fill="#15803D" />
      <rect x="44" y="32" width="4" height="20" rx="1" fill="#15803D" />
      <path d="M6 20H10V36H6V20Z" fill="#94A3B8" />
      <path d="M4 26H10V44H6V30H4V26Z" fill="#64748B" />
      <path d="M54 20H58V36H54V20Z" fill="#94A3B8" />
      <path d="M54 26H60V30H58V44H54V26Z" fill="#64748B" />
    </svg>
  );
}


