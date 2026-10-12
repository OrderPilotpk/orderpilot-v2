import { useState } from 'react';
import { AlertTriangle, X } from 'lucide-react';
import { Business } from '../mock/mockAdminData';

interface SuspendBusinessModalProps {
  business: (Business & { isActive?: boolean }) | null;
  isOpen: boolean;
  onClose: () => void;
  onConfirm: (businessId: string, newStatus: 'active' | 'suspended', reason?: string, notes?: string) => void;
}

export function SuspendBusinessModal({ business, isOpen, onClose, onConfirm }: SuspendBusinessModalProps) {
  const [reason, setReason] = useState('Payment Issue');
  const [customNotes, setCustomNotes] = useState('');

  if (!isOpen || !business) return null;

  const isSuspending = business.isActive !== undefined
    ? business.isActive
    : business.status === 'active' || business.status === 'trial';

  const handleAction = () => {
    onConfirm(
      business.id,
      isSuspending ? 'suspended' : 'active',
      isSuspending ? reason : undefined,
      isSuspending ? customNotes.trim() || undefined : undefined
    );
    onClose();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-brand-border space-y-4">
        <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
          <div className="flex items-center gap-2.5">
            <div className={`p-2 rounded-xl ${isSuspending ? 'bg-rose-100 text-rose-700' : 'bg-emerald-100 text-emerald-700'}`}>
              <AlertTriangle className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-brand-navy">
                {isSuspending ? 'Suspend Business' : 'Activate Business'}
              </h2>
              <p className="text-xs text-brand-muted">{business.name}</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-brand-muted hover:text-brand-navy">
            <X className="w-5 h-5" />
          </button>
        </div>

        {isSuspending ? (
          <div className="space-y-3.5">
            <p className="text-xs text-brand-slate">
              Suspending this business will temporarily disable its WhatsApp AI chatbot replies and workspace staff access.
            </p>

            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">Suspension Reason *</label>
              <select
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-rose-500/20 text-brand-navy"
              >
                <option value="Payment Issue">Payment Issue</option>
                <option value="Policy Issue">Policy Issue</option>
                <option value="Requested by Owner">Requested by Owner</option>
                <option value="Other">Other</option>
              </select>
            </div>

            <div>
              <label className="block text-xs font-semibold text-brand-navy mb-1">Additional Notes (Optional)</label>
              <textarea
                value={customNotes}
                onChange={(e) => setCustomNotes(e.target.value)}
                placeholder="Explain the suspension rationale..."
                rows={3}
                className="w-full px-3 py-1.5 text-xs border border-brand-border rounded-lg focus:outline-none focus:ring-2 focus:ring-rose-500/20 text-brand-navy"
              />
            </div>
          </div>
        ) : (
          <p className="text-xs text-brand-slate py-2">
            Are you sure you want to reactivate <strong>{business.name}</strong>? This will restore full WhatsApp AI automation and staff access.
          </p>
        )}

        <div className="flex items-center justify-end gap-2.5 pt-3 border-t border-brand-border/60">
          <button
            onClick={onClose}
            className="px-4 py-2 text-xs font-semibold text-brand-muted hover:text-brand-navy bg-brand-bg rounded-xl border border-brand-border"
          >
            Cancel
          </button>
          <button
            onClick={handleAction}
            className={`px-4 py-2 text-xs font-semibold text-white rounded-xl shadow-xs ${
              isSuspending ? 'bg-rose-600 hover:bg-rose-700' : 'bg-emerald-600 hover:bg-emerald-700'
            }`}
          >
            {isSuspending ? 'Confirm Suspension' : 'Reactivate Business'}
          </button>
        </div>
      </div>
    </div>
  );
}
