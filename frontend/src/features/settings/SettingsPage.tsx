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
} from 'lucide-react';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';

export function SettingsPage() {
  const queryClient = useQueryClient();
  const { currentWorkspace, setWorkspace } = useWorkspaceStore();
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

  const { data: settings } = useQuery({
    queryKey: ['workspace-settings'],
    queryFn: workspaceApi.getSettings,
  });

  const [savedSuccess, setSavedSuccess] = useState(false);

  // Business Profile Form states
  const [businessName, setBusinessName] = useState(settings?.businessName || currentWorkspace.name);
  const [phone, setPhone] = useState(settings?.phone || currentWorkspace.phone || '+92 300 1234567');
  const [whatsappPhone, setWhatsappPhone] = useState(settings?.whatsappPhone || currentWorkspace.phone || '+92 300 1234567');
  const [email, setEmail] = useState(settings?.email || 'contact@orderpilot.pk');
  const [address, setAddress] = useState(settings?.address || currentWorkspace.address);
  const [area, setArea] = useState(settings?.area || currentWorkspace.area);
  const [city, setCity] = useState(settings?.city || currentWorkspace.city);
  const [description, setDescription] = useState(
    settings?.description || `${currentWorkspace.name} - Quality services and customer assistance in ${currentWorkspace.city}.`
  );
  const [openingTime, setOpeningTime] = useState(settings?.openingTime || '10:00');
  const [closingTime, setClosingTime] = useState(settings?.closingTime || '22:00');
  const [deliveryFee, setDeliveryFee] = useState(settings?.deliveryFee || 150);
  const [minOrder, setMinOrder] = useState(settings?.minOrderAmount || 500);

  useEffect(() => {
    setBusinessName(settings?.businessName || currentWorkspace.name);
    setPhone(settings?.phone || currentWorkspace.phone);
    setAddress(settings?.address || currentWorkspace.address);
    setArea(settings?.area || currentWorkspace.area);
    setCity(settings?.city || currentWorkspace.city);
  }, [currentWorkspace, settings]);

  // WhatsApp states
  const [whatsappConnected, setWhatsappConnected] = useState(settings?.whatsappConnected ?? true);

  // AI Preferences states
  const [aiReplyStyle, setAiReplyStyle] = useState<'professional' | 'friendly' | 'casual' | 'enthusiastic'>(
    (settings?.aiReplyStyle as any) || 'friendly'
  );
  const [aiResponseLength, setAiResponseLength] = useState<'short' | 'balanced'>(
    (settings?.aiResponseLength as any) || 'balanced'
  );
  const [aiLanguages, setAiLanguages] = useState({
    english: settings?.aiLanguages?.english ?? true,
    urdu: settings?.aiLanguages?.urdu ?? false,
    romanUrdu: settings?.aiLanguages?.romanUrdu ?? true,
  });
  const [aiActive, setAiActive] = useState(settings?.aiActive ?? true);
  const [allowHumanTakeover, setAllowHumanTakeover] = useState(true);
  const [fallbackMessage, setFallbackMessage] = useState(
    settings?.fallbackMessage || 'Hamara staff member abhi aapse rabta karega. Please thora sa wait farmayein.'
  );

  // Account states
  const [accountName, setAccountName] = useState('Ali Raza');
  const [accountEmail, setAccountEmail] = useState('ali@burgerhousehyd.pk');
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [accountSuccess, setAccountSuccess] = useState(false);

  const handleSave = async () => {
    await workspaceApi.updateSettings({
      businessName,
      phone,
      whatsappPhone,
      whatsappConnected,
      email,
      address,
      area,
      city,
      description,
      openingTime,
      closingTime,
      deliveryFee,
      minOrderAmount: minOrder,
      aiReplyStyle,
      aiResponseLength,
      aiLanguages,
      aiActive,
      fallbackMessage,
    });
    setWorkspace({ name: businessName, area, city });
    queryClient.invalidateQueries({ queryKey: ['workspace-settings'] });
    setSavedSuccess(true);
    setTimeout(() => setSavedSuccess(false), 2500);
  };

  const handleSaveAccount = (e: React.FormEvent) => {
    e.preventDefault();
    setCurrentPassword('');
    setNewPassword('');
    setConfirmPassword('');
    setAccountSuccess(true);
    setTimeout(() => setAccountSuccess(false), 2500);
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
        <TabsList className="grid grid-cols-4 max-w-lg">
          <TabsTrigger value="profile">Business Profile</TabsTrigger>
          <TabsTrigger value="whatsapp">WhatsApp</TabsTrigger>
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
                  onChange={(e) => setEmail(e.target.value)}
                />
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
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Opening Time
                </label>
                <Input
                  type="time"
                  value={openingTime}
                  onChange={(e) => setOpeningTime(e.target.value)}
                />
              </div>

              <div className="space-y-1.5">
                <label className="text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Closing Time
                </label>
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

            <div className="pt-3 border-t border-brand-border flex justify-end">
              <Button onClick={handleSave} className="font-bold text-xs">
                Save Changes
              </Button>
            </div>
          </Card>
        </TabsContent>

        {/* 2. WHATSAPP (Section 78) */}
        <TabsContent value="whatsapp" className="pt-4">
          <Card className="p-6 space-y-6">
            <div className="flex items-center gap-2.5 pb-4 border-b border-brand-border">
              <MessageSquare className="w-5 h-5 text-brand-primary" />
              <CardTitle>WhatsApp Connection</CardTitle>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-12 gap-6 items-center">
              <div className="md:col-span-7 space-y-4">
                {/* Status banner */}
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
                      ? `Linked phone: ${connection.phone || whatsappPhone}. Receiving customer orders and inquiries.`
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

                {errorMessage && (
                  <div className="p-3 bg-red-50 border border-red-200 rounded-xl text-xs text-red-700 font-medium flex items-center gap-2">
                    <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
                    <span>WhatsApp connection failed: {errorMessage}</span>
                  </div>
                )}

                <div className="space-y-2 text-xs text-brand-slate">
                  <div className="flex items-center justify-between p-2.5 rounded-lg border border-brand-border bg-white">
                    <span className="text-brand-muted">Active Phone:</span>
                    <span className="font-semibold text-brand-navy">
                      {connection.phone || (connection.status === 'connected' ? whatsappPhone : 'Not linked')}
                    </span>
                  </div>
                  <div className="flex items-center justify-between p-2.5 rounded-lg border border-brand-border bg-white">
                    <span className="text-brand-muted">Provider:</span>
                    <span className="font-semibold text-brand-navy">
                      {connection.status === 'connected' ? 'WhatsApp Gateway (Active)' : 'WhatsApp Gateway'}
                    </span>
                  </div>
                </div>

                <div className="pt-2 flex gap-2">
                  {connection.status === 'connected' ? (
                    <Button
                      variant="outline"
                      onClick={() => handleDisconnectWhatsApp()}
                      disabled={isDisconnecting}
                      className="text-xs font-semibold border-red-200 text-red-700 hover:bg-red-50"
                    >
                      {isDisconnecting && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                      Disconnect WhatsApp
                    </Button>
                  ) : connection.status === 'connecting' || connection.status === 'reconnecting' ? (
                    <Button disabled className="text-xs font-semibold">
                      <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />
                      Connecting...
                    </Button>
                  ) : (
                    <Button
                      onClick={() => handleConnectWhatsApp()}
                      disabled={isConnecting}
                      className="text-xs font-semibold"
                    >
                      {isConnecting && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                      {connection.status === 'qr_ready' ? 'Refresh QR Code' : 'Connect WhatsApp'}
                    </Button>
                  )}
                </div>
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
                      Ready to send and receive WhatsApp messages
                    </span>
                  </div>
                ) : connection.status === 'connecting' || connection.status === 'reconnecting' ? (
                  <div className="flex flex-col items-center justify-center space-y-2">
                    <Loader2 className="w-10 h-10 text-brand-primary animate-spin" />
                    <span className="text-xs font-bold text-brand-navy">Generating QR Code...</span>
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
                    <div className="w-36 h-36 bg-white p-2.5 rounded-xl border border-brand-border shadow-sm flex items-center justify-center mb-3">
                      <QrCode className="w-full h-full text-brand-slate/40" />
                    </div>
                    <span className="text-xs font-bold text-brand-navy">OrderPilot Gateway</span>
                    <span className="text-[11px] text-brand-muted mt-0.5">
                      Click 'Connect WhatsApp' to generate a login QR
                    </span>
                  </div>
                )}
              </div>
            </div>
          </Card>
        </TabsContent>

        {/* 3. AI PREFERENCES (Section 79) */}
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
                    onChange={(e) => setAccountEmail(e.target.value)}
                  />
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
