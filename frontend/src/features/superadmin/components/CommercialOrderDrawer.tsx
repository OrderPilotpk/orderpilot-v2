import { X } from 'lucide-react';
import type { OrderDetail } from '../api/commercialBillingAdminApi';

export function CommercialOrderDrawer({ order, onClose }: { order: OrderDetail; onClose: () => void }) {
  const snapshot = order.order;
  const commercial = order.commercial;

  return <div className="fixed inset-0 z-40">
    <button aria-label="Close order details" className="absolute inset-0 bg-slate-950/25" onClick={onClose} />
    <aside className="absolute right-0 top-0 h-full w-full max-w-xl overflow-y-auto border-l border-slate-200 bg-white p-5 shadow-2xl sm:p-7">
      <div className="flex items-start justify-between border-b border-slate-200 pb-5">
        <div><p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Commercial order</p><h2 className="mt-1 text-xl font-bold text-slate-900">Order {order.order_number}</h2></div>
        <button aria-label="Close" onClick={onClose} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="h-5 w-5" /></button>
      </div>

      <div className="mt-5 grid grid-cols-2 gap-3"><Summary label="Normalized source" value={order.source_label} /><Summary label="Billing status" value={commercial?.billing_status || order.billing_status} /></div>

      <section className="mt-4 rounded-xl border border-slate-200 p-4"><h3 className="font-semibold">Order information</h3><div className="mt-3 space-y-2 text-sm">
        <Info label="Order ID" value={snapshot?.id || order.id} /><Info label="Customer" value={snapshot?.customer?.name || 'Not available'} /><Info label="Phone" value={snapshot?.customer?.phone || 'Not available'} /><Info label="Email" value={snapshot?.customer?.email || 'Not available'} /><Info label="Source" value={snapshot?.source || order.source_label} /><Info label="Status" value={snapshot?.status || 'Not available'} /><Info label="Completed at" value={formatDate(snapshot?.completed_at)} /><Info label="Fulfillment" value={snapshot?.fulfillment_type || 'Not available'} /><Info label="Payment" value={snapshot?.payment_method || 'Not available'} /><Info label="Delivery / table" value={snapshot?.area || snapshot?.delivery_address || snapshot?.table_number || 'Not available'} /><Info label="Order total" value={snapshot?.total?.formatted || 'Not available'} />
      </div></section>

      <section className="mt-4 rounded-xl border border-slate-200 p-4"><h3 className="font-semibold">Items</h3><div className="mt-3 space-y-3 text-sm">{snapshot?.items?.length ? snapshot.items.map((item) => <div key={item.id} className="border-b border-slate-100 pb-3"><div className="flex justify-between gap-3 font-semibold"><span>{item.quantity} × {item.name}</span><span>{item.line_total.formatted}</span></div><div className="mt-1 text-xs text-slate-500">Unit {item.unit_price.formatted}{item.variant ? ` · Variant: ${item.variant}` : ''}</div>{item.add_ons?.length ? <div className="mt-1 text-xs text-slate-500">Add-ons: {JSON.stringify(item.add_ons)}</div> : null}{item.deal ? <div className="mt-1 text-xs text-slate-500">Deal: {JSON.stringify(item.deal)}</div> : null}</div>) : <p className="text-slate-500">No historical item snapshot available.</p>}</div></section>

      <section className="mt-4 rounded-xl border border-blue-100 bg-blue-50/50 p-4"><h3 className="font-semibold">Billing calculation</h3><div className="mt-3 space-y-2 text-sm">
        <Info label="Pricing version" value={commercial?.pricing_version ? `v${commercial.pricing_version}` : commercial?.pricing_version_id || 'Not available'} /><Info label="Billing model" value={commercial?.billing_model || 'Not available'} /><Info label="Order value" value={commercial?.order_value?.formatted || 'Not available'} /><Info label="Eligible value" value={commercial?.eligible_value?.formatted || order.eligible_value.formatted} /><Info label="Applied rate" value={order.applied_rate?.percent || 'Not configured'} /><Info label="Commercial fee" value={commercial?.fee?.formatted || order.fee.formatted} /><Info label="Calculated at" value={formatDate(commercial?.calculated_at)} /><Info label="Finalized at" value={formatDate(commercial?.finalized_at)} /><Info label="Exclusion reason" value={commercial?.exclusion_reason ? readableReason(commercial.exclusion_reason) : order.exclusion_reason ? readableReason(order.exclusion_reason) : 'None'} />
      </div>{order.calculation && <pre className="mt-4 max-h-48 overflow-auto rounded-lg bg-white/70 p-3 text-[10px] text-slate-600">{JSON.stringify(order.calculation, null, 2)}</pre>}</section>
    </aside>
  </div>;
}

function Summary({ label, value }: { label: string; value: string }) { return <div className="rounded-xl bg-slate-50 p-3"><div className="text-[10px] uppercase tracking-wide text-slate-500">{label}</div><div className="mt-1 text-sm font-bold text-slate-900">{value}</div></div>; }
function Info({ label, value }: { label: string; value: string }) { return <div className="flex justify-between gap-3 border-b border-slate-100 py-1.5"><span className="text-slate-500">{label}</span><span className="text-right font-semibold text-slate-900">{value}</span></div>; }
function formatDate(value?: string | null) { return value ? new Date(value).toLocaleString() : 'Not available'; }
function readableReason(value: string) { return value.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase()); }
