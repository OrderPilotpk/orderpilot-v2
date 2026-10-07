import React, { useEffect, useState } from 'react';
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
  const [billingModel, setBillingModel] = useState<'pay_per_order' | ''>('');

  useEffect(() => {
    if (isOpen) setBillingModel('');
  }, [isOpen]);

  if (!isOpen) return null;

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!name || !ownerName || !email || !password) return;
    if (activateImmediately && billingModel !== 'pay_per_order') return;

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
      ...(activateImmediately ? { billing_model: billingModel } : {}),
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
              <h2 className="text-lg font-bold text-brand-navy">Add New Business Store</h2>
              <p className="text-xs text-brand-muted">Onboard a new business tenant directly from admin panel</p>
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
                onChange={(e) => setType(e.target.value)}
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy capitalize"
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
              <label className="block text-xs font-semibold text-brand-navy mb-1">Owner Full Name *</label>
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
              <label className="block text-xs font-semibold text-brand-navy mb-1">Owner Password *</label>
              <input
                type="text"
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="Password123!"
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy font-mono"
              />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5 pt-1">
            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">Plan Tier *</label>
              <select
                value={plan}
                onChange={(e) => setPlan(e.target.value)}
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy"
              >
                <option value="trial">3-Day Free Trial (Business Plan)</option>
                <option value="starter">Starter (Rs. 9,999/mo)</option>
                <option value="pro">Pro (Rs. 12,999/mo)</option>
                <option value="business">Business (Rs. 24,999/mo)</option>
              </select>
            </div>

            <div className="flex items-center pt-5">
              <label className="flex items-center gap-2 text-xs font-semibold text-brand-navy cursor-pointer select-none">
                <input
                  type="checkbox"
                  checked={activateImmediately}
                  onChange={(e) => setActivateImmediately(e.target.checked)}
                  className="h-4 w-4 rounded border-brand-border text-brand-primary focus:ring-brand-primary/20"
                />
                <span>Approve & Activate 3-Day Trial Immediately</span>
              </label>
            </div>
          </div>

          {activateImmediately && (
            <fieldset className="space-y-2 rounded-xl border border-brand-border p-3.5">
              <legend className="px-1 text-xs font-semibold text-brand-navy">Billing Model *</legend>
              <label className="flex items-start gap-2.5 cursor-pointer">
                <input
                  type="radio"
                  name="create-billing-model"
                  value="pay_per_order"
                  checked={billingModel === 'pay_per_order'}
                  onChange={() => setBillingModel('pay_per_order')}
                  className="mt-0.5"
                />
                <span>
                  <span className="block text-xs font-semibold text-brand-navy">Pay Per Order</span>
                  <span className="block text-[11px] text-brand-muted">Provision the canonical contract at activation.</span>
                </span>
              </label>
              <label className="flex items-start gap-2.5 opacity-60 cursor-not-allowed">
                <input type="radio" name="create-billing-model" value="monthly_subscription" disabled className="mt-0.5" />
                <span>
                  <span className="block text-xs font-semibold text-brand-navy">Monthly Subscription</span>
                  <span className="block text-[11px] text-brand-muted">Coming soon -- activation is not yet enabled.</span>
                </span>
              </label>
            </fieldset>
          )}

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
              disabled={activateImmediately && billingModel !== 'pay_per_order'}
              className="px-4 py-2 text-xs font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-xs disabled:opacity-50 disabled:cursor-not-allowed"
            >
              {activateImmediately ? 'Onboard & Activate Business' : 'Create Pending Business'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
