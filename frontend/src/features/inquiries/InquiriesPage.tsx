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
  Phone,
  MessageSquare,
  User,
} from 'lucide-react';
import { InquiryStatus } from '../../types';

export function InquiriesPage() {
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
        return 'bg-blue-100 text-blue-800 border-blue-200';
      case 'contacted':
        return 'bg-amber-100 text-amber-800 border-amber-200';
      case 'qualified':
        return 'bg-emerald-100 text-emerald-800 border-emerald-200';
      case 'closed':
        return 'bg-purple-100 text-purple-800 border-purple-200';
      case 'lost':
        return 'bg-rose-100 text-rose-800 border-rose-200';
    }
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
            Inquiries
          </h1>
          <p className="text-xs sm:text-sm text-brand-muted mt-0.5">
            Operational inquiry intake, customer follow-up & service request tracking.
          </p>
        </div>

        <Button
          size="sm"
          onClick={() => setIsCreateModalOpen(true)}
          className="bg-brand-primary hover:bg-brand-primary-hover text-white text-xs font-bold gap-1.5 shadow-sm"
        >
          <Plus className="w-3.5 h-3.5" />
          <span>New Inquiry</span>
        </Button>
      </div>

      {/* Filter Tabs & Search Bar */}
      <Card className="border-brand-border">
        <div className="p-4 border-b border-brand-border flex flex-col md:flex-row md:items-center justify-between gap-3">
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
                className={`text-xs px-3 py-1.5 rounded-lg font-semibold transition-colors flex items-center gap-1.5 ${
                  activeTab === tab.id
                    ? 'bg-brand-primary text-white shadow-xs'
                    : 'text-brand-muted hover:bg-brand-bg hover:text-brand-navy'
                }`}
              >
                <span>{tab.label}</span>
                <span
                  className={`text-[10px] px-1.5 py-0.2 rounded-full font-bold ${
                    activeTab === tab.id ? 'bg-white/25 text-white' : 'bg-brand-bg text-brand-slate'
                  }`}
                >
                  {tab.count}
                </span>
              </button>
            ))}
          </div>

          {/* Search & Service Filter */}
          <div className="flex items-center gap-2">
            <div className="relative w-full sm:w-64">
              <Search className="w-3.5 h-3.5 absolute left-3 top-1/2 -translate-y-1/2 text-brand-muted pointer-events-none" />
              <Input
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Search name, phone, ID..."
                className="pl-8 text-xs h-9"
              />
            </div>

            <select
              value={serviceFilter}
              onChange={(e) => setServiceFilter(e.target.value)}
              className="text-xs h-9 px-2.5 rounded-md border border-brand-border bg-white text-brand-navy font-medium focus:ring-1 focus:ring-brand-primary focus:outline-none"
            >
              <option value="all">All Services</option>
              {servicesList.map((srv) => (
                <option key={srv} value={srv}>
                  {srv}
                </option>
              ))}
            </select>
          </div>
        </div>

        {/* Inquiries Table (Desktop) */}
        <div className="hidden md:block overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="border-b border-brand-border bg-brand-bg/40 text-brand-muted font-bold text-[11px] uppercase tracking-wider">
                <th className="py-3 px-4">Inquiry</th>
                <th className="py-3 px-4">Customer</th>
                <th className="py-3 px-4">Requested Service</th>
                <th className="py-3 px-4">Source</th>
                <th className="py-3 px-4">Status</th>
                <th className="py-3 px-4">Last Contact</th>
                <th className="py-3 px-4">Created</th>
                <th className="py-3 px-4 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-brand-border/60">
              {filteredInquiries.length === 0 ? (
                <tr>
                  <td colSpan={8} className="py-8 text-center text-brand-muted text-xs">
                    No inquiries found matching current filters.
                  </td>
                </tr>
              ) : (
                filteredInquiries.map((inq) => (
                  <tr
                    key={inq.id}
                    onClick={() => openInquiryDetail(inq.id)}
                    className="hover:bg-brand-bg/40 transition-colors cursor-pointer group"
                  >
                    <td className="py-3.5 px-4 font-mono font-bold text-brand-navy">
                      {inq.inquiryNumber}
                    </td>
                    <td className="py-3.5 px-4">
                      <div className="font-bold text-brand-navy">{inq.customerName}</div>
                      <div className="text-[11px] text-brand-muted">{inq.customerPhone}</div>
                    </td>
                    <td className="py-3.5 px-4 font-medium text-brand-navy">
                      {inq.serviceName}
                    </td>
                    <td className="py-3.5 px-4 capitalize text-brand-muted">
                      <span className="inline-flex items-center gap-1 font-medium">
                        {inq.source === 'whatsapp' ? (
                          <MessageSquare className="w-3 h-3 text-brand-primary" />
                        ) : (
                          <User className="w-3 h-3 text-brand-muted" />
                        )}
                        {inq.source}
                      </span>
                    </td>
                    <td className="py-3.5 px-4">
                      <span
                        className={`text-[10px] font-bold px-2.5 py-0.5 rounded-full border capitalize ${getStatusBadge(
                          inq.status
                        )}`}
                      >
                        {inq.status}
                      </span>
                    </td>
                    <td className="py-3.5 px-4 text-brand-muted">{inq.lastContactDate}</td>
                    <td className="py-3.5 px-4 text-brand-muted text-[11px]">{inq.createdAt}</td>
                    <td className="py-3.5 px-4 text-right">
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={(e) => {
                          e.stopPropagation();
                          openInquiryDetail(inq.id);
                        }}
                        className="h-7 text-xs font-semibold text-brand-primary hover:text-brand-primary-hover gap-1"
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
        <div className="md:hidden divide-y divide-brand-border/60">
          {filteredInquiries.length === 0 ? (
            <div className="p-6 text-center text-brand-muted text-xs">
              No inquiries found matching current filters.
            </div>
          ) : (
            filteredInquiries.map((inq) => (
              <div
                key={inq.id}
                onClick={() => openInquiryDetail(inq.id)}
                className="p-4 space-y-2.5 active:bg-brand-bg/50 cursor-pointer"
              >
                <div className="flex items-center justify-between">
                  <span className="font-mono font-bold text-xs text-brand-navy">
                    {inq.inquiryNumber}
                  </span>
                  <span
                    className={`text-[10px] font-bold px-2 py-0.5 rounded-full border capitalize ${getStatusBadge(
                      inq.status
                    )}`}
                  >
                    {inq.status}
                  </span>
                </div>

                <div>
                  <h4 className="text-sm font-bold text-brand-navy">{inq.customerName}</h4>
                  <p className="text-xs text-brand-muted">{inq.customerPhone}</p>
                </div>

                <div className="text-xs text-brand-slate flex items-center justify-between pt-1 border-t border-brand-border/50">
                  <span className="font-medium text-brand-navy">{inq.serviceName}</span>
                  <span className="text-[11px] text-brand-muted">{inq.lastContactDate}</span>
                </div>
              </div>
            ))
          )}
        </div>
      </Card>

      {/* Manual Inquiry Modal */}
      {isCreateModalOpen && (
        <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
          <div className="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl border border-brand-border space-y-4 animate-in fade-in zoom-in-95 duration-150">
            <div className="flex items-center justify-between pb-3 border-b border-brand-border">
              <h3 className="text-base font-bold text-brand-navy flex items-center gap-2">
                <Plus className="w-4 h-4 text-brand-primary" />
                Record New Customer Inquiry
              </h3>
              <button
                onClick={() => setIsCreateModalOpen(false)}
                className="text-brand-muted hover:text-brand-navy text-sm font-bold"
              >
                ✕
              </button>
            </div>

            <form onSubmit={handleCreateSubmit} className="space-y-3.5">
              <div>
                <label className="text-xs font-semibold text-brand-navy">Customer Name</label>
                <Input
                  required
                  placeholder="e.g. Tariq Mehmood"
                  value={newCustomerName}
                  onChange={(e) => setNewCustomerName(e.target.value)}
                  className="mt-1 text-xs"
                />
              </div>

              <div className="grid grid-cols-2 gap-2.5">
                <div>
                  <label className="text-xs font-semibold text-brand-navy">Phone Number</label>
                  <Input
                    required
                    placeholder="+92 300 1234567"
                    value={newCustomerPhone}
                    onChange={(e) => setNewCustomerPhone(e.target.value)}
                    className="mt-1 text-xs"
                  />
                </div>
                <div>
                  <label className="text-xs font-semibold text-brand-navy">Email (Optional)</label>
                  <Input
                    placeholder="tariq@example.pk"
                    value={newCustomerEmail}
                    onChange={(e) => setNewCustomerEmail(e.target.value)}
                    className="mt-1 text-xs"
                  />
                </div>
              </div>

              <div>
                <label className="text-xs font-semibold text-brand-navy">Requested Service</label>
                <select
                  value={newServiceName}
                  onChange={(e) => setNewServiceName(e.target.value)}
                  className="mt-1 w-full text-xs h-9 px-3 rounded-md border border-brand-border bg-white text-brand-navy focus:ring-1 focus:ring-brand-primary focus:outline-none"
                >
                  {servicesList.map((srv) => (
                    <option key={srv} value={srv}>
                      {srv}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="text-xs font-semibold text-brand-navy">
                  Requirement / Message Summary
                </label>
                <textarea
                  required
                  rows={3}
                  placeholder="Customer requirements, service details, or follow-up notes..."
                  value={newMessageSummary}
                  onChange={(e) => setNewMessageSummary(e.target.value)}
                  className="mt-1 w-full text-xs p-2.5 rounded-lg border border-brand-border focus:ring-1 focus:ring-brand-primary focus:outline-none resize-none"
                />
              </div>

              <div className="pt-2 flex justify-end gap-2">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setIsCreateModalOpen(false)}
                  className="text-xs font-semibold"
                >
                  Cancel
                </Button>
                <Button
                  type="submit"
                  size="sm"
                  className="text-xs font-bold bg-brand-primary hover:bg-brand-primary-hover text-white"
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
