import { useState, useEffect } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useInbox } from '../../hooks/useInbox';
import { useCustomers } from '../../hooks/useCustomers';
import { useUIStore } from '../../store/ui.store';
import { Button } from '../../components/ui/button';
import { SearchInput } from '../../components/shared/SearchInput';
import { formatPKR } from '../../lib/utils';
import {
  MessageSquare,
  Bot,
  UserCheck,
  Send,
  Sparkles,
  Phone,
  MapPin,
  Clock,
  Check,
  CheckCheck,
  User,
  ShoppingBag,
  ArrowLeft,
  Scissors,
  CalendarDays,
  CreditCard,
  AlertTriangle,
  Mic,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';
import { getCustomerContextAdapter } from '../../verticals/adapters/customerContextAdapter';

export function WhatsAppInbox() {
  const [searchParams] = useSearchParams();
  const { conversations, sendMessage, toggleTakeover, markAsRead } = useInbox();
  const { customers } = useCustomers();
  const { openOrderDetail, openBookingDetail, openAppointmentDetail, openInquiryDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const config = getVerticalConfig(currentWorkspace.vertical);
  const customerAdapter = getCustomerContextAdapter(currentWorkspace.vertical);

  const [activeConvId, setActiveConvId] = useState<string>(conversations[0]?.id || '');
  const [showMobileChat, setShowMobileChat] = useState(false);
  const [inputText, setInputText] = useState('');
  const [searchQuery, setSearchQuery] = useState('');

  const targetCustomerId = searchParams.get('customer');
  const targetConvId = searchParams.get('conversation');
  const targetPhone = searchParams.get('phone');

  useEffect(() => {
    if (conversations.length > 0) {
      if (targetConvId) {
        const match = conversations.find((c) => c.id === targetConvId);
        if (match) {
          setActiveConvId(match.id);
          setShowMobileChat(true);
          return;
        }
      }
      if (targetCustomerId) {
        const match = conversations.find((c) => c.customerId === targetCustomerId);
        if (match) {
          setActiveConvId(match.id);
          setShowMobileChat(true);
          return;
        }
      }
      if (targetPhone) {
        const cleanPhone = targetPhone.replace(/\D/g, '');
        if (cleanPhone) {
          const match = conversations.find((c) => {
            const cPhone = (c.customerPhone || '').replace(/\D/g, '');
            return cPhone.includes(cleanPhone) || cleanPhone.includes(cPhone);
          });
          if (match) {
            setActiveConvId(match.id);
            setShowMobileChat(true);
            return;
          }
        }
      }

      if (!activeConvId || !conversations.some((c) => c.id === activeConvId)) {
        setActiveConvId(conversations[0].id);
      }
    }
  }, [conversations, targetCustomerId, targetConvId, targetPhone]);

  const activeConv = conversations.find((c) => c.id === activeConvId) || conversations[0];
  const activeCustomer = customers.find((c) => c.id === activeConv?.customerId);

  useEffect(() => {
    if (activeConv?.id && activeConv.unreadCount > 0) {
      markAsRead(activeConv.id);
    }
  }, [activeConv?.id, activeConv?.unreadCount, markAsRead]);

  const handleSend = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!inputText.trim() || !activeConv) return;
    const text = inputText;
    setInputText('');
    await sendMessage({
      conversationId: activeConv.id,
      content: text,
      sender: activeConv.isTakeoverActive ? 'operator' : 'ai',
    });
  };

  const handleToggleTakeover = async () => {
    if (!activeConv) return;
    await toggleTakeover({
      conversationId: activeConv.id,
      takeover: !activeConv.isTakeoverActive,
    });
  };

  const filteredConversations = conversations.filter((c) => {
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      c.customerName.toLowerCase().includes(q) ||
      c.customerPhone.includes(q) ||
      c.area.toLowerCase().includes(q)
    );
  });

  return (
    <div className="h-[calc(100vh-108px)] flex rounded-2xl border border-brand-border bg-white shadow-subtle overflow-hidden">
      {/* LEFT PANEL (320px): Conversation List */}
      <div className={cn(
        "w-full sm:w-80 md:w-[320px] border-r border-brand-border flex-col shrink-0 bg-brand-bg/30",
        showMobileChat ? "hidden sm:flex" : "flex"
      )}>
        <div className="p-3.5 border-b border-brand-border bg-white space-y-2.5">
          <div className="flex items-center justify-between">
            <h2 className="font-bold text-sm text-brand-navy flex items-center gap-1.5">
              <MessageSquare className="w-4 h-4 text-brand-primary" />
              WhatsApp Chats
            </h2>
            <span className="text-xs font-semibold px-2 py-0.5 rounded-full bg-brand-primary-light text-brand-primary-hover">
              {conversations.length} Active
            </span>
          </div>
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search conversations..."
            className="h-9 text-xs"
          />
        </div>

        {/* Conversation items */}
        <div className="flex-1 overflow-y-auto divide-y divide-brand-border/60">
          {filteredConversations.map((conv) => {
            const isSelected = conv.id === activeConv?.id;
            return (
              <button
                key={conv.id}
                onClick={() => {
                  setActiveConvId(conv.id);
                  setShowMobileChat(true);
                }}
                type="button"
                className={cn(
                  'w-full p-3.5 text-left transition-colors flex items-start gap-3 relative',
                  isSelected
                    ? 'bg-white shadow-sm border-l-4 border-l-brand-primary'
                    : 'hover:bg-brand-bg/80'
                )}
              >
                <div className="relative shrink-0">
                  <div className="w-10 h-10 rounded-full bg-brand-navy flex items-center justify-center text-white font-bold text-xs">
                    {conv.customerName
                      .split(' ')
                      .map((n) => n[0])
                      .join('')}
                  </div>
                  <span
                    className={cn(
                      'absolute bottom-0 right-0 w-3 h-3 rounded-full border-2 border-white',
                      conv.isTakeoverActive ? 'bg-status-warning' : 'bg-status-success'
                    )}
                  />
                </div>

                <div className="flex-1 min-w-0">
                  <div className="flex items-center justify-between mb-0.5">
                    <h4 className="font-semibold text-xs text-brand-navy truncate">
                      {conv.customerName}
                    </h4>
                    <span className="text-[10px] text-brand-muted shrink-0">
                      {conv.lastMessageTime}
                    </span>
                  </div>

                  <p className="text-xs text-brand-muted truncate leading-snug">
                    {conv.lastMessage}
                  </p>

                  <div className="flex items-center gap-1.5 mt-1.5 flex-wrap">
                    {conv.aiStatus === 'needs_attention' && (
                      <span className="text-[10px] font-bold px-2 py-0.5 rounded bg-red-100 text-red-700 border border-red-200 flex items-center gap-1 animate-pulse">
                        <AlertTriangle className="w-3 h-3 text-red-600 shrink-0" />
                        Needs Attention
                      </span>
                    )}
                    <span
                      className={cn(
                        'text-[10px] font-semibold px-1.5 py-0.2 rounded',
                        conv.isTakeoverActive
                          ? 'bg-status-warning-bg text-status-warning-text'
                          : 'bg-brand-primary-light text-brand-primary-hover'
                      )}
                    >
                      {conv.isTakeoverActive ? 'Operator' : 'AI Handled'}
                    </span>
                    {conv.recentOrderNumber && (
                      <span className="text-[10px] font-mono text-brand-muted">
                        {conv.recentOrderNumber}
                      </span>
                    )}
                  </div>
                </div>
              </button>
            );
          })}
        </div>
      </div>

      {/* MIDDLE PANEL (Fluid): WhatsApp Chat Thread */}
      <div className={cn(
        "flex-1 flex-col min-w-0 bg-[#F0F2F5]/60 relative",
        showMobileChat ? "flex" : "hidden sm:flex"
      )}>
        {activeConv ? (
          <>
            {/* Top Chat Header */}
            <div className="h-16 px-4 border-b border-brand-border bg-white flex items-center justify-between shrink-0">
              <div className="flex items-center gap-2 sm:gap-3 min-w-0">
                <button
                  type="button"
                  onClick={() => setShowMobileChat(false)}
                  className="sm:hidden p-1.5 -ml-1 text-brand-slate hover:text-brand-navy rounded-lg hover:bg-brand-bg"
                  title="Back to chats"
                >
                  <ArrowLeft className="w-5 h-5" />
                </button>
                <div className="w-9 h-9 rounded-full bg-brand-navy flex items-center justify-center text-white font-bold text-xs shrink-0">
                  {activeConv.customerName
                    .split(' ')
                    .map((n) => n[0])
                    .join('')}
                </div>
                <div className="min-w-0">
                  <h3 className="font-bold text-sm text-brand-navy truncate flex items-center gap-2">
                    <span>{activeConv.customerName}</span>
                    {activeConv.aiStatus === 'needs_attention' && (
                      <span className="text-[10px] font-bold px-2 py-0.5 rounded bg-red-100 text-red-700 border border-red-200 shrink-0">
                        Attention Required
                      </span>
                    )}
                  </h3>
                  <p className="text-[11px] text-brand-muted truncate">
                    {activeConv.customerPhone} • {activeConv.area}
                  </p>
                </div>
              </div>

              <div className="flex items-center gap-2">
                <Button
                  size="sm"
                  variant={activeConv.isTakeoverActive ? 'default' : 'outline'}
                  onClick={handleToggleTakeover}
                  className="text-xs font-semibold"
                >
                  {activeConv.isTakeoverActive ? (
                    <>
                      <Bot className="w-3.5 h-3.5 mr-1.5" />
                      Hand Back to AI
                    </>
                  ) : (
                    <>
                      <UserCheck className="w-3.5 h-3.5 mr-1.5 text-status-warning-text" />
                      Take Over Chat
                    </>
                  )}
                </Button>
              </div>
            </div>

            {/* Pinned AI / Operator / Alert Status Ribbon */}
            {activeConv.aiStatus === 'needs_attention' ? (
              <div className="px-4 py-2.5 text-xs font-bold bg-red-50 border-b border-red-200 text-red-800 flex items-center gap-2 shrink-0 animate-pulse">
                <AlertTriangle className="w-4 h-4 text-red-600 shrink-0" />
                <span>
                  SYSTEM ALERT: Technical issue or AI exception occurred in this chat. Action required by store owner! Please take over and respond.
                </span>
              </div>
            ) : (
              <div
                className={cn(
                  'px-4 py-2 text-xs font-medium flex items-center justify-between border-b transition-colors',
                  activeConv.isTakeoverActive
                    ? 'bg-amber-50 border-amber-200 text-amber-900'
                    : 'bg-emerald-50 border-emerald-200 text-emerald-900'
                )}
              >
                <div className="flex items-center gap-2">
                  {activeConv.isTakeoverActive ? (
                    <UserCheck className="w-4 h-4 text-amber-600 shrink-0" />
                  ) : (
                    <Sparkles className="w-4 h-4 text-emerald-600 shrink-0" />
                  )}
                  <span>
                    {activeConv.isTakeoverActive
                      ? 'Operator Mode: AI autonomous replies paused. Staff member is managing responses.'
                      : 'AI Mode: OrderPilot AI is actively taking orders and answering questions.'}
                  </span>
                </div>
              </div>
            )}

            {/* Messages Stream */}
            <div className="flex-1 overflow-y-auto p-4 space-y-3">
              {activeConv.messages.map((msg) => {
                if (msg.sender === 'system' || msg.isSystemAlert) {
                  return (
                    <div key={msg.id} className="flex justify-center my-2">
                      <div className="max-w-md w-full rounded-xl bg-amber-50 border border-amber-300 p-3 shadow-sm text-xs text-amber-900 flex items-start gap-2.5">
                        <AlertTriangle className="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                        <div className="flex-1 min-w-0">
                          <span className="font-bold block text-amber-900 mb-0.5">
                            {msg.senderName || 'System Alert'}
                          </span>
                          <p className="whitespace-pre-line leading-relaxed text-amber-800">
                            {msg.content}
                          </p>
                          <span className="text-[10px] text-amber-600 block mt-1 text-right">
                            {msg.timestamp}
                          </span>
                        </div>
                      </div>
                    </div>
                  );
                }

                const isOutbound = msg.sender !== 'customer';
                return (
                  <div
                    key={msg.id}
                    className={cn(
                      'flex flex-col',
                      isOutbound ? 'items-end' : 'items-start'
                    )}
                  >
                    <div
                      className={cn(
                        'max-w-md rounded-2xl px-4 py-2.5 text-xs sm:text-sm shadow-subtle relative',
                        isOutbound
                          ? 'bg-[#DCFCE7] text-slate-900 rounded-tr-none'
                          : 'bg-white text-brand-slate rounded-tl-none border border-brand-border/60'
                      )}
                    >
                      {/* Sender pill */}
                      {isOutbound && (
                        <span className="block text-[10px] font-bold text-brand-primary-hover mb-0.5">
                          {msg.senderName || 'OrderPilot AI'}
                        </span>
                      )}

                      {/* Message Content */}
                      {msg.messageType === 'audio' || msg.mediaUrl?.includes('/voice_notes/') || msg.mediaUrl?.startsWith('data:audio') ? (
                        <div className="my-1.5 p-2 rounded-xl bg-slate-100/90 border border-slate-200 space-y-1.5 min-w-[220px]">
                          <div className="flex items-center gap-1.5 font-semibold text-xs text-brand-navy">
                            <Mic className="w-3.5 h-3.5 text-brand-primary animate-pulse shrink-0" />
                            <span>Voice Note Recording</span>
                          </div>
                          {msg.mediaUrl ? (
                            <audio controls className="w-full h-8 rounded-lg outline-none">
                              <source src={msg.mediaUrl} type="audio/ogg" />
                              Your browser does not support audio playback.
                            </audio>
                          ) : (
                            <span className="text-[11px] text-brand-muted block italic">
                              🎤 Voice message received
                            </span>
                          )}
                        </div>
                      ) : msg.content && (msg.content.startsWith('http') && (/\.(jpeg|jpg|gif|png|webp)($|\?)/i.test(msg.content) || msg.content.includes('/storage/menu-flyers/'))) ? (
                        <div className="my-1 rounded-xl overflow-hidden border border-brand-border/80 max-w-xs shadow-sm bg-slate-50">
                          <img
                            src={msg.content}
                            alt="Menu Flyer"
                            className="w-full h-auto max-h-64 object-contain rounded-xl hover:scale-[1.02] transition-transform cursor-pointer"
                            onClick={() => window.open(msg.content, '_blank')}
                          />
                        </div>
                      ) : (
                        <p className="whitespace-pre-line leading-relaxed">
                          {msg.content}
                        </p>
                      )}

                      <div className="flex items-center justify-end gap-1 mt-1 text-[10px] text-brand-muted">
                        <span>{msg.timestamp}</span>
                        {isOutbound && (
                          <CheckCheck className="w-3 h-3 text-brand-primary" />
                        )}
                      </div>
                    </div>
                  </div>
                );
              })}
            </div>

            {/* Message Composer */}
            <form
              onSubmit={handleSend}
              className="p-3 border-t border-brand-border bg-white flex items-center gap-2"
            >
              <input
                type="text"
                value={inputText}
                onChange={(e) => setInputText(e.target.value)}
                placeholder={
                  activeConv.isTakeoverActive
                    ? 'Reply as Staff Operator on WhatsApp...'
                    : 'Type a message (or let AI respond automatically)...'
                }
                className="flex-1 h-10 px-3.5 rounded-xl border border-brand-border text-xs sm:text-sm focus:border-brand-primary focus:ring-1 focus:ring-brand-primary outline-none"
              />
              <Button type="submit" size="sm" className="h-10 px-4 font-semibold gap-1.5">
                <Send className="w-3.5 h-3.5" />
                <span>Send</span>
              </Button>
            </form>
          </>
        ) : (
          <div className="h-full flex items-center justify-center text-brand-muted text-sm">
            Select a conversation to begin chatting
          </div>
        )}
      </div>

      {/* RIGHT PANEL (340px): Customer Context Panel */}
      {activeCustomer && (
        <div className="hidden lg:flex w-80 md:w-[340px] border-l border-brand-border flex-col shrink-0 bg-white p-4 overflow-y-auto space-y-4">
          <div className="text-center pb-4 border-b border-brand-border">
            <div className="w-14 h-14 rounded-full bg-brand-navy flex items-center justify-center text-white font-bold text-lg mx-auto mb-2">
              {activeCustomer.name
                .split(' ')
                .map((n) => n[0])
                .join('')}
            </div>
            <h3 className="font-bold text-sm text-brand-navy">
              {activeCustomer.name}
            </h3>
            <p className="text-xs text-brand-muted">{activeCustomer.phone}</p>
          </div>

          {/* Quick Metrics */}
          <div className="grid grid-cols-2 gap-2 text-center">
            <div className="p-2.5 rounded-xl bg-brand-bg border border-brand-border">
              <span className="text-[10px] uppercase font-bold text-brand-muted block">
                Total Spent
              </span>
              <span className="text-sm font-bold text-brand-navy">
                {formatPKR(activeCustomer.totalSpent)}
              </span>
            </div>
            <div className="p-2.5 rounded-xl bg-brand-bg border border-brand-border">
              <span className="text-[10px] uppercase font-bold text-brand-muted block">
                Total {config.terminology.operationsLabel}
              </span>
              <span className="text-sm font-bold text-brand-navy">
                {activeCustomer.totalOrders}
              </span>
            </div>
          </div>

          {/* Vertical Customer Context via Adapter */}
          {customerAdapter.renderInboxContext({
            customer: activeCustomer,
            conversation: activeConv,
            openOrderDetail,
            openBookingDetail,
            openAppointmentDetail,
            openInquiryDetail,
          })}
        </div>
      )}
    </div>
  );
}
