import { useState, useEffect } from 'react';
import { Trash2, Archive, AlertTriangle, X, Check } from 'lucide-react';

interface DeleteBusinessModalProps {
  business: { id: string; name: string } | null;
  mode: 'archive' | 'purge';
  isOpen: boolean;
  onClose: () => void;
  onConfirm: (businessId: string) => Promise<void>;
  isLoading?: boolean;
}

export function DeleteBusinessModal({
  business,
  mode,
  isOpen,
  onClose,
  onConfirm,
  isLoading = false,
}: DeleteBusinessModalProps) {
  const [typedName, setTypedName] = useState('');
  const [typedPhrase, setTypedPhrase] = useState('');

  const requiredPhrase = mode === 'purge' ? 'delete permanently' : 'archive';

  useEffect(() => {
    if (isOpen) {
      setTypedName('');
      setTypedPhrase('');
    }
  }, [isOpen]);

  if (!isOpen || !business) return null;

  const isNameValid = typedName.trim().toLowerCase() === business.name.trim().toLowerCase();
  const isPhraseValid = typedPhrase.trim().toLowerCase() === requiredPhrase.toLowerCase();
  const canSubmit = isNameValid && isPhraseValid && !isLoading;

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!canSubmit) return;
    await onConfirm(business.id);
    onClose();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-brand-border space-y-4">
        {/* Header */}
        <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
          <div className="flex items-center gap-2.5">
            <div className={`p-2 rounded-xl ${mode === 'purge' ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-700'}`}>
              {mode === 'purge' ? <Trash2 className="w-5 h-5" /> : <Archive className="w-5 h-5" />}
            </div>
            <div>
              <h2 className="text-base font-bold text-brand-navy">
                {mode === 'purge' ? 'Purge Business Permanently' : 'Archive Business Entry'}
              </h2>
              <p className="text-xs text-brand-muted">{business.name}</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-brand-muted hover:text-brand-navy">
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Warning Banner */}
        <div className={`p-3 rounded-xl border text-xs leading-relaxed flex items-start gap-2.5 ${
          mode === 'purge' 
            ? 'bg-rose-50 border-rose-200 text-rose-800' 
            : 'bg-amber-50 border-amber-200 text-amber-800'
        }`}>
          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
          <div>
            {mode === 'purge' ? (
              <span>
                <strong>CRITICAL WARNING:</strong> Purging will permanently remove <strong>{business.name}</strong> from the database. All catalog items, customer orders, and credentials will be deleted forever. <strong>This action cannot be undone.</strong>
              </span>
            ) : (
              <span>
                <strong>Archiving:</strong> Moving <strong>{business.name}</strong> to archives will soft-delete the store and disable login access. You can safely restore this business at any time from the <strong>Archived</strong> tab.
              </span>
            )}
          </div>
        </div>

        {/* Form */}
        <form onSubmit={handleSubmit} className="space-y-3.5">
          <div>
            <label className="block text-xs font-semibold text-brand-navy mb-1">
              1. Type store name: <span className="font-mono bg-slate-100 px-1.5 py-0.5 rounded text-rose-600 font-bold">{business.name}</span>
            </label>
            <div className="relative">
              <input
                type="text"
                value={typedName}
                onChange={(e) => setTypedName(e.target.value)}
                placeholder={business.name}
                className={`w-full px-3 py-2 text-xs border rounded-xl focus:outline-none focus:ring-2 ${
                  isNameValid
                    ? 'border-emerald-500 focus:ring-emerald-500/20 text-brand-navy'
                    : 'border-brand-border focus:ring-rose-500/20 text-brand-navy'
                }`}
              />
              {isNameValid && (
                <Check className="w-4 h-4 text-emerald-600 absolute right-3 top-2.5" />
              )}
            </div>
          </div>

          <div>
            <label className="block text-xs font-semibold text-brand-navy mb-1">
              2. Type confirmation phrase: <span className="font-mono bg-slate-100 px-1.5 py-0.5 rounded text-rose-600 font-bold">{requiredPhrase}</span>
            </label>
            <div className="relative">
              <input
                type="text"
                value={typedPhrase}
                onChange={(e) => setTypedPhrase(e.target.value)}
                placeholder={requiredPhrase}
                className={`w-full px-3 py-2 text-xs border rounded-xl focus:outline-none focus:ring-2 ${
                  isPhraseValid
                    ? 'border-emerald-500 focus:ring-emerald-500/20 text-brand-navy'
                    : 'border-brand-border focus:ring-rose-500/20 text-brand-navy'
                }`}
              />
              {isPhraseValid && (
                <Check className="w-4 h-4 text-emerald-600 absolute right-3 top-2.5" />
              )}
            </div>
          </div>

          {/* Action Footer */}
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
              disabled={!canSubmit}
              className={`px-4 py-2 text-xs font-semibold text-white rounded-xl shadow-xs transition-all ${
                canSubmit
                  ? mode === 'purge'
                    ? 'bg-rose-600 hover:bg-rose-700 cursor-pointer'
                    : 'bg-amber-600 hover:bg-amber-700 cursor-pointer'
                  : 'bg-slate-300 text-slate-500 cursor-not-allowed opacity-60'
              }`}
            >
              {isLoading
                ? 'Processing...'
                : mode === 'purge'
                ? 'Purge Permanently'
                : 'Archive Business'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
