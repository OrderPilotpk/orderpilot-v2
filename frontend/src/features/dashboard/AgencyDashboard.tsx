import { useNavigate } from 'react-router-dom';
import { useAgency } from '../../hooks/useAgency';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import {
  FileText,
  Users,
  CheckCircle2,
  Clock,
  Briefcase,
  ArrowUpRight,
  MessageSquare,
  Bot,
  UserCheck,
  Plus,
  Phone,
  Sparkles,
} from 'lucide-react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';

export function AgencyDashboard() {
  const navigate = useNavigate();
  const { inquiries, services, isLoading } = useAgency();
  const { openInquiryDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();

  const newInquiries = inquiries.filter((i) => i.status === 'new');
  const contactedInquiries = inquiries.filter((i) => i.status === 'contacted');
  const qualifiedInquiries = inquiries.filter((i) => i.status === 'qualified');
  const closedInquiries = inquiries.filter((i) => i.status === 'closed');

  const uniqueCustomersCount = new Set(inquiries.map((i) => i.customerId)).size;

  const recentInquiry = inquiries[0];

  const getStatusBadge = (status: string) => {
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
      default:
        return 'bg-slate-100 text-slate-700 border-slate-200';
    }
  };

  return (
    <div className="space-y-6">
      {/* Header Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              {currentWorkspace.name}
            </h1>
            <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary">
              <Briefcase className="w-3 h-3" />
              Agency Operations
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Client inquiries, service requests & automated WhatsApp AI lead intake in {currentWorkspace.city}.
          </p>
        </div>

        <div className="flex items-center gap-2">
          <Button
            size="sm"
            onClick={() => navigate('/inquiries')}
            className="gap-1.5 font-bold text-xs bg-brand-primary hover:bg-brand-primary-hover text-white shadow-sm"
          >
            <FileText className="w-3.5 h-3.5" />
            <span>Manage Inquiries</span>
          </Button>
        </div>
      </div>

      {/* 1. KPIs */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="New Inquiries"
          value={newInquiries.length}
          change="+18% vs last week"
          changeType="positive"
          subtitle="Awaiting response"
          icon={FileText}
          iconColor="text-blue-600"
        />

        <KPIStatCard
          title="Customers"
          value={uniqueCustomersCount}
          change="+10% new accounts"
          changeType="positive"
          subtitle="Active clients"
          icon={Users}
          iconColor="text-brand-navy"
        />

        <KPIStatCard
          title="Qualified"
          value={qualifiedInquiries.length}
          change="Strong pipeline"
          changeType="positive"
          subtitle="Ready for proposal"
          icon={CheckCircle2}
          iconColor="text-brand-primary"
        />

        <KPIStatCard
          title="Closed"
          value={closedInquiries.length}
          change="5 closed engagements"
          changeType="positive"
          subtitle="Won engagements"
          icon={Sparkles}
          iconColor="text-purple-600"
        />
      </div>

      {/* 2. Main Grid: Hero Inquiry Card & WhatsApp AI Live Activity */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Left 2 Cols: Recent Inquiries & Most Requested Services */}
        <div className="lg:col-span-2 space-y-6">
          {/* Latest Inquiry Hero Card */}
          {recentInquiry && (
            <Card className="p-5 bg-gradient-to-br from-white to-brand-bg/60 border-brand-primary/30 shadow-subtle relative overflow-hidden">
              <div className="absolute top-0 right-0 w-32 h-32 bg-brand-primary/5 rounded-full -mr-10 -mt-10 blur-xl pointer-events-none" />
              <div className="flex items-center justify-between pb-3 border-b border-brand-border/80">
                <div className="flex items-center gap-2">
                  <span className="relative flex h-2.5 w-2.5">
                    <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-brand-primary opacity-75"></span>
                    <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-brand-primary"></span>
                  </span>
                  <span className="text-xs font-bold uppercase tracking-wider text-brand-navy">
                    Latest Client Inquiry
                  </span>
                </div>
                <span className={`text-[11px] font-semibold px-2.5 py-0.5 rounded-full border capitalize ${getStatusBadge(recentInquiry.status)}`}>
                  {recentInquiry.status}
                </span>
              </div>

              <div className="mt-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                  <h3 className="text-lg font-bold text-brand-navy">
                    {recentInquiry.customerName}
                  </h3>
                  <p className="text-xs text-brand-slate font-medium mt-0.5">
                    {recentInquiry.serviceName} • {recentInquiry.inquiryNumber}
                  </p>
                  <p className="text-xs text-brand-muted mt-2 max-w-lg line-clamp-2">
                    "{recentInquiry.messageSummary}"
                  </p>
                  <div className="flex items-center gap-3 mt-3 text-xs text-brand-muted">
                    <span className="flex items-center gap-1 font-semibold text-brand-navy">
                      <Clock className="w-3.5 h-3.5 text-brand-primary" />
                      Received {recentInquiry.lastContactDate}
                    </span>
                    <span>•</span>
                    <span className="flex items-center gap-1">
                      <Phone className="w-3.5 h-3.5 text-brand-primary" />
                      {recentInquiry.customerPhone}
                    </span>
                  </div>
                </div>

                <div className="flex items-center gap-2">
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => openInquiryDetail(recentInquiry.id)}
                    className="gap-1 text-xs border-brand-border hover:bg-brand-bg font-semibold"
                  >
                    <span>View Details</span>
                    <ArrowUpRight className="w-3.5 h-3.5" />
                  </Button>
                </div>
              </div>
            </Card>
          )}

          {/* Recent Inquiries List */}
          <Card className="border-brand-border">
            <CardHeader className="py-4 px-5 flex flex-row items-center justify-between border-b border-brand-border">
              <div>
                <CardTitle className="text-sm font-bold text-brand-navy">
                  Recent Inquiries
                </CardTitle>
                <p className="text-xs text-brand-muted mt-0.5">
                  Latest client lead submissions via WhatsApp and direct contact
                </p>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/inquiries')}
                className="text-xs font-semibold text-brand-primary hover:text-brand-primary-hover gap-1"
              >
                View all
                <ArrowUpRight className="w-3.5 h-3.5" />
              </Button>
            </CardHeader>
            <CardContent className="p-0 divide-y divide-brand-border/60">
              {inquiries.slice(0, 4).map((inq) => (
                <div
                  key={inq.id}
                  onClick={() => openInquiryDetail(inq.id)}
                  className="px-5 py-3.5 flex items-center justify-between hover:bg-brand-bg/50 transition-colors cursor-pointer"
                >
                  <div className="flex items-center gap-3">
                    <div className="w-9 h-9 rounded-lg bg-brand-primary-light/50 flex items-center justify-center text-brand-primary shrink-0 font-bold text-xs">
                      {inq.customerName.charAt(0)}
                    </div>
                    <div>
                      <p className="text-xs font-bold text-brand-navy">{inq.customerName}</p>
                      <p className="text-[11px] text-brand-muted mt-0.5">
                        {inq.serviceName} • {inq.inquiryNumber}
                      </p>
                    </div>
                  </div>

                  <div className="flex items-center gap-3">
                    <div className="text-right hidden sm:block">
                      <span className={`text-[10px] font-semibold px-2 py-0.5 rounded-full border capitalize ${getStatusBadge(inq.status)}`}>
                        {inq.status}
                      </span>
                      <p className="text-[10px] text-brand-muted mt-1">{inq.lastContactDate}</p>
                    </div>
                    <ArrowUpRight className="w-4 h-4 text-brand-muted" />
                  </div>
                </div>
              ))}
            </CardContent>
          </Card>
        </div>

        {/* Right 1 Col: Most Requested Services & WhatsApp AI Activity */}
        <div className="space-y-6">
          {/* Most Requested Services */}
          <Card className="border-brand-border">
            <CardHeader className="py-4 px-5 border-b border-brand-border flex flex-row items-center justify-between">
              <div>
                <CardTitle className="text-sm font-bold text-brand-navy">
                  Most Requested Services
                </CardTitle>
                <p className="text-xs text-brand-muted mt-0.5">Top agency offerings</p>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/services')}
                className="text-xs font-semibold text-brand-primary hover:text-brand-primary-hover"
              >
                Services
              </Button>
            </CardHeader>
            <CardContent className="p-5 space-y-3.5">
              {services.slice(0, 4).map((srv) => (
                <div key={srv.id} className="flex items-center justify-between">
                  <div>
                    <p className="text-xs font-bold text-brand-navy">{srv.name}</p>
                    <p className="text-[11px] text-brand-muted">{srv.turnaroundTime || 'Flexible timeline'}</p>
                  </div>
                  <span className="text-xs font-bold text-brand-primary">
                    From PKR {srv.startingPrice.toLocaleString()}
                  </span>
                </div>
              ))}
            </CardContent>
          </Card>

          {/* WhatsApp AI Lead Capture Live Feed */}
          <Card className="border-brand-border bg-gradient-to-br from-white to-brand-bg/40">
            <CardHeader className="py-4 px-5 border-b border-brand-border">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <Bot className="w-4 h-4 text-brand-primary" />
                  <CardTitle className="text-sm font-bold text-brand-navy">
                    WhatsApp AI Intake
                  </CardTitle>
                </div>
                <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
                  Automated
                </span>
              </div>
              <p className="text-xs text-brand-muted mt-1">
                AI answers service queries and creates structured inquiries automatically.
              </p>
            </CardHeader>
            <CardContent className="p-5 space-y-4">
              <div className="bg-white p-3 rounded-xl border border-brand-border space-y-2 text-xs">
                <div className="flex items-center justify-between text-[11px] text-brand-muted">
                  <span className="font-semibold text-brand-navy">Sara Khan</span>
                  <span>25 min ago</span>
                </div>
                <p className="text-brand-slate text-[11px]">
                  "Wants online clothing store setup with local payment gateway integration"
                </p>
                <div className="pt-2 border-t border-brand-border/60 flex items-center justify-between">
                  <span className="text-[10px] font-semibold text-brand-primary">
                    ✓ Structured Inquiry Captured (#INQ-202)
                  </span>
                  <span className="text-[10px] bg-brand-bg px-2 py-0.5 rounded text-brand-muted">
                    Ecommerce Dev
                  </span>
                </div>
              </div>

              <Button
                variant="outline"
                size="sm"
                onClick={() => navigate('/inbox')}
                className="w-full text-xs font-semibold text-brand-navy gap-1.5 border-brand-border"
              >
                <MessageSquare className="w-3.5 h-3.5 text-brand-primary" />
                <span>Open WhatsApp Inbox</span>
              </Button>
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  );
}
