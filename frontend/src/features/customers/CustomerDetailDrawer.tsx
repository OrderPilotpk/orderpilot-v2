import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useCustomers } from '../../hooks/useCustomers';
import { useOrders } from '../../hooks/useOrders';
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
} from 'lucide-react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';
import { getCustomerContextAdapter } from '../../verticals/adapters/customerContextAdapter';

export function CustomerDetailDrawer() {
  const navigate = useNavigate();
  const { customerDetailOpen, selectedCustomerId, closeCustomerDetail, openOrderDetail } = useUIStore();
  const { customers, updateNotes } = useCustomers();
  const { orders } = useOrders();
  const { currentWorkspace } = useWorkspaceStore();
  const config = getVerticalConfig(currentWorkspace.vertical);
  const adapter = getCustomerContextAdapter(currentWorkspace.vertical);

  const customer = customers.find((c) => c.id === selectedCustomerId);
  const [notes, setNotes] = useState(customer?.notes || '');
  const [savedNotes, setSavedNotes] = useState(false);

  if (!customer) return null;

  const customerOrders = orders.filter((o) => o.customerId === customer.id);

  const handleSaveNotes = async () => {
    await updateNotes({ id: customer.id, notes });
    setSavedNotes(true);
    setTimeout(() => setSavedNotes(false), 2000);
  };

  return (
    <Sheet open={customerDetailOpen} onOpenChange={(open) => !open && closeCustomerDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Header */}
        <div className="p-6 border-b border-slate-100 bg-slate-50/50">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-3">
              <div className="w-11 h-11 rounded-2xl bg-slate-900 flex items-center justify-center text-white font-bold text-base shadow-xs">
                {customer.name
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
                <p className="text-xs text-slate-500 mt-0.5">{customer.phone}</p>
              </div>
            </div>
            <button
              onClick={() => {
                closeCustomerDetail();
                navigate(`/inbox?customer=${customer.id}`);
              }}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-emerald-50 text-[#16A34A] border border-emerald-200/60 text-xs font-semibold hover:bg-emerald-100 transition-colors"
            >
              <MessageSquare className="w-3.5 h-3.5" />
              Chat
            </button>
          </div>
        </div>

        <div className="p-6 space-y-6">
          {/* Lifetime Value Metrics */}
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

          {/* Vertical Specific Drawer Details via Adapter */}
          {adapter.renderDrawerContext?.(customer)}

          {/* Location Details */}
          <div className="p-5 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-2">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
              <MapPin className="w-3.5 h-3.5 text-[#16A34A]" />
              {adapter.locationLabel}
            </span>
            <p className="text-sm font-semibold text-slate-900">
              {customer.area}
            </p>
            <p className="text-xs text-slate-500 leading-relaxed">
              {customer.address}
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
                onClick={handleSaveNotes}
                className="text-xs rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-9 px-3.5"
              >
                Save Notes
              </Button>
            </div>
          </div>

          {/* History Timeline */}
          <div>
            <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-2.5 flex items-center justify-between">
              <span>{config.terminology.operationsSingular} History ({customerOrders.length})</span>
            </h4>
            <div className="border border-slate-200/80 rounded-2xl divide-y divide-slate-100 bg-white overflow-hidden shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
              {customerOrders.length === 0 ? (
                <div className="p-6 text-center text-xs text-slate-400">
                  No orders recorded yet.
                </div>
              ) : (
                customerOrders.map((ord) => (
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
        </div>
      </SheetContent>
    </Sheet>
  );
}
