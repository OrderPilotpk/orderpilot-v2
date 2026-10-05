import { AlertTriangle, ChefHat, Clock, Utensils, Bike, ShoppingBag } from 'lucide-react';
import { KitchenOrder } from '../../api/kitchen.api';
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { Badge } from '../../components/ui/badge';
import { getKitchenHandoffActionLabel } from './kitchenOrderPolicy';

interface KitchenTicketDrawerProps {
  order: KitchenOrder | null;
  open: boolean;
  onClose: () => void;
  onConfirm?: (order: KitchenOrder) => void;
  onStartPreparing?: (order: KitchenOrder) => void;
  onMarkReady?: (order: KitchenOrder) => void;
  onHandoff?: (order: KitchenOrder) => void;
  isActionPending?: boolean;
}

function formatElapsed(dateString?: string | null): string {
  if (!dateString) return 'Just now';
  const diffSec = Math.floor((Date.now() - new Date(dateString).getTime()) / 1000);
  if (diffSec < 60) return `${Math.max(1, diffSec)}s ago`;
  const diffMin = Math.floor(diffSec / 60);
  if (diffMin < 60) return `${diffMin}m ago`;
  const diffHours = Math.floor(diffMin / 60);
  return `${diffHours}h ${diffMin % 60}m ago`;
}

export function KitchenTicketDrawer({
  order,
  open,
  onClose,
  onConfirm,
  onStartPreparing,
  onMarkReady,
  onHandoff,
  isActionPending,
}: KitchenTicketDrawerProps) {
  if (!order) return null;

  const fulfillmentIcon =
    order.fulfillmentType === 'dine_in' ? (
      <Utensils className="h-4 w-4 text-emerald-600" />
    ) : order.fulfillmentType === 'delivery' ? (
      <Bike className="h-4 w-4 text-blue-600" />
    ) : (
      <ShoppingBag className="h-4 w-4 text-purple-600" />
    );

  const fulfillmentLabel =
    order.fulfillmentType === 'dine_in'
      ? `Dine-In • Table ${order.tableNumber || '—'}`
      : order.fulfillmentType === 'delivery'
      ? 'Delivery'
      : 'Pickup';

  const statusBadge =
    order.status === 'new' || order.status === 'pending' ? (
      <Badge variant="outline" className="border-blue-300 bg-blue-50 text-blue-700">
        New Ticket
      </Badge>
    ) : order.status === 'confirmed' ? (
      <Badge variant="outline" className="border-amber-300 bg-amber-50 text-amber-700">
        To Prepare
      </Badge>
    ) : order.status === 'preparing' ? (
      <Badge variant="outline" className="border-purple-300 bg-purple-50 text-purple-700">
        Preparing
      </Badge>
    ) : (
      <Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-emerald-700">
        Ready
      </Badge>
    );

  return (
    <Sheet open={open} onOpenChange={(val) => !val && onClose()}>
      <SheetContent side="right" className="w-full sm:max-w-md flex flex-col p-6">
        <SheetHeader className="pb-4 border-b border-slate-200">
          <div className="flex items-center justify-between">
            <SheetTitle className="text-xl font-bold tracking-tight text-slate-900">
              Kitchen Ticket {order.orderNumber}
            </SheetTitle>
            {statusBadge}
          </div>
          <div className="flex items-center justify-between text-xs text-slate-500 mt-2">
            <div className="flex items-center gap-1.5 font-medium text-slate-700">
              {fulfillmentIcon}
              <span>{fulfillmentLabel}</span>
            </div>
            <div className="flex items-center gap-1">
              <Clock className="h-3.5 w-3.5 text-slate-400" />
              <span>{formatElapsed(order.placedAt || order.createdAt)}</span>
            </div>
          </div>
        </SheetHeader>

        {/* Order-level special instruction / note if present */}
        {order.orderNote && (
          <div className="mt-4 rounded-xl border border-amber-300 bg-amber-50 p-3 text-amber-900">
            <div className="flex items-center gap-1.5 font-bold text-xs uppercase tracking-wider text-amber-800">
              <AlertTriangle className="h-4 w-4 text-amber-600 shrink-0" />
              <span>SPECIAL INSTRUCTION</span>
            </div>
            <p className="mt-1 text-sm font-semibold whitespace-pre-wrap">{order.orderNote}</p>
          </div>
        )}

        {/* Items list */}
        <div className="flex-1 overflow-y-auto py-4 space-y-3">
          <h3 className="text-xs font-bold uppercase tracking-wider text-slate-400">
            Food Items ({order.items.reduce((sum, item) => sum + item.quantity, 0)})
          </h3>

          <div className="space-y-3">
            {order.items.map((item, idx) => (
              <div
                key={item.id || idx}
                className="rounded-xl border border-slate-200 bg-slate-50/50 p-3.5 space-y-2"
              >
                <div className="flex items-start justify-between gap-2">
                  <div className="flex items-baseline gap-2">
                    <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-lg bg-slate-900 text-xs font-bold text-white">
                      {item.quantity}×
                    </span>
                    <div>
                      <p className="font-bold text-slate-900 leading-snug">{item.name}</p>
                      {item.variant && (
                        <p className="text-xs font-medium text-slate-600 mt-0.5">
                          Variant: {item.variant}
                        </p>
                      )}
                    </div>
                  </div>
                </div>

                {/* Add-ons */}
                {item.addOns && item.addOns.length > 0 && (
                  <div className="pl-8 text-xs text-slate-600">
                    <span className="font-semibold text-slate-700">Add-ons: </span>
                    {item.addOns
                      .map((addon) => (typeof addon === 'string' ? addon : addon.name))
                      .filter(Boolean)
                      .join(', ')}
                  </div>
                )}

                {/* Item-level special instruction */}
                {item.specialInstructions && (
                  <div className="mt-2 rounded-lg border border-amber-200 bg-amber-50/80 p-2.5 text-amber-900">
                    <div className="flex items-center gap-1.5 font-bold text-[11px] uppercase tracking-wider text-amber-800">
                      <AlertTriangle className="h-3.5 w-3.5 text-amber-600 shrink-0" />
                      <span>SPECIAL INSTRUCTION</span>
                    </div>
                    <p className="mt-0.5 text-xs font-semibold">{item.specialInstructions}</p>
                  </div>
                )}
              </div>
            ))}
          </div>
        </div>

        {/* Footer Actions */}
        <div className="pt-4 border-t border-slate-200 flex items-center justify-end gap-2">
          <Button variant="outline" size="sm" onClick={onClose}>
            Close Ticket
          </Button>

          {(order.status === 'new' || order.status === 'pending') && onConfirm && (
            <Button
              size="sm"
              className="bg-blue-600 hover:bg-blue-700 text-white"
              disabled={isActionPending}
              onClick={() => onConfirm(order)}
            >
              Accept Order
            </Button>
          )}

          {order.status === 'confirmed' && onStartPreparing && (
            <Button
              size="sm"
              className="bg-purple-600 hover:bg-purple-700 text-white"
              disabled={isActionPending}
              onClick={() => onStartPreparing(order)}
            >
              <ChefHat className="h-4 w-4 mr-1.5" />
              Start Preparing
            </Button>
          )}

          {order.status === 'preparing' && onMarkReady && (
            <Button
              size="sm"
              className="bg-emerald-600 hover:bg-emerald-700 text-white"
              disabled={isActionPending}
              onClick={() => onMarkReady(order)}
            >
              Mark Ready
            </Button>
          )}

          {order.status === 'ready' && onHandoff && (
            <Button
              size="sm"
              className="bg-emerald-700 hover:bg-emerald-800 text-white font-semibold shadow-sm"
              disabled={isActionPending}
              onClick={() => onHandoff(order)}
            >
              {getKitchenHandoffActionLabel(order.fulfillmentType)}
            </Button>
          )}
        </div>
      </SheetContent>
    </Sheet>
  );
}
