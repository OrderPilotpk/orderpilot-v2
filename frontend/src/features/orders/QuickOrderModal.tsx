import { useState, useEffect, useMemo, useId } from 'react';
import { toast } from 'sonner';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useOrders } from '../../hooks/useOrders';
import { useCatalog } from '../../hooks/useCatalog';
import { ordersApi } from '../../api/orders.api';
import { DeliveryQuoteResponse } from '../../types';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { formatPKR, cn } from '../../lib/utils';
import { Trash2, Loader2 } from 'lucide-react';

type FieldErrors = Partial<Record<'customerName' | 'customerPhone' | 'items', string>>;

const fieldLabel = 'mb-1.5 block text-sm font-medium text-ink';
const fieldError = 'mt-1.5 text-sm text-danger';
const segment =
  'flex min-h-11 flex-1 items-center justify-center rounded-lg px-3 text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent';

/**
 * Create an order by hand (a phone call or a walk-in). A full-height sheet: the form scrolls, and the total with the Place order button
 * stays pinned at the bottom, so it is always in reach. The delivery fee and minimum come from the server's quote, never from this screen.
 */
export function QuickOrderModal() {
  const { isQuickOrderModalOpen, setQuickOrderModalOpen } = useUIStore();
  const { createOrder, isCreatingOrder } = useOrders({ enabled: false });
  const { items: menuItems } = useCatalog();
  const { currentWorkspace } = useWorkspaceStore();
  const ids = useId();

  const [fulfillmentType, setFulfillmentType] = useState<'delivery' | 'pickup'>('delivery');
  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [area, setArea] = useState('');
  const [address, setAddress] = useState('');
  const [selectedItems, setSelectedItems] = useState<{ id: string; quantity: number }[]>([]);
  const [notes, setNotes] = useState('');
  const [errors, setErrors] = useState<FieldErrors>({});

  // Per-form-session idempotency key
  const [idempotencyKey, setIdempotencyKey] = useState<string>(() => 'order_' + crypto.randomUUID());

  // Canonical server delivery quote state (zero frontend matching algorithms)
  const [deliveryQuote, setDeliveryQuote] = useState<DeliveryQuoteResponse | null>(null);
  const [isQuoting, setIsQuoting] = useState<boolean>(false);

  // Derive enabled payment methods strictly from workspace settings
  const enabledPaymentMethods = useMemo(() => {
    const methods: { code: string; label: string }[] = [];
    const ps = currentWorkspace.paymentSettings;
    if (ps) {
      if (ps.cod_enabled) {
        methods.push({ code: 'cod', label: 'Cash on delivery' });
      }
      if (ps.jazzcash?.enabled && (ps.jazzcash.account_title || ps.jazzcash.account_number)) {
        methods.push({ code: 'jazzcash', label: 'JazzCash' });
      }
      if (ps.easypaisa?.enabled && (ps.easypaisa.account_title || ps.easypaisa.account_number)) {
        methods.push({ code: 'easypaisa', label: 'EasyPaisa' });
      }
      if (ps.bank_transfer?.enabled && (ps.bank_transfer.account_number || ps.bank_transfer.iban)) {
        methods.push({ code: 'bank_transfer', label: 'Bank transfer' });
      }
    }
    return methods;
  }, [currentWorkspace.paymentSettings]);

  const [paymentMethod, setPaymentMethod] = useState<string>('');

  useEffect(() => {
    if (enabledPaymentMethods.length > 0) {
      if (!paymentMethod || !enabledPaymentMethods.some((m) => m.code === paymentMethod)) {
        setPaymentMethod(enabledPaymentMethods[0].code);
      }
    } else {
      setPaymentMethod('');
    }
  }, [enabledPaymentMethods, paymentMethod]);

  // Request canonical delivery quote from backend
  useEffect(() => {
    if (fulfillmentType === 'pickup') {
      setDeliveryQuote({
        status: 'configured',
        fee: 0,
        min_order: null,
        matched_zone_id: null,
        matched_zone_name: null,
      });
      setIsQuoting(false);
      return;
    }

    let isCancelled = false;
    setIsQuoting(true);

    const timer = setTimeout(async () => {
      try {
        const quote = await ordersApi.getDeliveryQuote({
          area: area.trim() || undefined,
          delivery_address: address.trim() || undefined,
        });
        if (!isCancelled) {
          setDeliveryQuote(quote);
        }
      } catch (err) {
        if (!isCancelled) {
          setDeliveryQuote(null);
        }
      } finally {
        if (!isCancelled) {
          setIsQuoting(false);
        }
      }
    }, 250);

    return () => {
      isCancelled = true;
      clearTimeout(timer);
    };
  }, [fulfillmentType, area, address]);

  const handleAddItem = (itemId: string) => {
    const existing = selectedItems.find((i) => i.id === itemId);
    if (existing) {
      setSelectedItems(
        selectedItems.map((i) =>
          i.id === itemId ? { ...i, quantity: i.quantity + 1 } : i
        )
      );
    } else {
      setSelectedItems([...selectedItems, { id: itemId, quantity: 1 }]);
    }
    setErrors((prev) => ({ ...prev, items: undefined }));
  };

  const handleRemoveItem = (itemId: string) => {
    setSelectedItems(selectedItems.filter((i) => i.id !== itemId));
  };

  const subtotal = selectedItems.reduce((sum, sel) => {
    const item = menuItems.find((m) => m.id === sel.id);
    return sum + (item ? item.price * sel.quantity : 0);
  }, 0);

  const deliveryFee = fulfillmentType === 'pickup' ? 0 : (deliveryQuote?.fee ?? null);
  const isDeliveryConfigured = fulfillmentType === 'pickup' ? true : deliveryFee !== null;
  const total = isDeliveryConfigured ? subtotal + (deliveryFee ?? 0) : null;
  const isMinOrderViolated =
    fulfillmentType === 'delivery' &&
    deliveryQuote?.min_order !== null &&
    deliveryQuote?.min_order !== undefined &&
    subtotal > 0 &&
    subtotal < deliveryQuote.min_order;

  // Why Place order cannot be pressed right now, said in plain words next to the button (never a silently disabled button).
  const blockedReason = (() => {
    if (enabledPaymentMethods.length === 0) return 'No payment method is set up. Turn one on in Settings.';
    if (fulfillmentType === 'delivery' && !isQuoting && !isDeliveryConfigured) return 'Delivery fee is not set up for this business.';
    if (isMinOrderViolated) {
      return `Add ${formatPKR(deliveryQuote!.min_order! - subtotal)} more: the minimum for ${deliveryQuote?.matched_zone_name || 'delivery'} is ${formatPKR(deliveryQuote!.min_order!)}.`;
    }
    return null;
  })();

  const validate = (): FieldErrors => {
    const next: FieldErrors = {};
    if (!customerName.trim()) next.customerName = 'Add the customer name.';
    if (!customerPhone.trim()) next.customerPhone = 'Add a phone number.';
    if (selectedItems.length === 0) next.items = 'Add at least one item.';
    return next;
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isCreatingOrder) return;

    const found = validate();
    setErrors(found);
    if (Object.keys(found).length > 0) {
      const first = found.customerName ? 'customer-name' : found.customerPhone ? 'customer-phone' : 'items';
      document.getElementById(`${ids}-${first}`)?.focus();
      return;
    }

    if (enabledPaymentMethods.length === 0) {
      toast.error('No payment method configured for this business.');
      return;
    }

    if (fulfillmentType === 'delivery' && !isDeliveryConfigured) {
      toast.error('Cannot place order: Delivery fee is not configured for this business.');
      return;
    }

    if (isMinOrderViolated) {
      toast.error(`Minimum order amount of ${formatPKR(deliveryQuote!.min_order!)} required for ${deliveryQuote?.matched_zone_name || 'delivery'}.`);
      return;
    }

    const orderItems = selectedItems.map((sel) => {
      const item = menuItems.find((m) => m.id === sel.id)!;
      return {
        id: `oi_${Date.now()}_${Math.random()}`,
        menuItemId: item.id,
        name: item.name,
        price: item.price,
        quantity: sel.quantity,
      };
    });

    const normalizePhone = (input: string): string => {
      const digits = input.replace(/\D/g, '');
      if (!digits) return '';
      if (digits.startsWith('92') && digits.length === 12) return `+${digits}`;
      if (digits.startsWith('03') && digits.length === 11) return `+92${digits.slice(1)}`;
      if (digits.startsWith('3') && digits.length === 10) return `+92${digits}`;
      return input.trim();
    };

    const resetForm = () => {
      setCustomerName('');
      setCustomerPhone('');
      setArea('');
      setAddress('');
      setSelectedItems([]);
      setNotes('');
      setErrors({});
      setFulfillmentType('delivery');
      setDeliveryQuote(null);
      setIdempotencyKey('order_' + crypto.randomUUID());
    };

    const currentCity = currentWorkspace.city;
    const computedAddress = address || (area ? (currentCity ? `${area}, ${currentCity}` : area) : '');

    try {
      await createOrder({
        customerName: customerName.trim() || 'Walk-in / Phone Customer',
        customerPhone: normalizePhone(customerPhone),
        area: fulfillmentType === 'delivery' ? area.trim() : '',
        deliveryAddress: fulfillmentType === 'delivery' ? computedAddress.trim() : '',
        fulfillmentType,
        idempotencyKey,
        items: orderItems,
        subtotal,
        deliveryFee: deliveryFee ?? 0,
        discount: 0,
        total: total ?? subtotal,
        paymentMethod: paymentMethod || 'cod',
        notes: notes.trim() || undefined,
      });

      resetForm();
      setQuickOrderModalOpen(false);
      toast.success('Order placed');
    } catch (err: any) {
      toast.error(err.message || 'Failed to create order');
    }
  };

  const handleOpenChange = (open: boolean) => {
    if (!open) {
      setCustomerName('');
      setCustomerPhone('');
      setArea('');
      setAddress('');
      setSelectedItems([]);
      setNotes('');
      setErrors({});
      setDeliveryQuote(null);
      setIdempotencyKey('order_' + crypto.randomUUID());
    }
    setQuickOrderModalOpen(open);
  };

  const errorList = [errors.customerName, errors.customerPhone, errors.items].filter(Boolean) as string[];
  const feeText =
    fulfillmentType === 'pickup'
      ? 'No fee'
      : isQuoting
        ? null
        : deliveryFee === null
          ? 'Not set up'
          : deliveryFee === 0
            ? 'Free'
            : `${formatPKR(deliveryFee)}${deliveryQuote?.matched_zone_name ? ` (${deliveryQuote.matched_zone_name})` : ''}`;

  return (
    <Sheet open={isQuickOrderModalOpen} onOpenChange={handleOpenChange}>
      <SheetContent side="right" className="flex w-full flex-col gap-0 overflow-hidden p-0 sm:max-w-lg" data-testid="new-order-sheet">
        <div className="shrink-0 border-b border-line bg-paper px-4 pb-4 pt-4 pr-16 sm:px-6">
          <SheetTitle className="text-xl font-bold text-ink">New order</SheetTitle>
          <SheetDescription className="mt-1 text-sm text-ink-muted">For an order taken by phone or at the counter.</SheetDescription>
        </div>

        <form id={`${ids}-form`} onSubmit={handleSubmit} noValidate className="min-h-0 flex-1 space-y-6 overflow-y-auto overscroll-contain px-4 py-5 sm:px-6">
          <fieldset>
            <legend className={fieldLabel}>How the customer gets it</legend>
            <div role="radiogroup" aria-label="How the customer gets it" className="flex gap-1 rounded-xl border border-line bg-counter p-1">
              {(['delivery', 'pickup'] as const).map((type) => (
                <button
                  key={type}
                  type="button"
                  role="radio"
                  aria-checked={fulfillmentType === type}
                  onClick={() => setFulfillmentType(type)}
                  className={cn(segment, fulfillmentType === type ? 'bg-paper text-ink shadow-none ring-1 ring-line-strong' : 'text-ink-muted hover:text-ink')}
                >
                  {type === 'delivery' ? 'Delivery' : 'Pick-up'}
                </button>
              ))}
            </div>
          </fieldset>

          <section aria-labelledby={`${ids}-customer`} className="space-y-4">
            <h3 id={`${ids}-customer`} className="text-base font-semibold text-ink">Customer</h3>
            <div>
              <label htmlFor={`${ids}-customer-name`} className={fieldLabel}>Name</label>
              <Input
                id={`${ids}-customer-name`}
                value={customerName}
                onChange={(e) => { setCustomerName(e.target.value); if (errors.customerName) setErrors((p) => ({ ...p, customerName: undefined })); }}
                placeholder="Asad Ali"
                autoComplete="off"
                aria-invalid={Boolean(errors.customerName)}
                aria-describedby={errors.customerName ? `${ids}-customer-name-error` : undefined}
                className={cn(errors.customerName && 'border-danger')}
              />
              {errors.customerName && <p id={`${ids}-customer-name-error`} className={fieldError}>{errors.customerName}</p>}
            </div>
            <div>
              <label htmlFor={`${ids}-customer-phone`} className={fieldLabel}>Phone number</label>
              <div className="relative flex items-center">
                <span className="pointer-events-none absolute left-3.5 text-sm font-medium text-ink-muted" aria-hidden="true">+92</span>
                <Input
                  id={`${ids}-customer-phone`}
                  type="tel"
                  inputMode="tel"
                  value={customerPhone}
                  onChange={(e) => { setCustomerPhone(e.target.value); if (errors.customerPhone) setErrors((p) => ({ ...p, customerPhone: undefined })); }}
                  placeholder="300 1234567"
                  autoComplete="off"
                  aria-invalid={Boolean(errors.customerPhone)}
                  aria-describedby={errors.customerPhone ? `${ids}-customer-phone-error` : undefined}
                  className={cn('pl-12', errors.customerPhone && 'border-danger')}
                />
              </div>
              {errors.customerPhone && <p id={`${ids}-customer-phone-error`} className={fieldError}>{errors.customerPhone}</p>}
            </div>
            {fulfillmentType === 'delivery' && (
              <div className="grid gap-4 sm:grid-cols-2">
                <div>
                  <label htmlFor={`${ids}-area`} className={fieldLabel}>Area</label>
                  <Input id={`${ids}-area`} value={area} onChange={(e) => setArea(e.target.value)} placeholder="Latifabad" autoComplete="off" />
                </div>
                <div>
                  <label htmlFor={`${ids}-address`} className={fieldLabel}>Street and house</label>
                  <Input id={`${ids}-address`} value={address} onChange={(e) => setAddress(e.target.value)} placeholder="House 12, Street 4" autoComplete="off" />
                </div>
              </div>
            )}
          </section>

          <fieldset>
            <legend className={fieldLabel}>Payment</legend>
            {enabledPaymentMethods.length === 0 ? (
              <p className="rounded-xl border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="status">
                No payment method is set up. Turn one on in Settings to take orders.
              </p>
            ) : (
              <div role="radiogroup" aria-label="Payment" className="grid gap-2 sm:grid-cols-2">
                {enabledPaymentMethods.map((m) => (
                  <button
                    key={m.code}
                    type="button"
                    role="radio"
                    aria-checked={paymentMethod === m.code}
                    onClick={() => setPaymentMethod(m.code)}
                    className={cn(
                      'flex min-h-11 items-center gap-3 rounded-lg border px-3 text-left text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent',
                      paymentMethod === m.code ? 'border-accent bg-accent-soft font-semibold text-ink' : 'border-line-strong bg-paper text-ink hover:bg-counter'
                    )}
                  >
                    <span className={cn('h-4 w-4 shrink-0 rounded-full border-2', paymentMethod === m.code ? 'border-accent bg-accent' : 'border-line-strong')} aria-hidden="true" />
                    <span className="truncate">{m.label}</span>
                  </button>
                ))}
              </div>
            )}
          </fieldset>

          <section aria-labelledby={`${ids}-menu`}>
            <h3 id={`${ids}-menu`} className="mb-1 text-base font-semibold text-ink">Add items</h3>
            <p className="mb-2 text-sm text-ink-muted">Tap an item to add one. Tap again to add another.</p>
            <ul
              id={`${ids}-items`}
              tabIndex={-1}
              aria-invalid={Boolean(errors.items)}
              aria-describedby={errors.items ? `${ids}-items-error` : undefined}
              className={cn('max-h-64 divide-y divide-line overflow-y-auto rounded-xl border bg-paper focus:outline-none', errors.items ? 'border-danger' : 'border-line')}
              data-testid="new-order-menu"
            >
              {menuItems.length === 0 && <li className="px-4 py-3 text-sm text-ink-muted">Your menu has no items yet.</li>}
              {menuItems.map((item) => {
                const count = selectedItems.find((s) => s.id === item.id)?.quantity ?? 0;
                return (
                  <li key={item.id}>
                    <button
                      type="button"
                      onClick={() => handleAddItem(item.id)}
                      className="flex min-h-11 w-full items-center justify-between gap-3 px-4 py-2.5 text-left transition-colors hover:bg-counter focus-visible:bg-counter focus-visible:outline-none"
                      aria-label={`Add ${item.name}, ${formatPKR(item.price)}${count ? `, ${count} in the order` : ''}`}
                    >
                      <span className="min-w-0 truncate text-sm font-medium text-ink">{item.name}</span>
                      <span className="flex shrink-0 items-center gap-2 text-sm tabular-nums text-ink-muted">
                        {count > 0 && <span className="font-semibold text-accent">{count}×</span>}
                        {formatPKR(item.price)}
                      </span>
                    </button>
                  </li>
                );
              })}
            </ul>
            {errors.items && <p id={`${ids}-items-error`} className={fieldError}>{errors.items}</p>}
          </section>

          {selectedItems.length > 0 && (
            <section aria-labelledby={`${ids}-order`} data-testid="new-order-basket">
              <h3 id={`${ids}-order`} className="mb-2 text-base font-semibold text-ink">This order</h3>
              <ul className="divide-y divide-line rounded-xl border border-line bg-paper">
                {selectedItems.map((sel) => {
                  const item = menuItems.find((m) => m.id === sel.id);
                  if (!item) return null;
                  return (
                    <li key={sel.id} className="flex items-center gap-3 py-1 pl-4 pr-1">
                      <span className="w-8 shrink-0 text-sm font-semibold tabular-nums text-ink">{sel.quantity}×</span>
                      <span className="min-w-0 flex-1 truncate text-sm text-ink">{item.name}</span>
                      <span className="shrink-0 text-sm font-semibold tabular-nums text-ink">{formatPKR(item.price * sel.quantity)}</span>
                      <button
                        type="button"
                        onClick={() => handleRemoveItem(sel.id)}
                        className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink-muted transition-colors hover:bg-danger-soft hover:text-danger focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                        aria-label={`Remove ${item.name}`}
                      >
                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                      </button>
                    </li>
                  );
                })}
              </ul>
            </section>
          )}

          <div>
            <label htmlFor={`${ids}-notes`} className={fieldLabel}>Note for the kitchen <span className="font-normal text-ink-muted">(optional)</span></label>
            <Input id={`${ids}-notes`} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Less spicy, no onion" autoComplete="off" />
          </div>
        </form>

        {/* Pinned under the scrolling form, above the phone's home bar: the bill and the one action. */}
        <div className="shrink-0 space-y-3 border-t border-line bg-paper px-4 pt-3 sm:px-6" style={{ paddingBottom: 'max(0.75rem, env(safe-area-inset-bottom))' }} data-testid="new-order-actions">
          <dl className="space-y-1 text-sm">
            <div className="flex items-center justify-between text-ink-muted">
              <dt>Items</dt>
              <dd className="tabular-nums text-ink">{formatPKR(subtotal)}</dd>
            </div>
            <div className="flex items-center justify-between text-ink-muted">
              <dt>{fulfillmentType === 'pickup' ? 'Pick-up fee' : 'Delivery fee'}</dt>
              <dd className={cn('tabular-nums', deliveryFee === null && fulfillmentType === 'delivery' && !isQuoting ? 'text-warning' : 'text-ink')}>
                {feeText ?? (
                  <span className="inline-flex items-center gap-1.5 text-ink-muted"><Loader2 className="h-3.5 w-3.5 animate-spin" aria-hidden="true" />Checking</span>
                )}
              </dd>
            </div>
            <div className="flex items-center justify-between border-t border-line pt-2 text-base font-bold text-ink">
              <dt>Total</dt>
              <dd className="tabular-nums" data-testid="new-order-total">
                {selectedItems.length === 0 ? <span className="font-normal text-ink-muted">Add items</span> : total !== null ? formatPKR(total) : `${formatPKR(subtotal)} + delivery`}
              </dd>
            </div>
          </dl>

          {(errorList.length > 0 || blockedReason) && (
            <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft px-3 py-2 text-sm text-danger" data-testid="new-order-problems">
              {errorList.length > 0 ? (
                <ul className="space-y-0.5">{errorList.map((msg) => <li key={msg}>{msg}</li>)}</ul>
              ) : (
                <p>{blockedReason}</p>
              )}
            </div>
          )}

          <div className="flex gap-2">
            <Button type="button" variant="outline" onClick={() => handleOpenChange(false)} className="min-h-11">
              Cancel
            </Button>
            <Button
              type="submit"
              form={`${ids}-form`}
              className="min-h-11 flex-1"
              disabled={isCreatingOrder || Boolean(blockedReason) || (fulfillmentType === 'delivery' && !isDeliveryConfigured)}
              data-testid="new-order-submit"
            >
              {isCreatingOrder ? (
                <>
                  <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                  Placing order
                </>
              ) : (
                'Place order'
              )}
            </Button>
          </div>
        </div>
      </SheetContent>
    </Sheet>
  );
}
