import { useState } from 'react';
import { useUIStore } from '../../store/ui.store';
import { useOrders } from '../../hooks/useOrders';
import { useCatalog } from '../../hooks/useCatalog';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { formatPKR } from '../../lib/utils';
import { Plus, Trash2 } from 'lucide-react';

export function QuickOrderModal() {
  const { isQuickOrderModalOpen, setQuickOrderModalOpen } = useUIStore();
  const { createOrder } = useOrders();
  const { items: menuItems } = useCatalog();

  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [area, setArea] = useState('');
  const [address, setAddress] = useState('');
  const [selectedItems, setSelectedItems] = useState<{ id: string; quantity: number }[]>([]);
  const [notes, setNotes] = useState('');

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

  const deliveryFee = 150;
  const total = subtotal > 0 ? subtotal + deliveryFee : 0;

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (selectedItems.length === 0) return;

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

    await createOrder({
      customerName: customerName || 'Walk-in / Phone Customer',
      customerPhone: customerPhone ? `+92 ${customerPhone}` : '+92 300 0000000',
      area,
      deliveryAddress: address || `${area}, Hyderabad`,
      items: orderItems,
      subtotal,
      deliveryFee,
      discount: 0,
      total,
      paymentMethod: 'cod',
      notes,
    });

    setQuickOrderModalOpen(false);
    // reset
    setCustomerName('');
    setCustomerPhone('');
    setSelectedItems([]);
    setNotes('');
  };

  return (
    <Dialog open={isQuickOrderModalOpen} onOpenChange={setQuickOrderModalOpen}>
      <DialogContent className="max-w-md max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Create New Manual Order</DialogTitle>
        </DialogHeader>

        <form onSubmit={handleSubmit} className="space-y-4">
          <div className="grid grid-cols-2 gap-3">
            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Customer Name
              </label>
              <Input
                value={customerName}
                onChange={(e) => setCustomerName(e.target.value)}
                placeholder="e.g. Asad Ali"
                required
              />
            </div>
            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Phone Number
              </label>
              <div className="relative flex items-center">
                <span className="absolute left-2.5 text-xs font-bold text-brand-muted pointer-events-none">
                  +92
                </span>
                <Input
                  value={customerPhone}
                  onChange={(e) => setCustomerPhone(e.target.value)}
                  className="pl-11 text-xs"
                  placeholder="300 1234567"
                  required
                />
              </div>
            </div>
          </div>

          <div className="grid grid-cols-2 gap-3">
            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Area
              </label>
              <Input
                value={area}
                onChange={(e) => setArea(e.target.value)}
                placeholder="Latifabad Unit 7"
              />
            </div>
            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Street / House
              </label>
              <Input
                value={address}
                onChange={(e) => setAddress(e.target.value)}
                placeholder="House 12, Street 4"
              />
            </div>
          </div>

          {/* Item Selector */}
          <div className="space-y-2 pt-2 border-t border-brand-border">
            <label className="text-xs font-semibold uppercase text-brand-slate block">
              Select Menu Items
            </label>
            <div className="grid grid-cols-2 gap-2 max-h-36 overflow-y-auto p-1 bg-brand-bg rounded-lg border border-brand-border">
              {menuItems.map((item) => (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => handleAddItem(item.id)}
                  className="p-2 text-left text-xs bg-white rounded border border-brand-border hover:border-brand-primary transition-colors flex flex-col justify-between"
                >
                  <span className="font-semibold text-brand-navy truncate">
                    {item.name}
                  </span>
                  <span className="text-[11px] text-brand-primary font-bold">
                    {formatPKR(item.price)}
                  </span>
                </button>
              ))}
            </div>
          </div>

          {/* Selected Items Basket */}
          {selectedItems.length > 0 && (
            <div className="space-y-1.5 p-3 rounded-lg border border-brand-border bg-white text-xs">
              <span className="font-bold text-brand-navy block mb-1">
                Order Basket
              </span>
              {selectedItems.map((sel) => {
                const item = menuItems.find((m) => m.id === sel.id);
                if (!item) return null;
                return (
                  <div
                    key={sel.id}
                    className="flex items-center justify-between text-xs py-1 border-b border-brand-border/40 last:border-0"
                  >
                    <span>
                      {sel.quantity}× {item.name}
                    </span>
                    <div className="flex items-center gap-2">
                      <span className="font-semibold text-brand-navy">
                        {formatPKR(item.price * sel.quantity)}
                      </span>
                      <button
                        type="button"
                        onClick={() => handleRemoveItem(sel.id)}
                        className="text-status-danger hover:opacity-80 p-0.5"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    </div>
                  </div>
                );
              })}

              <div className="pt-2 border-t border-brand-border flex items-center justify-between font-bold text-brand-navy text-sm">
                <span>Total Bill (inc. Delivery):</span>
                <span className="text-brand-primary">{formatPKR(total)}</span>
              </div>
            </div>
          )}

          <div className="pt-2 flex justify-end gap-2">
            <Button
              type="button"
              variant="outline"
              onClick={() => setQuickOrderModalOpen(false)}
            >
              Cancel
            </Button>
            <Button
              type="submit"
              disabled={selectedItems.length === 0}
              className="font-bold"
            >
              Place Order ({formatPKR(total)})
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
