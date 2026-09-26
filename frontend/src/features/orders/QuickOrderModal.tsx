import { useState, useEffect, useMemo } from 'react';
import { toast } from 'sonner';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useOrders } from '../../hooks/useOrders';
import { useCatalog } from '../../hooks/useCatalog';
import { ordersApi } from '../../api/orders.api';
import { DeliveryQuoteResponse } from '../../types';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { formatPKR, cn } from '../../lib/utils';
import { Trash2, UtensilsCrossed, Truck, Store, AlertCircle, Loader2 } from 'lucide-react';

export function QuickOrderModal() {
  const { isQuickOrderModalOpen, setQuickOrderModalOpen } = useUIStore();
  const { createOrder, isCreatingOrder } = useOrders();
  const { items: menuItems } = useCatalog();
  const { currentWorkspace } = useWorkspaceStore();

  const [fulfillmentType, setFulfillmentType] = useState<'delivery' | 'pickup'>('delivery');
  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [area, setArea] = useState('');
  const [address, setAddress] = useState('');
  const [selectedItems, setSelectedItems] = useState<{ id: string; quantity: number }[]>([]);
  const [notes, setNotes] = useState('');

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
        methods.push({ code: 'cod', label: 'Cash on Delivery (COD)' });
      }
      if (ps.jazzcash?.enabled && (ps.jazzcash.account_title || ps.jazzcash.account_number)) {
        methods.push({ code: 'jazzcash', label: 'JazzCash' });
      }
      if (ps.easypaisa?.enabled && (ps.easypaisa.account_title || ps.easypaisa.account_number)) {
        methods.push({ code: 'easypaisa', label: 'EasyPaisa' });
      }
      if (ps.bank_transfer?.enabled && (ps.bank_transfer.account_number || ps.bank_transfer.iban)) {
        methods.push({ code: 'bank_transfer', label: 'Bank Transfer' });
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

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (selectedItems.length === 0 || isCreatingOrder) return;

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
      toast.success('Manual order placed successfully');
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
      setDeliveryQuote(null);
      setIdempotencyKey('order_' + crypto.randomUUID());
    }
    setQuickOrderModalOpen(open);
  };

  return (
    <Dialog open={isQuickOrderModalOpen} onOpenChange={handleOpenChange}>
      <DialogContent className="max-w-md max-h-[90vh] overflow-y-auto p-6 rounded-2xl">
        <DialogHeader>
          <DialogTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
            <UtensilsCrossed className="w-5 h-5 text-[#16A34A]" />
            Create New Manual Order
          </DialogTitle>
        </DialogHeader>

        <form onSubmit={handleSubmit} className="space-y-4 mt-3">
          {/* Fulfillment Selection (Delivery vs Pickup) */}
          <div className="space-y-1.5">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Fulfillment Type
            </label>
            <div className="grid grid-cols-2 gap-2 bg-slate-100 p-1 rounded-xl">
              <button
                type="button"
                onClick={() => setFulfillmentType('delivery')}
                className={cn(
                  'flex items-center justify-center gap-2 py-2 text-xs font-semibold rounded-lg transition-colors',
                  fulfillmentType === 'delivery'
                    ? 'bg-white text-slate-900 shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                )}
              >
                <Truck className="w-3.5 h-3.5" />
                Delivery
              </button>
              <button
                type="button"
                onClick={() => setFulfillmentType('pickup')}
                className={cn(
                  'flex items-center justify-center gap-2 py-2 text-xs font-semibold rounded-lg transition-colors',
                  fulfillmentType === 'pickup'
                    ? 'bg-white text-slate-900 shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                )}
              >
                <Store className="w-3.5 h-3.5" />
                Takeaway / Pickup
              </button>
            </div>
          </div>

          <div className="grid grid-cols-2 gap-3.5">
            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                Customer Name
              </label>
              <Input
                value={customerName}
                onChange={(e) => setCustomerName(e.target.value)}
                placeholder="e.g. Asad Ali"
                className="w-full text-xs h-11 px-3.5 rounded-xl border-slate-200"
                required
              />
            </div>
            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                Phone Number
              </label>
              <div className="relative flex items-center">
                <span className="absolute left-3 text-xs font-bold text-slate-400 pointer-events-none">
                  +92
                </span>
                <Input
                  value={customerPhone}
                  onChange={(e) => setCustomerPhone(e.target.value)}
                  className="pl-11 text-xs h-11 rounded-xl border-slate-200"
                  placeholder="300 1234567"
                  required
                />
              </div>
            </div>
          </div>

          {fulfillmentType === 'delivery' && (
            <div className="grid grid-cols-2 gap-3.5">
              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Area / Zone
                </label>
                <Input
                  value={area}
                  onChange={(e) => setArea(e.target.value)}
                  placeholder="e.g. Gulberg III"
                  className="w-full text-xs h-11 px-3.5 rounded-xl border-slate-200"
                />
              </div>
              <div className="space-y-1.5">
                <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                  Street / House
                </label>
                <Input
                  value={address}
                  onChange={(e) => setAddress(e.target.value)}
                  placeholder="House 12, Street 4"
                  className="w-full text-xs h-11 px-3.5 rounded-xl border-slate-200"
                />
              </div>
            </div>
          )}

          {/* Payment Method Selector */}
          <div className="space-y-1.5">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Payment Method
            </label>
            {enabledPaymentMethods.length === 0 ? (
              <div className="p-3 bg-rose-50 border border-rose-200 rounded-xl flex items-center gap-2 text-rose-700 text-xs">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>No payment method configured. Please enable payment methods in Settings.</span>
              </div>
            ) : (
              <div className="grid grid-cols-2 gap-2">
                {enabledPaymentMethods.map((m) => (
                  <button
                    key={m.code}
                    type="button"
                    onClick={() => setPaymentMethod(m.code)}
                    className={cn(
                      'p-2.5 text-left text-xs rounded-xl border transition-colors flex items-center justify-between',
                      paymentMethod === m.code
                        ? 'border-[#16A34A] bg-emerald-50 text-slate-900 font-semibold shadow-2xs'
                        : 'border-slate-200 text-slate-700 hover:bg-slate-50'
                    )}
                  >
                    <span className="truncate">{m.label}</span>
                    {paymentMethod === m.code && (
                      <span className="w-2 h-2 rounded-full bg-[#16A34A] shrink-0" />
                    )}
                  </button>
                ))}
              </div>
            )}
          </div>

          {/* Item Selector */}
          <div className="space-y-2 pt-3 border-t border-slate-100">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Select Menu Items
            </label>
            <div className="grid grid-cols-2 gap-2 max-h-36 overflow-y-auto p-1.5 bg-slate-50 rounded-xl border border-slate-200">
              {menuItems.map((item) => (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => handleAddItem(item.id)}
                  className="p-2.5 text-left text-xs bg-white rounded-lg border border-slate-200/80 hover:border-[#16A34A] transition-colors flex flex-col justify-between shadow-2xs"
                >
                  <span className="font-semibold text-slate-900 truncate">
                    {item.name}
                  </span>
                  <span className="text-[11px] text-[#16A34A] font-bold mt-1">
                    {formatPKR(item.price)}
                  </span>
                </button>
              ))}
            </div>
          </div>

          {/* Selected Items Basket */}
          {selectedItems.length > 0 && (
            <div className="space-y-2 p-4 rounded-2xl border border-slate-200/80 bg-white text-xs shadow-xs">
              <span className="font-bold text-slate-900 block mb-1">
                Order Basket
              </span>
              {selectedItems.map((sel) => {
                const item = menuItems.find((m) => m.id === sel.id);
                if (!item) return null;
                return (
                  <div
                    key={sel.id}
                    className="flex items-center justify-between text-xs py-1.5 border-b border-slate-100 last:border-0"
                  >
                    <span className="text-slate-700">
                      {sel.quantity}× {item.name}
                    </span>
                    <div className="flex items-center gap-2.5">
                      <span className="font-semibold text-slate-900">
                        {formatPKR(item.price * sel.quantity)}
                      </span>
                      <button
                        type="button"
                        onClick={() => handleRemoveItem(sel.id)}
                        className="text-rose-500 hover:text-rose-700 p-0.5"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    </div>
                  </div>
                );
              })}

              {/* Delivery / Fulfillment Fee Line */}
              <div className="pt-2 flex items-center justify-between text-xs text-slate-600">
                <span>{fulfillmentType === 'pickup' ? 'Takeaway / Pickup Fee:' : 'Delivery Fee:'}</span>
                {fulfillmentType === 'pickup' ? (
                  <span className="text-[#16A34A] font-semibold">Free (Rs 0)</span>
                ) : isQuoting ? (
                  <span className="flex items-center gap-1 text-slate-400">
                    <Loader2 className="w-3 h-3 animate-spin" />
                    Calculating...
                  </span>
                ) : deliveryFee === null ? (
                  <span className="text-amber-600 font-semibold bg-amber-50 px-2 py-0.5 rounded-md border border-amber-200">
                    Delivery fee not configured
                  </span>
                ) : deliveryFee === 0 ? (
                  <span className="text-[#16A34A] font-semibold">Free Delivery (Rs 0)</span>
                ) : (
                  <span className="font-semibold text-slate-900">
                    {formatPKR(deliveryFee)}
                    {deliveryQuote?.matched_zone_name ? ` (${deliveryQuote.matched_zone_name})` : ''}
                  </span>
                )}
              </div>

              {isMinOrderViolated && (
                <div className="text-[11px] text-amber-700 bg-amber-50 p-2 rounded-lg border border-amber-200">
                  Minimum order amount of {formatPKR(deliveryQuote!.min_order!)} required for {deliveryQuote?.matched_zone_name || 'delivery'}. (Short by {formatPKR(deliveryQuote!.min_order! - subtotal)})
                </div>
              )}

              <div className="pt-2.5 border-t border-slate-100 flex items-center justify-between font-bold text-slate-900 text-sm">
                <span>Total Bill:</span>
                <span className="text-[#16A34A]">
                  {isDeliveryConfigured && total !== null ? formatPKR(total) : `${formatPKR(subtotal)} (excl. delivery)`}
                </span>
              </div>
            </div>
          )}

          <div className="pt-3 flex justify-end gap-2.5 border-t border-slate-100">
            <Button
              type="button"
              variant="outline"
              onClick={() => setQuickOrderModalOpen(false)}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
            >
              Cancel
            </Button>
            <Button
              type="submit"
              disabled={
                selectedItems.length === 0 ||
                isCreatingOrder ||
                enabledPaymentMethods.length === 0 ||
                (fulfillmentType === 'delivery' && !isDeliveryConfigured) ||
                isMinOrderViolated
              }
              className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold h-10 px-4 text-xs shadow-xs disabled:opacity-50 flex items-center gap-1.5"
            >
              {isCreatingOrder ? (
                <>
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                  Creating Order...
                </>
              ) : enabledPaymentMethods.length === 0 ? (
                'No payment method configured'
              ) : fulfillmentType === 'delivery' && !isDeliveryConfigured ? (
                'Delivery fee not configured'
              ) : isDeliveryConfigured && total !== null ? (
                `Place Order (${formatPKR(total)})`
              ) : (
                'Place Order'
              )}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
