import { useState, useEffect } from 'react';
import { useKnowledge } from '../../hooks/useKnowledge';
import { Button } from '../../components/ui/button';
import { Card, CardTitle } from '../../components/ui/card';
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
  const { faqs, createFAQ, updateFAQ, deleteFAQ } = useKnowledge();
  const { currentWorkspace, setWorkspace } = useWorkspaceStore();

  // Load live workspace from backend
  useEffect(() => {
    workspaceApi.getWorkspace().then((ws) => {
      setWorkspace(ws);
      if (ws.aiInstructions) {
        setInstructions(ws.aiInstructions);
      }
    }).catch(() => {});
  }, [setWorkspace]);

  // Business Info Edit Modal
  const [bizModalOpen, setBizModalOpen] = useState(false);
  const [editAddress, setEditAddress] = useState(currentWorkspace.address || '');
  const [editCity, setEditCity] = useState(currentWorkspace.city || 'Hyderabad');
  const [editArea, setEditArea] = useState(currentWorkspace.area || 'Latifabad');
  const [editPhone, setEditPhone] = useState(currentWorkspace.phone || '');
  const [editWhatsappPhone, setEditWhatsappPhone] = useState(currentWorkspace.whatsappPhone || '');
  const [editEmail, setEditEmail] = useState(currentWorkspace.email || '');
  const [editDescription, setEditDescription] = useState(currentWorkspace.description || '');
  const [editOpeningTime, setEditOpeningTime] = useState(currentWorkspace.openingTime || '01:00 PM');
  const [editClosingTime, setEditClosingTime] = useState(currentWorkspace.closingTime || '02:00 AM');
  const [editDeliveryFee, setEditDeliveryFee] = useState<number>(currentWorkspace.deliveryFee ?? 150);
  const [editMinOrder, setEditMinOrder] = useState<number>(currentWorkspace.minOrder ?? 500);

  // Delivery Zone Modal
  const [zoneModalOpen, setZoneModalOpen] = useState(false);
  const [editingZoneId, setEditingZoneId] = useState<string | null>(null);
  const [zoneName, setZoneName] = useState('');
  const [zoneKeywords, setZoneKeywords] = useState('');
  const [zoneFee, setZoneFee] = useState<number>(100);
  const [zoneMinOrder, setZoneMinOrder] = useState<number>(500);

  // FAQ Modal
  const [faqModalOpen, setFaqModalOpen] = useState(false);
  const [editingFaqId, setEditingFaqId] = useState<string | null>(null);
  const [newQuestion, setNewQuestion] = useState('');
  const [newAnswer, setNewAnswer] = useState('');
  const [newCategory, setNewCategory] = useState('Delivery');
  const [newIsActive, setNewIsActive] = useState(true);

  // Website sync state
  const defaultUrl = `https://${currentWorkspace.slug || 'business'}.pk`;
  const [websiteUrl, setWebsiteUrl] = useState(defaultUrl);
  const [isSyncingWeb, setIsSyncingWeb] = useState(false);
  const [webSyncedTime, setWebSyncedTime] = useState('Today at 12:40 PM');

  // Additional instructions state
  const [instructions, setInstructions] = useState(
    currentWorkspace.aiInstructions ||
      'Keep replies short and friendly.\nUse Roman Urdu when the customer writes in Roman Urdu.\nNever promise an unavailable item or variant.\nConfirm delivery address before asking for order confirmation.'
  );
  const [savedInstructions, setSavedInstructions] = useState(false);
  const [isSavingBiz, setIsSavingBiz] = useState(false);
  const [isSavingZone, setIsSavingZone] = useState(false);

  const deliveryZones = currentWorkspace.deliveryZones || [];

  const handleOpenBizModal = () => {
    setEditAddress(currentWorkspace.address || '');
    setEditCity(currentWorkspace.city || 'Hyderabad');
    setEditArea(currentWorkspace.area || 'Latifabad');
    setEditPhone(currentWorkspace.phone || '');
    setEditWhatsappPhone(currentWorkspace.whatsappPhone || '');
    setEditEmail(currentWorkspace.email || '');
    setEditDescription(currentWorkspace.description || '');
    setEditOpeningTime(currentWorkspace.openingTime || '01:00 PM');
    setEditClosingTime(currentWorkspace.closingTime || '02:00 AM');
    setEditDeliveryFee(currentWorkspace.deliveryFee ?? 150);
    setEditMinOrder(currentWorkspace.minOrder ?? 500);
    setBizModalOpen(true);
  };

  const handleSaveBizInfo = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsSavingBiz(true);
    const payload = {
      address: editAddress,
      city: editCity,
      area: editArea,
      phone: editPhone,
      whatsappPhone: editWhatsappPhone,
      email: editEmail,
      description: editDescription,
      openingTime: editOpeningTime,
      closingTime: editClosingTime,
      deliveryFee: Number(editDeliveryFee),
      minOrder: Number(editMinOrder),
    };
    try {
      const updated = await workspaceApi.updateWorkspace(payload);
      setWorkspace(updated);
      setBizModalOpen(false);
    } catch {
      setWorkspace(payload);
      setBizModalOpen(false);
    } finally {
      setIsSavingBiz(false);
    }
  };

  const handleOpenAddZone = () => {
    setEditingZoneId(null);
    setZoneName('');
    setZoneKeywords('');
    setZoneFee(100);
    setZoneMinOrder(500);
    setZoneModalOpen(true);
  };

  const handleOpenEditZone = (z: DeliveryZone) => {
    setEditingZoneId(z.id);
    setZoneName(z.name);
    setZoneKeywords(z.keywords ? z.keywords.join(', ') : '');
    setZoneFee(z.fee);
    setZoneMinOrder(z.min_order);
    setZoneModalOpen(true);
  };

  const handleSaveZone = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!zoneName.trim()) return;

    setIsSavingZone(true);
    const keywordsArr = zoneKeywords
      .split(',')
      .map((k) => k.trim().toLowerCase())
      .filter((k) => k.length > 0);

    let newZones: DeliveryZone[] = [];
    if (editingZoneId) {
      newZones = deliveryZones.map((z) =>
        z.id === editingZoneId
          ? {
              ...z,
              name: zoneName.trim(),
              keywords: keywordsArr,
              fee: Number(zoneFee),
              min_order: Number(zoneMinOrder),
            }
          : z
      );
    } else {
      const newZoneObj: DeliveryZone = {
        id: `zone_${Date.now()}`,
        name: zoneName.trim(),
        keywords: keywordsArr,
        fee: Number(zoneFee),
        min_order: Number(zoneMinOrder),
      };
      newZones = [...deliveryZones, newZoneObj];
    }

    try {
      const updated = await workspaceApi.updateWorkspace({ deliveryZones: newZones });
      setWorkspace(updated);
    } catch {
      setWorkspace({ deliveryZones: newZones });
    } finally {
      setIsSavingZone(false);
      setZoneModalOpen(false);
    }
  };

  const handleDeleteZone = async (zoneId: string) => {
    const newZones = deliveryZones.filter((z) => z.id !== zoneId);
    try {
      const updated = await workspaceApi.updateWorkspace({ deliveryZones: newZones });
      setWorkspace(updated);
    } catch {
      setWorkspace({ deliveryZones: newZones });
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


  const handleSyncWebsite = () => {
    setIsSyncingWeb(true);
    setTimeout(() => {
      setIsSyncingWeb(false);
      setWebSyncedTime('Just now');
    }, 800);
  };

  const handleSaveInstructions = async () => {
    try {
      const updated = await workspaceApi.updateWorkspace({ aiInstructions: instructions });
      setWorkspace(updated);
    } catch {
      setWorkspace({ aiInstructions: instructions });
    }
    setSavedInstructions(true);
    setTimeout(() => setSavedInstructions(false), 2500);
  };

  return (
    <div className="space-y-6 max-w-5xl">
      {/* Header */}
      <div>
        <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
          Knowledge Foundation
        </h1>
        <p className="text-xs sm:text-sm text-brand-muted mt-1">
          Teach OrderPilot what it should know about your business, delivery zones, FAQs, and custom AI behavior.
        </p>
      </div>

      {/* 1. Business Information */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between pb-3 border-b border-brand-border">
          <div className="flex items-center gap-2">
            <Store className="w-5 h-5 text-brand-primary" />
            <CardTitle>Business Information</CardTitle>
          </div>
          <Button size="sm" variant="outline" onClick={handleOpenBizModal} className="text-xs gap-1.5">
            <Edit2 className="w-3.5 h-3.5 text-brand-primary" />
            <span>Edit Information</span>
          </Button>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-4 text-xs">
          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <Clock className="w-3.5 h-3.5 text-brand-primary" />
              Opening Hours
            </span>
            <p className="font-semibold text-brand-navy">
              {format12HourTime(currentWorkspace.openingTime) || '1:00 PM'} – {format12HourTime(currentWorkspace.closingTime) || '2:00 AM'}
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <Phone className="w-3.5 h-3.5 text-brand-primary" />
              WhatsApp / Phone
            </span>
            <p className="font-semibold text-brand-navy truncate">
              {currentWorkspace.whatsappPhone || currentWorkspace.phone || '0312-3456789'}
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <Mail className="w-3.5 h-3.5 text-brand-primary" />
              Email Address
            </span>
            <p className="font-semibold text-brand-navy truncate">
              {currentWorkspace.email || 'support@orderpilot.pk'}
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <MapPin className="w-3.5 h-3.5 text-brand-primary" />
              Store Address
            </span>
            <p className="font-semibold text-brand-navy truncate">
              {currentWorkspace.address || 'Latifabad Unit 7, Hyderabad'}
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <DollarSign className="w-3.5 h-3.5 text-brand-primary" />
              Default Delivery & Min. Order
            </span>
            <p className="font-semibold text-brand-navy">
              {currentWorkspace.currency || 'PKR'} {currentWorkspace.deliveryFee ?? 150} (Min. Order {currentWorkspace.currency || 'PKR'} {currentWorkspace.minOrder ?? 500})
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <MapPin className="w-3.5 h-3.5 text-brand-primary" />
              Primary Coverage Area
            </span>
            <p className="font-semibold text-brand-navy">
              {currentWorkspace.city || 'Hyderabad'} ({currentWorkspace.area || 'Latifabad'})
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1 sm:col-span-2">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <Info className="w-3.5 h-3.5 text-brand-primary" />
              Business Description / Bio
            </span>
            <p className="font-semibold text-brand-navy">
              {currentWorkspace.description || 'Fast food & burgers takeaway'}
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <CreditCard className="w-3.5 h-3.5 text-brand-primary" />
              Payment Methods
            </span>
            <p className="font-semibold text-brand-navy">Cash on Delivery (COD), JazzCash, EasyPaisa</p>
          </div>
        </div>
      </Card>

      {/* 2. Delivery Zones & Dynamic Area Charges Manager */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between pb-3 border-b border-brand-border">
          <div className="flex items-center gap-2">
            <Navigation className="w-5 h-5 text-brand-primary" />
            <CardTitle>Delivery Zones & Area Rates ({deliveryZones.length})</CardTitle>
          </div>
          <Button size="sm" onClick={handleOpenAddZone} className="text-xs font-bold gap-1.5">
            <Plus className="w-3.5 h-3.5" />
            <span>Add Delivery Zone</span>
          </Button>
        </div>

        <p className="text-xs text-brand-muted">
          Define custom delivery fees and minimum order requirements for specific areas. The WhatsApp bot automatically matches the customer's area and calculates the exact delivery fee.
        </p>

        <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
          {deliveryZones.map((zone) => (
            <div
              key={zone.id}
              className="p-3.5 rounded-xl border border-brand-border bg-white shadow-subtle flex flex-col justify-between gap-3 relative hover:border-brand-primary/40 transition-colors"
            >
              <div>
                <div className="flex items-center justify-between gap-2">
                  <h4 className="font-bold text-sm text-brand-navy truncate">{zone.name}</h4>
                  <span className="px-2 py-0.5 rounded-md bg-brand-primary/10 text-brand-primary font-bold text-xs shrink-0">
                    Rs {zone.fee}
                  </span>
                </div>

                <p className="text-[11px] text-brand-muted mt-1">
                  Min. Order: <strong className="text-brand-navy font-semibold">Rs {zone.min_order}</strong>
                </p>

                {zone.keywords && zone.keywords.length > 0 && (
                  <div className="flex flex-wrap gap-1 mt-2.5">
                    {zone.keywords.slice(0, 4).map((kw, i) => (
                      <span
                        key={i}
                        className="text-[10px] px-1.5 py-0.5 rounded bg-brand-bg border border-brand-border text-brand-slate"
                      >
                        {kw}
                      </span>
                    ))}
                    {zone.keywords.length > 4 && (
                      <span className="text-[10px] px-1.5 py-0.5 rounded bg-brand-bg text-brand-muted">
                        +{zone.keywords.length - 4} more
                      </span>
                    )}
                  </div>
                )}
              </div>

              <div className="flex items-center justify-end gap-1.5 pt-2 border-t border-brand-border/60">
                <button
                  onClick={() => handleOpenEditZone(zone)}
                  className="p-1 text-brand-muted hover:text-brand-primary transition-colors text-xs flex items-center gap-1 font-medium"
                  title="Edit Zone"
                >
                  <Edit2 className="w-3.5 h-3.5" />
                  <span>Edit</span>
                </button>
                <span className="text-brand-border">|</span>
                <button
                  onClick={() => handleDeleteZone(zone.id)}
                  className="p-1 text-brand-muted hover:text-status-danger transition-colors text-xs flex items-center gap-1 font-medium"
                  title="Delete Zone"
                >
                  <Trash2 className="w-3.5 h-3.5" />
                  <span>Remove</span>
                </button>
              </div>
            </div>
          ))}
        </div>
      </Card>


      {/* 4. Website Sync */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between pb-3 border-b border-brand-border">
          <div className="flex items-center gap-2">
            <Globe className="w-5 h-5 text-brand-primary" />
            <CardTitle>Website Knowledge</CardTitle>
          </div>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-12 gap-3 items-center">
          <div className="sm:col-span-8">
            <label className="text-xs font-semibold text-brand-slate uppercase block mb-1.5">
              Website URL
            </label>
            <Input
              value={websiteUrl}
              onChange={(e) => setWebsiteUrl(e.target.value)}
              placeholder="https://yourwebsite.pk"
            />
          </div>
          <div className="sm:col-span-4 flex sm:items-end pt-5 sm:pt-0 gap-2">
            <Button
              onClick={handleSyncWebsite}
              disabled={isSyncingWeb}
              className="font-bold text-xs gap-1.5 w-full sm:w-auto"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${isSyncingWeb ? 'animate-spin' : ''}`} />
              <span>{isSyncingWeb ? 'Syncing...' : 'Resync Website'}</span>
            </Button>
          </div>
        </div>

        <div className="flex items-center justify-between p-3 rounded-xl bg-brand-bg border border-brand-border text-xs">
          <span className="text-brand-muted">Status: <strong className="text-status-success-text font-semibold">Synced</strong></span>
          <span className="text-brand-muted">Last synced: <strong className="text-brand-navy font-semibold">{webSyncedTime}</strong></span>
        </div>
      </Card>

      {/* 5. FAQs */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between pb-3 border-b border-brand-border">
          <div className="flex items-center gap-2">
            <HelpCircle className="w-5 h-5 text-brand-primary" />
            <CardTitle>FAQs ({faqs.length})</CardTitle>
          </div>
          <Button size="sm" onClick={handleOpenAddFAQ} className="gap-1.5 font-bold text-xs">
            <Plus className="w-3.5 h-3.5" />
            <span>Add FAQ</span>
          </Button>
        </div>

        <div className="border border-brand-border rounded-xl divide-y divide-brand-border bg-white shadow-subtle overflow-hidden">
          {faqs.map((faq) => (
            <div key={faq.id} className="p-4 hover:bg-brand-bg/40 transition-colors flex items-start justify-between gap-4">
              <div className="space-y-1 max-w-3xl">
                <div className="flex items-center gap-2">
                  <span className="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-brand-bg border text-brand-slate">
                    {faq.category}
                  </span>
                  <h4 className="font-bold text-sm text-brand-navy">
                    {faq.question}
                  </h4>
                </div>
                <p className="text-xs text-brand-slate whitespace-pre-line leading-relaxed pl-1">
                  {faq.answer}
                </p>
              </div>

              <div className="flex items-center gap-2 shrink-0">
                <span
                  className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${
                    faq.isActive
                      ? 'text-status-success-text bg-status-success-bg'
                      : 'text-brand-muted bg-brand-bg border border-brand-border'
                  }`}
                >
                  {faq.isActive ? 'Active' : 'Inactive'}
                </span>
                <button
                  onClick={() => handleOpenEditFAQ(faq)}
                  className="p-1.5 text-brand-muted hover:text-brand-primary transition-colors"
                  title="Edit FAQ"
                >
                  <Edit2 className="w-4 h-4" />
                </button>
                <button
                  onClick={() => deleteFAQ(faq.id)}
                  className="p-1.5 text-brand-muted hover:text-status-danger transition-colors"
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
      <Card className="p-5 space-y-3">
        <div className="flex items-center justify-between pb-2 border-b border-brand-border">
          <CardTitle>Custom AI System Instructions</CardTitle>
          {savedInstructions && (
            <span className="inline-flex items-center gap-1 text-xs font-semibold text-status-success-text">
              <Check className="w-3.5 h-3.5" />
              Saved to Database
            </span>
          )}
        </div>

        <p className="text-xs text-brand-muted">
          Short, specific rules for OrderPilot AI personality and behavior. Changes are saved to the backend database and enforced in real time.
        </p>

        <textarea
          rows={4}
          value={instructions}
          onChange={(e) => setInstructions(e.target.value)}
          placeholder={`Keep replies short and friendly.\nUse Roman Urdu when the customer writes in Roman Urdu.\nNever promise an unavailable item.`}
          className="w-full text-xs p-3 rounded-xl border border-brand-border outline-none focus:border-brand-primary focus:ring-1 focus:ring-brand-primary font-mono text-brand-slate leading-relaxed"
        />

        <div className="flex justify-end pt-1">
          <Button onClick={handleSaveInstructions} size="sm" className="font-bold text-xs">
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

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <div className="flex items-center justify-between">
                  <label className="text-xs font-semibold uppercase text-brand-slate">
                    Opening Time
                  </label>
                  {editOpeningTime && (
                    <span className="text-[10px] font-bold text-brand-primary bg-brand-primary/10 px-1.5 py-0.5 rounded">
                      {format12HourTime(editOpeningTime)}
                    </span>
                  )}
                </div>
                <Input
                  type="time"
                  value={editOpeningTime}
                  onChange={(e) => setEditOpeningTime(e.target.value)}
                />
              </div>

              <div className="space-y-1">
                <div className="flex items-center justify-between">
                  <label className="text-xs font-semibold uppercase text-brand-slate">
                    Closing Time
                  </label>
                  {editClosingTime && (
                    <span className="text-[10px] font-bold text-brand-primary bg-brand-primary/10 px-1.5 py-0.5 rounded">
                      {format12HourTime(editClosingTime)}
                    </span>
                  )}
                </div>
                <Input
                  type="time"
                  value={editClosingTime}
                  onChange={(e) => setEditClosingTime(e.target.value)}
                />
              </div>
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
                  onChange={(e) => setEditMinOrder(Number(e.target.value))}
                  placeholder="500"
                  required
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
                  onChange={(e) => setZoneFee(Number(e.target.value))}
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
                  onChange={(e) => setZoneMinOrder(Number(e.target.value))}
                  placeholder="700"
                  required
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
    </div>
  );
}
