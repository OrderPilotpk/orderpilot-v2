import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useCustomerDetail } from '../../hooks/useCustomers';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { StatusBadge } from '../../components/shared/StatusBadge';
import { cn, formatPKR } from '../../lib/utils';
import { MessageSquare, Check, Copy, Edit2, AlertCircle, Loader2, Phone } from 'lucide-react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';
import { getCustomerContextAdapter } from '../../verticals/adapters/customerContextAdapter';

/** Vertical labels are stored in title case; the drawer shows them in sentence case. */
const sentenceCase = (label: string) => (label ? label.charAt(0) + label.slice(1).toLowerCase() : label);

export function CustomerDetailDrawer() {
  const navigate = useNavigate();
  const { customerDetailOpen, selectedCustomerId, closeCustomerDetail, openOrderDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const config = getVerticalConfig(currentWorkspace.vertical);
  const adapter = getCustomerContextAdapter(currentWorkspace.vertical);
  const isRestaurant = currentWorkspace.vertical === 'restaurant';

  const {
    customer,
    isLoading,
    isError,
    error,
    updateCustomer,
    updateNotes,
    isUpdating,
  } = useCustomerDetail(selectedCustomerId, {
    enabled: customerDetailOpen && !!selectedCustomerId,
  });

  const [notes, setNotes] = useState('');
  const [savedNotes, setSavedNotes] = useState(false);
  const [copied, setCopied] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);

  // Profile editing state
  const [isEditingProfile, setIsEditingProfile] = useState(false);
  const [editName, setEditName] = useState('');
  const [editPhone, setEditPhone] = useState('');
  const [editEmail, setEditEmail] = useState('');
  const [editArea, setEditArea] = useState('');
  const [editAddress, setEditAddress] = useState('');

  const resetProfileDraft = () => {
    if (customer) {
      setEditName(customer.name || '');
      setEditPhone(customer.phone || '');
      setEditEmail(customer.email || '');
      setEditArea(customer.area || '');
      setEditAddress(customer.address || '');
    } else {
      setEditName('');
      setEditPhone('');
      setEditEmail('');
      setEditArea('');
      setEditAddress('');
    }
    setIsEditingProfile(false);
    setSaveError(null);
  };

  // Sync state whenever selected customer ID or customer payload changes
  useEffect(() => {
    if (customer && customer.id === selectedCustomerId) {
      setNotes(customer.notes || '');
      setEditName(customer.name || '');
      setEditPhone(customer.phone || '');
      setEditEmail(customer.email || '');
      setEditArea(customer.area || '');
      setEditAddress(customer.address || '');
      setIsEditingProfile(false);
      setSaveError(null);
    } else if (!customerDetailOpen) {
      setNotes('');
      setEditName('');
      setEditPhone('');
      setEditEmail('');
      setEditArea('');
      setEditAddress('');
      setIsEditingProfile(false);
      setSaveError(null);
    }
  }, [customer?.id, customerDetailOpen, selectedCustomerId]);

  if (!customerDetailOpen || !selectedCustomerId) return null;

  const handleSaveNotes = async () => {
    if (isUpdating) return;
    setSaveError(null);
    try {
      await updateNotes(notes);
      setSavedNotes(true);
      setTimeout(() => setSavedNotes(false), 2000);
    } catch (err: any) {
      setSaveError(err?.message || 'The notes were not saved. Try again.');
    }
  };

  const handleSaveProfile = async () => {
    if (isUpdating) return;
    setSaveError(null);
    try {
      const updated = await updateCustomer({
        name: editName,
        phone: editPhone || null,
        email: editEmail || null,
        delivery_area: editArea || null,
        delivery_address: editAddress || null,
      });
      if (updated) {
        setEditName(updated.name || '');
        setEditPhone(updated.phone || '');
        setEditEmail(updated.email || '');
        setEditArea(updated.area || '');
        setEditAddress(updated.address || '');
      }
      setIsEditingProfile(false);
      setSavedNotes(true);
      setTimeout(() => setSavedNotes(false), 2000);
    } catch (err: any) {
      setSaveError(err?.message || 'The changes were not saved. Try again.');
    }
  };

  const handleCopyPhone = async () => {
    if (!customer?.phone) return;
    try {
      await navigator.clipboard.writeText(customer.phone);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      setSaveError('The phone number could not be copied. Select it and copy it by hand.');
    }
  };

  const inputClass =
    'h-11 w-full rounded-lg border border-line-strong bg-paper px-3 text-base text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30';
  const actionClass =
    'inline-flex h-11 items-center justify-center gap-2 rounded-lg border border-line-strong bg-paper px-3.5 text-sm font-medium text-ink hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent disabled:cursor-not-allowed disabled:opacity-50';

  return (
    <Sheet open={customerDetailOpen} onOpenChange={(open) => !open && closeCustomerDetail()}>
      <SheetContent side="right" className="w-full overflow-y-auto p-0 sm:max-w-lg">
        {isLoading && !customer ? (
          <div className="flex flex-col items-center justify-center gap-3 p-12" role="status">
            <SheetTitle className="sr-only">Customer</SheetTitle>
            <Loader2 className="h-6 w-6 animate-spin text-ink-muted" aria-hidden="true" />
            <p className="text-sm text-ink-muted">Loading customer…</p>
          </div>
        ) : isError && !customer ? (
          <div className="space-y-4 p-8 text-center" role="alert">
            <div>
              <SheetTitle className="text-base font-semibold text-ink">This customer could not be loaded</SheetTitle>
              <p className="mt-1 text-sm text-ink-muted">{(error as Error)?.message || 'Check the connection and try again.'}</p>
            </div>
            <Button variant="outline" onClick={closeCustomerDetail} className="h-11">
              Close
            </Button>
          </div>
        ) : customer ? (
          <>
            <header className="border-b border-line px-5 pb-5 pt-6 pr-14">
              <div className="flex items-center gap-2">
                <SheetTitle className="text-xl font-semibold text-ink">{customer.name}</SheetTitle>
                {customer.isVip && <span className="rounded-full bg-warning-soft px-2 py-0.5 text-xs font-medium text-warning">VIP</span>}
              </div>
              <SheetDescription className="mt-0.5 text-base tabular-nums text-ink-muted">
                {customer.phone || 'No phone number saved'}
              </SheetDescription>

              <div className="mt-4 flex flex-wrap gap-2">
                {customer.phone && (
                  <a href={`tel:${customer.phone}`} className={actionClass} aria-label={`Call ${customer.name}`}>
                    <Phone className="h-4 w-4" aria-hidden="true" />
                    Call
                  </a>
                )}
                {customer.phone && (
                  <button type="button" onClick={handleCopyPhone} className={actionClass} aria-label={copied ? `Copied number for ${customer.name}` : `Copy number for ${customer.name}`}>
                    {copied ? <Check className="h-4 w-4 text-success" aria-hidden="true" /> : <Copy className="h-4 w-4" aria-hidden="true" />}
                    {copied ? 'Copied' : 'Copy number'}
                  </button>
                )}
                {customer.hasConversation ? (
                  <button
                    type="button"
                    onClick={() => {
                      closeCustomerDetail();
                      const url = customer.conversationId
                        ? `/inbox?customer=${customer.id}&conversation=${customer.conversationId}`
                        : `/inbox?customer=${customer.id}`;
                      navigate(url);
                    }}
                    className={actionClass}
                  >
                    <MessageSquare className="h-4 w-4" aria-hidden="true" />
                    Open chat
                  </button>
                ) : (
                  <span className="inline-flex h-11 items-center px-1 text-sm text-ink-muted">No WhatsApp chat yet</span>
                )}
                <button
                  type="button"
                  onClick={() => {
                    if (isEditingProfile) {
                      resetProfileDraft();
                    } else {
                      setIsEditingProfile(true);
                    }
                  }}
                  aria-expanded={isEditingProfile}
                  className={actionClass}
                >
                  <Edit2 className="h-4 w-4" aria-hidden="true" />
                  {isEditingProfile ? 'Cancel' : 'Edit details'}
                </button>
              </div>
              <p className="sr-only" role="status" aria-live="polite">{copied ? 'Phone number copied.' : ''}</p>
            </header>

            <div className="space-y-6 p-5">
              {saveError && (
                <div role="alert" className="flex items-start gap-2 rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger">
                  <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                  <span>{saveError}</span>
                </div>
              )}

              {isEditingProfile && (
                <form
                  className="space-y-4 rounded-xl border border-line-strong bg-paper p-4"
                  aria-labelledby="customer-edit-title"
                  onSubmit={(e) => {
                    e.preventDefault();
                    void handleSaveProfile();
                  }}
                >
                  <h3 id="customer-edit-title" className="text-base font-semibold text-ink">Edit customer details</h3>
                  <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                      <label htmlFor="customer-edit-name" className="mb-1.5 block text-sm font-medium text-ink">Name (required)</label>
                      <input id="customer-edit-name" type="text" value={editName} onChange={(e) => setEditName(e.target.value)} className={inputClass} />
                    </div>
                    <div>
                      <label htmlFor="customer-edit-phone" className="mb-1.5 block text-sm font-medium text-ink">Phone</label>
                      <input id="customer-edit-phone" type="tel" value={editPhone} onChange={(e) => setEditPhone(e.target.value)} placeholder="+923001234567" className={cn(inputClass, 'tabular-nums')} />
                    </div>
                    <div>
                      <label htmlFor="customer-edit-email" className="mb-1.5 block text-sm font-medium text-ink">Email</label>
                      <input id="customer-edit-email" type="email" value={editEmail} onChange={(e) => setEditEmail(e.target.value)} placeholder="name@example.com" className={inputClass} />
                    </div>
                    <div>
                      <label htmlFor="customer-edit-area" className="mb-1.5 block text-sm font-medium text-ink">Area</label>
                      <input id="customer-edit-area" type="text" value={editArea} onChange={(e) => setEditArea(e.target.value)} placeholder="Clifton Block 4" className={inputClass} />
                    </div>
                    <div className="sm:col-span-2">
                      <label htmlFor="customer-edit-address" className="mb-1.5 block text-sm font-medium text-ink">Delivery address</label>
                      <textarea
                        id="customer-edit-address"
                        rows={2}
                        value={editAddress}
                        onChange={(e) => setEditAddress(e.target.value)}
                        placeholder="Street, building, flat, landmark"
                        className={cn(inputClass, 'h-auto resize-none py-2.5')}
                      />
                    </div>
                  </div>
                  <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <Button type="button" variant="outline" disabled={isUpdating} onClick={resetProfileDraft} className="h-11">
                      Cancel
                    </Button>
                    <Button type="submit" disabled={isUpdating || !editName.trim()} className="h-11">
                      {isUpdating ? 'Saving…' : 'Save changes'}
                    </Button>
                  </div>
                </form>
              )}

              {isRestaurant ? (
                <dl className="grid grid-cols-2 divide-x divide-line rounded-xl border border-line">
                  <div className="p-4">
                    <dt className="text-sm text-ink-muted">Total spent</dt>
                    <dd className="mt-0.5 text-lg font-semibold tabular-nums text-ink">{formatPKR(customer.totalSpent)}</dd>
                  </div>
                  <div className="p-4">
                    <dt className="text-sm text-ink-muted">Completed {config.terminology.operationsLabel.toLowerCase()}</dt>
                    <dd className="mt-0.5 text-lg font-semibold tabular-nums text-ink">{customer.totalOrders}</dd>
                  </div>
                </dl>
              ) : null}

              {adapter.renderDrawerContext?.(customer)}

              <section aria-labelledby="customer-location-title">
                <h3 id="customer-location-title" className="text-base font-semibold text-ink">{sentenceCase(adapter.locationLabel)}</h3>
                <p className="mt-1 text-base text-ink">{customer.area || <span className="text-ink-muted">No area saved</span>}</p>
                <p className="text-sm text-ink-muted">{customer.address || 'No address saved'}</p>
              </section>

              <section aria-labelledby="customer-notes-title" className="space-y-2">
                <div className="flex items-center justify-between gap-3">
                  <h3 id="customer-notes-title" className="text-base font-semibold text-ink">Staff notes</h3>
                  <span role="status" className="text-sm font-medium text-success">{savedNotes ? 'Saved' : ''}</span>
                </div>
                <p id="customer-notes-help" className="text-sm text-ink-muted">Only your team sees these. The assistant does not send them to the customer.</p>
                <textarea
                  id="customer-notes"
                  aria-labelledby="customer-notes-title"
                  aria-describedby="customer-notes-help"
                  rows={3}
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  placeholder={adapter.notesPlaceholder}
                  className={cn(inputClass, 'h-auto resize-none py-2.5')}
                />
                <div className="flex justify-end">
                  <Button variant="outline" disabled={isUpdating} onClick={handleSaveNotes} className="h-11">
                    {isUpdating ? 'Saving…' : 'Save notes'}
                  </Button>
                </div>
              </section>

              {isRestaurant ? (
                <section aria-labelledby="customer-orders-title">
                  <h3 id="customer-orders-title" className="text-base font-semibold text-ink">
                    Recent {config.terminology.operationsLabel.toLowerCase()} <span className="font-normal text-ink-muted">({customer.recentOrders?.length || 0})</span>
                  </h3>
                  {!customer.recentOrders || customer.recentOrders.length === 0 ? (
                    <p className="mt-2 rounded-xl border border-line p-4 text-sm text-ink-muted">No orders from this customer yet.</p>
                  ) : (
                    <ul className="mt-2 space-y-2" data-testid="customer-recent-orders">
                      {customer.recentOrders.map((ord) => (
                        <li key={ord.id}>
                          <button
                            type="button"
                            onClick={() => {
                              closeCustomerDetail();
                              openOrderDetail(ord.id);
                            }}
                            aria-label={`Open order ${ord.orderNumber}`}
                            className="block w-full rounded-xl border border-line bg-paper p-3.5 text-left hover:border-line-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                          >
                            <span className="flex items-center justify-between gap-3">
                              <span className="flex items-center gap-2">
                                <span className="text-base font-semibold tabular-nums text-ink">{ord.orderNumber}</span>
                                <StatusBadge status={ord.status} />
                              </span>
                              <span className="text-base font-semibold tabular-nums text-ink">{formatPKR(ord.total)}</span>
                            </span>
                            <span className="mt-1 block text-sm text-ink-muted">
                              {ord.items.map((i) => `${i.quantity}× ${i.name}`).join(', ')}
                            </span>
                          </button>
                        </li>
                      ))}
                    </ul>
                  )}
                </section>
              ) : (
                <p className="rounded-xl border border-line p-4 text-sm text-ink-muted">
                  Operational history is not available for this business type yet.
                </p>
              )}
            </div>
          </>
        ) : null}
      </SheetContent>
    </Sheet>
  );
}
