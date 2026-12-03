import React, { useState } from 'react';
import { X, Building2, Lock } from 'lucide-react';

interface AddBusinessModalProps {
  isOpen: boolean;
  onClose: () => void;
  onAdd: (newBiz: any) => void;
}

export function AddBusinessModal({ isOpen, onClose, onAdd }: AddBusinessModalProps) {
  const [name, setName] = useState('');
  const [type, setType] = useState('restaurant');
  const [ownerName, setOwnerName] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [password, setPassword] = useState('Password123!');
  const [plan, setPlan] = useState('business');
  const [activateImmediately, setActivateImmediately] = useState(true);

  if (!isOpen) return null;

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!name || !ownerName || !email || !password) return;

    onAdd({
      name: ownerName.trim(),
      email: email.trim(),
      phone: phone.trim() || undefined,
      password: password,
      business_name: name.trim(),
      business_type: type,
      currency: 'PKR',
      plan_id: plan,
      activate_immediately: activateImmediately,
    });
    onClose();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-[2px] animate-in fade-in duration-200">
      <div className="bg-paper rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-line space-y-5">
        <div className="flex items-center justify-between border-b border-line/60 pb-4">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-accent-soft text-accent-strong">
              <Building2 className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-lg font-bold text-ink">Add New Business Store</h2>
              <p className="text-xs text-ink-muted">Onboard a new business tenant directly from admin panel</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-ink-muted hover:text-ink hover:bg-counter">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="space-y-4">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
            <div>
              <label className="block text-xs font-semibold text-ink mb-1">Business Name *</label>
              <input
                type="text"
                required
                value={name}
                onChange={(e) => setName(e.target.value)}
                placeholder="e.g. Royal Sweets & Bakers"
                className="w-full px-3 py-1.5 text-xs border border-line rounded-lg focus:outline-none focus:ring-2 focus:ring-accent/20 text-ink"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-ink mb-1">Business Type *</label>
              <select
                value={type}
                onChange={(e) => setType(e.target.value)}
                className="w-full px-3 py-1.5 text-xs border border-line rounded-lg focus:outline-none focus:ring-2 focus:ring-accent/20 text-ink capitalize"
              >
                <option value="restaurant">Restaurant</option>
                <option value="salon">Salon</option>
                <option value="clinic">Clinic</option>
                <option value="ecommerce">Ecommerce</option>
                <option value="agency">Agency</option>
                <option value="other">Other Services</option>
              </select>
            </div>

            <div>
              <label className="block text-xs font-semibold text-ink mb-1">Owner Full Name *</label>
              <input
                type="text"
                required
                value={ownerName}
                onChange={(e) => setOwnerName(e.target.value)}
                placeholder="e.g. Asad Umar"
                className="w-full px-3 py-1.5 text-xs border border-line rounded-lg focus:outline-none focus:ring-2 focus:ring-accent/20 text-ink"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-ink mb-1">Owner Email *</label>
              <input
                type="email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="e.g. owner@royalsweets.pk"
                className="w-full px-3 py-1.5 text-xs border border-line rounded-lg focus:outline-none focus:ring-2 focus:ring-accent/20 text-ink"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-ink mb-1">WhatsApp Phone Number</label>
              <input
                type="text"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="+92 300 1234567"
                className="w-full px-3 py-1.5 text-xs border border-line rounded-lg focus:outline-none focus:ring-2 focus:ring-accent/20 text-ink"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-ink mb-1">Owner Password *</label>
              <input
                type="text"
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="Password123!"
                className="w-full px-3 py-1.5 text-xs border border-line rounded-lg focus:outline-none focus:ring-2 focus:ring-accent/20 text-ink font-mono"
              />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5 pt-1">
            <div>
              <label className="block text-xs font-semibold text-ink mb-1">Plan Tier *</label>
              <select
                value={plan}
                onChange={(e) => setPlan(e.target.value)}
                className="w-full px-3 py-1.5 text-xs border border-line rounded-lg focus:outline-none focus:ring-2 focus:ring-accent/20 text-ink"
              >
                <option value="trial">Free Trial (Business Plan)</option>
                <option value="starter">Starter (Rs. 9,999/mo)</option>
                <option value="pro">Pro (Rs. 12,999/mo)</option>
                <option value="business">Business (Rs. 24,999/mo)</option>
              </select>
            </div>

            <div className="flex items-center pt-5">
              <label className="flex items-center gap-2 text-xs font-semibold text-ink cursor-pointer select-none">
                <input
                  type="checkbox"
                  checked={activateImmediately}
                  onChange={(e) => setActivateImmediately(e.target.checked)}
                  className="h-4 w-4 rounded border-line text-accent focus:ring-accent/20"
                />
                <span>Approve & Activate Free Trial Immediately</span>
              </label>
            </div>
          </div>

          <div className="flex items-center justify-end gap-2.5 pt-3 border-t border-line/60">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 text-xs font-semibold text-ink-muted hover:text-ink bg-counter rounded-lg border border-line"
            >
              Cancel
            </button>
            <button
              type="submit"
              className="px-4 py-2 text-xs font-semibold text-white bg-accent hover:bg-accent-strong rounded-lg"
            >
              Onboard & Activate Business
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
