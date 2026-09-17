import { useState } from 'react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useAgency } from '../../hooks/useAgency';
import {
  FileText,
  Users,
  CheckCircle2,
  Sparkles,
  TrendingUp,
  Bot,
  Briefcase,
} from 'lucide-react';
import {
  ResponsiveContainer,
  LineChart,
  Line,
  BarChart,
  Bar,
  PieChart,
  Pie,
  Cell,
  XAxis,
  YAxis,
  Tooltip,
  CartesianGrid,
} from 'recharts';

export function AgencyAnalytics() {
  const { currentWorkspace } = useWorkspaceStore();
  const { analytics } = useAgency();
  const [timeframe, setTimeframe] = useState<'today' | '7days' | '30days'>('7days');

  const timelineData = analytics?.timeline || [
    { day: 'Mon', count: 4, qualified: 3 },
    { day: 'Tue', count: 6, qualified: 4 },
    { day: 'Wed', count: 5, qualified: 3 },
    { day: 'Thu', count: 8, qualified: 6 },
    { day: 'Fri', count: 9, qualified: 7 },
    { day: 'Sat', count: 7, qualified: 5 },
    { day: 'Sun', count: 3, qualified: 2 },
  ];

  const topServicesData = analytics?.topServices || [
    { name: 'Website Development', count: 18, share: 38 },
    { name: 'Ecommerce Dev', count: 12, share: 25 },
    { name: 'AI Automation', count: 9, share: 19 },
    { name: 'Mobile App', count: 6, share: 12 },
    { name: 'UI Design', count: 3, share: 6 },
  ];

  const aiDistribution = [
    { name: 'AI Handled (Autonomous)', value: analytics?.aiHandledPct || 88, color: '#16A34A' },
    { name: 'Staff Takeover', value: analytics?.humanTakeoverPct || 12, color: '#F59E0B' },
  ];

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Agency Analytics
            </h1>
            <span className="inline-flex items-center gap-1.5 text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              <Briefcase className="w-3.5 h-3.5" />
              Inquiry Insights
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Client inquiry flow, lead qualification, and WhatsApp AI intake performance for {currentWorkspace.name}.
          </p>
        </div>

        {/* Timeframe Filter Pills */}
        <div className="flex items-center gap-1.5 p-1 bg-slate-100/80 rounded-xl border border-slate-200/80 self-start sm:self-auto">
          {(['today', '7days', '30days'] as const).map((tf) => (
            <button
              key={tf}
              onClick={() => setTimeframe(tf)}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold capitalize transition-all ${
                timeframe === tf
                  ? 'bg-white text-slate-900 shadow-xs'
                  : 'text-slate-500 hover:text-slate-900'
              }`}
            >
              {tf === '7days' ? 'Last 7 Days' : tf === '30days' ? 'Last 30 Days' : 'Today'}
            </button>
          ))}
        </div>
      </div>

      {/* 1. KPIs */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="New Inquiries"
          value={analytics?.newInquiriesCount || 8}
          change="+18% vs prev period"
          changeType="positive"
          subtitle="Incoming client requests"
          icon={FileText}
          iconColor="text-blue-600"
        />

        <KPIStatCard
          title="Customers"
          value={analytics?.customersCount || 19}
          change="+12% new leads"
          changeType="positive"
          subtitle="Active clients"
          icon={Users}
          iconColor="text-slate-800"
        />

        <KPIStatCard
          title="Qualified"
          value={analytics?.qualifiedCount || 12}
          change="High intent"
          changeType="positive"
          subtitle="Ready for scope & proposal"
          icon={CheckCircle2}
          iconColor="text-[#16A34A]"
        />

        <KPIStatCard
          title="Closed"
          value={analytics?.closedCount || 5}
          change="Won projects"
          changeType="positive"
          subtitle="Active client engagements"
          icon={Sparkles}
          iconColor="text-purple-600"
        />
      </div>

      {/* 2. Charts: Inquiries Over Time & Most Requested Services */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Inquiries Volume Trend */}
        <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
          <CardHeader className="py-4 px-6 border-b border-slate-100 flex flex-row items-center justify-between">
            <div>
              <CardTitle className="text-base font-bold text-slate-900 flex items-center gap-2">
                <TrendingUp className="w-4 h-4 text-[#16A34A]" />
                Inquiries Over Time
              </CardTitle>
              <p className="text-xs text-slate-500 mt-0.5">
                Total client inquiries and qualified lead progression
              </p>
            </div>
          </CardHeader>
          <CardContent className="p-6">
            <div className="h-64 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <LineChart data={timelineData} margin={{ top: 10, right: 10, left: -20, bottom: 0 }}>
                  <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#F1F5F9" />
                  <XAxis dataKey="day" tickLine={false} axisLine={false} tick={{ fontSize: 12, fill: '#64748B' }} />
                  <YAxis tickLine={false} axisLine={false} tick={{ fontSize: 12, fill: '#64748B' }} />
                  <Tooltip
                    contentStyle={{
                      backgroundColor: '#FFFFFF',
                      borderRadius: '12px',
                      border: '1px solid #E2E8F0',
                      fontSize: '12px',
                      boxShadow: '0 4px 6px -1px rgba(0, 0, 0, 0.05)',
                    }}
                  />
                  <Line
                    type="monotone"
                    dataKey="count"
                    name="Total Inquiries"
                    stroke="#0F172A"
                    strokeWidth={2.5}
                    dot={{ r: 4, fill: '#0F172A' }}
                    activeDot={{ r: 6 }}
                  />
                  <Line
                    type="monotone"
                    dataKey="qualified"
                    name="Qualified"
                    stroke="#16A34A"
                    strokeWidth={2.5}
                    dot={{ r: 4, fill: '#16A34A' }}
                    activeDot={{ r: 6 }}
                  />
                </LineChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>

        {/* Most Requested Services */}
        <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
          <CardHeader className="py-4 px-6 border-b border-slate-100 flex flex-row items-center justify-between">
            <div>
              <CardTitle className="text-base font-bold text-slate-900 flex items-center gap-2">
                <Briefcase className="w-4 h-4 text-[#16A34A]" />
                Most Requested Services
              </CardTitle>
              <p className="text-xs text-slate-500 mt-0.5">
                Breakdown of client inquiry demand by service type
              </p>
            </div>
          </CardHeader>
          <CardContent className="p-6">
            <div className="h-64 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <BarChart data={topServicesData} layout="vertical" margin={{ top: 10, right: 20, left: 20, bottom: 0 }}>
                  <CartesianGrid strokeDasharray="3 3" horizontal={false} stroke="#F1F5F9" />
                  <XAxis type="number" tickLine={false} axisLine={false} tick={{ fontSize: 12, fill: '#64748B' }} />
                  <YAxis dataKey="name" type="category" width={120} tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: '#0F172A', fontWeight: 600 }} />
                  <Tooltip
                    contentStyle={{
                      backgroundColor: '#FFFFFF',
                      borderRadius: '12px',
                      border: '1px solid #E2E8F0',
                      fontSize: '12px',
                      boxShadow: '0 4px 6px -1px rgba(0, 0, 0, 0.05)',
                    }}
                  />
                  <Bar dataKey="count" name="Inquiries" fill="#16A34A" radius={[0, 6, 6, 0]} />
                </BarChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>
      </div>

      {/* 3. WhatsApp AI Automation Efficiency */}
      <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <CardHeader className="py-4 px-6 border-b border-slate-100">
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-2">
              <Bot className="w-4 h-4 text-[#16A34A]" />
              <CardTitle className="text-base font-bold text-slate-900">
                WhatsApp AI Lead Qualification Performance
              </CardTitle>
            </div>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              {analytics?.aiConversations || 46} AI Chats
            </span>
          </div>
          <p className="text-xs text-slate-500 mt-0.5">
            Autonomous question answering, requirements extraction, and intake creation vs team takeover.
          </p>
        </CardHeader>
        <CardContent className="p-6">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-6 items-center">
            <div className="h-48 flex items-center justify-center">
              <ResponsiveContainer width="100%" height="100%">
                <PieChart>
                  <Pie
                    data={aiDistribution}
                    innerRadius={50}
                    outerRadius={75}
                    paddingAngle={4}
                    dataKey="value"
                  >
                    {aiDistribution.map((entry, index) => (
                      <Cell key={`cell-${index}`} fill={entry.color} />
                    ))}
                  </Pie>
                  <Tooltip
                    contentStyle={{
                      backgroundColor: '#FFFFFF',
                      borderRadius: '12px',
                      border: '1px solid #E2E8F0',
                      fontSize: '12px',
                      boxShadow: '0 4px 6px -1px rgba(0, 0, 0, 0.05)',
                    }}
                  />
                </PieChart>
              </ResponsiveContainer>
            </div>

            <div className="space-y-4 md:col-span-2">
              <div className="p-4 rounded-xl border border-slate-200/80 bg-slate-50/50 flex items-center justify-between">
                <div className="flex items-center gap-3">
                  <div className="w-3 h-3 rounded-full bg-[#16A34A]" />
                  <div>
                    <p className="text-xs font-bold text-slate-900">AI Handled Autonomously</p>
                    <p className="text-[11px] text-slate-500">
                      Clients whose requirements were fully captured & structured without human intervention
                    </p>
                  </div>
                </div>
                <span className="text-base font-bold text-[#16A34A]">
                  {analytics?.aiHandledPct || 88}%
                </span>
              </div>

              <div className="p-4 rounded-xl border border-slate-200/80 bg-slate-50/50 flex items-center justify-between">
                <div className="flex items-center gap-3">
                  <div className="w-3 h-3 rounded-full bg-amber-500" />
                  <div>
                    <p className="text-xs font-bold text-slate-900">Team Takeover</p>
                    <p className="text-[11px] text-slate-500">
                      Complex inquiries where team stepped in to answer custom technical inquiries
                    </p>
                  </div>
                </div>
                <span className="text-base font-bold text-amber-600">
                  {analytics?.humanTakeoverPct || 12}%
                </span>
              </div>
            </div>
          </div>
        </CardContent>
      </Card>
    </div>
  );
}
