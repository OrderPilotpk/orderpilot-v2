import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { useKnowledge } from '../../hooks/useKnowledge';
import { Button } from '../../components/ui/button';
import { ConfirmModal } from '../../components/ui/confirm-modal';
import { Input } from '../../components/ui/input';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Plus, Trash2, RefreshCw, Edit2 } from 'lucide-react';

import { useWorkspaceStore } from '../../store/workspace.store';
import { workspaceApi } from '../../api/workspace.api';
import { FAQItem } from '../../types';
import { format12HourTime } from '../../lib/utils';
import { useInAppShell } from '../../components/layout/appShellContext';

const sectionClass = 'space-y-4 rounded-xl border border-line bg-paper p-5';
const sectionHeadClass = 'flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between';
const labelClass = 'mb-1.5 block text-sm font-medium text-ink';
const fieldClass =
  'w-full rounded-lg border border-line-strong bg-paper px-3 text-base text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30 disabled:cursor-not-allowed disabled:bg-counter';
const iconButtonClass =
  'inline-flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-counter hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent';
const linkButtonClass =
  'inline-flex min-h-[44px] items-center rounded text-sm font-medium text-accent hover:text-accent-strong hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent';

export function KnowledgePage() {
  const inAppShell = useInAppShell();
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
      setBizError('Enter a delivery fee. Use 0 for free delivery.');
      toast.error('Enter a delivery fee. Use 0 for free delivery.');
      return;
    }
    const parsedDeliveryFee = Number(editDeliveryFee);
    if (isNaN(parsedDeliveryFee) || parsedDeliveryFee < 0) {
      setBizError('Enter a delivery fee of 0 or more.');
      toast.error('Enter a delivery fee of 0 or more.');
      return;
    }

    let parsedMinOrder: number | null = null;
    if (editMinOrder !== '' && editMinOrder !== null && editMinOrder !== undefined) {
      const numMin = Number(editMinOrder);
      if (isNaN(numMin) || numMin < 0) {
        setBizError('Enter a minimum order of 0 or more, or leave it empty.');
        toast.error('Enter a minimum order of 0 or more, or leave it empty.');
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
      toast.success('Business details saved.');
      setBizModalOpen(false);
    } catch (err: any) {
      const errMessage = err?.message || 'The business details were not saved. Try again.';
      setBizError(errMessage);
      toast.error(errMessage);
    } finally {
      setIsSavingBiz(false);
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
    const base = 'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium';
    switch (status) {
      case 'processing':
      case 'indexing':
        return (
          <span className={`${base} bg-counter text-ink`}>
            <RefreshCw className="h-3 w-3 animate-spin motion-reduce:animate-none" aria-hidden="true" />
            Reading the page
          </span>
        );
      case 'completed':
      case 'ready':
        return <span className={`${base} bg-success-soft text-success`}>Ready</span>;
      case 'failed':
        return <span className={`${base} bg-danger-soft text-danger`}>Failed</span>;
      case 'idle':
        return <span className={`${base} bg-counter text-ink-muted`}>Idle</span>;
      case 'pending':
      default:
        return <span className={`${base} bg-warning-soft text-warning`}>Waiting</span>;
    }
  };

  const requestErrorMessage = (error: unknown, resource: string) => {
    const status = (error as { status?: number } | null)?.status;
    if (status === 403) return `You do not have access to ${resource} in this workspace.`;
    if (status && status >= 500) return `${resource} could not be loaded because of a server error. Try again in a moment.`;
    return `${resource} could not be loaded. Check the connection and try again.`;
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
      setInstructionsError(err?.message || 'The instructions were not saved. Try again.');
    }
  };

  const currency = currentWorkspace.currency || 'PKR';
  const paymentMethods = (() => {
    const ps = currentWorkspace.paymentSettings;
    if (!ps) return '';
    const methods: string[] = [];
    if (ps.cod_enabled) methods.push('Cash on delivery');
    if (ps.jazzcash?.enabled) methods.push('JazzCash');
    if (ps.easypaisa?.enabled) methods.push('EasyPaisa');
    if (ps.bank_transfer?.enabled) methods.push('Bank transfer');
    return methods.join(', ');
  })();
  const notSet = <span className="text-ink-muted">Not set</span>;
  const businessRows: Array<{ label: string; value: React.ReactNode; action?: React.ReactNode }> = [
    {
      label: 'Opening hours',
      value:
        currentWorkspace.openingTime && currentWorkspace.closingTime
          ? `${format12HourTime(currentWorkspace.openingTime)} – ${format12HourTime(currentWorkspace.closingTime)}`
          : notSet,
      action: (
        <button type="button" onClick={() => navigate('/settings?tab=profile')} className={linkButtonClass}>
          Change in Settings
        </button>
      ),
    },
    { label: 'WhatsApp or phone', value: currentWorkspace.whatsappPhone || currentWorkspace.phone || notSet },
    { label: 'Email', value: currentWorkspace.email || notSet },
    { label: 'Address', value: currentWorkspace.address || notSet },
    {
      label: 'City and area',
      value: currentWorkspace.city ? `${currentWorkspace.city}${currentWorkspace.area ? `, ${currentWorkspace.area}` : ''}` : notSet,
    },
    {
      label: 'Delivery fee',
      value:
        currentWorkspace.deliveryFee != null
          ? `${currency} ${currentWorkspace.deliveryFee}${currentWorkspace.minOrder != null ? ` · minimum order ${currency} ${currentWorkspace.minOrder}` : ''}`
          : notSet,
    },
    { label: 'Payment methods', value: paymentMethods || notSet },
    { label: 'Description', value: currentWorkspace.description || notSet },
  ];
  const formatWhen = (value?: string | null) => (value ? new Date(value).toLocaleString() : 'Never');

  return (
    <div className={inAppShell ? 'max-w-5xl space-y-4' : 'max-w-5xl space-y-6'}>
      {!inAppShell && (
        <header>
          <h1 className="text-2xl font-semibold text-ink">Knowledge</h1>
          <p className="mt-1 text-base text-ink-muted">
            What the WhatsApp assistant knows when it answers customers: your business details, one web page and your FAQs. Delivery areas and
            rates are set in{' '}
            <button type="button" onClick={() => navigate('/settings?tab=profile')} className={linkButtonClass}>
              Settings
            </button>
            .
          </p>
        </header>
      )}

      {isRestaurant && (
        <section className={sectionClass} aria-labelledby="knowledge-business-title">
          <div className={sectionHeadClass}>
            <div>
              <h2 id="knowledge-business-title" className="text-lg font-semibold text-ink">Business details</h2>
              <p className="text-sm text-ink-muted">The assistant quotes these exactly.</p>
            </div>
            {canMutate && (
              <Button type="button" variant="outline" onClick={handleOpenBizModal} className="h-11 w-full gap-2 sm:w-auto">
                <Edit2 className="h-4 w-4" aria-hidden="true" />
                Edit details
              </Button>
            )}
          </div>
          <dl className="divide-y divide-line">
            {businessRows.map((row) => (
              <div key={row.label} className="grid grid-cols-1 gap-x-6 gap-y-0.5 py-3 sm:grid-cols-[12rem_minmax(0,1fr)_auto] sm:items-center">
                <dt className="text-sm text-ink-muted">{row.label}</dt>
                <dd className="break-words text-base text-ink">{row.value}</dd>
                {row.action ? <dd>{row.action}</dd> : <dd className="hidden sm:block" />}
              </div>
            ))}
          </dl>
        </section>
      )}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <section className={sectionClass} aria-labelledby="knowledge-web-title">
          <div className={sectionHeadClass}>
            <div>
              <h2 id="knowledge-web-title" className="text-lg font-semibold text-ink">Web page</h2>
              <p className="text-sm text-ink-muted">One public page, such as your menu or about page, that the assistant may read from.</p>
            </div>
          </div>

          {sourcesError && (
            <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger">
              {requestErrorMessage(sourcesError, 'Knowledge sources')}
            </p>
          )}
          {isLoadingSources && <p className="text-sm text-ink-muted">Loading sources…</p>}
          {!sourcesError && !isLoadingSources && sources.length === 0 && (
            <p className="text-sm text-ink-muted" data-testid="knowledge-sources-empty">No web page added yet.</p>
          )}

          {sources.length > 0 && (
            <ul className="divide-y divide-line rounded-lg border border-line">
              {sources.map((source) => (
                <li key={source.id} className="space-y-2 p-4">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="text-base font-medium text-ink">{source.title || source.name}</p>
                      <p className="break-all text-sm text-ink-muted">{source.url || 'Added by hand'}</p>
                    </div>
                    <div className="flex items-center gap-1">
                      {renderStatusBadge(source.indexing_status || source.status)}
                      {canMutate && (
                        <button type="button" onClick={() => resyncSource(source.id)} className={iconButtonClass} aria-label={`Read ${source.title || source.name || 'this page'} again`}>
                          <RefreshCw className="h-4 w-4" aria-hidden="true" />
                        </button>
                      )}
                      {canMutate && (
                        <button type="button" onClick={() => setSourceToDelete(source)} className={iconButtonClass} aria-label={`Delete ${source.title || source.name || 'this source'}`}>
                          <Trash2 className="h-4 w-4" aria-hidden="true" />
                        </button>
                      )}
                    </div>
                  </div>
                  <dl className="grid grid-cols-2 gap-x-4 gap-y-1 text-sm sm:grid-cols-3">
                    <div><dt className="text-ink-muted">Used in replies</dt><dd className="text-ink">{source.serving_status || 'unavailable'}</dd></div>
                    <div><dt className="text-ink-muted">Sections read</dt><dd className="tabular-nums text-ink">{source.active_chunk_count ?? 0}</dd></div>
                    <div><dt className="text-ink-muted">Searchable sections</dt><dd className="tabular-nums text-ink">{source.compatible_searchable_chunk_count ?? 0}</dd></div>
                    <div><dt className="text-ink-muted">Last read</dt><dd className="text-ink">{formatWhen(source.last_successful_index_at)}</dd></div>
                    <div><dt className="text-ink-muted">Last attempt</dt><dd className="text-ink">{formatWhen(source.last_attempt_at)}</dd></div>
                  </dl>
                  {source.last_error && <p className="text-sm text-danger">Last attempt failed: {source.last_error}</p>}
                </li>
              ))}
            </ul>
          )}

          <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
            <div className="flex-1">
              <label htmlFor="knowledge-web-url" className={labelClass}>Public web page address</label>
              <Input
                id="knowledge-web-url"
                value={websiteUrl}
                onChange={(e) => setWebsiteUrl(e.target.value)}
                placeholder="https://example.com/menu"
                className="h-11 text-base"
              />
            </div>
            <Button
              onClick={handleSyncWebsite}
              disabled={!canMutate || isSyncingWebsite || websiteSource?.indexing_status === 'processing'}
              className="h-11 w-full gap-2 sm:w-auto"
            >
              {(isSyncingWebsite || websiteSource?.indexing_status === 'processing') && (
                <RefreshCw className="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              )}
              {isSyncingWebsite || websiteSource?.indexing_status === 'processing' ? 'Reading the page…' : websiteSource ? 'Read the page again' : 'Add web page'}
            </Button>
          </div>
          {websiteSource?.last_error && <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger">{websiteSource.last_error}</p>}
        </section>

        <section className={sectionClass} aria-labelledby="knowledge-instructions-title">
          <div className={sectionHeadClass}>
            <div>
              <h2 id="knowledge-instructions-title" className="text-lg font-semibold text-ink">Instructions for the assistant</h2>
              <p id="knowledge-instructions-help" className="text-sm text-ink-muted">Short rules it follows in every reply, such as tone and language.</p>
            </div>
            <span role="status" className="text-sm font-medium text-success">{savedInstructions ? 'Saved' : ''}</span>
          </div>
          <textarea
            rows={4}
            value={instructions}
            disabled={!canMutate}
            onChange={(e) => setInstructions(e.target.value)}
            aria-labelledby="knowledge-instructions-title"
            aria-describedby="knowledge-instructions-help"
            placeholder={`Keep replies short and friendly.\nUse Roman Urdu when the customer writes in Roman Urdu.\nNever promise an unavailable item.`}
            className={`${fieldClass} resize-y py-2.5`}
          />
          {instructionsError && <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger">{instructionsError}</p>}
          <div className="flex justify-end">
            <Button type="button" onClick={handleSaveInstructions} disabled={!canMutate} className="h-11 w-full sm:w-auto">
              Save instructions
            </Button>
          </div>
        </section>
      </div>

      <section className={sectionClass} aria-labelledby="knowledge-faq-title">
        <div className={sectionHeadClass}>
          <div>
            <h2 id="knowledge-faq-title" className="text-lg font-semibold text-ink">
              FAQs <span className="font-normal text-ink-muted">({faqs.length})</span>
            </h2>
            <p className="text-sm text-ink-muted">Questions customers ask often, with the answer you want given.</p>
          </div>
          {canMutate && (
            <Button type="button" onClick={handleOpenAddFAQ} className="h-11 w-full gap-2 sm:w-auto">
              <Plus className="h-4 w-4" aria-hidden="true" />
              Add FAQ
            </Button>
          )}
        </div>

        {faqsError && <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger">{requestErrorMessage(faqsError, 'FAQs')}</p>}
        {isLoadingFaqs && <p className="text-sm text-ink-muted">Loading FAQs…</p>}
        {!faqsError && !isLoadingFaqs && faqs.length === 0 && (
          <p className="rounded-lg border border-line p-4 text-sm text-ink-muted" data-testid="knowledge-faqs-empty">
            No FAQs yet. Start with the questions you answer every day, such as delivery areas, timings or payment.
          </p>
        )}

        {faqs.length > 0 && (
          <ul className="divide-y divide-line rounded-lg border border-line">
            {faqs.map((faq) => (
              <li key={faq.id} className="flex items-start justify-between gap-3 p-4">
                <div className="min-w-0 space-y-1">
                  <p className="text-sm text-ink-muted">
                    {faq.category}
                    {' · '}
                    <span className={faq.isActive ? 'text-success' : 'text-ink-muted'}>{faq.isActive ? 'Active' : 'Hidden from the assistant'}</span>
                  </p>
                  <h3 className="text-base font-medium text-ink">{faq.question}</h3>
                  <p className="whitespace-pre-line text-sm text-ink-muted">{faq.answer}</p>
                </div>
                {canMutate && (
                  <div className="flex shrink-0 items-center">
                    <button type="button" onClick={() => handleOpenEditFAQ(faq)} className={iconButtonClass} aria-label={`Edit FAQ: ${faq.question}`}>
                      <Edit2 className="h-4 w-4" aria-hidden="true" />
                    </button>
                    <button type="button" onClick={() => setFaqToDelete(faq)} className={iconButtonClass} aria-label={`Delete FAQ: ${faq.question}`}>
                      <Trash2 className="h-4 w-4" aria-hidden="true" />
                    </button>
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
      </section>

      <Dialog open={bizModalOpen} onOpenChange={setBizModalOpen}>
        <DialogContent className="max-h-[90vh] max-w-md overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Edit business details</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSaveBizInfo} className="space-y-4">
            {bizError && <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger">{bizError}</p>}
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div>
                <label htmlFor="biz-whatsapp" className={labelClass}>WhatsApp number</label>
                <Input id="biz-whatsapp" value={editWhatsappPhone} onChange={(e) => setEditWhatsappPhone(e.target.value)} placeholder="+92 312 3456789" className="h-11 text-base" />
              </div>
              <div>
                <label htmlFor="biz-phone" className={labelClass}>Contact phone</label>
                <Input id="biz-phone" value={editPhone} onChange={(e) => setEditPhone(e.target.value)} placeholder="+92 312 3456789" className="h-11 text-base" />
              </div>
            </div>

            <div>
              <label htmlFor="biz-email" className={labelClass}>Email</label>
              <Input id="biz-email" type="email" value={editEmail} disabled readOnly aria-describedby="biz-email-help" className="h-11 cursor-not-allowed bg-counter text-base text-ink-muted" />
              <p id="biz-email-help" className="mt-1 text-sm text-ink-muted">This is your login email and cannot be changed here.</p>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-line bg-counter p-3 text-sm text-ink">
              <span>Opening hours are set in Settings, Business profile.</span>
              <button
                type="button"
                onClick={() => {
                  setBizModalOpen(false);
                  navigate('/settings?tab=profile');
                }}
                className={linkButtonClass}
              >
                Open Settings
              </button>
            </div>

            <div>
              <label htmlFor="biz-description" className={labelClass}>Description</label>
              <textarea
                id="biz-description"
                rows={2}
                value={editDescription}
                onChange={(e) => setEditDescription(e.target.value)}
                placeholder="What you serve, in one or two lines"
                className={`${fieldClass} resize-y py-2.5`}
              />
            </div>

            <div>
              <label htmlFor="biz-address" className={labelClass}>Address (required)</label>
              <Input id="biz-address" value={editAddress} onChange={(e) => setEditAddress(e.target.value)} placeholder="Latifabad Unit 7, Main Commercial Road" required className="h-11 text-base" />
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div>
                <label htmlFor="biz-city" className={labelClass}>City (required)</label>
                <Input id="biz-city" value={editCity} onChange={(e) => setEditCity(e.target.value)} placeholder="Hyderabad" required className="h-11 text-base" />
              </div>
              <div>
                <label htmlFor="biz-area" className={labelClass}>Main area (required)</label>
                <Input id="biz-area" value={editArea} onChange={(e) => setEditArea(e.target.value)} placeholder="Latifabad" required className="h-11 text-base" />
              </div>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div>
                <label htmlFor="biz-delivery-fee" className={labelClass}>Delivery fee, {currency} (required)</label>
                <Input id="biz-delivery-fee" type="number" inputMode="numeric" value={editDeliveryFee} onChange={(e) => setEditDeliveryFee(Number(e.target.value))} placeholder="150" required className="h-11 text-base tabular-nums" />
              </div>
              <div>
                <label htmlFor="biz-min-order" className={labelClass}>Minimum order, {currency}</label>
                <Input
                  id="biz-min-order"
                  type="number"
                  inputMode="numeric"
                  value={editMinOrder}
                  onChange={(e) => setEditMinOrder(e.target.value === '' ? '' : Number(e.target.value))}
                  placeholder="500 (Optional)"
                  className="h-11 text-base tabular-nums"
                />
              </div>
            </div>

            <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
              <Button type="button" variant="outline" onClick={() => setBizModalOpen(false)} className="h-11">
                Cancel
              </Button>
              <Button type="submit" disabled={isSavingBiz} className="h-11">
                {isSavingBiz ? 'Saving…' : 'Save details'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={faqModalOpen} onOpenChange={setFaqModalOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>{editingFaqId ? 'Edit FAQ' : 'Add FAQ'}</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSaveFAQ} className="space-y-4">
            <div>
              <label htmlFor="faq-category" className={labelClass}>Topic</label>
              <select id="faq-category" value={newCategory} onChange={(e) => setNewCategory(e.target.value)} className={`${fieldClass} h-11`}>
                <option value="Delivery">Delivery and areas</option>
                <option value="Timing">Opening and closing times</option>
                <option value="Payment">Payment (COD, JazzCash)</option>
                <option value="Food & Taste">Food and taste</option>
                <option value="General">General</option>
              </select>
            </div>

            <div>
              <label htmlFor="faq-question" className={labelClass}>Question (required)</label>
              <Input id="faq-question" value={newQuestion} onChange={(e) => setNewQuestion(e.target.value)} placeholder="Do you deliver in Latifabad Unit 7?" required className="h-11 text-base" />
            </div>

            <div>
              <label htmlFor="faq-answer" className={labelClass}>Answer (required)</label>
              <textarea
                id="faq-answer"
                rows={3}
                value={newAnswer}
                onChange={(e) => setNewAnswer(e.target.value)}
                placeholder="Yes. Delivery to Latifabad is PKR 100."
                className={`${fieldClass} resize-y py-2.5`}
                required
              />
            </div>

            <label htmlFor="faq-is-active" className="flex min-h-[44px] cursor-pointer items-center gap-3 text-base text-ink">
              <input
                type="checkbox"
                id="faq-is-active"
                checked={newIsActive}
                onChange={(e) => setNewIsActive(e.target.checked)}
                className="h-5 w-5 cursor-pointer accent-accent"
              />
              The assistant may use this answer
            </label>

            <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
              <Button type="button" variant="outline" onClick={() => setFaqModalOpen(false)} className="h-11">
                Cancel
              </Button>
              <Button type="submit" className="h-11">
                {editingFaqId ? 'Save FAQ' : 'Add FAQ'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <ConfirmModal
        isOpen={Boolean(faqToDelete)}
        onClose={() => setFaqToDelete(null)}
        onConfirm={async () => {
          if (faqToDelete) await deleteFAQ(faqToDelete.id);
          setFaqToDelete(null);
        }}
        title="Delete FAQ?"
        description="The assistant stops using this answer. This cannot be undone."
        confirmText="Delete FAQ"
      />

      <ConfirmModal
        isOpen={Boolean(sourceToDelete)}
        onClose={() => setSourceToDelete(null)}
        onConfirm={async () => {
          if (sourceToDelete) await deleteSource(sourceToDelete.id);
          setSourceToDelete(null);
        }}
        title="Delete this web page?"
        description="This removes the page and everything read from it, including FAQs that came from it."
        confirmText="Delete page"
      />
    </div>
  );
}
