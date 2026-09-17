import { useState } from 'react';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card, CardHeader, CardTitle } from '../../components/ui/card';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useClinic } from '../../hooks/useClinic';
import { formatPKR } from '../../lib/utils';
import {
  CalendarDays,
  Users,
  CheckCircle2,
  Sparkles,
  TrendingUp,
  Bot,
  UserCheck,
  AlertCircle,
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

export function ClinicAnalytics() {
  const { currentWorkspace } = useWorkspaceStore();
  const { analytics } = useClinic();
  const [timeframe, setTimeframe] = useState<'today' | '7days' | '30days'>('7days');

  const timelineData = analytics?.timeline || [
    { day: 'Mon', count: 12, revenue: 19500 },
    { day: 'Tue', count: 15, revenue: 24000 },
    { day: 'Wed', count: 14, revenue: 21500 },
    { day: 'Thu', count: 18, revenue: 29000 },
    { day: 'Fri', count: 22, revenue: 38500 },
    { day: 'Sat', count: 26, revenue: 46000 },
    { day: 'Sun', count: 10, revenue: 15000 },
  ];

  const topServicesData = analytics?.topServices || [
    { name: 'Teeth Cleaning', count: 48, revenue: 168000 },
    { name: 'Dental Consultation', count: 42, revenue: 63000 },
    { name: 'Ultrasonic Scaling', count: 28, revenue: 140000 },
    { name: 'Laser Whitening', count: 16, revenue: 32000 },
    { name: 'Follow-up Visit', count: 24, revenue: 19200 },
  ];

  const aiDistribution = [
    { name: 'AI Handled (Autonomous)', value: analytics?.aiHandledPct || 91, color: '#16A34A' },
    { name: 'Staff Takeover', value: analytics?.staffTakeoverPct || 9, color: '#F59E0B' },
  ];

  return (
    <div className="space-y-6 sm:space-y-8">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Clinic Analytics
            </h1>
            <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              <Sparkles className="w-3 h-3" />
              Scheduling Insights
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Track patient volume, doctor scheduling efficiency, and WhatsApp AI automation for {currentWorkspace.name}.
          </p>
        </div>

        {/* Timeframe Filter Pills */}
        <div className="flex items-center gap-1.5 p-1 bg-slate-100/90 rounded-xl border border-slate-200/80 self-start sm:self-auto">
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

      {/* KPI Cards */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4">
        <KPIStatCard
          title="Appointments"
          value={analytics?.appointmentsCount || 18}
          change="+12% vs prev"
          changeType="positive"
          subtitle="Consultations scheduled"
          icon={CalendarDays}
          iconColor="text-[#16A34A]"
        />

        <KPIStatCard
          title="Total Patients"
          value={analytics?.customersCount || 14}
          change="+18% new patients"
          changeType="positive"
          subtitle="Unique individuals"
          icon={Users}
          iconColor="text-blue-600"
        />

        <KPIStatCard
          title="Completed Visits"
          value={analytics?.completedCount || 11}
          change="92% show rate"
          changeType="positive"
          subtitle="Procedures done"
          icon={CheckCircle2}
          iconColor="text-[#16A34A]"
        />

        <KPIStatCard
          title="Cancellation Rate"
          value={`${analytics?.cancellationRate || 5.5}%`}
          change="-1.2% this month"
          changeType="positive"
          subtitle="Low no-show rate"
          icon={AlertCircle}
          iconColor="text-amber-500"
        />
      </div>

      {/* Charts Grid */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Appointments Over Time */}
        <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
          <div className="flex items-center justify-between pb-3 border-b border-slate-100">
            <div className="flex items-center gap-2">
              <TrendingUp className="w-4 h-4 text-[#16A34A]" />
              <CardTitle className="text-base font-bold text-slate-900">Patient Volume Trend</CardTitle>
            </div>
            <span className="text-xs text-slate-400 font-medium">Daily Appointments</span>
          </div>

          <div className="h-64 w-full pt-2">
            <ResponsiveContainer width="100%" height="100%">
              <LineChart data={timelineData}>
                <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#F1F5F9" />
                <XAxis dataKey="day" tick={{ fontSize: 11, fill: '#64748B' }} axisLine={{ stroke: '#E2E8F0' }} />
                <YAxis tick={{ fontSize: 11, fill: '#64748B' }} axisLine={{ stroke: '#E2E8F0' }} />
                <Tooltip
                  formatter={(value: any) => [`${value} Visits`, 'Appointments']}
                  contentStyle={{
                    borderRadius: '12px',
                    borderColor: '#E2E8F0',
                    fontSize: '12px',
                    boxShadow: '0 4px 6px -1px rgba(0, 0, 0, 0.05)',
                  }}
                />
                <Line
                  type="monotone"
                  dataKey="count"
                  stroke="#16A34A"
                  strokeWidth={2.5}
                  dot={{ r: 4, fill: '#16A34A' }}
                  activeDot={{ r: 6 }}
                />
              </LineChart>
            </ResponsiveContainer>
          </div>
        </Card>

        {/* Top Treatments / Services */}
        <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
          <div className="flex items-center justify-between pb-3 border-b border-slate-100">
            <div className="flex items-center gap-2">
              <Sparkles className="w-4 h-4 text-[#16A34A]" />
              <CardTitle className="text-base font-bold text-slate-900">Top Treatments by Volume</CardTitle>
            </div>
            <span className="text-xs text-slate-400 font-medium">Ranked</span>
          </div>

          <div className="h-64 w-full pt-2">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={topServicesData} layout="vertical">
                <CartesianGrid strokeDasharray="3 3" horizontal={false} stroke="#F1F5F9" />
                <XAxis type="number" tick={{ fontSize: 11, fill: '#64748B' }} axisLine={{ stroke: '#E2E8F0' }} />
                <YAxis dataKey="name" type="category" width={120} tick={{ fontSize: 11, fill: '#64748B' }} axisLine={{ stroke: '#E2E8F0' }} />
                <Tooltip
                  formatter={(value: any) => [`${value} procedures`, 'Count']}
                  contentStyle={{
                    borderRadius: '12px',
                    borderColor: '#E2E8F0',
                    fontSize: '12px',
                    boxShadow: '0 4px 6px -1px rgba(0, 0, 0, 0.05)',
                  }}
                />
                <Bar dataKey="count" fill="#16A34A" radius={[0, 6, 6, 0]} />
              </BarChart>
            </ResponsiveContainer>
          </div>
        </Card>
      </div>

      {/* AI Automation Breakdown */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3 lg:col-span-1">
          <div className="flex items-center justify-between pb-3 border-b border-slate-100">
            <div className="flex items-center gap-2">
              <Bot className="w-4 h-4 text-[#16A34A]" />
              <CardTitle className="text-base font-bold text-slate-900">WhatsApp AI Resolution</CardTitle>
            </div>
          </div>

          <div className="h-52 w-full flex items-center justify-center">
            <ResponsiveContainer width="100%" height="100%">
              <PieChart>
                <Pie
                  data={aiDistribution}
                  dataKey="value"
                  nameKey="name"
                  cx="50%"
                  cy="50%"
                  innerRadius={50}
                  outerRadius={75}
                  paddingAngle={4}
                >
                  {aiDistribution.map((entry, index) => (
                    <Cell key={`cell-${index}`} fill={entry.color} />
                  ))}
                </Pie>
                <Tooltip
                  formatter={(val: any) => [`${val}%`, 'Share']}
                  contentStyle={{
                    borderRadius: '12px',
                    borderColor: '#E2E8F0',
                    fontSize: '12px',
                  }}
                />
              </PieChart>
            </ResponsiveContainer>
          </div>

          <div className="space-y-2 pt-3 border-t border-slate-100 text-xs">
            <div className="flex items-center justify-between">
              <span className="flex items-center gap-1.5 text-slate-600">
                <span className="w-2.5 h-2.5 rounded-full bg-[#16A34A]" />
                AI Autonomous Bookings:
              </span>
              <span className="font-bold text-slate-900">{analytics?.aiHandledPct || 91}%</span>
            </div>
            <div className="flex items-center justify-between">
              <span className="flex items-center gap-1.5 text-slate-600">
                <span className="w-2.5 h-2.5 rounded-full bg-amber-500" />
                Staff Takeover:
              </span>
              <span className="font-bold text-slate-900">{analytics?.staffTakeoverPct || 9}%</span>
            </div>
          </div>
        </Card>

        {/* Procedures Revenue Contribution */}
        <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4 lg:col-span-2">
          <div className="flex items-center justify-between pb-3 border-b border-slate-100">
            <div className="flex items-center gap-2">
              <UserCheck className="w-4 h-4 text-[#16A34A]" />
              <CardTitle className="text-base font-bold text-slate-900">Treatment Revenue Overview</CardTitle>
            </div>
          </div>

          <div className="divide-y divide-slate-100 text-xs">
            {topServicesData.map((s, idx) => (
              <div key={idx} className="py-3 flex items-center justify-between">
                <div>
                  <h4 className="font-bold text-slate-900">{s.name}</h4>
                  <p className="text-[11px] text-slate-400">{s.count} appointments performed</p>
                </div>
                <div className="text-right">
                  <span className="font-bold text-slate-900">{formatPKR(s.revenue)}</span>
                </div>
              </div>
            ))}
          </div>
        </Card>
      </div>
    </div>
  );
}
