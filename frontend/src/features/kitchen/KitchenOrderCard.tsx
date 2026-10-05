import { KitchenOrder } from '../../api/kitchen.api';
import { timeAgo, cn } from '../../lib/utils';
import {
  Clock,
  Utensils,
  Store,
  Truck,
  AlertTriangle,
  GripVertical,
} from 'lucide-react';
import { Button } from '../../components/ui/button';
import { getKitchenHandoffActionLabel } from './kitchenOrderPolicy';

export interface KitchenOrderCardProps {
  order: KitchenOrder;
  onClick?: () => void;
  onHandoff?: (order: KitchenOrder) => void;
  isOverlay?: boolean;
  isDragging?: boolean;
  isDraggable?: boolean;
  isHandoffPending?: boolean;
}

export function KitchenOrderCard({
  order,
  onClick,
  onHandoff,
  isOverlay = false,
  isDragging = false,
  isDraggable = true,
  isHandoffPending = false,
}: KitchenOrderCardProps) {
  const handleClick = () => {
    onClick?.();
  };

  const totalItemCount = order.items.reduce((sum, item) => sum + item.quantity, 0);

  const getFulfillmentBadge = () => {
    switch (order.fulfillmentType) {
      case 'dine_in':
        return (
          <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-700 border border-emerald-200/80 font-bold text-xs">
            <Utensils className="w-3.5 h-3.5 shrink-0" />
            <span>Table {order.tableNumber || 'Unassigned'}</span>
          </span>
        );
      case 'pickup':
        return (
          <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-700 border border-indigo-200/80 font-semibold text-xs">
            <Store className="w-3.5 h-3.5 shrink-0" />
            <span>Pickup</span>
          </span>
        );
      case 'delivery':
      default:
        return (
          <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 text-amber-800 border border-amber-200/80 font-semibold text-xs">
            <Truck className="w-3.5 h-3.5 shrink-0" />
            <span>Delivery</span>
          </span>
        );
    }
  };

  return (
    <div
      onClick={handleClick}
      role="button"
      tabIndex={0}
      onKeyDown={(e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          handleClick();
        }
      }}
      className={cn(
        'group text-left p-4 rounded-2xl bg-white border shadow-[0_1px_3px_rgba(0,0,0,0.03)]',
        'transition-all duration-150 flex flex-col gap-3 relative select-none',
        isOverlay
          ? 'shadow-xl border-[#16A34A] scale-102 cursor-grabbing'
          : isDragging
          ? 'opacity-40 border-dashed border-slate-300'
          : 'border-slate-200/90 hover:shadow-md hover:border-slate-300 cursor-pointer'
      )}
    >
      {/* Header: Order Number, Age & Fulfillment */}
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0 flex-1">
          <div className="flex items-center gap-1.5">
            {isDraggable && !isOverlay && (
              <GripVertical className="w-3.5 h-3.5 text-slate-300 group-hover:text-slate-500 shrink-0 -ml-1 transition-colors" />
            )}
            <span className="font-bold text-base text-slate-900 tracking-tight group-hover:text-[#16A34A] transition-colors truncate">
              {order.orderNumber}
            </span>
          </div>
          <div className="flex items-center gap-1 text-[11px] text-slate-500 mt-0.5">
            <Clock className="w-3 h-3 text-slate-400 shrink-0" />
            <span>{timeAgo(order.placedAt || order.createdAt)}</span>
          </div>
        </div>
        {getFulfillmentBadge()}
      </div>

      {/* Items List */}
      <div className="bg-slate-50/80 rounded-xl p-2.5 border border-slate-100 space-y-1.5">
        <div className="text-[10px] font-bold uppercase tracking-wider text-slate-400 px-0.5 flex justify-between">
          <span>Items</span>
          <span>Qty: {totalItemCount}</span>
        </div>
        <div className="space-y-1.5 divide-y divide-slate-100/80 text-xs">
          {order.items.map((item) => (
            <div key={item.id} className="pt-1.5 first:pt-0">
              <div className="flex items-start justify-between gap-2">
                <span className="font-semibold text-slate-900 leading-snug">
                  <span className="inline-block min-w-[20px] font-bold text-[#16A34A]">
                    {item.quantity}×
                  </span>{' '}
                  {item.name}
                </span>
              </div>
              {item.variant && (
                <p className="text-[11px] text-slate-500 ml-5">
                  Variant: {item.variant}
                </p>
              )}
              {item.addOns && item.addOns.length > 0 && (
                <p className="text-[11px] text-slate-500 ml-5">
                  +{' '}
                  {item.addOns
                    .map((a) => (typeof a === 'string' ? a : a.name))
                    .filter(Boolean)
                    .join(', ')}
                </p>
              )}
              {item.specialInstructions && (
                <div className="ml-5 mt-1.5 rounded-md border border-amber-300 bg-amber-50 px-2 py-1.5 text-amber-950">
                  <div className="flex items-center gap-1 text-[10px] font-bold tracking-wide text-amber-800">
                    <AlertTriangle className="w-3 h-3 shrink-0" />
                    SPECIAL INSTRUCTION
                  </div>
                  <p className="mt-0.5 text-[11px] font-semibold leading-snug">{item.specialInstructions}</p>
                </div>
              )}
            </div>
          ))}
        </div>
      </div>

      {/* Special Instructions / Notes */}
      {order.orderNote && (
        <div className="p-2.5 rounded-xl bg-amber-50/90 border border-amber-200/70 text-xs text-amber-900 flex items-start gap-1.5">
          <AlertTriangle className="w-3.5 h-3.5 text-amber-600 shrink-0 mt-0.5" />
          <div className="leading-tight">
            <span className="font-bold uppercase tracking-wider text-[10px] text-amber-800 block">
              SPECIAL INSTRUCTION
            </span>
            <span className="font-medium mt-0.5 block">{order.orderNote}</span>
          </div>
        </div>
      )}

      {/* Direct Handoff Action on Ready lane */}
      {order.status === 'ready' && onHandoff && (
        <div className="mt-1 pt-2 border-t border-slate-100">
          <Button
            size="sm"
            className="w-full bg-emerald-700 hover:bg-emerald-800 text-white font-semibold shadow-sm text-xs py-1.5"
            disabled={isHandoffPending}
            onClick={(e) => {
              e.stopPropagation();
              onHandoff(order);
            }}
          >
            {getKitchenHandoffActionLabel(order.fulfillmentType)}
          </Button>
        </div>
      )}
    </div>
  );
}
