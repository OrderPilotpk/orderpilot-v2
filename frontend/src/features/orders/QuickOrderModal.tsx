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
import { Trash2, UtensilsCrossed } from 'lucide-react';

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
      <DialogContent className="max-w-md max-h-[90vh] overflow-y-auto p-6 rounded-2xl">
        <DialogHeader>
          <DialogTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
            <UtensilsCrossed className="w-5 h-5 text-[#16A34A]" />
            Create New Manual Order
          </DialogTitle>
        </DialogHeader>

        <form onSubmit={handleSubmit} className="space-y-4 mt-3">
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

          <div className="grid grid-cols-2 gap-3.5">
            <div className="space-y-1.5">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
                Area
              </label>
              <Input
                value={area}
                onChange={(e) => setArea(e.target.value)}
                placeholder="Latifabad Unit 7"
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

              <div className="pt-2.5 border-t border-slate-100 flex items-center justify-between font-bold text-slate-900 text-sm">
                <span>Total Bill (inc. Delivery):</span>
                <span className="text-[#16A34A]">{formatPKR(total)}</span>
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
              disabled={selectedItems.length === 0}
              className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold h-10 px-4 text-xs shadow-xs"
            >
              Place Order ({formatPKR(total)})
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
