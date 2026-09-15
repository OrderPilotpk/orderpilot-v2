import React, { useState } from 'react';
import { X, Building2 } from 'lucide-react';
import { BusinessType, PlanType } from '../mock/mockAdminData';

interface AddBusinessModalProps {
  isOpen: boolean;
  onClose: () => void;
  onAdd: (newBiz: any) => void;
}

export function AddBusinessModal({ isOpen, onClose, onAdd }: AddBusinessModalProps) {
  const [name, setName] = useState('');
  const [type, setType] = useState<BusinessType>('restaurant');
  const [ownerName, setOwnerName] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [plan, setPlan] = useState<PlanType>('Starter');
  const [address, setAddress] = useState('');

  if (!isOpen) return null;

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!name || !ownerName || !email) return;

    onAdd({
      id: `biz-${Date.now().toString().slice(-4)}`,
      name,
      type,
      ownerName,
      email,
      phone: phone || '+92 300 0000000',
      status: 'active',
      plan,
      whatsappStatus: 'setup_pending',
      whatsappNumber: phone || '+92 300 0000000',
      aiEnabled: true,
      onboardingStatus: 'complete',
      joinedAt: new Date().toISOString().split('T')[0],
      lastActiveAt: 'Just now',
      address: address || 'Main Commercial Area, Lahore',
      timezone: 'Asia/Karachi',
      currency: 'PKR',
      metrics: {
        customersCount: 0,
        newCustomersCount: 0,
        returningCustomersCount: 0,
        revenue: 0,
        totalTransactions: 0,
        completedTransactions: 0,
        pendingTransactions: 0,
        cancelledTransactions: 0,
      },
      operationalConfig: {
        orderingEnabled: true,
      },
    });
    onClose();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-brand-border space-y-5">
        <div className="flex items-center justify-between border-b border-brand-border/60 pb-4">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-brand-primary-light text-brand-primary-hover">
              <Building2 className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-lg font-bold text-brand-navy">Add New Business</h2>
              <p className="text-xs text-brand-muted">Onboard a new store or business tenant</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="space-y-4">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">Business Name *</label>
              <input
                type="text"
                required
                value={name}
                onChange={(e) => setName(e.target.value)}
                placeholder="e.g. Royal Sweets & Bakers"
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">Business Type *</label>
              <select
                value={type}
                onChange={(e) => setType(e.target.value as BusinessType)}
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy capitalize"
              >
                <option value="restaurant">Restaurant</option>
                <option value="salon">Salon</option>
                <option value="clinic">Clinic</option>
                <option value="ecommerce">Ecommerce</option>
                <option value="agency">Agency</option>
                <option value="other">Other</option>
              </select>
            </div>

            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">Owner Name *</label>
              <input
                type="text"
                required
                value={ownerName}
                onChange={(e) => setOwnerName(e.target.value)}
                placeholder="e.g. Asad Umar"
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">Owner Email *</label>
              <input
                type="email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="e.g. owner@royalsweets.pk"
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">WhatsApp Phone Number</label>
              <input
                type="text"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="+92 300 1234567"
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">Initial Plan *</label>
              <select
                value={plan}
                onChange={(e) => setPlan(e.target.value as PlanType)}
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy"
              >
                <option value="Starter">Starter (Rs. 3,000/mo)</option>
                <option value="Pro">Pro (Rs. 7,500/mo)</option>
                <option value="Business">Business (Rs. 18,000/mo)</option>
              </select>
            </div>
          </div>

          <div>
            <label className="block text-xs font-semibold text-brand-navy mb-1">Business Address</label>
            <input
              type="text"
              value={address}
              onChange={(e) => setAddress(e.target.value)}
              placeholder="e.g. Commercial Market, Rawalpindi"
              className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy"
            />
          </div>

          <div className="flex items-center justify-end gap-2.5 pt-3 border-t border-brand-border/60">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 text-xs font-semibold text-brand-muted hover:text-brand-navy bg-brand-bg rounded-xl border border-brand-border"
            >
              Cancel
            </button>
            <button
              type="submit"
              className="px-4 py-2 text-xs font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-xs"
            >
              Onboard Business
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
