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
  Phone,
  MapPin,
  ShoppingBag,
  Star,
  MessageSquare,
  FileText,
  Clock,
  Check,
  Scissors,
  UserCheck,
  CalendarDays,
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
        <div className="p-6 border-b border-brand-border bg-brand-bg/40">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2.5">
              <div className="w-11 h-11 rounded-full bg-brand-navy flex items-center justify-center text-white font-bold text-base">
                {customer.name
                  .split(' ')
                  .map((n) => n[0])
                  .join('')}
              </div>
              <div>
                <div className="flex items-center gap-2">
                  <h3 className="font-bold text-lg text-brand-navy">
                    {customer.name}
                  </h3>
                  {customer.isVip && (
                    <span className="inline-flex items-center gap-1 text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-800">
                      <Star className="w-3 h-3 fill-amber-500 text-amber-500" />
                      VIP
                    </span>
                  )}
                </div>
                <p className="text-xs text-brand-muted">{customer.phone}</p>
              </div>
            </div>
            <button
              onClick={() => {
                closeCustomerDetail();
                navigate(`/inbox?customer=${customer.id}`);
              }}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-status-success-bg text-status-success-text text-xs font-semibold hover:bg-status-success/20 transition-colors"
            >
              <MessageSquare className="w-3.5 h-3.5" />
              Chat
            </button>
          </div>
        </div>

        <div className="p-6 space-y-6">
          {/* Lifetime Value Metrics */}
          <div className="grid grid-cols-2 gap-3">
            <div className="p-3.5 rounded-xl border border-brand-border bg-white">
              <span className="text-[11px] font-semibold uppercase tracking-wider text-brand-muted block">
                Total Spent (LTV)
              </span>
              <span className="text-lg font-bold text-brand-navy mt-0.5 block">
                {formatPKR(customer.totalSpent)}
              </span>
            </div>
            <div className="p-3.5 rounded-xl border border-brand-border bg-white">
              <span className="text-[11px] font-semibold uppercase tracking-wider text-brand-muted block">
                Completed {config.terminology.operationsLabel}
              </span>
              <span className="text-lg font-bold text-brand-navy mt-0.5 block">
                {customer.totalOrders} {config.terminology.operationsLabel}
              </span>
            </div>
          </div>

          {/* Vertical Specific Drawer Details via Adapter */}
          {adapter.renderDrawerContext?.(customer)}

          {/* Location Details */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-1.5">
            <span className="text-xs font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1.5">
              <MapPin className="w-3.5 h-3.5 text-brand-primary" />
              {adapter.locationLabel}
            </span>
            <p className="text-sm font-semibold text-brand-navy">
              {customer.area}
            </p>
            <p className="text-xs text-brand-muted leading-relaxed">
              {customer.address}
            </p>
          </div>

          {/* Internal Notes */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-2">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1.5">
                <FileText className="w-3.5 h-3.5 text-brand-primary" />
                Staff Notes & Preferences
              </span>
              {savedNotes && (
                <span className="text-xs text-status-success-text flex items-center gap-1">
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
              className="w-full text-xs p-2.5 rounded-lg border border-brand-border focus:border-brand-primary focus:ring-1 focus:ring-brand-primary outline-none"
            />
            <div className="flex justify-end">
              <Button size="sm" variant="outline" onClick={handleSaveNotes} className="text-xs">
                Save Notes
              </Button>
            </div>
          </div>

          {/* History Timeline */}
          <div>
            <h4 className="text-xs font-bold uppercase tracking-wider text-brand-muted mb-3 flex items-center justify-between">
              <span>{config.terminology.operationsSingular} History ({customerOrders.length})</span>
            </h4>
            <div className="border border-brand-border rounded-xl divide-y divide-brand-border/80 bg-white overflow-hidden">
              {customerOrders.length === 0 ? (
                <div className="p-4 text-center text-xs text-brand-muted">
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
                    className="p-3.5 hover:bg-brand-bg transition-colors cursor-pointer flex items-center justify-between text-xs"
                  >
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="font-bold text-brand-navy">
                          {ord.orderNumber}
                        </span>
                        <StatusBadge status={ord.status} />
                      </div>
                      <p className="text-[11px] text-brand-muted mt-1">
                        {ord.items.map((i) => `${i.quantity}× ${i.name}`).join(', ')}
                      </p>
                    </div>
                    <span className="font-bold text-brand-navy">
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
