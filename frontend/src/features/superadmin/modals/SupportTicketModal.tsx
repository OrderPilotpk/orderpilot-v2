import { useState } from 'react';
import { SupportTicket, TicketStatus } from '../mock/mockAdminData';
import { X, Send, ShieldAlert } from 'lucide-react';
import { StatusBadge } from '../components/StatusBadge';

interface SupportTicketModalProps {
  ticket: SupportTicket | null;
  isOpen: boolean;
  onClose: () => void;
  onUpdateStatus: (ticketId: string, status: 'open' | 'in_progress' | 'resolved') => void;
  onSendReply: (ticketId: string, replyText: string) => void;
}

export function SupportTicketModal({
  ticket,
  isOpen,
  onClose,
  onUpdateStatus,
  onSendReply,
}: SupportTicketModalProps) {
  const [replyText, setReplyText] = useState('');

  if (!isOpen || !ticket) return null;

  const handleReplySubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!replyText.trim()) return;
    onSendReply(ticket.id, replyText);
    setReplyText('');
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white rounded-2xl max-w-2xl w-full p-6 shadow-2xl border border-brand-border flex flex-col max-h-[90vh] space-y-4">
        {/* Header */}
        <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
          <div>
            <div className="flex items-center gap-2">
              <span className="font-mono text-xs font-bold text-brand-primary">{ticket.ticketNumber}</span>
              <StatusBadge status={ticket.status} />
              <span className="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-slate-100 text-slate-700">
                {ticket.priority} priority
              </span>
            </div>
            <h2 className="text-base font-bold text-brand-navy mt-1">{ticket.subject}</h2>
            <p className="text-xs text-brand-muted">
              From {ticket.userName} ({ticket.userEmail}) &bull; Business: <strong>{ticket.businessName}</strong>
            </p>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-brand-muted hover:text-brand-navy">
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Change Ticket Status */}
        <div className="flex items-center justify-between bg-brand-bg/60 p-3 rounded-xl border border-brand-border/60 text-xs">
          <span className="font-semibold text-brand-navy">Update Ticket Status:</span>
          <div className="flex items-center gap-2">
            {(['open', 'in_progress', 'resolved'] as const).map((st) => (
              <button
                key={st}
                onClick={() => onUpdateStatus(ticket.id, st)}
                className={`px-3 py-1 rounded-lg text-xs font-semibold capitalize border transition-all ${
                  ticket.status === st
                    ? 'bg-brand-navy text-white border-brand-navy'
                    : 'bg-white text-brand-slate hover:bg-brand-bg border-brand-border'
                }`}
              >
                {st.replace('_', ' ')}
              </button>
            ))}
          </div>
        </div>

        {/* Message History Thread */}
        <div className="flex-1 overflow-y-auto space-y-3 p-3 bg-brand-bg/40 rounded-xl border border-brand-border/60">
          {ticket.messages.map((m) => {
            const isAdmin = m.senderRole === 'Super Admin';
            return (
              <div
                key={m.id}
                className={`flex gap-3 p-3.5 rounded-xl text-xs ${
                  isAdmin ? 'bg-purple-50 border border-purple-200/80 ml-6' : 'bg-white border border-brand-border/80 mr-6'
                }`}
              >
                <div
                  className={`w-7 h-7 rounded-full flex items-center justify-center font-bold text-white shrink-0 ${
                    isAdmin ? 'bg-purple-600' : 'bg-brand-navy'
                  }`}
                >
                  {isAdmin ? 'SA' : m.senderName.charAt(0)}
                </div>
                <div className="flex-1 min-w-0">
                  <div className="flex items-center justify-between mb-1">
                    <span className="font-bold text-brand-navy">
                      {m.senderName} ({m.senderRole})
                    </span>
                    <span className="text-[11px] text-brand-muted">{m.timestamp}</span>
                  </div>
                  <p className="text-brand-slate whitespace-pre-wrap leading-relaxed">{m.message}</p>
                </div>
              </div>
            );
          })}
        </div>

        {/* Reply Box */}
        <form onSubmit={handleReplySubmit} className="flex gap-2">
          <input
            type="text"
            value={replyText}
            onChange={(e) => setReplyText(e.target.value)}
            placeholder="Type your official admin response..."
            className="flex-1 px-3 py-2 text-xs border border-brand-border rounded-xl focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy"
          />
          <button
            type="submit"
            className="px-4 py-2 text-xs font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-xs flex items-center gap-1.5 shrink-0"
          >
            <Send className="w-3.5 h-3.5" />
            Send Reply
          </button>
        </form>
      </div>
    </div>
  );
}
