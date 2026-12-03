import { Loader2 } from 'lucide-react';
import { KitchenOrder } from '../../api/kitchen.api';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { cn } from '../../lib/utils';
import { getKitchenReadyContext } from './kitchenOrderPolicy';
import { PrepCheckCircle } from './KitchenOrderCard';
import { AGE_TONE_TEXT, AGE_TONE_WORD, fulfillmentLabel, ticketAgeLabel, ticketAgeMinutes, ticketAgeTone } from './kitchenTicketUi';

interface KitchenTicketDrawerProps {
  order: KitchenOrder | null;
  open: boolean;
  onClose: () => void;
  onStartPreparing?: (order: KitchenOrder) => void;
  onMarkReady?: (order: KitchenOrder) => void;
  isActionPending?: boolean;
  checkedItemIds?: string[];
  onToggleItem?: (orderId: string, itemId: string) => void;
}

const STATUS_WORD: Record<string, string> = { confirmed: 'To prepare', preparing: 'Preparing', ready: 'Ready' };

/** The full kitchen ticket: items with their notes and the one next step pinned at the bottom. No prices or customer data. */
export function KitchenTicketDrawer({
  order,
  open,
  onClose,
  onStartPreparing,
  onMarkReady,
  isActionPending,
  checkedItemIds = [],
  onToggleItem,
}: KitchenTicketDrawerProps) {
  if (!order) return null;

  const minutes = ticketAgeMinutes(order.placedAt || order.createdAt);
  const tone = ticketAgeTone(minutes, order.status);
  const itemCount = order.items.reduce((sum, item) => sum + item.quantity, 0);
  const canCheckItems = order.status !== 'ready' && Boolean(onToggleItem);
  const checkedSet = new Set(checkedItemIds);

  return (
    <Sheet open={open} onOpenChange={(val) => !val && onClose()}>
      <SheetContent side="right" className="flex w-full flex-col gap-0 p-0 sm:max-w-md">
        <SheetHeader className="space-y-1 border-b border-line p-5 pr-14 text-left">
          <SheetTitle className="text-xl font-semibold text-ink">Kitchen ticket {order.orderNumber}</SheetTitle>
          <SheetDescription className="text-base text-ink-muted">
            {STATUS_WORD[order.status] ?? order.status} · {fulfillmentLabel(order.fulfillmentType, order.tableNumber)} ·{' '}
            <span className={cn('font-medium tabular-nums', AGE_TONE_TEXT[tone])}>
              {ticketAgeLabel(minutes)}{AGE_TONE_WORD[tone] ? `, ${AGE_TONE_WORD[tone].toLowerCase()}` : ''}
            </span>
          </SheetDescription>
        </SheetHeader>

        <div className="flex-1 space-y-4 overflow-y-auto p-5">
          {order.orderNote && (
            <div className="rounded-lg border border-warning/40 bg-warning-soft p-3">
              <p className="text-sm font-semibold text-warning">Special instruction</p>
              <p className="mt-0.5 whitespace-pre-wrap text-base font-medium text-ink">{order.orderNote}</p>
            </div>
          )}

          <section aria-labelledby="ticket-items">
            <h3 id="ticket-items" className="mb-2 text-base font-semibold text-ink">Dishes ({itemCount})</h3>
            <ul className="divide-y divide-line rounded-lg border border-line">
              {order.items.map((item, idx) => {
                const isChecked = canCheckItems && checkedSet.has(item.id);
                return (
                  <li key={item.id || idx} className={cn('space-y-1 p-3 transition-colors', isChecked && 'opacity-70')}>
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0 flex-1 space-y-1">
                        <p className={cn('text-base text-ink', isChecked && 'text-ink-muted line-through')}>
                          <span className="inline-block min-w-[2rem] font-semibold tabular-nums">{item.quantity}×</span>
                          <span className="font-medium">{item.name}</span>
                        </p>
                        {item.variant && <p className={cn('pl-8 text-sm text-ink-muted', isChecked && 'line-through')}>Variant: {item.variant}</p>}
                        {item.addOns && item.addOns.length > 0 && (
                          <p className={cn('pl-8 text-sm text-ink-muted', isChecked && 'line-through')}>
                            <span className="font-medium text-ink">Add-ons: </span>
                            {item.addOns.map((addon) => (typeof addon === 'string' ? addon : addon.name)).filter(Boolean).join(', ')}
                          </p>
                        )}
                        {item.dealComponents && item.dealComponents.length > 0 && (
                          <p className={cn('pl-8 text-sm text-ink-muted', isChecked && 'line-through')}><span className="font-medium text-ink">Deal includes: </span>{item.dealComponents.map((component) => `${component.quantity || 1}× ${component.name || 'Item'}`).join(', ')}</p>
                        )}
                        {item.specialInstructions && (
                          <div className="ml-8 mt-1.5 rounded-lg border border-warning/40 bg-warning-soft px-2.5 py-1.5">
                            <p className="text-xs font-semibold text-warning">Special instruction</p>
                            <p className="text-sm font-medium text-ink">{item.specialInstructions}</p>
                          </div>
                        )}
                      </div>
                      {canCheckItems && onToggleItem && (
                        <PrepCheckCircle
                          checked={isChecked}
                          itemName={item.name}
                          onToggle={() => onToggleItem(order.id, item.id)}
                        />
                      )}
                    </div>
                  </li>
                );
              })}
            </ul>
          </section>
        </div>

        <footer className="flex items-center gap-3 border-t border-line bg-paper p-4">
          <Button variant="outline" onClick={onClose} className="h-11">
            Close
          </Button>
          {order.status === 'confirmed' && onStartPreparing && (
            <Button className="h-11 flex-1 gap-2" disabled={isActionPending} onClick={() => onStartPreparing(order)}>
              {isActionPending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
              Start preparing
            </Button>
          )}
          {order.status === 'preparing' && onMarkReady && (
            <Button className="h-11 flex-1 gap-2" disabled={isActionPending} onClick={() => onMarkReady(order)}>
              {isActionPending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
              Mark ready
            </Button>
          )}
          {order.status === 'ready' && (
            <p className="flex-1 text-right text-sm font-medium text-success">{getKitchenReadyContext(order.fulfillmentType)}</p>
          )}
        </footer>
      </SheetContent>
    </Sheet>
  );
}
