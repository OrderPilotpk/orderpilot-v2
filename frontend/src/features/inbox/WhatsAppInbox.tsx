import { useState, useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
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
  Clock,
  Check,
  CheckCheck,
  User,
  ShoppingBag,
  ArrowLeft,
  AlertTriangle,
  AlertCircle,
  FlaskConical,
  Plus,
  Paperclip,
  X,
  Reply,
  Copy,
  Info,
  Pause,
  Play,
  MoreVertical,
  Mic,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';
import { getCustomerContextAdapter } from '../../verticals/adapters/customerContextAdapter';
import { ChatMessage, MessageStatus } from '../../types';

function MessageStatusIcon({ status }: { status?: MessageStatus | string }) {
  switch (status) {
    case 'queued':
      return (
        <span title="Queued / Sending" className="inline-flex">
          <Clock className="w-3 h-3 text-slate-400 shrink-0" />
        </span>
      );
    case 'sent':
      return (
        <span title="Sent to WhatsApp server" className="inline-flex">
          <Check className="w-3 h-3 text-slate-400 shrink-0" />
        </span>
      );
    case 'delivered':
      return (
        <span title="Delivered to recipient" className="inline-flex">
          <CheckCheck className="w-3 h-3 text-slate-400 shrink-0" />
        </span>
      );
    case 'read':
      return (
        <span title="Read by recipient" className="inline-flex">
          <CheckCheck className="w-3 h-3 text-[#53bdeb] shrink-0" />
        </span>
      );
    case 'failed':
      return (
        <span title="Message failed to send" className="inline-flex">
          <AlertCircle className="w-3 h-3 text-red-500 shrink-0" />
        </span>
      );
    default:
      return (
        <span title="Sent" className="inline-flex">
          <Check className="w-3 h-3 text-slate-400 shrink-0" />
        </span>
      );
  }
}

export function WhatsAppInbox() {
  const [searchParams] = useSearchParams();
  const targetCustomerId = searchParams.get('customer');
  const targetConvId = searchParams.get('conversation');
  const targetPhone = searchParams.get('phone');

  const {
    conversations,
    sendMessage,
    createTestConversation,
    isCreatingTest,
    takeover,
    returnToAi,
    pauseAi,
    resumeAi,
    markAsRead,
  } = useInbox({ polling: true });
  const { customers } = useCustomers();
  const { openOrderDetail, openBookingDetail, openAppointmentDetail, openInquiryDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const config = getVerticalConfig(currentWorkspace.vertical);
  const customerAdapter = getCustomerContextAdapter(currentWorkspace.vertical);

  const [activeConvId, setActiveConvId] = useState<string>(conversations[0]?.id || '');
  const [showMobileChat, setShowMobileChat] = useState(false);
  const [showInfoPanel, setShowInfoPanel] = useState(false);
  const [inputText, setInputText] = useState('');
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedImage, setSelectedImage] = useState<File | null>(null);
  const [imagePreviewUrl, setImagePreviewUrl] = useState<string | null>(null);
  const [replyingTo, setReplyingTo] = useState<ChatMessage | null>(null);
  const [copiedMessageId, setCopiedMessageId] = useState<string | null>(null);

  const fileInputRef = useRef<HTMLInputElement>(null);
  const textInputRef = useRef<HTMLInputElement>(null);
  const messagesContainerRef = useRef<HTMLDivElement>(null);
  const messagesEndRef = useRef<HTMLDivElement>(null);
  const prevActiveConvIdRef = useRef<string>('');
  const prevLastMessageKeyRef = useRef<string>('');
  const seenMessageIdsRef = useRef<Set<string>>(new Set());

  const hasTargetParam = Boolean(targetCustomerId || targetConvId || targetPhone);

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

      // If target filter was requested but not found, fail safe: do NOT fall back to unrelated conversation
      if (hasTargetParam) {
        setActiveConvId('');
        setShowMobileChat(false);
        return;
      }

      if (!activeConvId || !conversations.some((c) => c.id === activeConvId)) {
        setActiveConvId(conversations[0]?.id || '');
      }
    } else {
      setActiveConvId('');
    }
  }, [conversations, targetCustomerId, targetConvId, targetPhone]);

  const activeConv = conversations.find((c) => c.id === activeConvId) || (hasTargetParam ? null : conversations[0] || null);
  const activeCustomer = customers.find((c) => c.id === activeConv?.customerId);

  // Guarantee chronological ascending order (oldest at top, newest at bottom)
  const sortedMessages: ChatMessage[] = [...(activeConv?.messages || [])].sort((a, b) => {
    if (a.createdAt && b.createdAt) {
      return new Date(a.createdAt).getTime() - new Date(b.createdAt).getTime();
    }
    return 0;
  });

  // Determine conversation handling state
  const isHumanMode = activeConv?.handlingMode === 'human' || Boolean(activeConv?.isTakeoverActive);
  const isAiPausedMode = activeConv?.handlingMode === 'ai_paused' || Boolean(activeConv?.isAiPaused);
  const isAiActiveMode = !isHumanMode && !isAiPausedMode;

  // Reliable Auto-scroll to bottom helper
  const scrollToBottom = (instant = false) => {
    if (messagesContainerRef.current) {
      if (instant) {
        messagesContainerRef.current.scrollTop = messagesContainerRef.current.scrollHeight;
      }
    }
    requestAnimationFrame(() => {
      messagesEndRef.current?.scrollIntoView({
        block: 'end',
        behavior: instant ? 'auto' : 'smooth',
      });
      requestAnimationFrame(() => {
        if (messagesContainerRef.current) {
          messagesContainerRef.current.scrollTop = messagesContainerRef.current.scrollHeight;
        }
      });
    });
  };

  // Scroll effect on thread switch and new message
  const lastMessage = sortedMessages[sortedMessages.length - 1];
  const lastMessageKey = lastMessage ? `${lastMessage.id}_${lastMessage.createdAt || lastMessage.timestamp}` : '';

  useEffect(() => {
    if (!activeConv?.id) return;

    const isThreadChanged = prevActiveConvIdRef.current !== activeConv.id;
    const isNewMessage = prevLastMessageKeyRef.current !== lastMessageKey;

    prevActiveConvIdRef.current = activeConv.id;
    prevLastMessageKeyRef.current = lastMessageKey;

    if (isThreadChanged) {
      seenMessageIdsRef.current = new Set(sortedMessages.map((m) => m.id));
      setReplyingTo(null);
      scrollToBottom(true);
    } else if (isNewMessage) {
      scrollToBottom(false);
    }
  }, [activeConv?.id, lastMessageKey, sortedMessages.length]);

  // Mark rendered messages as seen so they don't re-animate on re-render / polling
  useEffect(() => {
    if (sortedMessages.length > 0) {
      sortedMessages.forEach((m) => seenMessageIdsRef.current.add(m.id));
    }
  }, [sortedMessages]);

  // Mark read when selecting an unread conversation safely handling rejections
  useEffect(() => {
    if (activeConv?.id && activeConv.unreadCount > 0) {
      markAsRead(activeConv.id).catch((err) => {
        // Log safely without noisy toast loop or fabricating unreadCount = 0
        console.warn(`[Inbox] Auto markAsRead rejected for conversation ${activeConv.id}:`, err);
      });
    }
  }, [activeConv?.id, activeConv?.unreadCount, markAsRead]);

  const handleCreateTest = async () => {
    try {
      const newConv = await createTestConversation();
      if (newConv?.id) {
        setActiveConvId(newConv.id);
        setShowMobileChat(true);
      }
    } catch (err: any) {
      console.error('Failed to create test conversation:', err);
      toast.error(err.message || 'Failed to create test conversation');
    }
  };

  const handleImageChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (file) {
      setSelectedImage(file);
      setImagePreviewUrl(URL.createObjectURL(file));
    }
  };

  const clearImage = () => {
    setSelectedImage(null);
    if (imagePreviewUrl) {
      URL.revokeObjectURL(imagePreviewUrl);
      setImagePreviewUrl(null);
    }
    if (fileInputRef.current) {
      fileInputRef.current.value = '';
    }
  };

  const handleCopyMessage = async (msg: ChatMessage) => {
    if (!msg.content) return;
    try {
      await navigator.clipboard.writeText(msg.content);
      setCopiedMessageId(msg.id);
      setTimeout(() => {
        setCopiedMessageId((cur) => (cur === msg.id ? null : cur));
      }, 2000);
    } catch (err) {
      console.error('Failed to copy message:', err);
    }
  };

  const handleReplyMessage = (msg: ChatMessage) => {
    setReplyingTo(msg);
    if (isHumanMode) {
      textInputRef.current?.focus();
    }
  };

  const handleSend = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!isHumanMode && !activeConv?.isTest) return;
    if ((!inputText.trim() && !selectedImage) || !activeConv) return;

    const text = inputText;
    const imageToSend = selectedImage;
    setInputText('');
    clearImage();
    setReplyingTo(null);

    // Operator sends in human mode, or simulates customer message in test mode if chosen
    const sender = isHumanMode ? 'operator' : (activeConv.isTest ? 'customer' : 'operator');

    try {
      await sendMessage({
        conversationId: activeConv.id,
        content: text,
        sender,
        image: imageToSend,
      });
      scrollToBottom(false);
    } catch (err: any) {
      setInputText(text);
      if (imageToSend) {
        setSelectedImage(imageToSend);
        setImagePreviewUrl(URL.createObjectURL(imageToSend));
      }
      toast.error(err.message || 'Failed to send message. Please try again.');
    }
  };

  const handleTakeover = async () => {
    if (!activeConv) return;
    try {
      await takeover(activeConv.id);
    } catch (err: any) {
      toast.error(err.message || 'Failed to take over conversation');
    }
  };

  const handleReturnToAi = async () => {
    if (!activeConv) return;
    try {
      await returnToAi(activeConv.id);
    } catch (err: any) {
      toast.error(err.message || 'Failed to return conversation to AI');
    }
  };

  const handlePauseAi = async () => {
    if (!activeConv) return;
    try {
      await pauseAi(activeConv.id);
    } catch (err: any) {
      toast.error(err.message || 'Failed to pause AI');
    }
  };

  const handleResumeAi = async () => {
    if (!activeConv) return;
    try {
      await resumeAi(activeConv.id);
    } catch (err: any) {
      toast.error(err.message || 'Failed to resume AI');
    }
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
    <div className="h-[calc(100vh-108px)] flex rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden relative">
      {/* LEFT PANEL (320px): Conversation List */}
      <div
        className={cn(
          'w-full sm:w-80 md:w-[320px] border-r border-slate-200/80 flex-col shrink-0 bg-slate-50/50',
          showMobileChat ? 'hidden sm:flex' : 'flex'
        )}
      >
        <div className="p-3.5 border-b border-slate-200/80 bg-white space-y-2.5">
          <div className="flex items-center justify-between gap-2">
            <h2 className="font-bold text-sm text-slate-900 flex items-center gap-1.5 shrink-0">
              <MessageSquare className="w-4 h-4 text-[#16A34A]" />
              Chats
            </h2>
            <div className="flex items-center gap-1.5">
              <Button
                size="sm"
                variant="outline"
                onClick={handleCreateTest}
                disabled={isCreatingTest}
                className="h-7 px-2 text-[11px] font-semibold border-slate-200 hover:bg-slate-50 text-slate-700 flex items-center gap-1 rounded-lg"
                title="Create a local test conversation to test AI, orders and receipts"
              >
                <Plus className="w-3 h-3 text-[#16A34A]" />
                <span>New Test Conv</span>
              </Button>
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200/60 shrink-0">
                {conversations.length}
              </span>
            </div>
          </div>
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search conversations..."
            className="h-9 text-xs"
          />
        </div>

        {/* Conversation items */}
        <div className="flex-1 overflow-y-auto divide-y divide-slate-100">
          {filteredConversations.map((conv) => {
            const isSelected = conv.id === activeConv?.id;
            const convIsHuman = conv.handlingMode === 'human' || conv.isTakeoverActive;
            const convIsPaused = conv.handlingMode === 'ai_paused' || conv.isAiPaused;

            return (
              <button
                key={conv.id}
                onClick={() => {
                  setActiveConvId(conv.id);
                  setShowMobileChat(true);
                  if (conv.unreadCount > 0) {
                    markAsRead(conv.id).catch((err) => {
                      console.warn(`[Inbox] markAsRead rejected for conversation ${conv.id}:`, err);
                    });
                  }
                }}
                type="button"
                className={cn(
                  'w-full p-3.5 text-left transition-colors flex items-start gap-3 relative',
                  isSelected
                    ? 'bg-white shadow-xs border-l-4 border-l-[#16A34A]'
                    : 'hover:bg-slate-100/70'
                )}
              >
                <div className="relative shrink-0">
                  <div
                    className={cn(
                      'w-10 h-10 rounded-full flex items-center justify-center text-white font-bold text-xs',
                      conv.isTest ? 'bg-amber-600' : 'bg-slate-900'
                    )}
                  >
                    {conv.isTest ? (
                      <FlaskConical className="w-5 h-5 text-white" />
                    ) : (
                      conv.customerName
                        .split(' ')
                        .map((n) => n[0])
                        .join('')
                    )}
                  </div>
                  <span
                    className={cn(
                      'absolute bottom-0 right-0 w-3 h-3 rounded-full border-2 border-white',
                      convIsHuman
                        ? 'bg-amber-500'
                        : convIsPaused
                        ? 'bg-slate-400'
                        : 'bg-[#16A34A]'
                    )}
                  />
                </div>

                <div className="flex-1 min-w-0">
                  <div className="flex items-center justify-between mb-0.5">
                    <h4 className="font-semibold text-xs text-slate-900 truncate flex items-center gap-1.5">
                      <span>{conv.customerName}</span>
                      {conv.isTest && (
                        <span className="text-[9px] font-bold px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 border border-amber-300">
                          TEST
                        </span>
                      )}
                    </h4>
                    <span className="text-[10px] text-slate-400 shrink-0">
                      {conv.lastMessageTime}
                    </span>
                  </div>

                  <div className="flex items-center justify-between gap-2">
                    <p className="text-xs text-slate-500 truncate leading-snug flex-1 min-w-0">
                      {conv.lastMessage}
                    </p>
                    {/* WhatsApp-Style Unread Count Badge */}
                    {conv.unreadCount > 0 && (
                      <span className="px-1.5 py-0.2 rounded-full bg-[#16A34A] text-white text-[10px] font-bold shrink-0">
                        {conv.unreadCount}
                      </span>
                    )}
                  </div>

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
                        convIsHuman
                          ? 'bg-status-warning-bg text-status-warning-text'
                          : convIsPaused
                          ? 'bg-slate-100 text-slate-700 border border-slate-300'
                          : 'bg-brand-primary-light text-brand-primary-hover'
                      )}
                    >
                      {convIsHuman ? 'Operator' : convIsPaused ? 'AI Paused' : 'AI Handled'}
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
      <div
        className={cn(
          'flex-1 flex-col min-w-0 bg-[#F0F2F5]/60 relative',
          showMobileChat ? 'flex' : 'hidden sm:flex'
        )}
      >
        {activeConv ? (
          <>
            {/* Top Chat Header */}
            <div className="h-16 px-4 border-b border-slate-200/80 bg-white flex items-center justify-between shrink-0">
              <div className="flex items-center gap-2 sm:gap-3 min-w-0">
                <button
                  type="button"
                  onClick={() => setShowMobileChat(false)}
                  className="sm:hidden p-1.5 -ml-1 text-slate-600 hover:text-slate-900 rounded-lg hover:bg-slate-100"
                  title="Back to chats"
                >
                  <ArrowLeft className="w-5 h-5" />
                </button>
                <div
                  className={cn(
                    'w-9 h-9 rounded-full flex items-center justify-center text-white font-bold text-xs shrink-0',
                    activeConv.isTest ? 'bg-amber-600' : 'bg-slate-900'
                  )}
                >
                  {activeConv.isTest ? (
                    <FlaskConical className="w-4 h-4 text-white" />
                  ) : (
                    activeConv.customerName
                      .split(' ')
                      .map((n) => n[0])
                      .join('')
                  )}
                </div>
                <div className="min-w-0">
                  <h3 className="font-bold text-sm text-slate-900 truncate flex items-center gap-2">
                    <span>{activeConv.customerName}</span>
                    {activeConv.isTest && (
                      <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 border border-amber-300 flex items-center gap-1 shrink-0">
                        <FlaskConical className="w-3 h-3 text-amber-600" />
                        TEST MODE
                      </span>
                    )}
                    {activeConv.aiStatus === 'needs_attention' && (
                      <span className="text-[10px] font-bold px-2 py-0.5 rounded bg-red-100 text-red-700 border border-red-200 shrink-0">
                        Attention Required
                      </span>
                    )}
                  </h3>
                  <p className="text-[11px] text-slate-400 truncate">
                    {activeConv.customerPhone} {activeConv.area ? `• ${activeConv.area}` : ''}
                  </p>
                </div>
              </div>

              {/* Top Header Actions (Take Over, Pause/Resume AI, Info, More) */}
              <div className="flex items-center gap-1.5 sm:gap-2">
                {isAiActiveMode && (
                  <>
                    <Button
                      size="sm"
                      variant="outline"
                      onClick={handleTakeover}
                      className="h-8 px-2.5 text-xs font-semibold border-amber-300 text-amber-800 hover:bg-amber-50 rounded-lg"
                      title="Take over conversation from AI to reply manually"
                    >
                      <UserCheck className="w-3.5 h-3.5 mr-1 text-amber-600" />
                      <span>Take Over</span>
                    </Button>
                    <Button
                      size="sm"
                      variant="ghost"
                      onClick={handlePauseAi}
                      className="h-8 px-2.5 text-xs font-semibold text-slate-700 hover:bg-slate-100 rounded-lg"
                      title="Temporarily pause AI auto-replies"
                    >
                      <Pause className="w-3.5 h-3.5 mr-1 text-slate-500" />
                      <span className="hidden md:inline">Pause AI</span>
                    </Button>
                  </>
                )}

                {isAiPausedMode && (
                  <>
                    <Button
                      size="sm"
                      variant="outline"
                      onClick={handleTakeover}
                      className="h-8 px-2.5 text-xs font-semibold border-amber-300 text-amber-800 hover:bg-amber-50 rounded-lg"
                      title="Take over conversation to reply manually"
                    >
                      <UserCheck className="w-3.5 h-3.5 mr-1 text-amber-600" />
                      <span>Take Over</span>
                    </Button>
                    <Button
                      size="sm"
                      onClick={handleResumeAi}
                      className="h-8 px-2.5 text-xs font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-lg"
                      title="Resume AI autonomous handling"
                    >
                      <Play className="w-3.5 h-3.5 mr-1" />
                      <span>Resume AI</span>
                    </Button>
                  </>
                )}

                {isHumanMode && (
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={handleReturnToAi}
                    className="h-8 px-2.5 text-xs font-semibold border-emerald-300 bg-emerald-50/70 text-emerald-800 hover:bg-emerald-100 rounded-lg"
                    title="Hand conversation back to autonomous AI"
                  >
                    <Bot className="w-3.5 h-3.5 mr-1.5 text-[#16A34A]" />
                    <span>Return to AI</span>
                  </Button>
                )}

                {/* Info toggle button */}
                <Button
                  size="sm"
                  variant={showInfoPanel ? 'default' : 'ghost'}
                  onClick={() => setShowInfoPanel((prev) => !prev)}
                  className={cn(
                    'h-8 w-8 p-0 rounded-lg',
                    showInfoPanel ? 'bg-[#16A34A] text-white' : 'text-slate-600 hover:bg-slate-100'
                  )}
                  title="Toggle customer details panel"
                >
                  <Info className="w-4 h-4" />
                </Button>

                {/* More options button */}
                <Button
                  size="sm"
                  variant="ghost"
                  className="h-8 w-8 p-0 rounded-lg text-brand-slate hover:bg-brand-bg"
                  title="More options"
                >
                  <MoreVertical className="w-4 h-4" />
                </Button>
              </div>
            </div>

            {/* Pinned AI / Operator / Test / Alert Status Ribbon */}
            {activeConv.isTest ? (
              <div className="px-4 py-2 text-xs font-medium bg-amber-50 border-b border-amber-200 text-amber-900 flex items-center justify-between shrink-0">
                <div className="flex items-center gap-2">
                  <FlaskConical className="w-4 h-4 text-amber-600 shrink-0" />
                  <span>
                    <strong>TEST MODE:</strong> Live simulation environment. Real AI &amp; order engine run locally with no WhatsApp gateway needed.
                  </span>
                </div>
                <span className="text-[10px] uppercase font-bold tracking-wider px-2 py-0.5 rounded bg-amber-200/70 text-amber-900 shrink-0">
                  Local Simulation
                </span>
              </div>
            ) : activeConv.aiStatus === 'needs_attention' ? (
              <div className="px-4 py-2.5 text-xs font-bold bg-red-50 border-b border-red-200 text-red-800 flex items-center gap-2 shrink-0 animate-pulse">
                <AlertTriangle className="w-4 h-4 text-red-600 shrink-0" />
                <span>
                  SYSTEM ALERT: Technical issue or exception occurred. Action required by restaurant team!
                </span>
              </div>
            ) : (
              <div
                className={cn(
                  'px-4 py-2 text-xs font-medium flex items-center justify-between border-b transition-colors shrink-0',
                  isHumanMode
                    ? 'bg-amber-50 border-amber-200 text-amber-900'
                    : isAiPausedMode
                    ? 'bg-slate-100 border-slate-300 text-slate-800'
                    : 'bg-emerald-50 border-emerald-200 text-emerald-900'
                )}
              >
                <div className="flex items-center gap-2">
                  {isHumanMode ? (
                    <UserCheck className="w-4 h-4 text-amber-600 shrink-0" />
                  ) : isAiPausedMode ? (
                    <Pause className="w-4 h-4 text-slate-600 shrink-0" />
                  ) : (
                    <Sparkles className="w-4 h-4 text-emerald-600 shrink-0" />
                  )}
                  <span>
                    {isHumanMode
                      ? 'Operator Mode: AI auto-replies stopped. Staff member is managing responses.'
                      : isAiPausedMode
                      ? 'AI Paused: Automatic replies are temporarily stopped.'
                      : 'AI Mode: OrderPilot AI is actively taking orders and answering questions.'}
                  </span>
                </div>
              </div>
            )}

            {/* Messages Stream (Chronological Ascending Order: Oldest at top, Newest at bottom) */}
            <div
              ref={messagesContainerRef}
              className="flex-1 overflow-y-auto p-4 space-y-3"
            >
              {sortedMessages.map((msg) => {
                const isNew = !seenMessageIdsRef.current.has(msg.id);

                // Internal Timeline System Event
                if (msg.isSystemEvent || msg.messageType === 'system_event') {
                  return (
                    <div
                      key={msg.id}
                      className={cn(
                        'flex justify-center my-2.5 px-4 group relative',
                        isNew && 'message-rise-in'
                      )}
                    >
                      <div className="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-slate-200/90 border border-slate-300/80 text-[11px] font-medium text-slate-700 shadow-2xs">
                        <Clock className="w-3 h-3 text-slate-500 shrink-0" />
                        <span>{msg.content}</span>
                        <span className="text-[10px] text-slate-400 shrink-0">• {msg.timestamp}</span>
                      </div>
                    </div>
                  );
                }

                // Alert / System Alert Bubble
                if (msg.sender === 'system' || msg.isSystemAlert) {
                  return (
                    <div
                      key={msg.id}
                      className={cn(
                        'flex justify-center my-2 group relative',
                        isNew && 'message-rise-in'
                      )}
                    >
                      <div className="max-w-md w-full rounded-xl bg-amber-50 border border-amber-300 p-3 shadow-sm text-xs text-amber-900 flex items-start gap-2.5 relative group/sys">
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

                        {/* Copy Action on System Messages */}
                        <button
                          type="button"
                          onClick={() => handleCopyMessage(msg)}
                          className="opacity-0 group-hover/sys:opacity-100 transition-opacity p-1 rounded bg-white/90 border border-amber-200 hover:bg-white text-amber-800 text-[10px] flex items-center gap-1 shadow-xs absolute top-2 right-2"
                          title="Copy text"
                        >
                          {copiedMessageId === msg.id ? (
                            <Check className="w-3 h-3 text-emerald-600" />
                          ) : (
                            <Copy className="w-3 h-3 text-amber-700" />
                          )}
                        </button>
                      </div>
                    </div>
                  );
                }

                const isOutbound = msg.sender !== 'customer';
                const hasMedia =
                  msg.mediaUrl ||
                  (msg.content &&
                    (msg.content.startsWith('http') || msg.content.startsWith('/storage/')) &&
                    /\.(jpeg|jpg|gif|png|webp)($|\?)/i.test(msg.content));
                const mediaSrc = msg.mediaUrl || msg.content;

                return (
                  <div
                    key={msg.id}
                    className={cn(
                      'flex flex-col group relative',
                      isOutbound ? 'items-end' : 'items-start',
                      isNew && 'message-rise-in'
                    )}
                  >
                    <div
                      className={cn(
                        'max-w-md rounded-2xl px-4 py-2.5 text-xs sm:text-sm shadow-subtle relative group/bubble',
                        isOutbound
                          ? 'bg-[#DCFCE7] text-slate-900 rounded-tr-none'
                          : 'bg-white text-brand-slate rounded-tl-none border border-brand-border/60'
                      )}
                    >
                      {/* Floating Action Menu (Reply & Copy) on Bubble Hover/Focus */}
                      <div
                        className={cn(
                          'absolute -top-3 z-10 opacity-0 group-hover/bubble:opacity-100 focus-within:opacity-100 transition-opacity bg-white border border-brand-border shadow-md rounded-lg px-1 py-0.5 flex items-center gap-0.5',
                          isOutbound ? 'right-2' : 'left-2'
                        )}
                      >
                        <button
                          type="button"
                          onClick={() => handleReplyMessage(msg)}
                          className="p-1 rounded hover:bg-slate-100 text-slate-600 hover:text-brand-navy transition-colors flex items-center gap-1 text-[10px] font-medium"
                          title="Reply to message"
                        >
                          <Reply className="w-3 h-3 text-slate-500" />
                          <span className="hidden sm:inline">Reply</span>
                        </button>

                        <div className="w-[1px] h-3 bg-slate-200" />

                        <button
                          type="button"
                          onClick={() => handleCopyMessage(msg)}
                          className="p-1 rounded hover:bg-slate-100 text-slate-600 hover:text-brand-navy transition-colors flex items-center gap-1 text-[10px] font-medium"
                          title="Copy text"
                        >
                          {copiedMessageId === msg.id ? (
                            <>
                              <Check className="w-3 h-3 text-emerald-600" />
                              <span className="text-[10px] text-emerald-600 font-semibold">Copied</span>
                            </>
                          ) : (
                            <>
                              <Copy className="w-3 h-3 text-slate-500" />
                              <span className="hidden sm:inline">Copy</span>
                            </>
                          )}
                        </button>
                      </div>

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
                      ) : hasMedia ? (
                        <div className="my-1 rounded-xl overflow-hidden border border-brand-border/80 max-w-xs shadow-sm bg-slate-50">
                          <img
                            src={mediaSrc}
                            alt="Attachment"
                            className="w-full h-auto max-h-64 object-contain rounded-xl hover:scale-[1.02] transition-transform cursor-pointer"
                            onClick={() => window.open(mediaSrc, '_blank')}
                          />
                          {msg.content && msg.mediaUrl && (
                            <p className="p-2 text-xs whitespace-pre-line leading-relaxed bg-white/80 border-t border-brand-border/50">
                              {msg.content}
                            </p>
                          )}
                        </div>
                      ) : (
                        <p className="whitespace-pre-line leading-relaxed">{msg.content}</p>
                      )}

                      <div className="flex items-center justify-end gap-1 mt-1 text-[10px] text-brand-muted">
                        <span>{msg.timestamp}</span>
                        {isOutbound && <MessageStatusIcon status={msg.status} />}
                      </div>
                    </div>
                  </div>
                );
              })}
              <div ref={messagesEndRef} />
            </div>

            {/* Message Composer Section */}
            <div className="border-t border-brand-border bg-white">
              {/* Informational Banner when AI is handling or paused */}
              {!isHumanMode && (
                <div className="px-4 py-2.5 bg-slate-50 border-b border-brand-border flex items-center justify-between gap-3 text-xs">
                  <div className="flex items-center gap-2 text-slate-700 min-w-0">
                    {isAiPausedMode ? (
                      <Pause className="w-4 h-4 text-slate-500 shrink-0" />
                    ) : (
                      <Sparkles className="w-4 h-4 text-emerald-600 shrink-0" />
                    )}
                    <span className="truncate">
                      {isAiPausedMode
                        ? 'AI is paused. Automatic replies are temporarily stopped.'
                        : 'AI is active. Replies are disabled while AI is handling this conversation.'}
                    </span>
                  </div>
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={handleTakeover}
                    className="h-7 px-2.5 text-xs font-semibold border-amber-300 text-amber-800 hover:bg-amber-100/60 shrink-0"
                  >
                    <UserCheck className="w-3.5 h-3.5 mr-1 text-amber-600" />
                    <span>Take Over</span>
                  </Button>
                </div>
              )}

              {/* Quoted Reply Preview */}
              {replyingTo && (
                <div className="px-4 py-2 bg-slate-50 border-b border-brand-border flex items-center justify-between animate-in fade-in slide-in-from-bottom-2 duration-150">
                  <div className="flex items-start gap-2.5 min-w-0 border-l-2 border-brand-primary pl-2.5">
                    <Reply className="w-3.5 h-3.5 text-brand-primary shrink-0 mt-0.5" />
                    <div className="text-xs min-w-0">
                      <span className="font-semibold text-brand-navy block truncate">
                        Replying to{' '}
                        {replyingTo.senderName ||
                          (replyingTo.sender === 'customer'
                            ? activeConv.customerName
                            : 'OrderPilot')}
                      </span>
                      <p className="text-[11px] text-brand-muted truncate max-w-md">
                        {replyingTo.content || (replyingTo.mediaUrl ? 'Photo attachment' : '')}
                      </p>
                    </div>
                  </div>
                  <button
                    type="button"
                    onClick={() => setReplyingTo(null)}
                    className="p-1 text-brand-muted hover:text-brand-navy rounded-full hover:bg-brand-border/50 transition-colors"
                    title="Cancel reply"
                  >
                    <X className="w-4 h-4" />
                  </button>
                </div>
              )}

              {/* Image Attachment Preview */}
              {imagePreviewUrl && (
                <div className="px-3 py-2 bg-brand-bg/80 border-b border-brand-border flex items-center justify-between">
                  <div className="flex items-center gap-2">
                    <img
                      src={imagePreviewUrl}
                      alt="Preview"
                      className="w-9 h-9 object-cover rounded-lg border border-brand-border"
                    />
                    <div className="text-xs">
                      <span className="font-semibold text-brand-navy block truncate max-w-xs">
                        {selectedImage?.name}
                      </span>
                      <span className="text-[10px] text-brand-muted">
                        Payment receipt / media attachment
                      </span>
                    </div>
                  </div>
                  <button
                    type="button"
                    onClick={clearImage}
                    className="p-1 text-brand-muted hover:text-brand-navy rounded-full hover:bg-brand-border/50 transition-colors"
                  >
                    <X className="w-4 h-4" />
                  </button>
                </div>
              )}

              <form onSubmit={handleSend} className="p-3 flex items-center gap-2">
                <input
                  ref={fileInputRef}
                  type="file"
                  accept="image/*"
                  disabled={!isHumanMode && !activeConv.isTest}
                  className="hidden"
                  onChange={handleImageChange}
                />
                <Button
                  type="button"
                  variant="ghost"
                  size="sm"
                  disabled={!isHumanMode && !activeConv.isTest}
                  onClick={() => fileInputRef.current?.click()}
                  className="h-10 w-10 p-0 rounded-xl text-brand-muted hover:text-brand-navy hover:bg-brand-bg shrink-0 disabled:opacity-40"
                  title="Upload receipt / image"
                >
                  <Paperclip className="w-4 h-4" />
                </Button>

                <input
                  ref={textInputRef}
                  type="text"
                  value={inputText}
                  disabled={!isHumanMode && !activeConv.isTest}
                  onChange={(e) => setInputText(e.target.value)}
                  placeholder={
                    !isHumanMode && !activeConv.isTest
                      ? isAiPausedMode
                        ? 'AI is paused. Take over to reply manually'
                        : 'Replies are disabled while AI is handling this conversation'
                      : replyingTo
                      ? `Type your reply to ${
                          replyingTo.senderName ||
                          (replyingTo.sender === 'customer'
                            ? activeConv.customerName
                            : 'OrderPilot')
                        }...`
                      : isHumanMode
                      ? 'Type your message...'
                      : 'Simulate customer message (e.g. Mujhe 2 burgers chahiye)...'
                  }
                  className="flex-1 h-10 px-3.5 rounded-xl border border-brand-border text-xs sm:text-sm focus:border-brand-primary focus:ring-1 focus:ring-brand-primary outline-none disabled:bg-slate-100/70 disabled:text-slate-400 disabled:cursor-not-allowed"
                />
                <Button
                  type="submit"
                  size="sm"
                  disabled={(!isHumanMode && !activeConv.isTest) || (!inputText.trim() && !selectedImage)}
                  className="h-10 px-4 font-semibold gap-1.5 disabled:opacity-40"
                >
                  <Send className="w-3.5 h-3.5" />
                  <span>{activeConv.isTest && !isHumanMode ? 'Simulate' : 'Send'}</span>
                </Button>
              </form>
            </div>
          </>
        ) : hasTargetParam ? (
          <div className="h-full flex flex-col items-center justify-center p-8 text-center space-y-3">
            <AlertCircle className="w-10 h-10 text-slate-300 mx-auto" />
            <div className="max-w-sm">
              <p className="font-semibold text-slate-700 text-sm">No Conversation Found</p>
              <p className="text-xs text-slate-500 mt-1">
                No active WhatsApp conversation exists for the requested contact in this workspace.
              </p>
            </div>
            <button
              onClick={() => {
                setActiveConvId(conversations[0]?.id || '');
              }}
              className="px-3.5 py-1.5 rounded-xl border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50 shadow-xs transition-colors"
            >
              View Recent Conversations
            </button>
          </div>
        ) : (
          <div className="h-full flex items-center justify-center text-brand-muted text-sm">
            Select a conversation to begin chatting
          </div>
        )}
      </div>

      {/* RIGHT PANEL (340px): Customer Context Panel (CLOSED BY DEFAULT, opened via "i" button) */}
      {showInfoPanel && activeCustomer && (
        <div className="fixed inset-0 z-30 lg:relative lg:inset-auto w-full lg:w-[340px] border-l border-brand-border flex flex-col shrink-0 bg-white p-4 overflow-y-auto space-y-4 shadow-xl lg:shadow-none animate-in fade-in lg:animate-none duration-150">
          <div className="flex items-center justify-between pb-3 border-b border-brand-border">
            <h3 className="font-bold text-sm text-brand-navy flex items-center gap-1.5">
              <User className="w-4 h-4 text-brand-primary" />
              Customer Details
            </h3>
            <button
              type="button"
              onClick={() => setShowInfoPanel(false)}
              className="p-1.5 text-brand-muted hover:text-brand-navy rounded-lg hover:bg-brand-bg transition-colors"
              title="Close panel"
            >
              <X className="w-5 h-5" />
            </button>
          </div>

          <div className="text-center pb-4 border-b border-brand-border">
            <div className="w-14 h-14 rounded-full bg-brand-navy flex items-center justify-center text-white font-bold text-lg mx-auto mb-2">
              {activeCustomer.name
                .split(' ')
                .map((n) => n[0])
                .join('')}
            </div>
            <h3 className="font-bold text-sm text-brand-navy">{activeCustomer.name}</h3>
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
            conversation: activeConv || undefined,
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
