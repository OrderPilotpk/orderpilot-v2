import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { useWorkspaceStore } from '../../store/workspace.store';
import { formatPKR } from '../../lib/utils';
import {
  CalendarDays,
  DollarSign,
  Users,
  CheckCircle2,
  Sparkles,
  TrendingUp,
  Scissors,
} from 'lucide-react';
import {
  ResponsiveContainer,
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

export function SalonAnalytics() {
  const { currentWorkspace } = useWorkspaceStore();

  const bookingsData = [
    { day: 'Mon', bookings: 14, revenue: 11200 },
    { day: 'Tue', bookings: 16, revenue: 13400 },
    { day: 'Wed', bookings: 15, revenue: 12800 },
    { day: 'Thu', bookings: 22, revenue: 18600 },
    { day: 'Fri', bookings: 34, revenue: 31200 },
    { day: 'Sat', bookings: 38, revenue: 35400 },
    { day: 'Sun', bookings: 29, revenue: 26800 },
  ];

  const topServices = [
    { name: "King's Combo", count: 124, revenue: 105400 },
    { name: 'Classic Fade', count: 98, revenue: 49000 },
    { name: 'Beard Trim', count: 82, revenue: 32800 },
    { name: 'Royal Beard Spa', count: 46, revenue: 32200 },
    { name: 'Keratin Spa', count: 28, revenue: 61600 },
  ];

  const aiDistribution = [
    { name: 'AI Handled (Autonomous)', value: 88, color: '#16A34A' },
    { name: 'Staff Takeover', value: 12, color: '#F59E0B' },
  ];

  return (
    <div className="space-y-6 sm:space-y-8">
      {/* Header */}
      <div>
        <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
          Salon & Barber Analytics
        </h1>
        <p className="text-sm text-slate-500 mt-1">
          {currentWorkspace.name} appointment volume, revenue trends, service popularity, and WhatsApp AI automation.
        </p>
      </div>

      {/* 4 KPI Stat Cards */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4">
        <KPIStatCard
          title="Total Bookings"
          value="342"
          change="+14% this month"
          changeType="positive"
          subtitle="Monthly appointments"
          icon={CalendarDays}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title="Total Revenue"
          value={formatPKR(384500)}
          change="+19.2% vs last mo"
          changeType="positive"
          subtitle="Avg PKR 1,124 / client"
          icon={DollarSign}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title="Total Clients"
          value="210"
          change="84% repeat clients"
          changeType="positive"
          subtitle="Autobahn Studio"
          icon={Users}
          iconColor="text-blue-600"
        />
        <KPIStatCard
          title="Completion Rate"
          value="94.2%"
          change="5.8% cancelled"
          changeType="positive"
          subtitle="High chair occupancy"
          icon={CheckCircle2}
          iconColor="text-purple-600"
        />
      </div>

      {/* Charts Grid */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {/* Bookings Over Time (8 cols) */}
        <Card className="lg:col-span-8 p-6 sm:p-8 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
          <CardHeader className="p-0 pb-6 flex flex-row items-center justify-between">
            <div>
              <CardTitle className="text-base font-bold text-slate-900 flex items-center gap-2">
                <TrendingUp className="w-4 h-4 text-[#16A34A]" />
                Weekly Bookings & Peak Days
              </CardTitle>
              <p className="text-xs text-slate-400 mt-0.5">
                Friday & Saturday show highest grooming demand in Hyderabad.
              </p>
            </div>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              Live Data
            </span>
          </CardHeader>
          <CardContent className="p-0">
            <div className="h-72 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <BarChart data={bookingsData}>
                  <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#F1F5F9" />
                  <XAxis
                    dataKey="day"
                    tickLine={false}
                    axisLine={{ stroke: '#E2E8F0' }}
                    tick={{ fill: '#64748B', fontSize: 12 }}
                  />
                  <YAxis
                    tickLine={false}
                    axisLine={{ stroke: '#E2E8F0' }}
                    tick={{ fill: '#64748B', fontSize: 12 }}
                  />
                  <Tooltip
                    formatter={(value: any, name: any) => [
                      name === 'revenue' ? formatPKR(Number(value)) : `${value} appointments`,
                      name === 'revenue' ? 'Revenue' : 'Bookings',
                    ]}
                    contentStyle={{
                      backgroundColor: '#FFFFFF',
                      borderRadius: '12px',
                      border: '1px solid #E2E8F0',
                      boxShadow: '0 4px 6px -1px rgba(0, 0, 0, 0.05)',
                      fontSize: '12px',
                    }}
                  />
                  <Bar dataKey="bookings" fill="#16A34A" radius={[6, 6, 0, 0]} />
                </BarChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>

        {/* AI Automation Donut (4 cols) */}
        <Card className="lg:col-span-4 p-6 sm:p-8 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] flex flex-col justify-between">
          <div>
            <CardHeader className="p-0 pb-4">
              <CardTitle className="text-base font-bold text-slate-900 flex items-center gap-2">
                <Sparkles className="w-4 h-4 text-[#16A34A]" />
                WhatsApp AI Automation
              </CardTitle>
              <p className="text-xs text-slate-400 mt-0.5">
                428 AI conversations processed this month.
              </p>
            </CardHeader>

            <div className="h-44 w-full relative flex items-center justify-center my-2">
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
                  <Tooltip />
                </PieChart>
              </ResponsiveContainer>
              <div className="absolute text-center pointer-events-none">
                <span className="text-2xl font-bold text-slate-900 block">88%</span>
                <span className="text-[10px] text-slate-400 block uppercase tracking-wider font-semibold">
                  AI Handled
                </span>
              </div>
            </div>
          </div>

          <div className="space-y-2.5 pt-4 border-t border-slate-100 text-xs">
            <div className="flex items-center justify-between">
              <span className="flex items-center gap-1.5 text-slate-600">
                <span className="w-2.5 h-2.5 rounded-full bg-[#16A34A]" />
                AI Autonomous (Bookings & FAQs):
              </span>
              <span className="font-bold text-slate-900">88% (377)</span>
            </div>
            <div className="flex items-center justify-between">
              <span className="flex items-center gap-1.5 text-slate-600">
                <span className="w-2.5 h-2.5 rounded-full bg-amber-500" />
                Operator Takeover:
              </span>
              <span className="font-bold text-slate-900">12% (51)</span>
            </div>
          </div>
        </Card>
      </div>

      {/* Top Services Breakdown */}
      <Card className="p-6 sm:p-8 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
        <CardHeader className="p-0 pb-6">
          <CardTitle className="text-base font-bold text-slate-900 flex items-center gap-2">
            <Scissors className="w-4 h-4 text-[#16A34A]" />
            Top Performing Grooming Services
          </CardTitle>
          <p className="text-xs text-slate-400 mt-0.5">
            Most booked services and revenue generation at {currentWorkspace.name}.
          </p>
        </CardHeader>
        <CardContent className="p-0">
          <div className="overflow-x-auto">
            <table className="w-full text-xs text-left">
              <thead className="bg-slate-50/70 text-slate-400 uppercase font-bold text-[11px] tracking-wider border-b border-slate-200/80">
                <tr>
                  <th className="p-3.5">Service Name</th>
                  <th className="p-3.5">Total Appointments</th>
                  <th className="p-3.5">Total Revenue Generated</th>
                  <th className="p-3.5">Share of Studio Revenue</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {topServices.map((srv, idx) => {
                  const share = Math.round((srv.revenue / 384500) * 100);
                  return (
                    <tr key={srv.name} className="hover:bg-slate-50/60 transition-colors">
                      <td className="p-3.5 font-semibold text-slate-900 flex items-center gap-2">
                        <span className="w-5 h-5 rounded-full bg-slate-100 flex items-center justify-center font-mono text-[10px] text-slate-500 font-bold">
                          {idx + 1}
                        </span>
                        <span>{srv.name}</span>
                      </td>
                      <td className="p-3.5 text-slate-600">{srv.count} bookings</td>
                      <td className="p-3.5 font-bold text-slate-900">
                        {formatPKR(srv.revenue)}
                      </td>
                      <td className="p-3.5">
                        <div className="flex items-center gap-2 max-w-[180px]">
                          <div className="flex-1 h-2 rounded-full bg-slate-100 overflow-hidden">
                            <div
                              className="h-full bg-[#16A34A] rounded-full"
                              style={{ width: `${share}%` }}
                            />
                          </div>
                          <span className="font-mono text-slate-500 text-[11px] font-semibold">
                            {share}%
                          </span>
                        </div>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>
    </div>
  );
}
