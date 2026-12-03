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
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-[2px] animate-in fade-in duration-200">
      <div className="bg-paper rounded-2xl max-w-2xl w-full p-6 shadow-2xl border border-line flex flex-col max-h-[90vh] space-y-4">
        {/* Header */}
        <div className="flex items-center justify-between border-b border-line/60 pb-3">
          <div>
            <div className="flex items-center gap-2">
              <span className="font-mono text-xs font-bold text-accent">{ticket.ticketNumber}</span>
              <StatusBadge status={ticket.status} />
              <span className="text-xs font-bold px-2 py-0.5 rounded bg-counter text-ink">
                {ticket.priority} priority
              </span>
            </div>
            <h2 className="text-base font-bold text-ink mt-1">{ticket.subject}</h2>
            <p className="text-xs text-ink-muted">
              From {ticket.userName} ({ticket.userEmail}) &bull; Business: <strong>{ticket.businessName}</strong>
            </p>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-ink-muted hover:text-ink">
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Change Ticket Status */}
        <div className="flex items-center justify-between bg-counter/60 p-3 rounded-xl border border-line/60 text-xs">
          <span className="font-semibold text-ink">Update Ticket Status:</span>
          <div className="flex items-center gap-2">
            {(['open', 'in_progress', 'resolved'] as const).map((st) => (
              <button
                key={st}
                onClick={() => onUpdateStatus(ticket.id, st)}
                className={`px-3 py-1 rounded-lg text-xs font-semibold capitalize border transition-colors ${
                  ticket.status === st
                    ? 'bg-ink text-white border-ink'
                    : 'bg-paper text-ink hover:bg-counter border-line'
                }`}
              >
                {st.replace('_', ' ')}
              </button>
            ))}
          </div>
        </div>

        {/* Message History Thread */}
        <div className="flex-1 overflow-y-auto space-y-3 p-3 bg-counter/40 rounded-xl border border-line/60">
          {ticket.messages.map((m) => {
            const isAdmin = m.senderRole === 'Super Admin';
            return (
              <div
                key={m.id}
                className={`flex gap-3 p-3.5 rounded-xl text-xs ${
                  isAdmin ? 'bg-counter border border-line ml-6' : 'bg-paper border border-line/80 mr-6'
                }`}
              >
                <div
                  className={`w-7 h-7 rounded-full flex items-center justify-center font-bold text-white shrink-0 ${
                    isAdmin ? 'bg-accent' : 'bg-ink'
                  }`}
                >
                  {isAdmin ? 'SA' : m.senderName.charAt(0)}
                </div>
                <div className="flex-1 min-w-0">
                  <div className="flex items-center justify-between mb-1">
                    <span className="font-bold text-ink">
                      {m.senderName} ({m.senderRole})
                    </span>
                    <span className="text-xs text-ink-muted">{m.timestamp}</span>
                  </div>
                  <p className="text-ink whitespace-pre-wrap leading-relaxed">{m.message}</p>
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
            className="flex-1 px-3 py-2 text-xs border border-line rounded-xl focus:outline-none focus:ring-2 focus:ring-accent/20 text-ink"
          />
          <button
            type="submit"
            className="px-4 py-2 text-xs font-semibold text-white bg-accent hover:bg-accent-strong rounded-lg flex items-center gap-1.5 shrink-0"
          >
            <Send className="w-3.5 h-3.5" />
            Send Reply
          </button>
        </form>
      </div>
    </div>
  );
}
