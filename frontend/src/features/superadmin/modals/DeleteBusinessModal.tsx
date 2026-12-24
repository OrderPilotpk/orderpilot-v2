import { useState, useEffect } from 'react';
import { Trash2, Archive, AlertTriangle, X, Check } from 'lucide-react';

interface DeleteBusinessModalProps {
  business: { id: string; name: string } | null;
  mode: 'archive' | 'purge';
  isOpen: boolean;
  onClose: () => void;
  onConfirm: (businessId: string, reason?: string, totpCode?: string) => Promise<void>;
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
  const [reason, setReason] = useState('');
  const [totpCode, setTotpCode] = useState('');

  const requiredPhrase = mode === 'purge' ? 'delete permanently' : 'archive';

  useEffect(() => {
    if (isOpen) {
      setTypedName('');
      setTypedPhrase('');
      setReason('');
      setTotpCode('');
    }
  }, [isOpen]);

  if (!isOpen || !business) return null;

  const isNameValid = typedName.trim().toLowerCase() === business.name.trim().toLowerCase();
  const isPhraseValid = typedPhrase.trim().toLowerCase() === requiredPhrase.toLowerCase();
  // A purge is audited: the reason is required (the server refuses fewer than 10 characters).
  const isReasonValid = mode !== 'purge' || reason.trim().length >= 10;
  // A purge also needs a fresh authenticator code (or an unused recovery code) typed now; the server refuses without it.
  const isCodeValid = mode !== 'purge' || totpCode.trim().length >= 6;
  const canSubmit = isNameValid && isPhraseValid && isReasonValid && isCodeValid && !isLoading;

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!canSubmit) return;
    await onConfirm(business.id, mode === 'purge' ? reason.trim() : undefined, mode === 'purge' ? totpCode.trim() : undefined);
    onClose();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-[2px] animate-in fade-in duration-200">
      <div className="bg-paper rounded-2xl max-w-md w-full p-6 shadow-2xl border border-line space-y-4">
        {/* Header */}
        <div className="flex items-center justify-between border-b border-line/60 pb-3">
          <div className="flex items-center gap-2.5">
            <div className={`p-2 rounded-xl ${mode === 'purge' ? 'bg-danger-soft text-danger' : 'bg-warning-soft text-warning'}`}>
              {mode === 'purge' ? <Trash2 className="w-5 h-5" /> : <Archive className="w-5 h-5" />}
            </div>
            <div>
              <h2 className="text-base font-bold text-ink">
                {mode === 'purge' ? 'Purge Business Permanently' : 'Archive Business Entry'}
              </h2>
              <p className="text-xs text-ink-muted">{business.name}</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-ink-muted hover:text-ink">
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Warning Banner */}
        <div className={`p-3 rounded-xl border text-xs leading-relaxed flex items-start gap-2.5 ${
          mode === 'purge' 
            ? 'bg-danger-soft border-danger/30 text-danger' 
            : 'bg-warning-soft border-warning/30 text-warning'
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
            <label className="block text-xs font-semibold text-ink mb-1">
              1. Type store name: <span className="font-mono bg-counter px-1.5 py-0.5 rounded text-danger font-bold">{business.name}</span>
            </label>
            <div className="relative">
              <input
                type="text"
                value={typedName}
                onChange={(e) => setTypedName(e.target.value)}
                placeholder={business.name}
                className={`w-full px-3 py-2 text-xs border rounded-xl focus:outline-none focus:ring-2 ${
                  isNameValid
                    ? 'border-accent/30 focus:ring-accent/30 text-ink'
                    : 'border-line focus:ring-danger/20 text-ink'
                }`}
              />
              {isNameValid && (
                <Check className="w-4 h-4 text-accent-strong absolute right-3 top-2.5" />
              )}
            </div>
          </div>

          <div>
            <label className="block text-xs font-semibold text-ink mb-1">
              2. Type confirmation phrase: <span className="font-mono bg-counter px-1.5 py-0.5 rounded text-danger font-bold">{requiredPhrase}</span>
            </label>
            <div className="relative">
              <input
                type="text"
                value={typedPhrase}
                onChange={(e) => setTypedPhrase(e.target.value)}
                placeholder={requiredPhrase}
                className={`w-full px-3 py-2 text-xs border rounded-xl focus:outline-none focus:ring-2 ${
                  isPhraseValid
                    ? 'border-accent/30 focus:ring-accent/30 text-ink'
                    : 'border-line focus:ring-danger/20 text-ink'
                }`}
              />
              {isPhraseValid && (
                <Check className="w-4 h-4 text-accent-strong absolute right-3 top-2.5" />
              )}
            </div>
          </div>

          {mode === 'purge' && (
            <div>
              <label className="block text-xs font-semibold text-ink mb-1">3. Reason (recorded in the audit trail, at least 10 characters)</label>
              <textarea
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                rows={2}
                maxLength={500}
                placeholder="Why is this business being purged?"
                className="w-full px-3 py-2 text-xs border border-line rounded-xl focus:outline-none focus:ring-2 focus:ring-danger/20 text-ink"
              />
              <p className="text-[11px] text-ink-muted mt-1">
                A business that has subscription invoices or payments cannot be purged. Close and anonymise it instead.
              </p>
              <label htmlFor="purge-totp" className="block text-xs font-semibold text-ink mt-3 mb-1">4. Authenticator code (a fresh code, used once)</label>
              <input
                id="purge-totp"
                type="text"
                inputMode="numeric"
                autoComplete="one-time-code"
                value={totpCode}
                onChange={(e) => setTotpCode(e.target.value)}
                maxLength={32}
                placeholder="123456"
                className="w-full px-3 py-2 text-xs border border-line rounded-xl focus:outline-none focus:ring-2 focus:ring-danger/20 text-ink"
              />
            </div>
          )}

          {/* Action Footer */}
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
              disabled={!canSubmit}
              className={`px-4 py-2 text-xs font-semibold text-white rounded-lg transition-colors ${
                canSubmit
                  ? mode === 'purge'
                    ? 'bg-danger hover:bg-danger cursor-pointer'
                    : 'bg-warning hover:bg-amber-700 cursor-pointer'
                  : 'bg-line-strong text-ink-muted cursor-not-allowed opacity-60'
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
