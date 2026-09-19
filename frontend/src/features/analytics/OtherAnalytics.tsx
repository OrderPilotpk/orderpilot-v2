import { useState } from 'react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useOther } from '../../hooks/useOther';
import {
  FileText,
  Users,
  CheckCircle2,
  Sparkles,
  TrendingUp,
  Bot,
  Wrench,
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

export function OtherAnalytics() {
  const { currentWorkspace } = useWorkspaceStore();
  const { analytics } = useOther();
  const [timeframe, setTimeframe] = useState<'today' | '7days' | '30days'>('7days');

  const timelineData = analytics?.timeline || [];
  const topServicesData = analytics?.topServices || [];

  const aiDistribution = [
    { name: 'AI Handled (Autonomous)', value: analytics?.aiHandledPct || 0, color: '#16A34A' },
    { name: 'Staff Takeover', value: analytics?.humanTakeoverPct || 0, color: '#F59E0B' },
  ];

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Service Analytics
            </h1>
            <span className="inline-flex items-center gap-1.5 text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              <Wrench className="w-3.5 h-3.5" />
              Operational Insights
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Service inquiry volume, customer request patterns, and WhatsApp AI resolution metrics for {currentWorkspace.name}.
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
          value={analytics?.newInquiriesCount || 0}
          change="+0% vs prev period"
          changeType="neutral"
          subtitle="Incoming customer requests"
          icon={FileText}
          iconColor="text-blue-600"
        />

        <KPIStatCard
          title="Customers"
          value={analytics?.customersCount || 0}
          change="+0% new clients"
          changeType="neutral"
          subtitle="Active customer accounts"
          icon={Users}
          iconColor="text-slate-800"
        />

        <KPIStatCard
          title="Qualified"
          value={analytics?.qualifiedCount || 0}
          change="Diagnosed"
          changeType="neutral"
          subtitle="Ready for service visit"
          icon={CheckCircle2}
          iconColor="text-[#16A34A]"
        />

        <KPIStatCard
          title="Closed"
          value={analytics?.closedCount || 0}
          change="Resolved"
          changeType="neutral"
          subtitle="Completed service jobs"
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
                Total customer requests and qualified job progression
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
                <Wrench className="w-4 h-4 text-[#16A34A]" />
                Most Requested Services
              </CardTitle>
              <p className="text-xs text-slate-500 mt-0.5">
                Distribution of service demand across offerings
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
                  <Bar dataKey="count" name="Requests" fill="#16A34A" radius={[0, 6, 6, 0]} />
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
                WhatsApp AI Service Intake Performance
              </CardTitle>
            </div>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              {analytics?.aiConversations || 0} AI Chats
            </span>
          </div>
          <p className="text-xs text-slate-500 mt-0.5">
            Automated fault identification, location capture, and inquiry generation vs staff intervention.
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
                      Customers whose service needs and locations were fully structured without staff takeover
                    </p>
                  </div>
                </div>
                <span className="text-base font-bold text-[#16A34A]">
                  {analytics?.aiHandledPct || 0}%
                </span>
              </div>

              <div className="p-4 rounded-xl border border-slate-200/80 bg-slate-50/50 flex items-center justify-between">
                <div className="flex items-center gap-3">
                  <div className="w-3 h-3 rounded-full bg-amber-500" />
                  <div>
                    <p className="text-xs font-bold text-slate-900">Staff Takeover</p>
                    <p className="text-[11px] text-slate-500">
                      Custom queries requiring direct technician discussion or complex scheduling
                    </p>
                  </div>
                </div>
                <span className="text-base font-bold text-amber-600">
                  {analytics?.humanTakeoverPct || 0}%
                </span>
              </div>
            </div>
          </div>
        </CardContent>
      </Card>
    </div>
  );
}
