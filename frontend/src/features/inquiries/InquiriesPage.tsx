import { useState, useMemo } from 'react';
import { useInquiries } from '../../hooks/useInquiries';
import { useUIStore } from '../../store/ui.store';
import { Card } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import {
  Search,
  Plus,
  Eye,
  MessageSquare,
  User,
} from 'lucide-react';
import { InquiryStatus } from '../../types';
import { useInAppShell } from '../../components/layout/appShellContext';

export function InquiriesPage() {
  const inAppShell = useInAppShell();
  const { inquiries, createInquiry, vertical } = useInquiries();
  const { openInquiryDetail } = useUIStore();

  const [activeTab, setActiveTab] = useState<'all' | InquiryStatus>('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [serviceFilter, setServiceFilter] = useState('all');
  const [isCreateModalOpen, setIsCreateModalOpen] = useState(false);

  // New inquiry modal form state
  const [newCustomerName, setNewCustomerName] = useState('');
  const [newCustomerPhone, setNewCustomerPhone] = useState('');
  const [newCustomerEmail, setNewCustomerEmail] = useState('');
  const defaultService = vertical === 'other' ? 'AC Repair & Servicing' : 'Website Development';
  const [newServiceName, setNewServiceName] = useState(defaultService);
  const [newMessageSummary, setNewMessageSummary] = useState('');

  const servicesList = useMemo(() => {
    const list = Array.from(new Set(inquiries.map((i) => i.serviceName)));
    if (list.length === 0) {
      return vertical === 'other'
        ? ['AC Repair & Servicing', 'Refrigerator Repair', 'Washing Machine Repair', 'General Inspection', 'Home Diagnostic Visit']
        : ['Website Development', 'Mobile App Development', 'UI Design', 'Ecommerce Development', 'AI Automation'];
    }
    return list;
  }, [inquiries, vertical]);

  const filteredInquiries = useMemo(() => {
    return inquiries.filter((inq) => {
      // Tab filter
      if (activeTab !== 'all' && inq.status !== activeTab) return false;

      // Service filter
      if (serviceFilter !== 'all' && inq.serviceName !== serviceFilter) return false;

      // Search query
      if (searchQuery.trim()) {
        const q = searchQuery.toLowerCase();
        const matchName = inq.customerName.toLowerCase().includes(q);
        const matchPhone = inq.customerPhone.includes(q);
        const matchNumber = inq.inquiryNumber.toLowerCase().includes(q);
        const matchService = inq.serviceName.toLowerCase().includes(q);
        if (!matchName && !matchPhone && !matchNumber && !matchService) {
          return false;
        }
      }

      return true;
    });
  }, [inquiries, activeTab, serviceFilter, searchQuery]);

  const statusCounts = useMemo(() => {
    return {
      all: inquiries.length,
      new: inquiries.filter((i) => i.status === 'new').length,
      contacted: inquiries.filter((i) => i.status === 'contacted').length,
      qualified: inquiries.filter((i) => i.status === 'qualified').length,
      closed: inquiries.filter((i) => i.status === 'closed').length,
      lost: inquiries.filter((i) => i.status === 'lost').length,
    };
  }, [inquiries]);

  const handleCreateSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!newCustomerName || !newCustomerPhone || !newMessageSummary) return;

    await createInquiry({
      customerId: `cust_${Date.now()}`,
      customerName: newCustomerName,
      customerPhone: newCustomerPhone,
      customerEmail: newCustomerEmail || undefined,
      serviceId: 'srv_custom',
      serviceName: newServiceName,
      messageSummary: newMessageSummary,
      source: 'manual',
      status: 'new',
    });

    setIsCreateModalOpen(false);
    setNewCustomerName('');
    setNewCustomerPhone('');
    setNewCustomerEmail('');
    setNewMessageSummary('');
  };

  const getStatusBadge = (status: InquiryStatus) => {
    switch (status) {
      case 'new':
        return 'bg-blue-50 text-blue-700 border-blue-200/80';
      case 'contacted':
        return 'bg-warning-soft text-warning border-warning/30';
      case 'qualified':
        return 'bg-accent-soft text-accent border-accent/30';
      case 'closed':
        return 'bg-purple-50 text-purple-700 border-purple-200/80';
      case 'lost':
        return 'bg-danger-soft text-danger border-danger/30';
    }
  };

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6'}>
      {/* Standalone mode keeps the page header above the card */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <div>
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
              Inquiries
            </h1>
            <p className="text-sm text-ink-muted mt-1">
              Operational inquiry intake, customer follow-up & service request tracking.
            </p>
          </div>

          <Button
            size="sm"
            onClick={() => setIsCreateModalOpen(true)}
            className="rounded-lg bg-accent hover:bg-accent-strong text-white text-xs font-semibold gap-2 shadow-subtle px-4 h-10"
          >
            <Plus className="w-4 h-4" />
            <span>New Inquiry</span>
          </Button>
        </div>
      )}

      {/* Filter Tabs & Search Bar */}
      <Card className="rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <div className="p-3.5 sm:px-4 border-b border-line flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          {/* Status Tabs */}
          <div className="flex flex-wrap items-center gap-1.5 overflow-x-auto pb-1 md:pb-0">
            {(
              [
                { id: 'all', label: 'All Inquiries', count: statusCounts.all },
                { id: 'new', label: 'New', count: statusCounts.new },
                { id: 'contacted', label: 'Contacted', count: statusCounts.contacted },
                { id: 'qualified', label: 'Qualified', count: statusCounts.qualified },
                { id: 'closed', label: 'Closed', count: statusCounts.closed },
                { id: 'lost', label: 'Lost', count: statusCounts.lost },
              ] as const
            ).map((tab) => (
              <button
                key={tab.id}
                onClick={() => setActiveTab(tab.id)}
                className={`text-xs px-3.5 py-1.5 rounded-lg font-semibold transition-all flex items-center gap-2 border ${
                  activeTab === tab.id
                    ? 'bg-slate-900 text-white border-slate-900 shadow-subtle'
                    : 'bg-paper text-ink-muted border-line hover:bg-counter hover:text-ink'
                }`}
              >
                <span>{tab.label}</span>
                <span
                  className={`text-[10px] px-1.5 py-0.5 rounded-full font-bold ${
                    activeTab === tab.id ? 'bg-paper/25 text-white' : 'bg-counter text-ink-muted'
                  }`}
                >
                  {tab.count}
                </span>
              </button>
            ))}
          </div>

          {/* Search, Service Filter & New Inquiry inside AppShell */}
          <div className="flex flex-wrap items-center gap-2.5">
            <div className="relative w-full sm:w-56">
              <Search className="w-4 h-4 absolute left-3.5 top-1/2 -translate-y-1/2 text-ink-subtle pointer-events-none" />
              <Input
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Search name, phone, ID..."
                className="pl-9 text-xs h-10 rounded-xl border-line bg-paper"
              />
            </div>

            <select
              value={serviceFilter}
              onChange={(e) => setServiceFilter(e.target.value)}
              className="text-xs h-10 px-3 rounded-xl border border-line bg-paper text-ink font-medium focus:border-accent focus:ring-1 focus:ring-accent outline-none"
            >
              <option value="all">All Services</option>
              {servicesList.map((srv) => (
                <option key={srv} value={srv}>
                  {srv}
                </option>
              ))}
            </select>

            {inAppShell && (
              <Button
                size="sm"
                onClick={() => setIsCreateModalOpen(true)}
                className="rounded-lg bg-accent hover:bg-accent-strong text-white text-xs font-semibold gap-2 shadow-subtle px-4 h-10 shrink-0"
              >
                <Plus className="w-4 h-4" />
                <span>New Inquiry</span>
              </Button>
            )}
          </div>
        </div>

        {/* Inquiries Table (Desktop) */}
        <div className="hidden md:block overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="border-b border-line bg-counter text-ink-subtle font-bold text-[11px] uppercase tracking-wider">
                <th className="py-3.5 px-6">Inquiry</th>
                <th className="py-3.5 px-6">Customer</th>
                <th className="py-3.5 px-6">Requested Service</th>
                <th className="py-3.5 px-6">Source</th>
                <th className="py-3.5 px-6">Status</th>
                <th className="py-3.5 px-6">Last Contact</th>
                <th className="py-3.5 px-6">Created</th>
                <th className="py-3.5 px-6 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {filteredInquiries.length === 0 ? (
                <tr>
                  <td colSpan={8} className="py-12 text-center text-ink-subtle text-xs">
                    No inquiries found matching current filters.
                  </td>
                </tr>
              ) : (
                filteredInquiries.map((inq) => (
                  <tr
                    key={inq.id}
                    onClick={() => openInquiryDetail(inq.id)}
                    className="hover:bg-counter transition-colors cursor-pointer group"
                  >
                    <td className="py-4 px-6 font-mono font-bold text-accent">
                      {inq.inquiryNumber}
                    </td>
                    <td className="py-4 px-6">
                      <div className="font-bold text-ink">{inq.customerName}</div>
                      <div className="text-[11px] text-ink-subtle">{inq.customerPhone}</div>
                    </td>
                    <td className="py-4 px-6 font-medium text-ink">
                      {inq.serviceName}
                    </td>
                    <td className="py-4 px-6 capitalize text-ink-muted">
                      <span className="inline-flex items-center gap-1.5 font-medium">
                        {inq.source === 'whatsapp' ? (
                          <MessageSquare className="w-3.5 h-3.5 text-accent" />
                        ) : (
                          <User className="w-3.5 h-3.5 text-ink-subtle" />
                        )}
                        {inq.source}
                      </span>
                    </td>
                    <td className="py-4 px-6">
                      <span
                        className={`text-[10px] font-semibold px-2.5 py-0.5 rounded-full border capitalize ${getStatusBadge(
                          inq.status
                        )}`}
                      >
                        {inq.status}
                      </span>
                    </td>
                    <td className="py-4 px-6 text-ink-muted">{inq.lastContactDate}</td>
                    <td className="py-4 px-6 text-ink-subtle text-[11px]">{inq.createdAt}</td>
                    <td className="py-4 px-6 text-right">
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={(e) => {
                          e.stopPropagation();
                          openInquiryDetail(inq.id);
                        }}
                        className="h-8 text-xs font-semibold text-accent hover:text-accent-strong hover:bg-accent-soft gap-1 rounded-lg"
                      >
                        <Eye className="w-3.5 h-3.5" />
                        <span>View</span>
                      </Button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>

        {/* Mobile Inquiries Card View */}
        <div className="md:hidden divide-y divide-line">
          {filteredInquiries.length === 0 ? (
            <div className="p-6 text-center text-ink-subtle text-xs">
              No inquiries found matching current filters.
            </div>
          ) : (
            filteredInquiries.map((inq) => (
              <div
                key={inq.id}
                onClick={() => openInquiryDetail(inq.id)}
                className="p-4 space-y-2.5 active:bg-counter cursor-pointer"
              >
                <div className="flex items-center justify-between">
                  <span className="font-mono font-bold text-xs text-accent">
                    {inq.inquiryNumber}
                  </span>
                  <span
                    className={`text-[10px] font-semibold px-2 py-0.5 rounded-full border capitalize ${getStatusBadge(
                      inq.status
                    )}`}
                  >
                    {inq.status}
                  </span>
                </div>

                <div>
                  <h4 className="text-sm font-bold text-ink">{inq.customerName}</h4>
                  <p className="text-xs text-ink-muted">{inq.customerPhone}</p>
                </div>

                <div className="text-xs text-ink-muted flex items-center justify-between pt-1 border-t border-line">
                  <span className="font-medium text-ink">{inq.serviceName}</span>
                  <span className="text-[11px] text-ink-subtle">{inq.lastContactDate}</span>
                </div>
              </div>
            ))
          )}
        </div>
      </Card>

      {/* Manual Inquiry Modal */}
      {isCreateModalOpen && (
        <div className="fixed inset-0 z-50 bg-black/50 backdrop-blur-[2px] flex items-center justify-center p-4">
          <div className="bg-paper rounded-2xl max-w-md w-full p-6 shadow-2xl border border-line space-y-4 animate-in fade-in zoom-in-95 duration-150">
            <div className="flex items-center justify-between pb-3.5 border-b border-line">
              <h3 className="text-lg font-bold text-ink flex items-center gap-2">
                <Plus className="w-5 h-5 text-accent" />
                Record New Customer Inquiry
              </h3>
              <button
                onClick={() => setIsCreateModalOpen(false)}
                className="text-ink-subtle hover:text-ink text-sm font-bold w-8 h-8 rounded-lg hover:bg-counter flex items-center justify-center transition-colors"
              >
                ✕
              </button>
            </div>

            <form onSubmit={handleCreateSubmit} className="space-y-4">
              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                  Customer Name
                </label>
                <Input
                  required
                  placeholder="e.g. Tariq Mehmood"
                  value={newCustomerName}
                  onChange={(e) => setNewCustomerName(e.target.value)}
                  className="w-full text-xs h-11 px-3.5 rounded-xl border-line"
                />
              </div>

              <div className="grid grid-cols-2 gap-3.5">
                <div>
                  <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                    Phone Number
                  </label>
                  <Input
                    required
                    placeholder="+92 300 1234567"
                    value={newCustomerPhone}
                    onChange={(e) => setNewCustomerPhone(e.target.value)}
                    className="w-full text-xs h-11 px-3.5 rounded-xl border-line"
                  />
                </div>
                <div>
                  <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                    Email (Optional)
                  </label>
                  <Input
                    placeholder="tariq@example.pk"
                    value={newCustomerEmail}
                    onChange={(e) => setNewCustomerEmail(e.target.value)}
                    className="w-full text-xs h-11 px-3.5 rounded-xl border-line"
                  />
                </div>
              </div>

              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                  Requested Service
                </label>
                <select
                  value={newServiceName}
                  onChange={(e) => setNewServiceName(e.target.value)}
                  className="w-full text-xs h-11 px-3.5 rounded-xl border border-line bg-paper text-ink focus:border-accent focus:ring-1 focus:ring-accent outline-none"
                >
                  {servicesList.map((srv) => (
                    <option key={srv} value={srv}>
                      {srv}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="text-[11px] font-bold uppercase tracking-wider text-ink-muted block mb-1.5">
                  Requirement / Message Summary
                </label>
                <textarea
                  required
                  rows={3}
                  placeholder="Customer requirements, service details, or follow-up notes..."
                  value={newMessageSummary}
                  onChange={(e) => setNewMessageSummary(e.target.value)}
                  className="w-full text-xs p-3.5 rounded-xl border border-line bg-paper text-ink focus:border-accent focus:ring-1 focus:ring-accent outline-none resize-none"
                />
              </div>

              <div className="pt-3 flex justify-end gap-2.5 border-t border-line">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setIsCreateModalOpen(false)}
                  className="rounded-lg border-line text-ink hover:bg-counter font-semibold h-10 px-4 text-xs"
                >
                  Cancel
                </Button>
                <Button
                  type="submit"
                  size="sm"
                  className="rounded-lg bg-accent hover:bg-accent-strong text-white font-semibold h-10 px-4 text-xs shadow-subtle"
                >
                  Save Inquiry
                </Button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
