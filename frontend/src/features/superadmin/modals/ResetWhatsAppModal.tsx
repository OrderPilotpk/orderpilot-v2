import { RefreshCw, X } from 'lucide-react';
import { Business } from '../mock/mockAdminData';

interface ResetWhatsAppModalProps {
  business: Business | null;
  isOpen: boolean;
  onClose: () => void;
  onConfirm: (businessId: string) => void;
}

export function ResetWhatsAppModal({ business, isOpen, onClose, onConfirm }: ResetWhatsAppModalProps) {
  if (!isOpen || !business) return null;

  const handleReset = () => {
    onConfirm(business.id);
    onClose();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-[2px] animate-in fade-in duration-200">
      <div className="bg-paper rounded-2xl max-w-md w-full p-6 shadow-2xl border border-line space-y-4">
        <div className="flex items-center justify-between border-b border-line/60 pb-3">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-counter text-ink">
              <RefreshCw className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-ink">Reset WhatsApp Connection</h2>
              <p className="text-xs text-ink-muted">{business.name}</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-ink-muted hover:text-ink">
            <X className="w-5 h-5" />
          </button>
        </div>

        <p className="text-xs text-ink py-1 leading-relaxed">
          Resetting the WhatsApp session will disconnect the current Baileys socket for <strong>{business.whatsappNumber}</strong> and generate a fresh pair pairing / QR code token.
        </p>

        <div className="flex items-center justify-end gap-2.5 pt-3 border-t border-line/60">
          <button
            onClick={onClose}
            className="px-4 py-2 text-xs font-semibold text-ink-muted hover:text-ink bg-counter rounded-lg border border-line"
          >
            Cancel
          </button>
          <button
            onClick={handleReset}
            className="px-4 py-2 text-xs font-semibold text-white bg-accent hover:bg-accent rounded-lg"
          >
            Reset Session & Re-Generate QR
          </button>
        </div>
      </div>
    </div>
  );
}
