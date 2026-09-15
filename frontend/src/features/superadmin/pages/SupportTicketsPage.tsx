import { useState, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import { HelpCircle, MessageSquare, Plus } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { SupportTicketModal } from '../modals/SupportTicketModal';
import { MOCK_SUPPORT_TICKETS, SupportTicket, TicketCategory, TicketStatus } from '../mock/mockAdminData';

export function SupportTicketsPage() {
  const navigate = useNavigate();
  const [tickets, setTickets] = useState<SupportTicket[]>(MOCK_SUPPORT_TICKETS);

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedCategory, setSelectedCategory] = useState<TicketCategory | 'all'>('all');
  const [selectedStatus, setSelectedStatus] = useState<TicketStatus | 'all'>('all');
  const [currentPage, setCurrentPage] = useState(1);

  const [activeTicket, setActiveTicket] = useState<SupportTicket | null>(null);

  const filteredTickets = useMemo(() => {
    return tickets.filter((t) => {
      const q = searchQuery.toLowerCase().trim();
      if (q) {
        const matches =
          t.subject.toLowerCase().includes(q) ||
          t.businessName.toLowerCase().includes(q) ||
          t.userName.toLowerCase().includes(q) ||
          t.ticketNumber.toLowerCase().includes(q);
        if (!matches) return false;
      }

      if (selectedCategory !== 'all' && t.category !== selectedCategory) return false;
      if (selectedStatus !== 'all' && t.status !== selectedStatus) return false;

      return true;
    });
  }, [tickets, searchQuery, selectedCategory, selectedStatus]);

  const isFiltered = searchQuery !== '' || selectedCategory !== 'all' || selectedStatus !== 'all';

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedCategory('all');
    setSelectedStatus('all');
  };

  const handleUpdateStatus = (ticketId: string, status: TicketStatus) => {
    setTickets((prev) =>
      prev.map((t) => (t.id === ticketId ? { ...t, status, updatedAt: new Date().toLocaleTimeString() } : t))
    );
    if (activeTicket && activeTicket.id === ticketId) {
      setActiveTicket({ ...activeTicket, status });
    }
  };

  const handleSendReply = (ticketId: string, replyText: string) => {
    const newMsg = {
      id: `msg-${Date.now()}`,
      senderName: 'Super Admin',
      senderRole: 'Super Admin' as const,
      message: replyText,
      timestamp: 'Just now',
    };

    setTickets((prev) =>
      prev.map((t) =>
        t.id === ticketId
          ? { ...t, messages: [...t.messages, newMsg], updatedAt: 'Just now' }
          : t
      )
    );

    if (activeTicket && activeTicket.id === ticketId) {
      setActiveTicket({
        ...activeTicket,
        messages: [...activeTicket.messages, newMsg],
      });
    }
  };

  const columns = [
    { key: 'ticket', label: 'Ticket #' },
    { key: 'subject', label: 'Subject' },
    { key: 'business', label: 'Business' },
    { key: 'category', label: 'Category' },
    { key: 'priority', label: 'Priority' },
    { key: 'status', label: 'Status' },
    { key: 'created', label: 'Created' },
    { key: 'actions', label: 'Actions', align: 'right' as const },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Support Tickets"
        subtitle="Business owner help requests and platform ticket queue."
      />

      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={setSearchQuery}
        searchPlaceholder="Search tickets by subject, ticket #, business, or user..."
        isFiltered={isFiltered}
        onClearFilters={handleClearFilters}
        filters={
          <>
            <select
              value={selectedCategory}
              onChange={(e) => setSelectedCategory(e.target.value as any)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy capitalize"
            >
              <option value="all">Category: All</option>
              <option value="whatsapp">WhatsApp</option>
              <option value="ai">AI Chatbot</option>
              <option value="billing">Billing</option>
              <option value="account">Account</option>
              <option value="technical">Technical</option>
              <option value="other">Other</option>
            </select>

            <select
              value={selectedStatus}
              onChange={(e) => setSelectedStatus(e.target.value as any)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy capitalize"
            >
              <option value="all">Status: All</option>
              <option value="open">Open</option>
              <option value="in_progress">In Progress</option>
              <option value="resolved">Resolved</option>
            </select>
          </>
        }
      />

      <AdminDataTable
        columns={columns}
        isEmpty={filteredTickets.length === 0}
        totalItems={filteredTickets.length}
        currentPage={currentPage}
        totalPages={1}
        onPageChange={setCurrentPage}
      >
        {filteredTickets.map((t) => (
          <tr key={t.id} className="hover:bg-brand-bg/50 transition-colors">
            <td className="px-4 py-3 font-mono font-bold text-brand-primary">{t.ticketNumber}</td>

            <td className="px-4 py-3 font-semibold text-brand-navy max-w-xs truncate">{t.subject}</td>

            <td className="px-4 py-3 font-medium text-brand-slate">
              <div
                onClick={() => navigate(`/admin/businesses/${t.businessId}`)}
                className="hover:text-brand-primary cursor-pointer font-semibold"
              >
                {t.businessName}
              </div>
            </td>

            <td className="px-4 py-3 capitalize text-brand-muted">{t.category}</td>

            <td className="px-4 py-3">
              <span
                className={`text-[10px] font-bold uppercase px-2 py-0.5 rounded ${
                  t.priority === 'urgent' || t.priority === 'high'
                    ? 'bg-rose-100 text-rose-800'
                    : 'bg-slate-100 text-slate-700'
                }`}
              >
                {t.priority}
              </span>
            </td>

            <td className="px-4 py-3">
              <StatusBadge status={t.status} />
            </td>

            <td className="px-4 py-3 text-brand-muted">{t.createdAt}</td>

            <td className="px-4 py-3 text-right">
              <button
                onClick={() => setActiveTicket(t)}
                className="px-2.5 py-1 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-lg border border-brand-border shadow-xs"
              >
                View & Reply
              </button>
            </td>
          </tr>
        ))}
      </AdminDataTable>

      <SupportTicketModal
        ticket={activeTicket}
        isOpen={!!activeTicket}
        onClose={() => setActiveTicket(null)}
        onUpdateStatus={handleUpdateStatus}
        onSendReply={handleSendReply}
      />
    </div>
  );
}
