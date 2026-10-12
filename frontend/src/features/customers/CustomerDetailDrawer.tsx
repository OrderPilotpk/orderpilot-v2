import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useCustomerDetail } from '../../hooks/useCustomers';
import {
  Sheet,
  SheetContent,
} from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { StatusBadge } from '../../components/shared/StatusBadge';
import { formatPKR } from '../../lib/utils';
import {
  MapPin,
  Star,
  MessageSquare,
  FileText,
  Check,
  Edit2,
  X,
  AlertCircle,
  Loader2,
  Info,
} from 'lucide-react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';
import { getCustomerContextAdapter } from '../../verticals/adapters/customerContextAdapter';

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
      setSaveError(err?.message || 'Failed to save customer notes.');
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
      setSaveError(err?.message || 'Failed to save customer profile.');
    }
  };

  return (
    <Sheet open={customerDetailOpen} onOpenChange={(open) => !open && closeCustomerDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {isLoading && !customer ? (
          <div className="p-12 flex flex-col items-center justify-center space-y-3">
            <Loader2 className="w-8 h-8 text-[#16A34A] animate-spin" />
            <p className="text-xs text-slate-500 font-medium">Loading customer profile...</p>
          </div>
        ) : isError && !customer ? (
          <div className="p-8 text-center space-y-4">
            <AlertCircle className="w-10 h-10 text-red-500 mx-auto" />
            <div>
              <p className="text-sm font-semibold text-slate-900">Customer profile unavailable</p>
              <p className="text-xs text-slate-500 mt-1">
                {(error as Error)?.message || 'Could not load customer detail.'}
              </p>
            </div>
            <Button
              variant="outline"
              size="sm"
              onClick={closeCustomerDetail}
              className="rounded-xl border-slate-200"
            >
              Close
            </Button>
          </div>
        ) : customer ? (
          <>
            {/* Header */}
            <div className="p-6 border-b border-slate-100 bg-slate-50/50">
              <div className="flex items-center justify-between mb-2">
                <div className="flex items-center gap-3">
                  <div className="w-11 h-11 rounded-2xl bg-slate-900 flex items-center justify-center text-white font-bold text-base shadow-xs">
                    {(customer.name || 'C')
                      .split(' ')
                      .map((n) => n[0])
                      .join('')}
                  </div>
                  <div>
                    <div className="flex items-center gap-2">
                      <h3 className="font-bold text-lg text-slate-900">
                        {customer.name}
                      </h3>
                      {customer.isVip && (
                        <span className="inline-flex items-center gap-1 text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200/80">
                          <Star className="w-3 h-3 fill-amber-500 text-amber-500" />
                          VIP
                        </span>
                      )}
                    </div>
                    <p className="text-xs text-slate-500 mt-0.5 font-mono">
                      {customer.phone || <span className="italic">No phone attached</span>}
                    </p>
                  </div>
                </div>

                <div className="flex items-center gap-2">
                  <button
                    onClick={() => {
                      if (isEditingProfile) {
                        resetProfileDraft();
                      } else {
                        setIsEditingProfile(true);
                      }
                    }}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-slate-700 text-xs font-semibold hover:bg-slate-50 transition-colors shadow-xs"
                    title="Edit Profile Fields"
                  >
                    <Edit2 className="w-3.5 h-3.5" />
                    {isEditingProfile ? 'Cancel' : 'Edit'}
                  </button>

                  {customer.hasConversation ? (
                    <button
                      onClick={() => {
                        closeCustomerDetail();
                        const url = customer.conversationId
                          ? `/inbox?customer=${customer.id}&conversation=${customer.conversationId}`
                          : `/inbox?customer=${customer.id}`;
                        navigate(url);
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-emerald-50 text-[#16A34A] border border-emerald-200/60 text-xs font-semibold hover:bg-emerald-100 transition-colors"
                      title="Open WhatsApp Chat in Inbox"
                    >
                      <MessageSquare className="w-3.5 h-3.5" />
                      Chat
                    </button>
                  ) : (
                    <button
                      disabled
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-100 text-slate-400 border border-slate-200 text-xs font-semibold cursor-not-allowed opacity-60"
                      title="No WhatsApp conversation exists"
                    >
                      <MessageSquare className="w-3.5 h-3.5" />
                      No Chat
                    </button>
                  )}
                </div>
              </div>
            </div>

            <div className="p-6 space-y-6">
              {/* Feedback Error / Success */}
              {saveError && (
                <div className="p-3.5 rounded-xl border border-red-200 bg-red-50 text-red-700 text-xs flex items-center gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0" />
                  <span>{saveError}</span>
                </div>
              )}

              {/* Profile Editor Form */}
              {isEditingProfile && (
                <div className="p-5 rounded-2xl border border-emerald-200/80 bg-emerald-50/30 space-y-3.5">
                  <div className="flex items-center justify-between">
                    <span className="text-[11px] font-bold uppercase tracking-wider text-slate-700">
                      Edit Customer Profile
                    </span>
                    <button
                      onClick={resetProfileDraft}
                      className="text-slate-400 hover:text-slate-600"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <div>
                      <label className="text-[11px] font-bold text-slate-500 block mb-1">Name</label>
                      <input
                        type="text"
                        value={editName}
                        onChange={(e) => setEditName(e.target.value)}
                        className="w-full p-2.5 rounded-xl border border-slate-200 bg-white text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none"
                      />
                    </div>
                    <div>
                      <label className="text-[11px] font-bold text-slate-500 block mb-1">Phone</label>
                      <input
                        type="text"
                        value={editPhone}
                        onChange={(e) => setEditPhone(e.target.value)}
                        placeholder="e.g. +923001234567"
                        className="w-full p-2.5 rounded-xl border border-slate-200 bg-white text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none font-mono"
                      />
                    </div>
                    <div>
                      <label className="text-[11px] font-bold text-slate-500 block mb-1">Email</label>
                      <input
                        type="email"
                        value={editEmail}
                        onChange={(e) => setEditEmail(e.target.value)}
                        placeholder="name@example.com"
                        className="w-full p-2.5 rounded-xl border border-slate-200 bg-white text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none"
                      />
                    </div>
                    <div>
                      <label className="text-[11px] font-bold text-slate-500 block mb-1">Area / Locality</label>
                      <input
                        type="text"
                        value={editArea}
                        onChange={(e) => setEditArea(e.target.value)}
                        placeholder="e.g. Clifton Block 4"
                        className="w-full p-2.5 rounded-xl border border-slate-200 bg-white text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none"
                      />
                    </div>
                    <div className="sm:col-span-2">
                      <label className="text-[11px] font-bold text-slate-500 block mb-1">Delivery Address</label>
                      <textarea
                        rows={2}
                        value={editAddress}
                        onChange={(e) => setEditAddress(e.target.value)}
                        placeholder="Street, building, apartment, landmark..."
                        className="w-full p-2.5 rounded-xl border border-slate-200 bg-white text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none resize-none"
                      />
                    </div>
                  </div>

                  <div className="flex justify-end gap-2 pt-1">
                    <Button
                      size="sm"
                      variant="outline"
                      disabled={isUpdating}
                      onClick={resetProfileDraft}
                      className="text-xs rounded-xl border-slate-200"
                    >
                      Cancel
                    </Button>
                    <Button
                      size="sm"
                      disabled={isUpdating || !editName.trim()}
                      onClick={handleSaveProfile}
                      className="text-xs rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold"
                    >
                      {isUpdating ? 'Saving...' : 'Save Changes'}
                    </Button>
                  </div>
                </div>
              )}

              {/* Lifetime Value Metrics */}
              {isRestaurant ? (
                <div className="grid grid-cols-2 gap-3.5">
                  <div className="p-4 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
                    <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 block">
                      Total Spent (LTV)
                    </span>
                    <span className="text-lg font-bold text-slate-900 mt-1 block">
                      {formatPKR(customer.totalSpent)}
                    </span>
                  </div>
                  <div className="p-4 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
                    <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 block">
                      Completed {config.terminology.operationsLabel}
                    </span>
                    <span className="text-lg font-bold text-slate-900 mt-1 block">
                      {customer.totalOrders} {config.terminology.operationsLabel}
                    </span>
                  </div>
                </div>
              ) : null}

              {/* Vertical Specific Drawer Details via Adapter */}
              {adapter.renderDrawerContext?.(customer)}

              {/* Location Details */}
              <div className="p-5 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-2">
                <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
                  <MapPin className="w-3.5 h-3.5 text-[#16A34A]" />
                  {adapter.locationLabel}
                </span>
                <p className="text-sm font-semibold text-slate-900">
                  {customer.area || <span className="text-slate-400 italic">Area not provided</span>}
                </p>
                <p className="text-xs text-slate-500 leading-relaxed">
                  {customer.address || <span className="text-slate-400 italic">Address not provided</span>}
                </p>
              </div>

              {/* Internal Notes */}
              <div className="p-5 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-2.5">
                <div className="flex items-center justify-between">
                  <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
                    <FileText className="w-3.5 h-3.5 text-[#16A34A]" />
                    Staff Notes & Preferences
                  </span>
                  {savedNotes && (
                    <span className="text-[11px] text-[#16A34A] font-semibold flex items-center gap-1">
                      <Check className="w-3.5 h-3.5" />
                      Saved
                    </span>
                  )}
                </div>
                <textarea
                  rows={3}
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  placeholder={adapter.notesPlaceholder}
                  className="w-full text-xs p-3.5 rounded-xl border border-slate-200 bg-white focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none resize-none"
                />
                <div className="flex justify-end">
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={isUpdating}
                    onClick={handleSaveNotes}
                    className="text-xs rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-9 px-3.5"
                  >
                    {isUpdating ? 'Saving...' : 'Save Notes'}
                  </Button>
                </div>
              </div>

              {/* History Timeline */}
              {isRestaurant ? (
                <div>
                  <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-2.5 flex items-center justify-between">
                    <span>{config.terminology.operationsSingular} History ({customer.recentOrders?.length || 0})</span>
                  </h4>
                  <div className="border border-slate-200/80 rounded-2xl divide-y divide-slate-100 bg-white overflow-hidden shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
                    {!customer.recentOrders || customer.recentOrders.length === 0 ? (
                      <div className="p-6 text-center text-xs text-slate-400">
                        No orders recorded yet.
                      </div>
                    ) : (
                      customer.recentOrders.map((ord) => (
                        <div
                          key={ord.id}
                          onClick={() => {
                            closeCustomerDetail();
                            openOrderDetail(ord.id);
                          }}
                          className="p-4 hover:bg-slate-50/70 transition-colors cursor-pointer flex items-center justify-between text-xs"
                        >
                          <div>
                            <div className="flex items-center gap-2">
                              <span className="font-bold text-slate-900">
                                {ord.orderNumber}
                              </span>
                              <StatusBadge status={ord.status} />
                            </div>
                            <p className="text-[11px] text-slate-400 mt-1">
                              {ord.items.map((i) => `${i.quantity}× ${i.name}`).join(', ')}
                            </p>
                          </div>
                          <span className="font-bold text-slate-900">
                            {formatPKR(ord.total)}
                          </span>
                        </div>
                      ))
                    )}
                  </div>
                </div>
              ) : (
                <div className="p-4 rounded-2xl border border-dashed border-slate-200 bg-slate-50 text-center text-xs text-slate-500 flex items-center justify-center gap-2">
                  <Info className="w-4 h-4 text-slate-400 shrink-0" />
                  <span>Operational history is not available for this business type yet.</span>
                </div>
              )}
            </div>
          </>
        ) : null}
      </SheetContent>
    </Sheet>
  );
}
