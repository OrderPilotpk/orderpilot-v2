import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { useKnowledge } from '../../hooks/useKnowledge';
import { Button } from '../../components/ui/button';
import { Card, CardTitle } from '../../components/ui/card';
import { ConfirmModal } from '../../components/ui/confirm-modal';
import { Input } from '../../components/ui/input';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import {
  Plus,
  HelpCircle,
  Trash2,
  Globe,
  RefreshCw,
  Store,
  Clock,
  MapPin,
  DollarSign,
  CreditCard,
  Check,
  Edit2,
  Navigation,
  Phone,
  Mail,
  Info,
} from 'lucide-react';

import { useWorkspaceStore } from '../../store/workspace.store';
import { workspaceApi } from '../../api/workspace.api';
import { DeliveryZone, FAQItem } from '../../types';
import { format12HourTime } from '../../lib/utils';

export function KnowledgePage() {
  const navigate = useNavigate();
  const {
    faqs,
    createFAQ,
    updateFAQ,
    deleteFAQ,
    sources,
    syncWebsite,
    isSyncingWebsite,
    resyncSource,
    deleteSource,
    faqsError,
    sourcesError,
    isLoadingFaqs,
    isLoadingSources,
  } = useKnowledge();
  const { currentWorkspace, currentUser, setWorkspace } = useWorkspaceStore();
  const canMutate = currentUser.role === 'owner' || currentUser.role === 'manager';
  const isRestaurant = currentWorkspace.vertical === 'restaurant';

  // Load live workspace from backend
  useEffect(() => {
    setInstructions('');
    workspaceApi.getWorkspace().then((ws) => {
      setWorkspace(ws);
      setInstructions(ws.aiInstructions ?? '');
    }).catch(() => setInstructions(''));
  }, [currentWorkspace.id, setWorkspace]);

  // Business Info Edit Modal
  const [bizModalOpen, setBizModalOpen] = useState(false);
  const [bizError, setBizError] = useState<string | null>(null);
  const [editAddress, setEditAddress] = useState(currentWorkspace.address || '');
  const [editCity, setEditCity] = useState(currentWorkspace.city || '');
  const [editArea, setEditArea] = useState(currentWorkspace.area || '');
  const [editPhone, setEditPhone] = useState(currentWorkspace.phone || '');
  const [editWhatsappPhone, setEditWhatsappPhone] = useState(currentWorkspace.whatsappPhone || '');
  const [editEmail, setEditEmail] = useState(currentWorkspace.email || '');
  const [editDescription, setEditDescription] = useState(currentWorkspace.description || '');
  const [editDeliveryFee, setEditDeliveryFee] = useState<number | ''>(currentWorkspace.deliveryFee ?? '');
  const [editMinOrder, setEditMinOrder] = useState<number | ''>(currentWorkspace.minOrder ?? '');

  // Delivery Zone Modal
  const [zoneModalOpen, setZoneModalOpen] = useState(false);
  const [zoneToDelete, setZoneToDelete] = useState<DeliveryZone | null>(null);
  const [zoneError, setZoneError] = useState<string | null>(null);
  const [editingZoneId, setEditingZoneId] = useState<string | null>(null);
  const [zoneName, setZoneName] = useState('');
  const [zoneKeywords, setZoneKeywords] = useState('');
  const [zoneFee, setZoneFee] = useState<number | ''>('');
  const [zoneMinOrder, setZoneMinOrder] = useState<number | ''>('');

  // FAQ Modal
  const [faqModalOpen, setFaqModalOpen] = useState(false);
  const [editingFaqId, setEditingFaqId] = useState<string | null>(null);
  const [newQuestion, setNewQuestion] = useState('');
  const [newAnswer, setNewAnswer] = useState('');
  const [newCategory, setNewCategory] = useState('Delivery');
  const [newIsActive, setNewIsActive] = useState(true);

  const websiteSource = sources.find((s) => s.type === 'website');

  // Website sync state
  const [websiteUrl, setWebsiteUrl] = useState('');

  useEffect(() => {
    if (websiteSource?.url) {
      setWebsiteUrl(websiteSource.url);
    }
  }, [websiteSource?.url]);

  // Additional instructions state
  const [instructions, setInstructions] = useState(currentWorkspace.aiInstructions || '');
  const [savedInstructions, setSavedInstructions] = useState(false);
  const [isSavingBiz, setIsSavingBiz] = useState(false);
  const [isSavingZone, setIsSavingZone] = useState(false);

  const deliveryZones = currentWorkspace.deliveryZones || [];

  const handleOpenBizModal = () => {
    setBizError(null);
    setEditAddress(currentWorkspace.address || '');
    setEditCity(currentWorkspace.city || '');
    setEditArea(currentWorkspace.area || '');
    setEditPhone(currentWorkspace.phone || '');
    setEditWhatsappPhone(currentWorkspace.whatsappPhone || '');
    setEditEmail(currentWorkspace.email || '');
    setEditDescription(currentWorkspace.description || '');
    setEditDeliveryFee(currentWorkspace.deliveryFee ?? '');
    setEditMinOrder(currentWorkspace.minOrder ?? '');
    setBizModalOpen(true);
  };

  const handleSaveBizInfo = async (e: React.FormEvent) => {
    e.preventDefault();
    setBizError(null);

    if (editDeliveryFee === '' || editDeliveryFee === null || editDeliveryFee === undefined) {
      setBizError('Default delivery fee is required.');
      toast.error('Default delivery fee is required.');
      return;
    }
    const parsedDeliveryFee = Number(editDeliveryFee);
    if (isNaN(parsedDeliveryFee) || parsedDeliveryFee < 0) {
      setBizError('Default delivery fee must be a valid non-negative number.');
      toast.error('Default delivery fee must be a valid non-negative number.');
      return;
    }

    let parsedMinOrder: number | null = null;
    if (editMinOrder !== '' && editMinOrder !== null && editMinOrder !== undefined) {
      const numMin = Number(editMinOrder);
      if (isNaN(numMin) || numMin < 0) {
        setBizError('Default minimum order must be a valid non-negative number.');
        toast.error('Default minimum order must be a valid non-negative number.');
        return;
      }
      parsedMinOrder = numMin;
    }

    setIsSavingBiz(true);
    const payload = {
      address: editAddress,
      city: editCity,
      area: editArea,
      phone: editPhone,
      whatsappPhone: editWhatsappPhone,
      email: editEmail,
      description: editDescription,
      deliveryFee: parsedDeliveryFee,
      minOrder: parsedMinOrder,
    };
    try {
      const updated = await workspaceApi.updateWorkspace(payload);
      setWorkspace(updated);
      toast.success('Business information updated successfully.');
      setBizModalOpen(false);
    } catch (err: any) {
      const errMessage = err?.message || 'Failed to update business information. Please try again.';
      setBizError(errMessage);
      toast.error(errMessage);
    } finally {
      setIsSavingBiz(false);
    }
  };

  const handleOpenAddZone = () => {
    setEditingZoneId(null);
    setZoneError(null);
    setZoneName('');
    setZoneKeywords('');
    setZoneFee('');
    setZoneMinOrder('');
    setZoneModalOpen(true);
  };

  const handleOpenEditZone = (z: DeliveryZone) => {
    setEditingZoneId(z.id);
    setZoneName(z.name);
    setZoneKeywords(z.keywords ? z.keywords.join(', ') : '');
    setZoneFee(z.fee);
    setZoneMinOrder(z.min_order ?? '');
    setZoneModalOpen(true);
  };

  const handleSaveZone = async (e: React.FormEvent) => {
    e.preventDefault();
    setZoneError(null);

    if (!zoneName.trim()) {
      setZoneError('Zone name is required.');
      toast.error('Zone name is required.');
      return;
    }

    if (zoneFee === '' || zoneFee === null || zoneFee === undefined) {
      setZoneError('Delivery fee is required.');
      toast.error('Delivery fee is required.');
      return;
    }

    const parsedFee = Number(zoneFee);
    if (isNaN(parsedFee) || parsedFee < 0) {
      setZoneError('Delivery fee must be a valid non-negative number.');
      toast.error('Delivery fee must be a valid non-negative number.');
      return;
    }

    let parsedMinOrder: number | null = null;
    if (zoneMinOrder !== '' && zoneMinOrder !== null && zoneMinOrder !== undefined) {
      const numMin = Number(zoneMinOrder);
      if (isNaN(numMin) || numMin < 0) {
        setZoneError('Minimum order requirement must be a valid non-negative number.');
        toast.error('Minimum order requirement must be a valid non-negative number.');
        return;
      }
      parsedMinOrder = numMin;
    }

    setIsSavingZone(true);
    const keywordsArr = zoneKeywords
      .split(',')
      .map((k) => k.trim().toLowerCase())
      .filter((k) => k.length > 0);

    let newZones: DeliveryZone[] = [];
    if (editingZoneId !== null && editingZoneId !== '') {
      newZones = deliveryZones.map((z) =>
        z.id === editingZoneId
          ? {
              ...z,
              name: zoneName.trim(),
              keywords: keywordsArr,
              fee: parsedFee,
              min_order: parsedMinOrder,
            }
          : z
      );
    } else {
      const newZoneObj: DeliveryZone = {
        id: crypto.randomUUID ? crypto.randomUUID() : `zone_${Date.now()}`,
        name: zoneName.trim(),
        keywords: keywordsArr,
        fee: parsedFee,
        min_order: parsedMinOrder,
      };
      newZones = [...deliveryZones, newZoneObj];
    }

    try {
      const updated = await workspaceApi.updateWorkspace({ deliveryZones: newZones });
      setWorkspace(updated);
      toast.success('Delivery zone saved successfully.');
      setZoneModalOpen(false);
    } catch (err: any) {
      const errMessage = err?.message || 'Failed to save delivery zone. Please try again.';
      setZoneError(errMessage);
      toast.error(errMessage);
    } finally {
      setIsSavingZone(false);
    }
  };

  const handleDeleteZone = async (zoneId: string) => {
    if (!canMutate) return;
    const zone = deliveryZones.find((z) => z.id === zoneId);
    if (!zone) {
      toast.error('This delivery zone could not be identified. Refresh the page and try again.');
      return;
    }
    const newZones = deliveryZones.filter((z) => z.id !== zoneId);
    setIsSavingZone(true);
    try {
      const updated = await workspaceApi.updateWorkspace({ deliveryZones: newZones });
      setWorkspace(updated);
      toast.success('Delivery zone removed successfully.');
    } catch (err: any) {
      toast.error(err?.message || 'Failed to delete delivery zone. Please try again.');
    } finally {
      setIsSavingZone(false);
    }
  };

  const handleOpenAddFAQ = () => {
    setEditingFaqId(null);
    setNewQuestion('');
    setNewAnswer('');
    setNewCategory('Delivery');
    setNewIsActive(true);
    setFaqModalOpen(true);
  };

  const handleOpenEditFAQ = (faq: FAQItem) => {
    setEditingFaqId(faq.id);
    setNewQuestion(faq.question);
    setNewAnswer(faq.answer);
    setNewCategory(faq.category || 'Delivery');
    setNewIsActive(faq.isActive ?? true);
    setFaqModalOpen(true);
  };

  const handleSaveFAQ = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!newQuestion.trim() || !newAnswer.trim()) return;

    if (editingFaqId) {
      await updateFAQ(editingFaqId, {
        category: newCategory,
        question: newQuestion,
        answer: newAnswer,
        isActive: newIsActive,
      });
    } else {
      await createFAQ({
        category: newCategory,
        question: newQuestion,
        answer: newAnswer,
        isActive: newIsActive,
      });
    }

    setEditingFaqId(null);
    setNewQuestion('');
    setNewAnswer('');
    setFaqModalOpen(false);
  };


  const handleSyncWebsite = async () => {
    if (!websiteUrl.trim()) return;
    try {
      await syncWebsite({ url: websiteUrl.trim() });
    } catch (e) {
      console.error('Failed to sync website', e);
    }
  };

  const renderStatusBadge = (status?: string) => {
    switch (status) {
      case 'processing':
      case 'indexing':
        return (
          <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-blue-600 px-2 py-0.5 rounded-full bg-blue-50 border border-blue-200">
            <RefreshCw className="w-3 h-3 animate-spin" />
            Processing
          </span>
        );
      case 'completed':
      case 'ready':
        return (
          <span className="text-[11px] font-semibold text-status-success-text px-2 py-0.5 rounded-full bg-status-success-bg">
            Completed
          </span>
        );
      case 'failed':
        return (
          <span className="text-[11px] font-semibold text-status-danger px-2 py-0.5 rounded-full bg-red-50 border border-red-200">
            Failed
          </span>
        );
      case 'idle':
        return (
          <span className="text-[11px] font-semibold text-slate-600 px-2 py-0.5 rounded-full bg-slate-100 border border-slate-200">
            Idle
          </span>
        );
      case 'pending':
      default:
        return (
          <span className="text-[11px] font-semibold text-amber-700 px-2 py-0.5 rounded-full bg-amber-50 border border-amber-200">
            Pending
          </span>
        );
    }
  };

  const requestErrorMessage = (error: unknown, resource: string) => {
    const status = (error as { status?: number } | null)?.status;
    if (status === 403) return `You do not have access to ${resource} in this workspace.`;
    if (status && status >= 500) return `${resource} could not be loaded because the server returned an error. Please retry.`;
    return `${resource} could not be loaded because of a network or service error. Please retry.`;
  };

  const [instructionsError, setInstructionsError] = useState<string | null>(null);
  const [faqToDelete, setFaqToDelete] = useState<FAQItem | null>(null);
  const [sourceToDelete, setSourceToDelete] = useState<(typeof sources)[number] | null>(null);

  const handleSaveInstructions = async () => {
    setInstructionsError(null);
    try {
      const updated = await workspaceApi.updateWorkspace({ aiInstructions: instructions });
      setWorkspace(updated);
      setSavedInstructions(true);
      setTimeout(() => setSavedInstructions(false), 2500);
    } catch (err: any) {
      setInstructionsError(err?.message || 'Failed to save instructions. Please try again.');
    }
  };

  return (
    <div className="space-y-6 max-w-5xl">
      {/* Header */}
      <div>
        <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
          Knowledge Foundation
        </h1>
        <p className="text-sm text-slate-500 mt-1">
          Teach OrderPilot what it should know through FAQs, Web Page Knowledge, and custom AI behavior.
        </p>
      </div>

      {/* 1. Business Information */}
      {isRestaurant && <Card className="p-6 sm:p-8 space-y-6 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
        <div className="flex flex-col gap-3 pb-3 border-b border-slate-100 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-center gap-3">
            <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
              <Store className="w-4.5 h-4.5 stroke-[2]" />
            </div>
            <CardTitle className="text-base font-bold text-slate-900">Business Information</CardTitle>
          </div>
          {canMutate && <Button type="button" variant="outline" onClick={handleOpenBizModal} className="h-11 w-full min-w-[170px] px-5 text-sm font-semibold gap-2 border-slate-200 text-slate-700 hover:bg-slate-50 rounded-xl sm:w-auto">
            <Edit2 className="w-4 h-4 text-[#16A34A]" />
            <span>Edit Information</span>
          </Button>}
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3.5 text-xs">
          <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/70 space-y-1">
            <div className="flex items-center justify-between">
              <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
                <Clock className="w-3.5 h-3.5 text-[#16A34A]" />
                Operating Hours
              </span>
              <button
                type="button"
                onClick={() => navigate('/settings?tab=profile')}
                className="text-slate-400 hover:text-[#16A34A] transition-colors p-0.5 rounded-md hover:bg-slate-100"
                title="Edit Operating Hours in Settings"
              >
                <Edit2 className="w-3 h-3 text-[#16A34A]" />
              </button>
            </div>
            <p className="font-semibold text-slate-900 text-xs sm:text-sm">
              {currentWorkspace.openingTime && currentWorkspace.closingTime
                ? `${format12HourTime(currentWorkspace.openingTime)} – ${format12HourTime(currentWorkspace.closingTime)}`
                : 'Not configured'}
            </p>
            <span className="text-[10px] text-slate-400 block">Managed from Business Settings</span>
          </div>

          <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/70 space-y-1">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
              <Phone className="w-3.5 h-3.5 text-[#16A34A]" />
              WhatsApp / Phone
            </span>
            <p className="font-semibold text-slate-900 text-xs sm:text-sm truncate">
              {currentWorkspace.whatsappPhone || currentWorkspace.phone || 'Not configured'}
            </p>
          </div>

          <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/70 space-y-1">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
              <Mail className="w-3.5 h-3.5 text-[#16A34A]" />
              Email Address
            </span>
            <p className="font-semibold text-slate-900 text-xs sm:text-sm truncate">
              {currentWorkspace.email || 'Not configured'}
            </p>
          </div>

          <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/70 space-y-1">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
              <MapPin className="w-3.5 h-3.5 text-[#16A34A]" />
              Store Address
            </span>
            <p className="font-semibold text-slate-900 text-xs sm:text-sm truncate">
              {currentWorkspace.address || 'Not configured'}
            </p>
          </div>

          <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/70 space-y-1">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
              <DollarSign className="w-3.5 h-3.5 text-[#16A34A]" />
              Default Delivery & Min. Order
            </span>
            <p className="font-semibold text-slate-900 text-xs sm:text-sm">
              {currentWorkspace.deliveryFee != null
                ? `${currentWorkspace.currency || 'PKR'} ${currentWorkspace.deliveryFee}`
                : 'Not configured'}
              {currentWorkspace.minOrder != null
                ? ` (Min. Order ${currentWorkspace.currency || 'PKR'} ${currentWorkspace.minOrder})`
                : ''}
            </p>
          </div>

          <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/70 space-y-1">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
              <MapPin className="w-3.5 h-3.5 text-[#16A34A]" />
              Primary Coverage Area
            </span>
            <p className="font-semibold text-slate-900 text-xs sm:text-sm">
              {currentWorkspace.city
                ? `${currentWorkspace.city}${currentWorkspace.area ? ` (${currentWorkspace.area})` : ''}`
                : 'Not configured'}
            </p>
          </div>

          <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/70 space-y-1 sm:col-span-2">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
              <Info className="w-3.5 h-3.5 text-[#16A34A]" />
              Business Description / Bio
            </span>
            <p className="font-semibold text-slate-900 text-xs sm:text-sm">
              {currentWorkspace.description || 'Not configured'}
            </p>
          </div>

          <div className="p-3.5 rounded-xl bg-slate-50/80 border border-slate-200/70 space-y-1">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
              <CreditCard className="w-3.5 h-3.5 text-[#16A34A]" />
              Payment Methods (Settings)
            </span>
            <p className="font-semibold text-slate-900 text-xs sm:text-sm">
              {(() => {
                const ps = currentWorkspace.paymentSettings;
                if (!ps) return 'None configured';
                const methods: string[] = [];
                if (ps.cod_enabled) methods.push('Cash on Delivery (COD)');
                if (ps.jazzcash?.enabled) methods.push('JazzCash');
                if (ps.easypaisa?.enabled) methods.push('EasyPaisa');
                if (ps.bank_transfer?.enabled) methods.push('Bank Transfer');
                return methods.length > 0 ? methods.join(', ') : 'None configured';
              })()}
            </p>
          </div>
        </div>
      </Card>}

      {/* 2. Delivery Zones & Dynamic Area Charges Manager */}
      {isRestaurant && <Card className="p-6 sm:p-8 space-y-6 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
        <div className="flex flex-col gap-3 pb-3 border-b border-slate-100 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-center gap-3">
            <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
              <Navigation className="w-4.5 h-4.5 stroke-[2]" />
            </div>
            <CardTitle className="text-base font-bold text-slate-900">Delivery Zones & Area Rates ({deliveryZones.length})</CardTitle>
          </div>
          {canMutate && <Button type="button" onClick={handleOpenAddZone} className="h-11 w-full min-w-[180px] px-5 text-sm font-semibold gap-2 bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-sm whitespace-nowrap sm:w-auto">
            <Plus className="w-4 h-4" />
            <span>Add Delivery Zone</span>
          </Button>}
        </div>

        <p className="text-sm text-slate-500">
          Define custom delivery fees and minimum order requirements for specific areas. The WhatsApp bot automatically matches the customer's area and calculates the exact delivery fee.
        </p>

        <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5">
          {deliveryZones.map((zone) => (
            <div
              key={zone.id}
              className="p-4 rounded-xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] flex flex-col justify-between gap-3 relative hover:border-slate-300 transition-all"
            >
              <div>
                <div className="flex items-center justify-between gap-2">
                  <h4 className="font-bold text-sm text-slate-900 truncate">{zone.name}</h4>
                  <span className="px-2 py-0.5 rounded-md bg-emerald-50 border border-emerald-200/60 text-[#16A34A] font-bold text-xs shrink-0">
                    Rs {zone.fee}
                  </span>
                </div>

                <p className="text-[11px] text-slate-500 mt-1">
                  Min. Order:{' '}
                  <strong className="text-slate-900 font-semibold">
                    {zone.min_order !== null && zone.min_order !== undefined
                      ? (zone.min_order === 0 ? 'Rs 0 (No minimum)' : `Rs ${zone.min_order}`)
                      : currentWorkspace.minOrder !== null && currentWorkspace.minOrder !== undefined
                      ? `Uses default minimum (Rs ${currentWorkspace.minOrder})`
                      : 'No minimum'}
                  </strong>
                </p>

                {zone.keywords && zone.keywords.length > 0 && (
                  <div className="flex flex-wrap gap-1 mt-2.5">
                    {zone.keywords.slice(0, 4).map((kw, i) => (
                      <span
                        key={i}
                        className="text-[10px] px-1.5 py-0.5 rounded-md bg-slate-100 border border-slate-200 text-slate-700 font-medium"
                      >
                        {kw}
                      </span>
                    ))}
                    {zone.keywords.length > 4 && (
                      <span className="text-[10px] px-1.5 py-0.5 rounded-md bg-slate-100 text-slate-500 font-medium">
                        +{zone.keywords.length - 4} more
                      </span>
                    )}
                  </div>
                )}
              </div>

              <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                <button
                  onClick={() => handleOpenEditZone(zone)}
                  disabled={!canMutate}
                  className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-sm font-medium text-slate-600 transition-colors hover:border-emerald-200 hover:bg-emerald-50 hover:text-[#16A34A]"
                  title="Edit Zone"
                >
                  <Edit2 className="w-3.5 h-3.5" />
                  <span>Edit</span>
                </button>
                <span className="text-slate-300">|</span>
                <button
                  onClick={() => canMutate && setZoneToDelete(zone)}
                  disabled={!canMutate}
                  className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-sm font-medium text-slate-600 transition-colors hover:border-red-200 hover:bg-red-50 hover:text-red-600"
                  title="Delete Zone"
                >
                  <Trash2 className="w-3.5 h-3.5" />
                  <span>Remove</span>
                </button>
              </div>
            </div>
          ))}
        </div>
      </Card>}

      {/* 4. Website Sync */}
      <Card className="p-6 sm:p-8 space-y-6 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
        <div className="flex items-center justify-between pb-3 border-b border-slate-100">
          <div className="flex items-center gap-3">
            <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
              <Globe className="w-4.5 h-4.5 stroke-[2]" />
            </div>
            <CardTitle className="text-base font-bold text-slate-900">Web Page Knowledge</CardTitle>
          </div>
            {websiteSource && renderStatusBadge(websiteSource.indexing_status)}
        </div>

        {sourcesError && (
          <div className="text-sm text-red-700 bg-red-50 border border-red-200 rounded-xl p-3">
            {requestErrorMessage(sourcesError, 'Knowledge sources')}
          </div>
        )}
        {isLoadingSources && <p className="text-sm text-slate-500">Loading Knowledge sources…</p>}
        {!sourcesError && !isLoadingSources && sources.length === 0 && (
          <p className="text-sm text-slate-500">No Knowledge sources added.</p>
        )}
        {sources.map((source) => (
          <div key={source.id} className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-2">
            <div className="flex items-center justify-between gap-3">
              <div>
                <p className="font-semibold text-sm text-slate-900">{source.title || source.name}</p>
                <p className="text-xs text-slate-500 capitalize">{source.type === 'website' ? 'Web Page Knowledge' : source.type} · {source.url || 'Manual source'}</p>
              </div>
              <div className="flex items-center gap-2">{renderStatusBadge(source.indexing_status || source.status)}
                {canMutate && <button onClick={() => resyncSource(source.id)} className="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-400 hover:border-blue-200 hover:bg-blue-50 hover:text-blue-600" title="Resync source"><RefreshCw className="w-4 h-4" /></button>}
                {canMutate && <button onClick={() => setSourceToDelete(source)} className="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-400 hover:border-red-200 hover:bg-red-50 hover:text-red-600" title="Delete Knowledge source"><Trash2 className="w-4 h-4" /></button>}
              </div>
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs text-slate-600">
              <span>Serving: <strong>{source.serving_status || 'unavailable'}</strong></span>
              <span>Active chunks: <strong>{source.active_chunk_count ?? 0}</strong></span>
              <span>Searchable chunks: <strong>{source.compatible_searchable_chunk_count ?? 0}</strong></span>
              <span>Last success: <strong>{source.last_successful_index_at ? new Date(source.last_successful_index_at).toLocaleString() : 'Never'}</strong></span>
              <span>Last attempt: <strong>{source.last_attempt_at ? new Date(source.last_attempt_at).toLocaleString() : 'Never'}</strong></span>
            </div>
            {source.last_error && <p className="text-xs text-red-700">Last failed attempt: {source.last_error}</p>}
          </div>
        ))}

        <p className="text-sm text-slate-500">Add one public webpage for OrderPilot AI to reference.</p>
        <div className="grid grid-cols-1 sm:grid-cols-12 gap-3 items-center">
          <div className="sm:col-span-8">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
              Public webpage URL
            </label>
            <Input
              value={websiteUrl}
              onChange={(e) => setWebsiteUrl(e.target.value)}
              placeholder="https://example.com/page"
            />
          </div>
          <div className="sm:col-span-4 flex sm:items-end pt-5 sm:pt-0 gap-2">
            <Button
              onClick={handleSyncWebsite}
              disabled={!canMutate || isSyncingWebsite || websiteSource?.indexing_status === 'processing'}
              className="h-11 w-full min-w-[175px] px-5 text-sm font-semibold gap-2 bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-sm sm:w-auto"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${isSyncingWebsite || websiteSource?.status === 'processing' ? 'animate-spin' : ''}`} />
              <span>{isSyncingWebsite || websiteSource?.indexing_status === 'processing' ? 'Indexing...' : (websiteSource ? 'Resync Web Page' : 'Add Web Page')}</span>
            </Button>
          </div>
        </div>

        <div className="flex items-center justify-between p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 text-xs">
          <span className="text-slate-500">
            Serving: <strong className="font-semibold text-slate-900 capitalize">{websiteSource?.serving_status || 'unavailable'}</strong>
            {websiteSource?.active_chunk_count !== undefined && (
              <span className="ml-2 text-slate-400">({websiteSource.active_chunk_count} active chunks)</span>
            )}
          </span>
          <span className="text-slate-500">
            Last successful index: <strong className="text-slate-900 font-semibold">
              {websiteSource?.last_successful_index_at ? new Date(websiteSource.last_successful_index_at).toLocaleString() : 'Never'}
            </strong>
          </span>
        </div>
        {websiteSource?.last_error && <p className="text-xs text-red-700 bg-red-50 border border-red-200 rounded-lg p-2">{websiteSource.last_error}</p>}
      </Card>

      {/* 5. FAQs */}
      <Card className="p-6 sm:p-8 space-y-6 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
        <div className="flex flex-col gap-3 pb-3 border-b border-slate-100 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-center gap-3">
            <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
              <HelpCircle className="w-4.5 h-4.5 stroke-[2]" />
            </div>
            <CardTitle className="text-base font-bold text-slate-900">FAQs ({faqs.length})</CardTitle>
          </div>
          {canMutate && <Button type="button" onClick={handleOpenAddFAQ} className="h-11 w-full min-w-[130px] px-5 text-sm font-semibold gap-2 bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-sm sm:w-auto">
            <Plus className="w-4 h-4" />
            <span>Add FAQ</span>
          </Button>}
        </div>

        {faqsError && <div className="text-sm text-red-700 bg-red-50 border border-red-200 rounded-xl p-3">{requestErrorMessage(faqsError, 'FAQs')}</div>}
        {isLoadingFaqs && <p className="text-sm text-slate-500">Loading FAQs…</p>}

        <div className="border border-slate-200/80 rounded-2xl divide-y divide-slate-100 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
          {faqs.map((faq) => (
            <div key={faq.id} className="p-4 hover:bg-slate-50/60 transition-colors flex items-start justify-between gap-4">
              <div className="space-y-1 max-w-3xl">
                <div className="flex items-center gap-2">
                  <span className="text-[10px] font-bold uppercase px-2 py-0.5 rounded-md bg-slate-100 border border-slate-200 text-slate-700">
                    {faq.category}
                  </span>
                  <h4 className="font-bold text-sm text-slate-900">
                    {faq.question}
                  </h4>
                </div>
                <p className="text-xs text-slate-600 whitespace-pre-line leading-relaxed pl-1">
                  {faq.answer}
                </p>
              </div>

              <div className="flex items-center gap-2 shrink-0">
                <span
                  className={`text-[11px] font-semibold px-2 py-0.5 rounded-md ${
                    faq.isActive
                      ? 'text-emerald-700 bg-emerald-50 border border-emerald-200/60'
                      : 'text-slate-500 bg-slate-100 border border-slate-200'
                  }`}
                >
                  {faq.isActive ? 'Active' : 'Inactive'}
                </span>
                <button
                  onClick={() => canMutate && handleOpenEditFAQ(faq)}
                  disabled={!canMutate}
                  className="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-400 hover:border-emerald-200 hover:bg-emerald-50 hover:text-[#16A34A] transition-colors"
                  title="Edit FAQ"
                >
                  <Edit2 className="w-4 h-4" />
                </button>
                <button
                  onClick={() => canMutate && setFaqToDelete(faq)}
                  disabled={!canMutate}
                  className="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-400 hover:border-red-200 hover:bg-red-50 hover:text-red-600 transition-colors"
                  title="Delete FAQ"
                >
                  <Trash2 className="w-4 h-4" />
                </button>
              </div>
            </div>
          ))}
        </div>
      </Card>

      {/* 6. Additional Instructions */}
      <Card className="p-6 sm:p-8 space-y-6 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
        <div className="flex items-center justify-between pb-2 border-b border-slate-100">
          <CardTitle className="text-base font-bold text-slate-900">Custom AI System Instructions</CardTitle>
          {savedInstructions && (
            <span className="inline-flex items-center gap-1 text-xs font-semibold text-[#16A34A]">
              <Check className="w-3.5 h-3.5" />
              Saved to Database
            </span>
          )}
        </div>

        <p className="text-sm text-slate-500">
          Short, specific rules for OrderPilot AI personality and behavior. Changes are saved to the backend database and enforced in real time.
        </p>

        <textarea
          rows={4}
          value={instructions}
          disabled={!canMutate}
          onChange={(e) => setInstructions(e.target.value)}
          placeholder={`Keep replies short and friendly.\nUse Roman Urdu when the customer writes in Roman Urdu.\nNever promise an unavailable item.`}
          className="w-full text-sm p-3.5 rounded-xl border border-slate-200 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] font-mono text-slate-900 leading-relaxed shadow-xs"
        />

        {savedInstructions && (
          <div className="text-xs text-emerald-700 font-semibold bg-emerald-50 border border-emerald-200 px-3 py-1.5 rounded-lg">
            AI instructions saved successfully.
          </div>
        )}
        {instructionsError && (
          <div className="text-xs text-red-600 font-semibold bg-red-50 border border-red-200 px-3 py-1.5 rounded-lg">
            {instructionsError}
          </div>
        )}

        <div className="flex justify-end pt-1">
          <Button type="button" onClick={handleSaveInstructions} disabled={!canMutate} className="h-11 min-w-[170px] px-5 text-sm font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-sm">
            Save Instructions
          </Button>
        </div>
      </Card>

      {/* Edit Business Info Modal */}
      <Dialog open={bizModalOpen} onOpenChange={setBizModalOpen}>
        <DialogContent className="max-w-md max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Edit Business Ground Truth</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSaveBizInfo} className="space-y-3">
            {bizError && (
              <div className="text-xs text-red-600 font-semibold bg-red-50 border border-red-200 px-3 py-1.5 rounded-lg">
                {bizError}
              </div>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  WhatsApp Number
                </label>
                <Input
                  value={editWhatsappPhone}
                  onChange={(e) => setEditWhatsappPhone(e.target.value)}
                  placeholder="+92 312 3456789"
                />
              </div>

              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  Contact Phone
                </label>
                <Input
                  value={editPhone}
                  onChange={(e) => setEditPhone(e.target.value)}
                  placeholder="+92 312 3456789"
                />
              </div>
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Email Address
              </label>
              <Input
                type="email"
                value={editEmail}
                disabled
                readOnly
                className="bg-brand-bg text-brand-slate cursor-not-allowed select-none"
              />
              <span className="text-[11px] text-brand-muted block">
                Account email is fixed and cannot be changed.
              </span>
            </div>

            {/* Read-Only Operating Hours notice */}
            <div className="p-3 rounded-xl bg-slate-50 border border-slate-200/80 flex items-center justify-between text-xs text-slate-600">
              <div className="flex items-center gap-2">
                <Clock className="w-4 h-4 text-[#16A34A] shrink-0" />
                <span>Operating hours are managed from <strong>Settings → Business Profile</strong>.</span>
              </div>
              <button
                type="button"
                onClick={() => {
                  setBizModalOpen(false);
                  navigate('/settings?tab=profile');
                }}
                className="text-[#16A34A] font-semibold hover:underline flex items-center gap-1 text-xs shrink-0 ml-2"
              >
                <span>Edit</span>
                <Edit2 className="w-3 h-3" />
              </button>
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Business Description
              </label>
              <textarea
                rows={2}
                value={editDescription}
                onChange={(e) => setEditDescription(e.target.value)}
                placeholder="Brief summary of your business..."
                className="w-full text-xs p-2 rounded-lg border border-brand-border outline-none focus:border-brand-primary"
              />
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Store Address
              </label>
              <Input
                value={editAddress}
                onChange={(e) => setEditAddress(e.target.value)}
                placeholder="e.g. Latifabad Unit 7, Main Commercial Road"
                required
              />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  City
                </label>
                <Input
                  value={editCity}
                  onChange={(e) => setEditCity(e.target.value)}
                  placeholder="Hyderabad"
                  required
                />
              </div>

              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  Primary Area
                </label>
                <Input
                  value={editArea}
                  onChange={(e) => setEditArea(e.target.value)}
                  placeholder="Latifabad"
                  required
                />
              </div>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  Default Delivery Fee (PKR)
                </label>
                <Input
                  type="number"
                  value={editDeliveryFee}
                  onChange={(e) => setEditDeliveryFee(Number(e.target.value))}
                  placeholder="150"
                  required
                />
              </div>

              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  Default Min. Order (PKR)
                </label>
                <Input
                  type="number"
                  value={editMinOrder}
                  onChange={(e) => setEditMinOrder(e.target.value === '' ? '' : Number(e.target.value))}
                  placeholder="500 (Optional)"
                />
              </div>
            </div>

            <div className="pt-2 flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setBizModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={isSavingBiz} className="font-bold">
                {isSavingBiz ? 'Saving...' : 'Save Changes'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {/* Add / Edit Delivery Zone Modal */}
      <Dialog open={zoneModalOpen} onOpenChange={setZoneModalOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>
              {editingZoneId ? 'Edit Delivery Zone' : 'Add Delivery Zone & Rate'}
            </DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSaveZone} className="space-y-4">
            {zoneError && (
              <div className="text-xs text-red-600 font-semibold bg-red-50 border border-red-200 px-3 py-1.5 rounded-lg">
                {zoneError}
              </div>
            )}
            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Zone Name
              </label>
              <Input
                value={zoneName}
                onChange={(e) => setZoneName(e.target.value)}
                placeholder="e.g. Qasimabad & Wadhu Wah"
                required
              />
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Keywords / Sub-areas (Comma Separated)
              </label>
              <Input
                value={zoneKeywords}
                onChange={(e) => setZoneKeywords(e.target.value)}
                placeholder="e.g. qasimabad, wadhu wah, nasim nagar, citizen colony"
              />
              <span className="text-[11px] text-brand-muted block">
                The bot uses these keywords to detect customer delivery locations on WhatsApp.
              </span>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  Delivery Fee (PKR)
                </label>
                <Input
                  type="number"
                  value={zoneFee}
                  onChange={(e) => setZoneFee(e.target.value === '' ? '' : Number(e.target.value))}
                  placeholder="150"
                  required
                />
              </div>

              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  Min. Order Requirement (PKR)
                </label>
                <Input
                  type="number"
                  value={zoneMinOrder}
                  onChange={(e) => setZoneMinOrder(e.target.value === '' ? '' : Number(e.target.value))}
                  placeholder="700 (Optional)"
                />
              </div>
            </div>

            <div className="pt-2 flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setZoneModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={isSavingZone} className="font-bold">
                {isSavingZone ? 'Saving...' : 'Save Zone'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {/* Add / Edit Custom FAQ Modal */}
      <Dialog open={faqModalOpen} onOpenChange={setFaqModalOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>{editingFaqId ? 'Edit FAQ' : 'Add FAQ'}</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSaveFAQ} className="space-y-4">
            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Topic Category
              </label>
              <select
                value={newCategory}
                onChange={(e) => setNewCategory(e.target.value)}
                className="w-full text-xs h-9 rounded-lg border border-brand-border bg-white px-2.5 outline-none"
              >
                <option value="Delivery">Delivery & Areas</option>
                <option value="Timing">Opening & Closing Timing</option>
                <option value="Payment">Payment Methods (COD/JazzCash)</option>
                <option value="Food & Taste">Food Ingredients & Taste</option>
                <option value="General">General</option>
              </select>
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Question
              </label>
              <Input
                value={newQuestion}
                onChange={(e) => setNewQuestion(e.target.value)}
                placeholder="e.g. Do you deliver in Latifabad Unit 7?"
                required
              />
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Answer
              </label>
              <textarea
                rows={3}
                value={newAnswer}
                onChange={(e) => setNewAnswer(e.target.value)}
                placeholder="e.g. Yes. Delivery charge for Latifabad is PKR 100."
                className="w-full text-xs p-2.5 rounded-lg border border-brand-border outline-none focus:border-brand-primary"
                required
              />
            </div>

            <div className="flex items-center gap-2 pt-1">
              <input
                type="checkbox"
                id="faq-is-active"
                checked={newIsActive}
                onChange={(e) => setNewIsActive(e.target.checked)}
                className="rounded border-brand-border text-brand-primary focus:ring-brand-primary cursor-pointer"
              />
              <label htmlFor="faq-is-active" className="text-xs text-brand-slate select-none cursor-pointer">
                Active (OrderPilot AI will reference this FAQ)
              </label>
            </div>

            <div className="pt-2 flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setFaqModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" className="font-bold">
                {editingFaqId ? 'Update FAQ' : 'Save FAQ'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <ConfirmModal
        isOpen={Boolean(zoneToDelete)}
        onClose={() => setZoneToDelete(null)}
        onConfirm={async () => {
          if (zoneToDelete) await handleDeleteZone(zoneToDelete.id);
          setZoneToDelete(null);
        }}
        title="Delete Delivery Zone?"
        description={zoneToDelete ? `This will remove the delivery zone "${zoneToDelete.name}" and its area rate from this workspace.` : ''}
        confirmText="Delete Zone"
        isLoading={isSavingZone}
      />

      <ConfirmModal
        isOpen={Boolean(faqToDelete)}
        onClose={() => setFaqToDelete(null)}
        onConfirm={async () => {
          if (faqToDelete) await deleteFAQ(faqToDelete.id);
          setFaqToDelete(null);
        }}
        title="Delete FAQ?"
        description="This removes the FAQ from this workspace's Knowledge base."
        confirmText="Delete FAQ"
      />

      <ConfirmModal
        isOpen={Boolean(sourceToDelete)}
        onClose={() => setSourceToDelete(null)}
        onConfirm={async () => {
          if (sourceToDelete) await deleteSource(sourceToDelete.id);
          setSourceToDelete(null);
        }}
        title="Delete Knowledge source?"
        description="This deletes the source and its linked indexed chunks and FAQs from this workspace."
        confirmText="Delete source"
      />

    </div>
  );
}
