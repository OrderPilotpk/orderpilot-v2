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
  Sparkles,
  Phone,
} from 'lucide-react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';

export function AgencyDashboard() {
  const navigate = useNavigate();
  const { inquiries, services } = useAgency();
  const { openInquiryDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();

  const newInquiries = inquiries.filter((i) => i.status === 'new');
  const qualifiedInquiries = inquiries.filter((i) => i.status === 'qualified');
  const closedInquiries = inquiries.filter((i) => i.status === 'closed');
  const uniqueCustomersCount = new Set(inquiries.map((i) => i.customerId)).size;

  const recentInquiry = inquiries[0];

  const getStatusBadge = (status: string) => {
    switch (status) {
      case 'new':
        return 'bg-blue-50 text-blue-700 border-blue-200/80';
      case 'contacted':
        return 'bg-amber-50 text-amber-700 border-amber-200/80';
      case 'qualified':
        return 'bg-emerald-50 text-[#16A34A] border-emerald-200/80';
      case 'closed':
        return 'bg-purple-50 text-purple-700 border-purple-200/80';
      case 'lost':
        return 'bg-rose-50 text-rose-700 border-rose-200/80';
      default:
        return 'bg-slate-50 text-slate-700 border-slate-200/80';
    }
  };

  return (
    <div className="space-y-6">
      {/* Header Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              {currentWorkspace.name}
            </h1>
            <span className="inline-flex items-center gap-1.5 text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              <Briefcase className="w-3.5 h-3.5" />
              Agency Operations
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Client inquiries, service requests & automated WhatsApp AI lead intake in {currentWorkspace.city}.
          </p>
        </div>

        <div className="flex items-center gap-2">
          <Button
            size="sm"
            onClick={() => navigate('/inquiries')}
            className="gap-2 font-semibold text-xs rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white shadow-xs px-4 h-10"
          >
            <FileText className="w-4 h-4" />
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
          iconColor="text-slate-800"
        />

        <KPIStatCard
          title="Qualified"
          value={qualifiedInquiries.length}
          change="Strong pipeline"
          changeType="positive"
          subtitle="Ready for proposal"
          icon={CheckCircle2}
          iconColor="text-[#16A34A]"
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
            <Card className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] relative overflow-hidden">
              <div className="absolute top-0 right-0 w-32 h-32 bg-emerald-500/5 rounded-full -mr-10 -mt-10 blur-xl pointer-events-none" />
              <div className="flex items-center justify-between pb-3.5 border-b border-slate-100">
                <div className="flex items-center gap-2">
                  <span className="relative flex h-2.5 w-2.5">
                    <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-[#16A34A] opacity-75"></span>
                    <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-[#16A34A]"></span>
                  </span>
                  <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    Latest Client Inquiry
                  </span>
                </div>
                <span className={`text-[11px] font-semibold px-2.5 py-0.5 rounded-full border capitalize ${getStatusBadge(recentInquiry.status)}`}>
                  {recentInquiry.status}
                </span>
              </div>

              <div className="mt-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                  <h3 className="text-lg font-bold text-slate-900">
                    {recentInquiry.customerName}
                  </h3>
                  <p className="text-xs text-slate-500 font-medium mt-0.5">
                    {recentInquiry.serviceName} • {recentInquiry.inquiryNumber}
                  </p>
                  <p className="text-xs text-slate-600 mt-2.5 max-w-lg line-clamp-2 leading-relaxed bg-slate-50/80 p-2.5 rounded-xl border border-slate-100">
                    "{recentInquiry.messageSummary}"
                  </p>
                  <div className="flex items-center gap-3 mt-3.5 text-xs text-slate-500">
                    <span className="flex items-center gap-1.5 font-medium text-slate-700">
                      <Clock className="w-3.5 h-3.5 text-[#16A34A]" />
                      Received {recentInquiry.lastContactDate}
                    </span>
                    <span>•</span>
                    <span className="flex items-center gap-1.5">
                      <Phone className="w-3.5 h-3.5 text-[#16A34A]" />
                      {recentInquiry.customerPhone}
                    </span>
                  </div>
                </div>

                <div className="flex items-center gap-2">
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => openInquiryDetail(recentInquiry.id)}
                    className="gap-1.5 text-xs rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold"
                  >
                    <span>View Details</span>
                    <ArrowUpRight className="w-3.5 h-3.5" />
                  </Button>
                </div>
              </div>
            </Card>
          )}

          {/* Recent Inquiries List */}
          <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
            <CardHeader className="py-4 px-6 flex flex-row items-center justify-between border-b border-slate-100">
              <div>
                <CardTitle className="text-base font-bold text-slate-900">
                  Recent Inquiries
                </CardTitle>
                <p className="text-xs text-slate-500 mt-0.5">
                  Latest client lead submissions via WhatsApp and direct contact
                </p>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/inquiries')}
                className="text-xs font-semibold text-[#16A34A] hover:text-[#15803D] hover:bg-emerald-50 gap-1 rounded-xl"
              >
                View all
                <ArrowUpRight className="w-3.5 h-3.5" />
              </Button>
            </CardHeader>
            <CardContent className="p-0 divide-y divide-slate-100">
              {inquiries.slice(0, 4).map((inq) => (
                <div
                  key={inq.id}
                  onClick={() => openInquiryDetail(inq.id)}
                  className="px-6 py-4 flex items-center justify-between hover:bg-slate-50/70 transition-colors cursor-pointer"
                >
                  <div className="flex items-center gap-3.5">
                    <div className="w-10 h-10 rounded-xl bg-emerald-50 flex items-center justify-center text-[#16A34A] shrink-0 font-bold text-xs border border-emerald-100">
                      {inq.customerName.charAt(0)}
                    </div>
                    <div>
                      <p className="text-xs font-bold text-slate-900">{inq.customerName}</p>
                      <p className="text-[11px] text-slate-500 mt-0.5">
                        {inq.serviceName} • {inq.inquiryNumber}
                      </p>
                    </div>
                  </div>

                  <div className="flex items-center gap-4">
                    <div className="text-right hidden sm:block">
                      <span className={`text-[10px] font-semibold px-2.5 py-0.5 rounded-full border capitalize ${getStatusBadge(inq.status)}`}>
                        {inq.status}
                      </span>
                      <p className="text-[10px] text-slate-400 mt-1">{inq.lastContactDate}</p>
                    </div>
                    <ArrowUpRight className="w-4 h-4 text-slate-400" />
                  </div>
                </div>
              ))}
            </CardContent>
          </Card>
        </div>

        {/* Right 1 Col: Most Requested Services & WhatsApp AI Activity */}
        <div className="space-y-6">
          {/* Most Requested Services */}
          <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
            <CardHeader className="py-4 px-6 border-b border-slate-100 flex flex-row items-center justify-between">
              <div>
                <CardTitle className="text-base font-bold text-slate-900">
                  Most Requested Services
                </CardTitle>
                <p className="text-xs text-slate-500 mt-0.5">Top agency offerings</p>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/services')}
                className="text-xs font-semibold text-[#16A34A] hover:text-[#15803D] hover:bg-emerald-50 rounded-xl"
              >
                Services
              </Button>
            </CardHeader>
            <CardContent className="p-6 space-y-4">
              {services.slice(0, 4).map((srv) => (
                <div key={srv.id} className="flex items-center justify-between">
                  <div>
                    <p className="text-xs font-bold text-slate-900">{srv.name}</p>
                    <p className="text-[11px] text-slate-500">{srv.turnaroundTime || 'Flexible timeline'}</p>
                  </div>
                  <span className="text-xs font-bold text-[#16A34A]">
                    From PKR {srv.startingPrice.toLocaleString()}
                  </span>
                </div>
              ))}
            </CardContent>
          </Card>

          {/* WhatsApp AI Lead Capture Live Feed */}
          <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
            <CardHeader className="py-4 px-6 border-b border-slate-100">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <Bot className="w-4 h-4 text-[#16A34A]" />
                  <CardTitle className="text-base font-bold text-slate-900">
                    WhatsApp AI Intake
                  </CardTitle>
                </div>
                <span className="text-[10px] font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
                  Automated
                </span>
              </div>
              <p className="text-xs text-slate-500 mt-1">
                AI answers service queries and creates structured inquiries automatically.
              </p>
            </CardHeader>
            <CardContent className="p-6 space-y-4">
              <div className="bg-slate-50/80 p-3.5 rounded-xl border border-slate-100 space-y-2 text-xs">
                <div className="flex items-center justify-between text-[11px] text-slate-500">
                  <span className="font-semibold text-slate-900">Sara Khan</span>
                  <span>25 min ago</span>
                </div>
                <p className="text-slate-600 text-[11px] leading-relaxed">
                  "Wants online clothing store setup with local payment gateway integration"
                </p>
                <div className="pt-2 border-t border-slate-200/60 flex items-center justify-between">
                  <span className="text-[10px] font-semibold text-[#16A34A]">
                    ✓ Structured Inquiry Captured (#INQ-202)
                  </span>
                  <span className="text-[10px] bg-white px-2 py-0.5 rounded-md border border-slate-200/60 font-medium text-slate-500">
                    Ecommerce Dev
                  </span>
                </div>
              </div>

              <Button
                variant="outline"
                size="sm"
                onClick={() => navigate('/inbox')}
                className="w-full text-xs font-semibold text-slate-700 hover:bg-slate-50 gap-2 border-slate-200 rounded-xl h-10"
              >
                <MessageSquare className="w-3.5 h-3.5 text-[#16A34A]" />
                <span>Open WhatsApp Inbox</span>
              </Button>
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  );
}
