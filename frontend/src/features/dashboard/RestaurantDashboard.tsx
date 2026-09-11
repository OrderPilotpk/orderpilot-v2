import { useNavigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useOrders } from '../../hooks/useOrders';
import { useUIStore } from '../../store/ui.store';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { StatusBadge } from '../../components/shared/StatusBadge';
import { Button } from '../../components/ui/button';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { formatPKR, timeAgo } from '../../lib/utils';
import {
  Banknote,
  ShoppingBag,
  Clock,
  Sparkles,
  ArrowRight,
  Plus,
  MessageSquare,
  Bot,
  UserCheck,
  Eye,
} from 'lucide-react';

export function RestaurantDashboard() {
  const navigate = useNavigate();
  const { currentWorkspace, currentUser } = useWorkspaceStore();
  const { orders } = useOrders();
  const { openOrderDetail, setQuickOrderModalOpen } = useUIStore();

  const recentOrders = orders.slice(0, 5);
  const activeOrders = orders.filter(
    (o) => o.status !== 'completed' && o.status !== 'cancelled'
  ).length;

  const mockLiveAiFeed = [
    {
      id: 'f1',
      icon: Bot,
      iconBg: 'bg-status-success-bg text-status-success',
      title: 'AI took order #ORD-9021',
      desc: 'Bilawal Memon ordered 2x Smash Beef & Loaded Fries (PKR 2,840) to Qasimabad.',
      time: '6 mins ago',
    },
    {
      id: 'f2',
      icon: Sparkles,
      iconBg: 'bg-brand-primary-light text-brand-primary',
      title: 'AI resolved spicy inquiry',
      desc: 'Hamza Shaikh asked about buffalo wings spice level. AI provided cooling ranch details.',
      time: '32 mins ago',
    },
    {
      id: 'f3',
      icon: UserCheck,
      iconBg: 'bg-status-warning-bg text-status-warning-text',
      title: 'Human operator takeover',
      desc: 'Ali Raza took over chat with Ayesha Khan for Easypaisa payment verification.',
      time: '45 mins ago',
    },
    {
      id: 'f4',
      icon: Bot,
      iconBg: 'bg-status-success-bg text-status-success',
      title: 'AI took order #ORD-9018',
      desc: 'Zainab Baloch ordered 3x Double Cheese Zinger to Citizen Colony.',
      time: '1 hour ago',
    },
  ];

  return (
    <div className="space-y-6">
      {/* Greeting Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-5 sm:p-6 rounded-2xl bg-brand-navy text-white shadow-sm relative overflow-hidden">
        <div className="relative z-10">
          <div className="flex items-center gap-2">
            <span className="text-xs uppercase tracking-wider font-semibold text-brand-primary-light">
              Live Operations
            </span>
            <span className="w-1.5 h-1.5 rounded-full bg-status-success animate-pulse" />
          </div>
          <h1 className="text-xl sm:text-2xl font-bold tracking-tight mt-1">
            Good afternoon, {currentUser.name}!
          </h1>
          <p className="text-xs sm:text-sm text-slate-300 mt-1 max-w-lg">
            {currentWorkspace.name} ({currentWorkspace.area}, {currentWorkspace.city}) is operating smoothly. WhatsApp AI is actively taking customer orders.
          </p>
        </div>

        <div className="flex items-center gap-2.5 relative z-10 shrink-0">
          <Button
            onClick={() => setQuickOrderModalOpen(true)}
            className="bg-brand-primary hover:bg-brand-primary-hover text-white font-bold gap-1.5 shadow-sm"
          >
            <Plus className="w-4 h-4" />
            <span>New Order</span>
          </Button>
          <Button
            variant="outline"
            onClick={() => navigate('/orders')}
            className="bg-white/10 hover:bg-white/20 text-white border-white/20"
          >
            <span>Open Board</span>
            <ArrowRight className="w-4 h-4 ml-1" />
          </Button>
        </div>

        {/* Decorative ambient background circle */}
        <div className="absolute -right-10 -bottom-10 w-48 h-48 bg-brand-primary/10 rounded-full blur-2xl pointer-events-none" />
      </div>

      {/* 4 Core KPI Stat Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="Today's Revenue"
          value={formatPKR(54320)}
          change="+11.2%"
          changeType="positive"
          subtitle="vs yesterday"
          icon={Banknote}
          iconColor="text-brand-primary"
        />
        <KPIStatCard
          title="Active Orders"
          value={`${activeOrders} Live`}
          change="3 in kitchen"
          changeType="neutral"
          subtitle="1 ready for pickup"
          icon={ShoppingBag}
          iconColor="text-blue-600"
        />
        <KPIStatCard
          title="Avg Fulfillment"
          value="18 mins"
          change="-2 mins"
          changeType="positive"
          subtitle="from order to ready"
          icon={Clock}
          iconColor="text-amber-500"
        />
        <KPIStatCard
          title="AI Handled %"
          value="86%"
          change="42 chats"
          changeType="positive"
          subtitle="14% operator takeover"
          icon={Sparkles}
          iconColor="text-purple-600"
        />
      </div>

      {/* Main Operational Split: Recent Orders & AI Live Activity */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {/* Left Column: Recent Orders Mini Table */}
        <div className="lg:col-span-7">
          <Card className="h-full flex flex-col">
            <CardHeader className="flex flex-row items-center justify-between pb-3">
              <div>
                <CardTitle>Recent Orders</CardTitle>
                <p className="text-xs text-brand-muted mt-0.5">
                  Latest customer orders across WhatsApp and counter
                </p>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/orders')}
                className="text-xs font-semibold gap-1 text-brand-primary hover:text-brand-primary-hover"
              >
                <span>View All</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </Button>
            </CardHeader>

            <CardContent className="p-0 flex-1">
              <div className="divide-y divide-brand-border/80">
                {recentOrders.map((order) => (
                  <div
                    key={order.id}
                    onClick={() => openOrderDetail(order.id)}
                    className="p-4 hover:bg-brand-bg/50 transition-colors cursor-pointer flex items-center justify-between gap-3 text-xs"
                  >
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="font-bold text-sm text-brand-navy">
                          {order.orderNumber}
                        </span>
                        <StatusBadge status={order.status} />
                      </div>
                      <p className="font-medium text-brand-slate mt-1">
                        {order.customerName} •{' '}
                        <span className="text-brand-muted">{order.area}</span>
                      </p>
                      <p className="text-[11px] text-brand-muted line-clamp-1 mt-0.5">
                        {order.items.map((i) => `${i.quantity}× ${i.name}`).join(', ')}
                      </p>
                    </div>

                    <div className="text-right shrink-0">
                      <span className="font-bold text-sm text-brand-navy block">
                        {formatPKR(order.total)}
                      </span>
                      <span className="text-[11px] text-brand-muted">
                        {timeAgo(order.createdAt)}
                      </span>
                    </div>
                  </div>
                ))}
              </div>
            </CardContent>
          </Card>
        </div>

        {/* Right Column: Live AI & Operator Activity Stream */}
        <div className="lg:col-span-5">
          <Card className="h-full flex flex-col">
            <CardHeader className="pb-3 flex flex-row items-center justify-between">
              <div>
                <CardTitle className="flex items-center gap-2">
                  <Sparkles className="w-4 h-4 text-brand-primary" />
                  Live WhatsApp Activity
                </CardTitle>
                <p className="text-xs text-brand-muted mt-0.5">
                  Autonomous AI responses and human staff handoffs
                </p>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => navigate('/inbox')}
                className="text-xs font-semibold gap-1 text-brand-primary hover:text-brand-primary-hover"
              >
                <span>Inbox</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </Button>
            </CardHeader>

            <CardContent className="space-y-4">
              {mockLiveAiFeed.map((event) => {
                const Icon = event.icon;
                return (
                  <div key={event.id} className="flex items-start gap-3 text-xs">
                    <div className={`p-2 rounded-lg shrink-0 mt-0.5 ${event.iconBg}`}>
                      <Icon className="w-4 h-4" />
                    </div>
                    <div className="flex-1 min-w-0">
                      <div className="flex items-center justify-between">
                        <span className="font-bold text-brand-navy">
                          {event.title}
                        </span>
                        <span className="text-[10px] text-brand-muted">
                          {event.time}
                        </span>
                      </div>
                      <p className="text-brand-muted mt-0.5 leading-relaxed">
                        {event.desc}
                      </p>
                    </div>
                  </div>
                );
              })}

              <div className="pt-2 border-t border-brand-border">
                <Button
                  variant="outline"
                  onClick={() => navigate('/inbox')}
                  className="w-full text-xs font-semibold"
                >
                  <MessageSquare className="w-3.5 h-3.5 mr-1.5 text-brand-primary" />
                  Open WhatsApp Inbox
                </Button>
              </div>
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  );
}
