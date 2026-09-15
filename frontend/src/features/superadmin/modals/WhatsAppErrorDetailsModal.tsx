import { useState } from 'react';
import { WhatsAppErrorItem } from '../mock/mockAdminData';
import { X, AlertCircle, Copy, Check } from 'lucide-react';

interface WhatsAppErrorDetailsModalProps {
  error: WhatsAppErrorItem | null;
  isOpen: boolean;
  onClose: () => void;
}

export function WhatsAppErrorDetailsModal({ error, isOpen, onClose }: WhatsAppErrorDetailsModalProps) {
  const [copied, setCopied] = useState(false);

  if (!isOpen || !error) return null;

  const handleCopy = () => {
    navigator.clipboard.writeText(`Timestamp: ${error.timestamp}\nType: ${error.type}\nMessage: ${error.message}\nDetails: ${error.details}`);
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-brand-border space-y-4">
        <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-rose-100 text-rose-700">
              <AlertCircle className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-brand-navy">WhatsApp Diagnostic Log</h2>
              <p className="text-xs text-brand-muted">{error.timestamp}</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-brand-muted hover:text-brand-navy">
            <X className="w-5 h-5" />
          </button>
        </div>

        <div className="space-y-3 text-xs">
          <div>
            <span className="text-brand-muted font-medium block mb-1">Issue Category</span>
            <span className="font-mono font-bold uppercase text-rose-600 px-2 py-0.5 rounded bg-rose-50 border border-rose-200">
              {error.type.replace('_', ' ')}
            </span>
          </div>

          <div>
            <span className="text-brand-muted font-medium block mb-1">Symptom Summary</span>
            <p className="font-semibold text-brand-navy bg-brand-bg p-2.5 rounded-lg border border-brand-border">
              {error.message}
            </p>
          </div>

          <div>
            <span className="text-brand-muted font-medium block mb-1">Technical Stack Trace / Context</span>
            <pre className="font-mono text-[11px] text-slate-800 bg-slate-900 text-slate-100 p-3 rounded-xl border border-slate-800 overflow-x-auto whitespace-pre-wrap leading-relaxed">
              {error.details}
            </pre>
          </div>
        </div>

        <div className="flex items-center justify-between pt-3 border-t border-brand-border/60">
          <button
            onClick={handleCopy}
            className="px-3 py-1.5 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl border border-brand-border flex items-center gap-1.5"
          >
            {copied ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5 text-brand-primary" />}
            {copied ? 'Copied Log' : 'Copy Log to Clipboard'}
          </button>
          <button
            onClick={onClose}
            className="px-4 py-2 text-xs font-semibold text-white bg-brand-navy hover:bg-brand-navy-hover rounded-xl"
          >
            Close
          </button>
        </div>
      </div>
    </div>
  );
}
