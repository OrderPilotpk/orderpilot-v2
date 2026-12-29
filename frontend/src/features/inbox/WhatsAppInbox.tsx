import { useState, useEffect, useRef } from 'react';
import { ModuleLockNotice } from '../../components/shared/ModuleLockNotice';
import { Link, useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  useInbox,
  useConversationMessages,
  useActiveOrder,
  usePresence,
  useProfilePicture,
} from '../../hooks/useInbox';
import { useCustomers, useCustomerDetail } from '../../hooks/useCustomers';
import { useUIStore } from '../../store/ui.store';
import { IDLE_REMINDER_MINUTES, IDLE_RETURN_MINUTES, minutesQuiet } from '../alerts/alertState';
import { Button } from '../../components/ui/button';
import { SearchInput } from '../../components/shared/SearchInput';
import { ConfirmModal } from '../../components/ui/confirm-modal';
import { ActiveOrderReceiptCard } from './ActiveOrderReceiptCard';
import { formatPKR } from '../../lib/utils';
import { conversationsApi } from '../../api/conversations.api';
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
  ArrowDown,
  AlertTriangle,
  AlertCircle,
  FlaskConical,
  Plus,
  Paperclip,
  X,
  Copy,
  Info,
  Pause,
  Play,
  Mic,
  FileText,
  Download,
  ExternalLink,
  Pin,
  PinOff,
  Archive,
  ArchiveRestore,
  Ban,
  ShieldCheck,
  Trash2,
  MoreVertical,
  Search,
  CheckSquare,
  Square,
  MailCheck,
  Mail,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  Loader2,
  RefreshCw,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';
import { getCustomerContextAdapter } from '../../verticals/adapters/customerContextAdapter';
import { ChatMessage, Conversation, ConversationFilter, MessageStatus } from '../../types';
import {
  SecureAudioPlayer,
  SecureImagePreview,
  SecureDocumentLink,
  resolveMediaUrl,
} from './SecureMedia';

function MessageStatusIcon({ status }: { status?: MessageStatus | string }) {
  const icon = 'h-4 w-4 shrink-0';
  switch (status) {
    case 'queued':
      return (
        <span title="Sending" className="inline-flex">
          <Clock className={cn(icon, 'text-ink-subtle')} aria-hidden="true" />
          <span className="sr-only">Sending</span>
        </span>
      );
    case 'sent':
      return (
        <span title="Sent" className="inline-flex">
          <Check className={cn(icon, 'text-ink-subtle')} aria-hidden="true" />
          <span className="sr-only">Sent</span>
        </span>
      );
    case 'delivered':
      return (
        <span title="Delivered" className="inline-flex">
          <CheckCheck className={cn(icon, 'text-ink-subtle')} aria-hidden="true" />
          <span className="sr-only">Delivered</span>
        </span>
      );
    case 'read':
      return (
        <span title="Read" className="inline-flex">
          <CheckCheck className={cn(icon, 'text-accent')} aria-hidden="true" />
          <span className="sr-only">Read</span>
        </span>
      );
    case 'failed':
      return (
        <span title="Not sent" className="inline-flex">
          <AlertCircle className={cn(icon, 'text-danger')} aria-hidden="true" />
          <span className="sr-only">Not sent</span>
        </span>
      );
    default:
      return (
        <span title="Sent" className="inline-flex">
          <Check className={cn(icon, 'text-ink-subtle')} aria-hidden="true" />
          <span className="sr-only">Sent</span>
        </span>
      );
  }
}

/** Who wrote a message, in plain words: shown above outbound bubbles and read out before every bubble by screen readers. */
export function messageAuthor(msg: Pick<ChatMessage, 'sender' | 'senderName'>): { visible: string; spoken: string } {
  if (msg.sender === 'customer') return { visible: '', spoken: 'Customer' };
  if (msg.sender === 'operator') {
    const name = msg.senderName && !/orderpilot ai/i.test(msg.senderName) ? msg.senderName : 'Staff';
    return { visible: name, spoken: `${name} (staff)` };
  }
  return { visible: 'Assistant', spoken: 'Assistant' };
}

/** A day heading for the thread ("Today", "Yesterday", or the date), from the message's ISO time when the server sent one. */
export function messageDayLabel(iso?: string, now: Date = new Date()): string | null {
  if (!iso) return null;
  const when = new Date(iso);
  if (Number.isNaN(when.getTime())) return null;
  const startOf = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
  const days = Math.round((startOf(now) - startOf(when)) / 86400000);
  if (days === 0) return 'Today';
  if (days === 1) return 'Yesterday';
  return when.toLocaleDateString([], { weekday: 'long', day: 'numeric', month: 'long' });
}

export function normalizePhone(phone?: string | null): string {
  if (!phone) return '';
  const digits = phone.replace(/\D/g, '');
  if (!digits) return '';
  if (digits.startsWith('92') && digits.length === 12) return digits;
  if (digits.startsWith('03') && digits.length === 11) return '92' + digits.slice(1);
  if (digits.startsWith('3') && digits.length === 10) return '92' + digits;
  return digits;
}

export function isExactPhoneMatch(a?: string | null, b?: string | null): boolean {
  const normA = normalizePhone(a);
  const normB = normalizePhone(b);
  if (!normA || !normB) return false;
  return normA === normB;
}

interface FailedMessageDraft {
  conversationId: string;
  text: string;
  image: File | null;
  replyingTo: ChatMessage | null;
  failedAt: number;
  clientMessageId?: string;
}

function generateClientMessageId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return 'msg_' + crypto.randomUUID();
  }
  return 'msg_' + Date.now() + '_' + Math.random().toString(36).substring(2, 11);
}

export function WhatsAppInbox() {
  const [searchParams, setSearchParams] = useSearchParams();
  const targetCustomerId = searchParams.get('customer');
  const targetConvId = searchParams.get('conversation');
  const targetPhone = searchParams.get('phone');

  const [currentFilter, setCurrentFilter] = useState<ConversationFilter>('all');
  const [currentPage, setCurrentPage] = useState(1);
  const [searchInput, setSearchInput] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [selectedConv, setSelectedConv] = useState<Conversation | null>(null);

  // Debounce search input to avoid requests on every keystroke
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(searchInput.trim());
    }, 300);
    return () => clearTimeout(timer);
  }, [searchInput]);

  // Reset pagination to page 1 on filter or search change
  useEffect(() => {
    setCurrentPage(1);
  }, [debouncedSearch, currentFilter]);

  const {
    conversations,
    pagination,
    isLoading: isInboxLoading,
    isFetching: isInboxFetching,
    isError: isInboxError,
    error: inboxError,
    refetch: refetchConversations,
    sendMessage,
    createTestConversation,
    isCreatingTest,
    takeover,
    returnToAi,
    pauseAi,
    resumeAi,
    markAsRead,
    markAsUnread,
    pinConversation,
    unpinConversation,
    archiveConversation,
    unarchiveConversation,
    blockConversation,
    unblockConversation,
    clearChat,
    bulkDeleteMessages,
  } = useInbox({
    // The first page of "All" is the very query the sidebar and alert center already poll every 5 s (same page size, 50): the
    // inbox reads it without a second interval. Any other filter, page or search is its own list and polls itself.
    polling: !(currentFilter === 'all' && currentPage === 1 && !debouncedSearch.trim()),
    filter: currentFilter,
    page: currentPage,
    perPage: 50,
    search: debouncedSearch,
  });

  const { customers } = useCustomers();
  const { openOrderDetail, openBookingDetail, openAppointmentDetail, openInquiryDetail } = useUIStore();
  const { currentWorkspace, currentUser, businesses } = useWorkspaceStore();
  const config = getVerticalConfig(currentWorkspace.vertical);
  const customerAdapter = getCustomerContextAdapter(currentWorkspace.vertical);

  // INB-10: Determine permitted role for active workspace
  // Privileged Inbox permissions are resolved strictly from verified membership matching active workspace ID
  // If no matching membership exists, deny destructive Inbox UI permissions.
  // Never fall back to an unrelated workspace's currentUser.role.
  const isUserInitialized = Boolean(currentUser?.id && currentWorkspace?.id);
  const activeBizMembership = businesses?.find((b) => b.id === currentWorkspace.id);
  const resolvedRole = activeBizMembership?.role ?? null;

  const canManageInbox = Boolean(
    isUserInitialized &&
    activeBizMembership &&
    (resolvedRole === 'owner' || resolvedRole === 'manager')
  );

  const [activeConvId, setActiveConvId] = useState<string>('');
  const [showMobileChat, setShowMobileChat] = useState(false);
  const [showInfoPanel, setShowInfoPanel] = useState(false);
  const [inputText, setInputText] = useState('');
  const [selectedImage, setSelectedImage] = useState<File | null>(null);
  const [imagePreviewUrl, setImagePreviewUrl] = useState<string | null>(null);
  const [replyingTo, setReplyingTo] = useState<ChatMessage | null>(null);
  const [copiedMessageId, setCopiedMessageId] = useState<string | null>(null);

  // In-thread message search and jump-to-context state
  const [isMessageSearchOpen, setIsMessageSearchOpen] = useState(false);
  const [messageSearchQuery, setMessageSearchQuery] = useState('');
  const [extraMessages, setExtraMessages] = useState<ChatMessage[]>([]);
  const [highlightedMessageId, setHighlightedMessageId] = useState<string | null>(null);
  const [isViewingHistoryContext, setIsViewingHistoryContext] = useState(false);

  // Message selection mode for bulk delete
  const [isSelectionMode, setIsSelectionMode] = useState(false);
  const [selectedMessageIds, setSelectedMessageIds] = useState<string[]>([]);

  // Action modals
  const [clearModalConv, setClearModalConv] = useState<Conversation | null>(null);
  const [blockModalData, setBlockModalData] = useState<{ conv: Conversation; isBlock: boolean } | null>(null);
  const [isBulkDeleteModalOpen, setIsBulkDeleteModalOpen] = useState(false);
  const [openMenuConvId, setOpenMenuConvId] = useState<string | null>(null);
  const [isHeaderMenuOpen, setIsHeaderMenuOpen] = useState(false);

  const fileInputRef = useRef<HTMLInputElement>(null);
  const textInputRef = useRef<HTMLInputElement>(null);
  const messageSearchInputRef = useRef<HTMLInputElement>(null);
  const messagesContainerRef = useRef<HTMLDivElement>(null);
  const messagesEndRef = useRef<HTMLDivElement>(null);
  const prevActiveConvIdRef = useRef<string>('');
  const prevLastMessageKeyRef = useRef<string>('');
  const seenMessageIdsRef = useRef<Set<string>>(new Set());
  const contextRequestIdRef = useRef<number>(0);
  const activeConvIdRef = useRef<string>('');
  const setOpenInboxChatId = useUIStore((s) => s.setOpenInboxChatId);
  const inputTextRef = useRef<string>('');
  const selectedImageRef = useRef<File | null>(null);
  const imagePreviewUrlRef = useRef<string | null>(null);
  const replyingToRef = useRef<ChatMessage | null>(null);
  const conversationDraftsRef = useRef<
    Map<string, { text: string; image: File | null; replyingTo: ChatMessage | null }>
  >(new Map());
  const [failedDrafts, setFailedDrafts] = useState<Record<string, FailedMessageDraft>>({});
  const failedDraftsRef = useRef<Map<string, FailedMessageDraft>>(new Map());
  const pendingSendsRef = useRef<Set<string>>(new Set());
  const [pendingSendConvIds, setPendingSendConvIds] = useState<Set<string>>(new Set());
  const conversationClientMessageIdRef = useRef<Map<string, string>>(new Map());
  const manuallyUnreadActiveConvIdRef = useRef<string | null>(null);

  const setConversationFailedDraft = (convId: string, draft: FailedMessageDraft | null) => {
    if (draft) {
      failedDraftsRef.current.set(convId, draft);
      setFailedDrafts((prev) => ({ ...prev, [convId]: draft }));
    } else {
      failedDraftsRef.current.delete(convId);
      setFailedDrafts((prev) => {
        if (!prev[convId]) return prev;
        const next = { ...prev };
        delete next[convId];
        return next;
      });
    }
  };

  // INB-10: Guard against stale selection or modals on role / workspace switch
  const prevWorkspaceIdRef = useRef(currentWorkspace.id);
  const prevCanManageInboxRef = useRef(canManageInbox);

  useEffect(() => {
    const workspaceChanged = prevWorkspaceIdRef.current !== currentWorkspace.id;
    const canManageChanged = prevCanManageInboxRef.current !== canManageInbox;
    prevWorkspaceIdRef.current = currentWorkspace.id;
    prevCanManageInboxRef.current = canManageInbox;

    if (!canManageInbox || workspaceChanged || canManageChanged) {
      if (!canManageInbox || workspaceChanged) {
        setClearModalConv(null);
        setBlockModalData(null);
        setIsBulkDeleteModalOpen(false);
        setIsSelectionMode(false);
        setSelectedMessageIds([]);
      }
    }
  }, [canManageInbox, currentWorkspace.id]);

  const hasTargetParam = Boolean(targetCustomerId || targetConvId || targetPhone);

  useEffect(() => {
    let isCancelled = false;

    // 1. Deep link by conversation ID
    if (targetConvId) {
      const match = conversations.find((c) => c.id === targetConvId);
      if (match) {
        setActiveConvId(match.id);
        setSelectedConv(match);
        setShowMobileChat(true);
        if (targetCustomerId || targetPhone) {
          setSearchParams({ conversation: match.id }, { replace: true });
        }
        return;
      }

      // Conversation not in current page: resolve bounded summary
      conversationsApi
        .getConversationById(targetConvId, { summary: true })
        .then((conv) => {
          if (!isCancelled && conv) {
            setActiveConvId(conv.id);
            setSelectedConv(conv);
            setShowMobileChat(true);
            if (targetCustomerId || targetPhone) {
              setSearchParams({ conversation: conv.id }, { replace: true });
            }
          } else if (!isCancelled && !conv) {
            setActiveConvId('');
            setSelectedConv(null);
            setShowMobileChat(false);
          }
        })
        .catch((err) => {
          console.warn('[Inbox] Failed to resolve deep-link conversation:', err);
          if (!isCancelled) {
            setActiveConvId('');
            setSelectedConv(null);
            setShowMobileChat(false);
          }
        });
      return () => {
        isCancelled = true;
      };
    }

    // 2. Deep link by customer ID
    if (targetCustomerId) {
      const match = conversations.find((c) => c.customerId === targetCustomerId);
      if (match) {
        setActiveConvId(match.id);
        setSelectedConv(match);
        setShowMobileChat(true);
        setSearchParams({ conversation: match.id }, { replace: true });
        return;
      }

      // Customer not in current page: resolve bounded summary by customer_id
      conversationsApi
        .getPaginatedConversations({ customer_id: targetCustomerId, per_page: 1 })
        .then((res) => {
          if (!isCancelled && res.data.length > 0) {
            const conv = res.data[0];
            setActiveConvId(conv.id);
            setSelectedConv(conv);
            setShowMobileChat(true);
            setSearchParams({ conversation: conv.id }, { replace: true });
          } else if (!isCancelled) {
            setActiveConvId('');
            setSelectedConv(null);
            setShowMobileChat(false);
          }
        })
        .catch((err) => {
          console.warn('[Inbox] Failed to resolve deep-link customer conversation:', err);
          if (!isCancelled) {
            setActiveConvId('');
            setSelectedConv(null);
            setShowMobileChat(false);
          }
        });
      return () => {
        isCancelled = true;
      };
    }

    // 3. Deep link by phone
    if (targetPhone) {
      const match = conversations.find((c) => isExactPhoneMatch(c.customerPhone, targetPhone));
      if (match) {
        setActiveConvId(match.id);
        setSelectedConv(match);
        setShowMobileChat(true);
        setSearchParams({ conversation: match.id }, { replace: true });
        return;
      }

      // Phone not in current page: resolve bounded summary by exact phone lookup
      conversationsApi
        .getPaginatedConversations({ phone: targetPhone, per_page: 1 })
        .then((res) => {
          if (!isCancelled && res.data.length > 0) {
            const conv = res.data[0];
            if (isExactPhoneMatch(conv.customerPhone, targetPhone)) {
              setActiveConvId(conv.id);
              setSelectedConv(conv);
              setShowMobileChat(true);
              setSearchParams({ conversation: conv.id }, { replace: true });
              return;
            }
          }
          if (!isCancelled) {
            setActiveConvId('');
            setSelectedConv(null);
            setShowMobileChat(false);
          }
        })
        .catch((err) => {
          console.warn('[Inbox] Failed to resolve deep-link phone conversation:', err);
          if (!isCancelled) {
            setActiveConvId('');
            setSelectedConv(null);
            setShowMobileChat(false);
          }
        });
      return () => {
        isCancelled = true;
      };
    }

    // 4. Default selection on initial load (only when no conversation is active)
    if (!hasTargetParam) {
      if (!activeConvId && conversations.length > 0) {
        setActiveConvId(conversations[0].id);
        setSelectedConv(conversations[0]);
      }
    }
  }, [conversations, targetCustomerId, targetConvId, targetPhone, setSearchParams, hasTargetParam, activeConvId]);

  // Close menus on outside click
  useEffect(() => {
    const handleClickOutside = () => {
      setOpenMenuConvId(null);
      setIsHeaderMenuOpen(false);
    };
    window.addEventListener('click', handleClickOutside);
    return () => window.removeEventListener('click', handleClickOutside);
  }, []);

  const activeConv =
    conversations.find((c) => c.id === activeConvId) ||
    (selectedConv?.id === activeConvId ? selectedConv : null) ||
    (hasTargetParam ? null : conversations[0] || null);

  // The alert strip does not alert about the chat the owner is already looking at.
  const openChatId = activeConv?.id ?? '';
  useEffect(() => {
    setOpenInboxChatId(openChatId);

    return () => setOpenInboxChatId('');
  }, [openChatId, setOpenInboxChatId]);

  activeConvIdRef.current = activeConv?.id || '';

  const activeFailedDraft = activeConv?.id ? failedDrafts[activeConv.id] || null : null;

  const activeCustomerDetailQuery = useCustomerDetail(
    activeConv?.customerId && !activeConv.isTest ? activeConv.customerId : null
  );
  const activeCustomer =
    activeCustomerDetailQuery.customer || customers.find((c) => c.id === activeConv?.customerId);

  // Dedicated queries for active conversation context
  const activeOrderQuery = useActiveOrder(activeConv?.id || null);
  const presenceQuery = usePresence(activeConv?.id || null);
  const profilePictureQuery = useProfilePicture(activeConv?.id || null);

  // Server-side message search query across full conversation history
  const messageSearchResultsQuery = useQuery({
    queryKey: ['message-search', activeConv?.id, messageSearchQuery],
    queryFn: () => {
      if (!activeConv?.id || !messageSearchQuery.trim()) return Promise.resolve([]);
      return conversationsApi.searchMessages(activeConv.id, messageSearchQuery.trim());
    },
    enabled: isMessageSearchOpen && Boolean(activeConv?.id) && messageSearchQuery.trim().length > 0,
  });

  // Fetch dedicated message thread & merge with loaded historical context messages
  const threadMessagesQuery = useConversationMessages(activeConv?.id || null, { polling: true });

  // A successfully resolved thread query (even if empty []) is authoritative.
  // Fall back to activeConv.messages only during initial uninitialized load before query resolves.
  const threadMessages = threadMessagesQuery.data !== undefined
    ? threadMessagesQuery.data
    : (activeConv?.messages || []);

  const allMessagesMap = new Map<string, ChatMessage>();
  threadMessages.forEach((m) => allMessagesMap.set(m.id, m));
  extraMessages.forEach((m) => {
    if (!m.conversationId || m.conversationId === activeConv?.id) {
      allMessagesMap.set(m.id, m);
    }
  });
  const rawMessages = Array.from(allMessagesMap.values());

  // Guarantee chronological ascending order (oldest at top, newest at bottom)
  const sortedMessages: ChatMessage[] = [...rawMessages].sort((a, b) => {
    if (a.createdAt && b.createdAt) {
      return new Date(a.createdAt).getTime() - new Date(b.createdAt).getTime();
    }
    return 0;
  });

  // Filter messages for search highlighting
  const matchingMessageIds = new Set<string>();
  if (isMessageSearchOpen && messageSearchQuery.trim().length > 0) {
    const q = messageSearchQuery.toLowerCase();
    sortedMessages.forEach((m) => {
      if (m.content && m.content.toLowerCase().includes(q)) {
        matchingMessageIds.add(m.id);
      }
    });
    (messageSearchResultsQuery.data || []).forEach((m) => {
      matchingMessageIds.add(m.id);
    });
  }

  // Handle jump to search result across full history (already mounted or load context)
  const handleJumpToSearchResult = async (targetMsg: { id: string; content?: string }) => {
    const isAlreadyMounted = sortedMessages.some((m) => m.id === targetMsg.id);

    if (isAlreadyMounted) {
      setHighlightedMessageId(targetMsg.id);
      const el = document.getElementById(`chat-msg-${targetMsg.id}`);
      if (el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
      setTimeout(() => setHighlightedMessageId(null), 3000);
      return;
    }

    if (!activeConv) return;
    const targetConvId = activeConv.id;
    const currentReqId = ++contextRequestIdRef.current;
    try {
      const context = await conversationsApi.getMessageContext(targetConvId, targetMsg.id, {
        before: 25,
        after: 25,
      });

      // Guard: Discard late response if thread switched, cleared, or superseded
      if (contextRequestIdRef.current !== currentReqId || activeConvIdRef.current !== targetConvId) {
        return;
      }

      setExtraMessages((prev) => {
        const map = new Map<string, ChatMessage>();
        prev.forEach((m) => map.set(m.id, m));
        context.messages.forEach((m) => {
          map.set(m.id, {
            ...m,
            conversationId: m.conversationId || targetConvId,
          });
        });
        return Array.from(map.values());
      });
      setIsViewingHistoryContext(true);

      requestAnimationFrame(() => {
        setTimeout(() => {
          if (contextRequestIdRef.current !== currentReqId || activeConvIdRef.current !== targetConvId) return;
          setHighlightedMessageId(targetMsg.id);
          const el = document.getElementById(`chat-msg-${targetMsg.id}`);
          if (el) {
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }
          setTimeout(() => setHighlightedMessageId(null), 3000);
        }, 120);
      });
    } catch (err: any) {
      if (contextRequestIdRef.current === currentReqId && activeConvIdRef.current === targetConvId) {
        toast.error(err.message || 'Failed to load message context');
      }
    }
  };

  // Determine conversation handling state
  const isHumanMode = activeConv?.handlingMode === 'human' || Boolean(activeConv?.isTakeoverActive);
  const isAiPausedMode = activeConv?.handlingMode === 'ai_paused' || Boolean(activeConv?.isAiPaused);
  const isAiActiveMode = !isHumanMode && !isAiPausedMode;
  const isBlocked = Boolean(activeConv?.isBlocked);

  // Reliable Auto-scroll to bottom helper
  const scrollToBottom = (instant = false) => {
    if (messagesContainerRef.current) {
      if (instant) {
        messagesContainerRef.current.scrollTop = messagesContainerRef.current.scrollHeight;
      }
    }
    requestAnimationFrame(() => {
      if (typeof messagesEndRef.current?.scrollIntoView === 'function') {
        messagesEndRef.current.scrollIntoView({
          block: 'end',
          behavior: instant ? 'auto' : 'smooth',
        });
      }
      requestAnimationFrame(() => {
        if (messagesContainerRef.current) {
          messagesContainerRef.current.scrollTop = messagesContainerRef.current.scrollHeight;
        }
      });
    });
  };

  // Scroll effect on thread switch and new message
  const lastMessage = sortedMessages[sortedMessages.length - 1];
  const lastMessageKey = lastMessage
    ? `${lastMessage.id}_${lastMessage.createdAt || lastMessage.timestamp}`
    : '';

  useEffect(() => {
    if (!activeConv?.id) return;

    const isThreadChanged = prevActiveConvIdRef.current !== activeConv.id;
    const isNewMessage = prevLastMessageKeyRef.current !== lastMessageKey;
    const prevConvId = prevActiveConvIdRef.current;

    prevActiveConvIdRef.current = activeConv.id;
    activeConvIdRef.current = activeConv.id;
    prevLastMessageKeyRef.current = lastMessageKey;

    if (isThreadChanged) {
      if (manuallyUnreadActiveConvIdRef.current && manuallyUnreadActiveConvIdRef.current !== activeConv.id) {
        manuallyUnreadActiveConvIdRef.current = null;
      }
      contextRequestIdRef.current++;
      seenMessageIdsRef.current = new Set(sortedMessages.map((m) => m.id));
      setIsSelectionMode(false);
      setSelectedMessageIds([]);
      setIsMessageSearchOpen(false);
      setMessageSearchQuery('');
      setExtraMessages([]);
      setIsViewingHistoryContext(false);
      setHighlightedMessageId(null);
      scrollToBottom(true);

      // Save previous conversation draft before switching away
      if (prevConvId && prevConvId !== activeConv.id) {
        if (inputTextRef.current.trim() || selectedImageRef.current || replyingToRef.current) {
          conversationDraftsRef.current.set(prevConvId, {
            text: inputTextRef.current,
            image: selectedImageRef.current,
            replyingTo: replyingToRef.current,
          });
        } else {
          conversationDraftsRef.current.delete(prevConvId);
        }
      }

      // Revoke any previous image preview object URL from previous conversation
      if (imagePreviewUrlRef.current) {
        URL.revokeObjectURL(imagePreviewUrlRef.current);
        imagePreviewUrlRef.current = null;
        setImagePreviewUrl(null);
      }

      // Check drafts for newly activated conversation
      const failedDraft = failedDraftsRef.current.get(activeConv.id);
      const regularDraft = conversationDraftsRef.current.get(activeConv.id);

      const hasFailedDraft = Boolean(
        failedDraft && (failedDraft.text.trim() || failedDraft.image || failedDraft.replyingTo)
      );
      const hasRegularDraft = Boolean(
        regularDraft && (regularDraft.text.trim() || regularDraft.image || regularDraft.replyingTo)
      );

      if (hasFailedDraft && hasRegularDraft) {
        // BOTH exist:
        // 1. Preserve newer regular draft in composer
        setInputText(regularDraft!.text || '');
        inputTextRef.current = regularDraft!.text || '';

        setSelectedImage(regularDraft!.image);
        selectedImageRef.current = regularDraft!.image;
        if (regularDraft!.image) {
          const url = URL.createObjectURL(regularDraft!.image);
          setImagePreviewUrl(url);
          imagePreviewUrlRef.current = url;
        } else {
          setImagePreviewUrl(null);
          imagePreviewUrlRef.current = null;
        }

        setReplyingTo(regularDraft!.replyingTo);
        replyingToRef.current = regularDraft!.replyingTo;

        // 2. Preserve older failed draft in failedDrafts for explicit recovery affordance (do NOT delete)
      } else if (hasFailedDraft && !hasRegularDraft) {
        // ONLY failed draft exists:
        // Preserve standard recovery behavior: restore into composer and remove from failed store
        setInputText(failedDraft!.text || '');
        inputTextRef.current = failedDraft!.text || '';

        setSelectedImage(failedDraft!.image);
        selectedImageRef.current = failedDraft!.image;
        if (failedDraft!.image) {
          const url = URL.createObjectURL(failedDraft!.image);
          setImagePreviewUrl(url);
          imagePreviewUrlRef.current = url;
        } else {
          setImagePreviewUrl(null);
          imagePreviewUrlRef.current = null;
        }

        setReplyingTo(failedDraft!.replyingTo);
        replyingToRef.current = failedDraft!.replyingTo;

        setConversationFailedDraft(activeConv.id, null);
      } else if (hasRegularDraft) {
        // ONLY regular draft exists: restore it
        setInputText(regularDraft!.text || '');
        inputTextRef.current = regularDraft!.text || '';

        setSelectedImage(regularDraft!.image);
        selectedImageRef.current = regularDraft!.image;
        if (regularDraft!.image) {
          const url = URL.createObjectURL(regularDraft!.image);
          setImagePreviewUrl(url);
          imagePreviewUrlRef.current = url;
        } else {
          setImagePreviewUrl(null);
          imagePreviewUrlRef.current = null;
        }

        setReplyingTo(regularDraft!.replyingTo);
        replyingToRef.current = regularDraft!.replyingTo;
      } else {
        // Neither exists: clear composer
        setInputText('');
        inputTextRef.current = '';
        setSelectedImage(null);
        selectedImageRef.current = null;
        setImagePreviewUrl(null);
        imagePreviewUrlRef.current = null;
        setReplyingTo(null);
        replyingToRef.current = null;
      }
    } else if (isNewMessage && !isViewingHistoryContext) {
      scrollToBottom(false);
    }
  }, [activeConv?.id, lastMessageKey, sortedMessages.length, isViewingHistoryContext]);

  // Clean up any remaining object URL on unmount
  useEffect(() => {
    return () => {
      if (imagePreviewUrlRef.current) {
        URL.revokeObjectURL(imagePreviewUrlRef.current);
      }
    };
  }, []);

  // Mark rendered messages as seen
  useEffect(() => {
    if (sortedMessages.length > 0) {
      sortedMessages.forEach((m) => seenMessageIdsRef.current.add(m.id));
    }
  }, [sortedMessages]);

  // Auto-focus search input when opened
  useEffect(() => {
    if (isMessageSearchOpen) {
      messageSearchInputRef.current?.focus();
    }
  }, [isMessageSearchOpen]);

  // Mark read when selecting an unread conversation
  useEffect(() => {
    if (!activeConv?.id) return;

    // Guard: When operator manually marks the active conversation unread, preserve it while active
    if (manuallyUnreadActiveConvIdRef.current === activeConv.id) {
      // If a real incoming message arrives (unreadCount > 0), clear suppression and allow auto-read
      if (activeConv.unreadCount > 0) {
        manuallyUnreadActiveConvIdRef.current = null;
      } else {
        return;
      }
    }

    if (activeConv.unreadCount > 0 || activeConv.isManuallyUnread) {
      markAsRead(activeConv.id).catch((err) => {
        console.warn(`[Inbox] Auto markAsRead rejected for conversation ${activeConv.id}:`, err);
      });
    }
  }, [activeConv?.id, activeConv?.unreadCount, activeConv?.isManuallyUnread, markAsRead]);

  const handleCreateTest = async () => {
    if (!canManageInbox) {
      return;
    }
    try {
      const newConv = await createTestConversation();
      if (newConv?.id) {
        activeConvIdRef.current = newConv.id;
        setActiveConvId(newConv.id);
        setShowMobileChat(true);
        setSearchParams({ conversation: newConv.id }, { replace: true });
      }
    } catch (err: any) {
      console.error('Failed to create test conversation:', err);
      toast.error(err.message || 'Failed to create test conversation');
    }
  };

  const handleImageChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (file) {
      if (imagePreviewUrlRef.current) {
        URL.revokeObjectURL(imagePreviewUrlRef.current);
      }
      setSelectedImage(file);
      selectedImageRef.current = file;
      const url = URL.createObjectURL(file);
      setImagePreviewUrl(url);
      imagePreviewUrlRef.current = url;
    }
  };

  const clearImage = () => {
    setSelectedImage(null);
    selectedImageRef.current = null;
    if (imagePreviewUrl) {
      URL.revokeObjectURL(imagePreviewUrl);
      setImagePreviewUrl(null);
    }
    if (imagePreviewUrlRef.current) {
      URL.revokeObjectURL(imagePreviewUrlRef.current);
      imagePreviewUrlRef.current = null;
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

  const handleSend = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isBlocked) {
      toast.error('Conversation is blocked. Unblock to send messages.');
      return;
    }
    if (!isHumanMode && !activeConv?.isTest) return;
    if ((!inputText.trim() && !selectedImage) || !activeConv) return;

    const targetConvId = activeConv.id;

    // Synchronous pending guard to prevent rapid double-click or repeated Enter submissions
    if (pendingSendsRef.current.has(targetConvId)) {
      return;
    }
    pendingSendsRef.current.add(targetConvId);
    setPendingSendConvIds(new Set(pendingSendsRef.current));

    // 1. Capture ownership and payload at submission time
    const textToSend = inputTextRef.current || inputText;
    const imageToSend = selectedImageRef.current || selectedImage;
    const replyingToSend = replyingToRef.current || replyingTo;

    // Stable request identity: reuse existing clientMessageId if retrying, else generate fresh
    const existingFailed = failedDraftsRef.current.get(targetConvId);
    let clientMsgId = conversationClientMessageIdRef.current.get(targetConvId);
    if (!clientMsgId) {
      if (
        existingFailed &&
        existingFailed.text === textToSend &&
        existingFailed.image === imageToSend &&
        existingFailed.clientMessageId
      ) {
        clientMsgId = existingFailed.clientMessageId;
      } else {
        clientMsgId = generateClientMessageId();
      }
      conversationClientMessageIdRef.current.set(targetConvId, clientMsgId);
    }

    // Immediately clear active composer and draft store for this conversation
    setInputText('');
    inputTextRef.current = '';
    clearImage();
    setReplyingTo(null);
    replyingToRef.current = null;

    conversationDraftsRef.current.delete(targetConvId);
    // If the message being sent matches the stored failed draft, clear it from failed drafts
    if (existingFailed && existingFailed.text === textToSend && existingFailed.image === imageToSend) {
      setConversationFailedDraft(targetConvId, null);
    }

    const sender = isHumanMode ? 'operator' : activeConv.isTest ? 'customer' : 'operator';

    try {
      await sendMessage({
        conversationId: targetConvId,
        content: textToSend,
        sender,
        image: imageToSend,
        clientMessageId: clientMsgId,
      });

      // Clear stable operation ID on confirmed success so next intentional message gets a new ID
      conversationClientMessageIdRef.current.delete(targetConvId);

      // 3. Safe successful send: only scroll if operator is still viewing this exact conversation
      if (activeConvIdRef.current === targetConvId) {
        scrollToBottom(false);
      }
    } catch (err: any) {
      // 2. Safe failure recovery:
      const isStillActive = activeConvIdRef.current === targetConvId;

      if (isStillActive) {
        // Operator is still in the same conversation:
        const hasNewerContent = Boolean(
          inputTextRef.current.trim() || selectedImageRef.current || replyingToRef.current
        );

        if (!hasNewerContent) {
          // No newer content typed: restore directly into composer
          setInputText(textToSend);
          inputTextRef.current = textToSend;

          if (imageToSend) {
            setSelectedImage(imageToSend);
            selectedImageRef.current = imageToSend;
            const url = URL.createObjectURL(imageToSend);
            setImagePreviewUrl(url);
            imagePreviewUrlRef.current = url;
          }

          if (replyingToSend) {
            setReplyingTo(replyingToSend);
            replyingToRef.current = replyingToSend;
          }

          setConversationFailedDraft(targetConvId, {
            conversationId: targetConvId,
            text: textToSend,
            image: imageToSend,
            replyingTo: replyingToSend,
            failedAt: Date.now(),
            clientMessageId: clientMsgId,
          });
        } else {
          // Newer text/image exists; preserve failed draft in failed store without overwriting composer
          setConversationFailedDraft(targetConvId, {
            conversationId: targetConvId,
            text: textToSend,
            image: imageToSend,
            replyingTo: replyingToSend,
            failedAt: Date.now(),
            clientMessageId: clientMsgId,
          });
        }
      } else {
        // Operator switched to another conversation:
        // NEVER restore text, image, or reply into the other conversation's composer!
        // Preserve failed draft for safe retry when original conversation is reopened
        setConversationFailedDraft(targetConvId, {
          conversationId: targetConvId,
          text: textToSend,
          image: imageToSend,
          replyingTo: replyingToSend,
          failedAt: Date.now(),
          clientMessageId: clientMsgId,
        });
      }

      toast.error(err.message || 'Failed to send message. Please try again.');
    } finally {
      pendingSendsRef.current.delete(targetConvId);
      setPendingSendConvIds(new Set(pendingSendsRef.current));
    }
  };

  const handleRestoreFailedDraft = () => {
    if (!activeConv?.id) return;
    const failedDraft = failedDraftsRef.current.get(activeConv.id);
    if (!failedDraft) return;

    const currentComposerText = inputTextRef.current;
    const currentComposerImage = selectedImageRef.current;
    const currentComposerReplyingTo = replyingToRef.current;
    const hasCurrentComposerContent = Boolean(
      currentComposerText.trim() || currentComposerImage || currentComposerReplyingTo
    );

    if (imagePreviewUrlRef.current) {
      URL.revokeObjectURL(imagePreviewUrlRef.current);
      imagePreviewUrlRef.current = null;
      setImagePreviewUrl(null);
    }

    setInputText(failedDraft.text || '');
    inputTextRef.current = failedDraft.text || '';

    setSelectedImage(failedDraft.image);
    selectedImageRef.current = failedDraft.image;
    if (failedDraft.image) {
      const url = URL.createObjectURL(failedDraft.image);
      setImagePreviewUrl(url);
      imagePreviewUrlRef.current = url;
    } else {
      setImagePreviewUrl(null);
      imagePreviewUrlRef.current = null;
    }

    setReplyingTo(failedDraft.replyingTo);
    replyingToRef.current = failedDraft.replyingTo;

    if (failedDraft.clientMessageId) {
      conversationClientMessageIdRef.current.set(activeConv.id, failedDraft.clientMessageId);
    }

    if (hasCurrentComposerContent) {
      const alternateDraft: FailedMessageDraft = {
        conversationId: activeConv.id,
        text: currentComposerText,
        image: currentComposerImage,
        replyingTo: currentComposerReplyingTo,
        failedAt: Date.now(),
      };
      conversationDraftsRef.current.set(activeConv.id, {
        text: currentComposerText,
        image: currentComposerImage,
        replyingTo: currentComposerReplyingTo,
      });
      setConversationFailedDraft(activeConv.id, alternateDraft);
    } else {
      setConversationFailedDraft(activeConv.id, null);
    }
  };

  const handleDismissFailedDraft = () => {
    if (!activeConv?.id) return;
    conversationClientMessageIdRef.current.delete(activeConv.id);
    setConversationFailedDraft(activeConv.id, null);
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

  // Conversation Management Handlers
  const handleTogglePin = async (conv: Conversation) => {
    try {
      if (conv.isPinned) {
        await unpinConversation(conv.id);
        toast.success('Conversation unpinned');
      } else {
        await pinConversation(conv.id);
        toast.success('Conversation pinned to top');
      }
    } catch (err: any) {
      toast.error(err.message || 'Failed to update pin status');
    }
  };

  const handleToggleArchive = async (conv: Conversation) => {
    try {
      if (conv.isArchived) {
        await unarchiveConversation(conv.id);
        toast.success('Conversation unarchived');
      } else {
        await archiveConversation(conv.id);
        toast.success('Conversation archived');
      }
    } catch (err: any) {
      toast.error(err.message || 'Failed to update archive status');
    }
  };

  const handleToggleReadStatus = async (conv: Conversation) => {
    try {
      if (conv.isManuallyUnread || conv.unreadCount > 0) {
        if (manuallyUnreadActiveConvIdRef.current === conv.id) {
          manuallyUnreadActiveConvIdRef.current = null;
        }
        setSelectedConv((prev) => (prev && prev.id === conv.id ? { ...prev, isManuallyUnread: false, unreadCount: 0 } : prev));
        await markAsRead(conv.id);
        toast.success('Marked as read');
      } else {
        if (activeConvIdRef.current === conv.id) {
          manuallyUnreadActiveConvIdRef.current = conv.id;
        }
        setSelectedConv((prev) => (prev && prev.id === conv.id ? { ...prev, isManuallyUnread: true } : prev));
        await markAsUnread(conv.id);
        toast.success('Marked as unread');
      }
    } catch (err: any) {
      toast.error(err.message || 'Failed to update read status');
    }
  };

  const handleConfirmBlock = async () => {
    if (!canManageInbox || !blockModalData) {
      setBlockModalData(null);
      return;
    }
    try {
      if (blockModalData.isBlock) {
        await blockConversation(blockModalData.conv.id);
        toast.success('Conversation blocked');
      } else {
        await unblockConversation(blockModalData.conv.id);
        toast.success('Conversation unblocked');
      }
    } catch (err: any) {
      toast.error(err.message || 'Failed to update block status');
    } finally {
      setBlockModalData(null);
    }
  };

  const handleConfirmClearChat = async () => {
    if (!canManageInbox || !clearModalConv) {
      setClearModalConv(null);
      return;
    }
    const targetConvId = clearModalConv.id;
    try {
      await clearChat(targetConvId);

      // Invalidate any in-flight historical context fetch
      contextRequestIdRef.current++;

      // Only reset visible thread state if the cleared conversation is still the active conversation
      if (activeConvIdRef.current === targetConvId) {
        setExtraMessages([]);
        setHighlightedMessageId(null);
        setIsViewingHistoryContext(false);
        setSelectedMessageIds([]);
        setIsSelectionMode(false);
        setReplyingTo(null);
        replyingToRef.current = null;
        setIsMessageSearchOpen(false);
        setMessageSearchQuery('');
        setInputText('');
        inputTextRef.current = '';
        clearImage();
      }

      // Delete any saved drafts or failed drafts for this cleared conversation
      conversationDraftsRef.current.delete(targetConvId);
      setConversationFailedDraft(targetConvId, null);

      // Update selectedConv metadata if it matches the cleared conversation
      setSelectedConv((prev) => {
        if (prev && prev.id === targetConvId) {
          return {
            ...prev,
            messages: [],
            lastMessage: '',
            clearedAt: new Date().toISOString(),
          };
        }
        return prev;
      });

      toast.success('Chat history cleared from OrderPilot');
    } catch (err: any) {
      toast.error(err.message || 'Failed to clear chat');
    } finally {
      setClearModalConv(null);
    }
  };

  const handleToggleSelectMessage = (msgId: string) => {
    if (!canManageInbox) return;
    setSelectedMessageIds((prev) =>
      prev.includes(msgId) ? prev.filter((id) => id !== msgId) : [...prev, msgId]
    );
  };

  const handleSelectAllMessages = () => {
    if (!canManageInbox) return;
    if (selectedMessageIds.length === sortedMessages.length) {
      setSelectedMessageIds([]);
    } else {
      setSelectedMessageIds(sortedMessages.map((m) => m.id));
    }
  };

  const handleConfirmBulkDelete = async () => {
    if (!canManageInbox || !activeConv || selectedMessageIds.length === 0) {
      setIsBulkDeleteModalOpen(false);
      setIsSelectionMode(false);
      setSelectedMessageIds([]);
      return;
    }
    try {
      const res = await bulkDeleteMessages({
        conversationId: activeConv.id,
        messageIds: selectedMessageIds,
      });
      toast.success(`Deleted ${res.deleted_count || selectedMessageIds.length} messages`);
      setIsSelectionMode(false);
      setSelectedMessageIds([]);
    } catch (err: any) {
      toast.error(err.message || 'Failed to delete selected messages');
    } finally {
      setIsBulkDeleteModalOpen(false);
    }
  };

  // Render Presence Text
  const renderPresence = () => {
    if (!presenceQuery.data) {
      return activeConv?.customerPhone || '';
    }
    const { presence, last_seen_at } = presenceQuery.data;
    if (presence === 'available') {
      return <span className="font-medium text-success">Online now</span>;
    }
    if (presence === 'composing') {
      return <span className="font-medium text-ink">Typing</span>;
    }
    if (presence === 'recording') {
      return <span className="font-medium text-ink">Recording a voice note</span>;
    }
    if (presence === 'unavailable' && last_seen_at) {
      return <span className="text-ink-muted">Last seen {new Date(last_seen_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</span>;
    }
    return activeConv?.customerPhone ? `${activeConv.customerPhone}${activeConv.area ? ` · ${activeConv.area}` : ''}` : 'WhatsApp';
  };

  // One plain line about who is answering this customer, with the one action that changes it. The other hand-off moves (pause,
  // take over while paused) stay available in the conversation options menu, so no behaviour is lost.
  const handlingLine: { text: string; tone: 'neutral' | 'warning' | 'danger'; action?: { label: string; onClick: () => void } } | null =
    !activeConv
      ? null
      : activeConv.isBlocked
      ? {
          text: 'This contact is blocked. The assistant and staff cannot send messages.',
          tone: 'danger',
          action: canManageInbox ? { label: 'Unblock contact', onClick: () => setBlockModalData({ conv: activeConv, isBlock: false }) } : undefined,
        }
      : {
          text: [
            activeConv.isTest ? 'Test chat: the assistant and the order engine run here without WhatsApp.' : '',
            activeConv.aiStatus === 'needs_attention' ? 'Something went wrong in this chat and it needs a person.' : '',
            isHumanMode
              ? (() => {
                  const quiet = minutesQuiet(activeConv, Date.now());

                  return quiet !== null && quiet >= IDLE_REMINDER_MINUTES
                    ? `You took this chat over ${quiet} minutes ago and have not replied. The assistant takes it back after ${IDLE_RETURN_MINUTES} minutes without a reply from you, or you can hand it back now.`
                    : `You are replying. The assistant will not answer until you hand the chat back, or until ${IDLE_RETURN_MINUTES} minutes pass without a reply from you.`;
                })()
              : isAiPausedMode
              ? 'The assistant is paused. No automatic replies are sent.'
              : 'The assistant is answering this customer.',
          ]
            .filter(Boolean)
            .join(' '),
          tone: activeConv.aiStatus === 'needs_attention' ? 'warning' : 'neutral',
          action: isHumanMode
            ? { label: 'Hand back to assistant', onClick: handleReturnToAi }
            : isAiPausedMode
            ? { label: 'Resume assistant', onClick: handleResumeAi }
            : { label: 'Take over', onClick: handleTakeover },
        };

  const initialsOf = (name?: string | null) =>
    (name || '?')
      .split(' ')
      .filter(Boolean)
      .slice(0, 2)
      .map((n) => n[0])
      .join('')
      .toUpperCase();

  const customerPhone = activeConv?.customerPhone || activeCustomer?.phone || '';

  const menuItemClass = 'flex min-h-11 w-full items-center gap-2 px-3 text-left text-sm text-ink hover:bg-counter sm:min-h-9';

  return (
    <div className="space-y-3">
    {/* The plan lock sits above the inbox at full width (not squeezed into the chat list); it renders nothing while the inbox is open. */}
    <ModuleLockNotice feature="whatsapp_gateway" />
    <div className="relative flex h-[calc(100dvh-88px)] min-h-[400px] overflow-hidden rounded-xl border border-line bg-paper sm:h-[calc(100dvh-116px)] sm:min-h-[500px]" data-testid="inbox">
      {/* Chat list */}
      <section
        aria-label="Chats"
        className={cn(
          'w-full shrink-0 flex-col border-r border-line bg-paper sm:w-80 md:w-[340px]',
          showMobileChat ? 'hidden sm:flex' : 'flex'
        )}
        data-testid="inbox-list"
      >
        <div className="space-y-3 border-b border-line p-4">
          <div className="flex items-center justify-between gap-2">
            <h2 className="flex items-baseline gap-2 text-lg font-semibold text-ink">
              Chats
              <span className="text-sm font-normal tabular-nums text-ink-muted">
                {pagination?.total !== undefined ? pagination.total : conversations.length}
              </span>
            </h2>
            {canManageInbox && (
              <Button
                size="sm"
                variant="outline"
                onClick={handleCreateTest}
                disabled={isCreatingTest}
                title="Create a local test chat to try the assistant, orders and receipts"
              >
                <Plus className="h-4 w-4" aria-hidden="true" />
                <span>New test chat</span>
              </Button>
            )}
          </div>

          <SearchInput
            value={searchInput}
            onChange={(e) => setSearchInput(e.target.value)}
            placeholder="Search chats"
            aria-label="Search chats"
          />

          {/* All five filters stay visible: they wrap onto a second line instead of scrolling out of sight. */}
          <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Chat filters" data-testid="inbox-filters">
            {(['all', 'unread', 'pinned', 'archived', 'blocked'] as ConversationFilter[]).map((f) => {
              const isActive = currentFilter === f;
              return (
                <button
                  key={f}
                  type="button"
                  aria-pressed={isActive}
                  onClick={() => setCurrentFilter(f)}
                  className={cn(
                    'min-h-11 shrink-0 whitespace-nowrap rounded-lg border px-3 text-sm font-medium capitalize transition-colors sm:min-h-9',
                    isActive ? 'border-ink bg-ink text-paper' : 'border-line bg-paper text-ink hover:bg-counter'
                  )}
                >
                  {f}
                </button>
              );
            })}
          </div>
        </div>

        <div className="flex-1 divide-y divide-line overflow-y-auto">
          {isInboxError && conversations.length > 0 && (
            <div className="flex items-center justify-between gap-2 bg-warning-soft px-4 py-2 text-sm text-ink" role="status">
              <span className="min-w-0">Sync issue: Unable to refresh conversations.</span>
              <Button type="button" size="sm" variant="ghost" onClick={() => refetchConversations()}>
                Retry
              </Button>
            </div>
          )}

          {isInboxLoading && conversations.length === 0 ? (
            <div className="flex flex-col items-center justify-center gap-2 p-8 text-center text-sm text-ink-muted" aria-busy="true">
              <Loader2 className="h-5 w-5 animate-spin text-ink-subtle" aria-hidden="true" />
              <p>Loading conversations...</p>
            </div>
          ) : isInboxError && conversations.length === 0 ? (
            <div className="flex flex-col items-center justify-center gap-3 p-8 text-center" role="alert">
              <div className="space-y-1">
                <p className="text-sm font-semibold text-ink">Unable to load conversations.</p>
                <p className="text-sm text-ink-muted">Check the connection, then try again.</p>
              </div>
              <Button size="sm" variant="outline" onClick={() => refetchConversations()}>
                <RefreshCw className="h-4 w-4" aria-hidden="true" />
                <span>Retry</span>
              </Button>
            </div>
          ) : conversations.length === 0 ? (
            <div className="space-y-1 p-8 text-center">
              <p className="text-sm font-semibold text-ink">
                {debouncedSearch ? 'No matching chats' : currentFilter === 'all' ? 'No chats yet' : `No ${currentFilter} chats`}
              </p>
              <p className="text-sm text-ink-muted">
                {debouncedSearch
                  ? `No chats match "${debouncedSearch}".`
                  : currentFilter === 'all'
                  ? 'Chats appear here when a customer messages your WhatsApp number.'
                  : 'Choose All to see every chat.'}
              </p>
              {!debouncedSearch && currentFilter === 'all' && !currentWorkspace.whatsappConnected && (
                <Link to="/settings?tab=whatsapp" className="inline-block pt-2 text-sm font-semibold text-accent hover:underline">
                  Connect WhatsApp
                </Link>
              )}
            </div>
          ) : (
            conversations.map((conv) => {
              const isSelected = conv.id === activeConv?.id;
              const convIsHuman = conv.handlingMode === 'human' || conv.isTakeoverActive;
              const convIsPaused = conv.handlingMode === 'ai_paused' || conv.isAiPaused;
              const hasUnread = conv.unreadCount > 0 || conv.isManuallyUnread;
              const isMenuOpen = openMenuConvId === conv.id;
              // A state is written only when it changes what staff should do.
              const rowState = conv.isBlocked
                ? { text: 'Blocked', tone: 'text-danger' }
                : conv.aiStatus === 'needs_attention'
                ? { text: 'Needs a person', tone: 'text-warning' }
                : convIsHuman
                ? { text: 'You are replying', tone: 'text-ink-muted' }
                : convIsPaused
                ? { text: 'Assistant paused', tone: 'text-ink-muted' }
                : null;

              return (
                <div
                  key={conv.id}
                  className={cn('group relative flex w-full items-start gap-1 pr-2 transition-colors', isSelected ? 'bg-counter' : 'hover:bg-counter')}
                  data-testid="inbox-row"
                >
                  {isSelected && <span className="absolute inset-y-0 left-0 w-1 bg-accent" aria-hidden="true" />}
                  <button
                    type="button"
                    aria-current={isSelected ? 'true' : undefined}
                    onClick={() => {
                      const isNewlyOpened = activeConvId !== conv.id;
                      activeConvIdRef.current = conv.id;
                      contextRequestIdRef.current++;
                      setActiveConvId(conv.id);
                      setSelectedConv(conv);
                      setShowMobileChat(true);
                      setSearchParams({ conversation: conv.id }, { replace: true });
                      if (hasUnread && (isNewlyOpened || manuallyUnreadActiveConvIdRef.current !== conv.id)) {
                        if (isNewlyOpened) {
                          manuallyUnreadActiveConvIdRef.current = null;
                        }
                        markAsRead(conv.id).catch((err) => {
                          console.warn(`[Inbox] markAsRead rejected for conversation ${conv.id}:`, err);
                        });
                      }
                    }}
                    className="min-w-0 flex-1 px-4 py-3 text-left"
                  >
                    <span className="flex items-baseline justify-between gap-3">
                      <span className={cn('flex min-w-0 items-center gap-1.5 text-sm text-ink', hasUnread ? 'font-semibold' : 'font-medium')}>
                        {conv.isPinned && (
                          <>
                            <Pin className="h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true" />
                            <span className="sr-only">Pinned. </span>
                          </>
                        )}
                        <span className="truncate">{conv.customerName}</span>
                        {conv.isTest && <span className="shrink-0 text-xs font-normal text-ink-muted">Test chat</span>}
                      </span>
                      <span className="shrink-0 text-xs tabular-nums text-ink-muted">{conv.lastMessageTime}</span>
                    </span>
                    <span className="mt-0.5 flex items-center justify-between gap-3">
                      <span className="min-w-0 flex-1 truncate text-sm text-ink-muted">{conv.lastMessage}</span>
                      {conv.unreadCount > 0 ? (
                        <span className="min-w-5 shrink-0 rounded-full bg-accent px-1.5 text-center text-xs font-semibold tabular-nums text-accent-on" title="Unread messages">
                          {conv.unreadCount}
                        </span>
                      ) : conv.isManuallyUnread ? (
                        <span className="h-2.5 w-2.5 shrink-0 rounded-full bg-accent" title="Unread" />
                      ) : null}
                    </span>
                    {(rowState || conv.recentOrderNumber) && (
                      <span className="mt-1 flex items-center gap-2 text-xs">
                        {rowState && <span className={cn('font-medium', rowState.tone)}>{rowState.text}</span>}
                        {conv.recentOrderNumber && <span className="tabular-nums text-ink-muted">{conv.recentOrderNumber}</span>}
                      </span>
                    )}
                  </button>

                  <div className="relative mt-2 shrink-0" onClick={(e) => e.stopPropagation()}>
                    <button
                      type="button"
                      onClick={(e) => {
                        e.stopPropagation();
                        setOpenMenuConvId(isMenuOpen ? null : conv.id);
                      }}
                      aria-label={`More options for ${conv.customerName}`}
                      aria-expanded={isMenuOpen}
                      className="flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-paper hover:text-ink sm:h-9 sm:w-9 sm:opacity-0 sm:focus-visible:opacity-100 sm:group-hover:opacity-100"
                      title="More options"
                    >
                      <MoreVertical className="h-4 w-4" aria-hidden="true" />
                    </button>

                    {isMenuOpen && (
                      <div className="absolute right-0 top-11 z-40 w-52 rounded-xl border border-line bg-paper py-1 shadow-raised">
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuConvId(null);
                            handleTogglePin(conv);
                          }}
                          className={menuItemClass}
                        >
                          {conv.isPinned ? <PinOff className="h-4 w-4 text-ink-muted" aria-hidden="true" /> : <Pin className="h-4 w-4 text-ink-muted" aria-hidden="true" />}
                          <span>{conv.isPinned ? 'Unpin chat' : 'Pin chat'}</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuConvId(null);
                            handleToggleReadStatus(conv);
                          }}
                          className={menuItemClass}
                        >
                          {conv.isManuallyUnread || conv.unreadCount > 0 ? <MailCheck className="h-4 w-4 text-ink-muted" aria-hidden="true" /> : <Mail className="h-4 w-4 text-ink-muted" aria-hidden="true" />}
                          <span>{conv.isManuallyUnread || conv.unreadCount > 0 ? 'Mark as read' : 'Mark as unread'}</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuConvId(null);
                            handleToggleArchive(conv);
                          }}
                          className={menuItemClass}
                        >
                          {conv.isArchived ? <ArchiveRestore className="h-4 w-4 text-ink-muted" aria-hidden="true" /> : <Archive className="h-4 w-4 text-ink-muted" aria-hidden="true" />}
                          <span>{conv.isArchived ? 'Unarchive chat' : 'Archive chat'}</span>
                        </button>
                        {canManageInbox && (
                          <>
                            <div className="my-1 border-t border-line" />
                            <button
                              type="button"
                              onClick={() => {
                                setOpenMenuConvId(null);
                                setClearModalConv(conv);
                              }}
                              className={menuItemClass}
                            >
                              <Trash2 className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                              <span>Clear chat history</span>
                            </button>
                            <button
                              type="button"
                              onClick={() => {
                                setOpenMenuConvId(null);
                                setBlockModalData({ conv, isBlock: !conv.isBlocked });
                              }}
                              className={cn(menuItemClass, conv.isBlocked ? 'text-ink' : 'text-danger')}
                            >
                              {conv.isBlocked ? <ShieldCheck className="h-4 w-4 text-ink-muted" aria-hidden="true" /> : <Ban className="h-4 w-4" aria-hidden="true" />}
                              <span>{conv.isBlocked ? 'Unblock contact' : 'Block contact'}</span>
                            </button>
                          </>
                        )}
                      </div>
                    )}
                  </div>
                </div>
              );
            })
          )}
        </div>

        {pagination && pagination.last_page > 1 && (
          <nav className="flex shrink-0 items-center justify-between gap-2 border-t border-line p-3 text-sm text-ink-muted" aria-label="Chat pages">
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => setCurrentPage((p) => Math.max(1, p - 1))}
              disabled={currentPage <= 1 || isInboxFetching}
            >
              <ChevronLeft className="h-4 w-4" aria-hidden="true" />
              <span>Previous</span>
            </Button>
            <span className="tabular-nums">
              Page {pagination.current_page} of {pagination.last_page}
            </span>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => setCurrentPage((p) => Math.min(pagination.last_page, p + 1))}
              disabled={currentPage >= pagination.last_page || isInboxFetching}
            >
              <span>Next</span>
              <ChevronRight className="h-4 w-4" aria-hidden="true" />
            </Button>
          </nav>
        )}
      </section>

      {/* Conversation */}
      <section
        aria-label={activeConv ? `Chat with ${activeConv.customerName}` : 'Chat'}
        className={cn('relative min-w-0 flex-1 flex-col bg-counter', showMobileChat ? 'flex' : 'hidden sm:flex')}
        data-testid="inbox-thread"
      >
        {activeConv ? (
          <>
            <header className="flex shrink-0 items-center justify-between gap-2 border-b border-line bg-paper px-2 py-2 sm:px-4">
              <div className="flex min-w-0 items-center gap-1 sm:gap-3">
                <button
                  type="button"
                  onClick={() => setShowMobileChat(false)}
                  className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink hover:bg-counter sm:hidden"
                  aria-label="Back to chats"
                  title="Back to chats"
                >
                  <ArrowLeft className="h-5 w-5" aria-hidden="true" />
                </button>
                <div className="min-w-0">
                  <h3 className="flex min-w-0 items-center gap-2 text-base font-semibold text-ink">
                    <span className="truncate">{activeConv.customerName}</span>
                    {activeConv.isPinned && (
                      <>
                        <Pin className="h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true" />
                        <span className="sr-only">Pinned</span>
                      </>
                    )}
                  </h3>
                  <p className="truncate text-xs text-ink-muted">
                    {activeConv.customerPhone}
                    {activeConv.area ? ` · ${activeConv.area}` : ''}
                    {activeConv.isTest ? ' · Test chat' : ''}
                  </p>
                </div>
              </div>

              {/* On phones only options and details stay in the header, so the customer name has room; search and select move into
                  the options menu (they stay one tap away). */}
              <div className="flex shrink-0 items-center gap-1" data-testid="inbox-thread-actions">
                <Button
                  size="icon"
                  variant="ghost"
                  onClick={() => setIsMessageSearchOpen((prev) => !prev)}
                  aria-pressed={isMessageSearchOpen}
                  aria-label="Search inside this conversation"
                  title="Search inside this conversation"
                  className={cn('hidden sm:inline-flex', isMessageSearchOpen && 'bg-counter text-ink')}
                >
                  <Search className="h-4 w-4" aria-hidden="true" />
                </Button>

                {canManageInbox && (
                  <Button
                    size="icon"
                    variant="ghost"
                    onClick={() => {
                      setIsSelectionMode((prev) => !prev);
                      setSelectedMessageIds([]);
                    }}
                    aria-pressed={isSelectionMode}
                    aria-label="Select messages to delete"
                    title="Select messages to delete"
                    className={cn('hidden sm:inline-flex', isSelectionMode && 'bg-counter text-ink')}
                  >
                    <CheckSquare className="h-4 w-4" aria-hidden="true" />
                  </Button>
                )}

                <div className="relative" onClick={(e) => e.stopPropagation()}>
                  <Button
                    size="icon"
                    variant="ghost"
                    onClick={(e) => {
                      e.stopPropagation();
                      setIsHeaderMenuOpen((prev) => !prev);
                    }}
                    aria-expanded={isHeaderMenuOpen}
                    aria-label="Conversation options"
                    title="Conversation options"
                  >
                    <MoreVertical className="h-4 w-4" aria-hidden="true" />
                  </Button>

                  {isHeaderMenuOpen && (
                    <div className="absolute right-0 top-12 z-40 w-60 rounded-xl border border-line bg-paper py-1 shadow-raised" data-testid="inbox-thread-menu">
                      {/* Phones: the two header tools that do not fit next to the name */}
                      <div className="sm:hidden" data-testid="inbox-thread-menu-phone-tools">
                        <button
                          type="button"
                          onClick={() => {
                            setIsHeaderMenuOpen(false);
                            setIsMessageSearchOpen((prev) => !prev);
                          }}
                          className={menuItemClass}
                        >
                          <Search className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                          <span>{isMessageSearchOpen ? 'Close message search' : 'Search messages'}</span>
                        </button>
                        {canManageInbox && (
                          <button
                            type="button"
                            onClick={() => {
                              setIsHeaderMenuOpen(false);
                              setIsSelectionMode((prev) => !prev);
                              setSelectedMessageIds([]);
                            }}
                            className={menuItemClass}
                          >
                            <CheckSquare className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                            <span>{isSelectionMode ? 'Stop selecting' : 'Select messages'}</span>
                          </button>
                        )}
                        <div className="my-1 border-t border-line" />
                      </div>
                      {isAiActiveMode && !isBlocked && (
                        <button
                          type="button"
                          onClick={() => {
                            setIsHeaderMenuOpen(false);
                            handlePauseAi();
                          }}
                          className={menuItemClass}
                        >
                          <Pause className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                          <span>Pause assistant</span>
                        </button>
                      )}
                      {isAiPausedMode && !isBlocked && (
                        <button
                          type="button"
                          onClick={() => {
                            setIsHeaderMenuOpen(false);
                            handleTakeover();
                          }}
                          className={menuItemClass}
                        >
                          <UserCheck className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                          <span>Take over</span>
                        </button>
                      )}
                      {!isBlocked && !isHumanMode && <div className="my-1 border-t border-line" />}
                      <button
                        type="button"
                        onClick={() => {
                          setIsHeaderMenuOpen(false);
                          handleTogglePin(activeConv);
                        }}
                        className={menuItemClass}
                      >
                        {activeConv.isPinned ? <PinOff className="h-4 w-4 text-ink-muted" aria-hidden="true" /> : <Pin className="h-4 w-4 text-ink-muted" aria-hidden="true" />}
                        <span>{activeConv.isPinned ? 'Unpin chat' : 'Pin to top'}</span>
                      </button>
                      <button
                        type="button"
                        onClick={() => {
                          setIsHeaderMenuOpen(false);
                          handleToggleReadStatus(activeConv);
                        }}
                        className={menuItemClass}
                      >
                        {activeConv.isManuallyUnread || activeConv.unreadCount > 0 ? <MailCheck className="h-4 w-4 text-ink-muted" aria-hidden="true" /> : <Mail className="h-4 w-4 text-ink-muted" aria-hidden="true" />}
                        <span>{activeConv.isManuallyUnread || activeConv.unreadCount > 0 ? 'Mark as read' : 'Mark as unread'}</span>
                      </button>
                      <button
                        type="button"
                        onClick={() => {
                          setIsHeaderMenuOpen(false);
                          handleToggleArchive(activeConv);
                        }}
                        className={menuItemClass}
                      >
                        {activeConv.isArchived ? <ArchiveRestore className="h-4 w-4 text-ink-muted" aria-hidden="true" /> : <Archive className="h-4 w-4 text-ink-muted" aria-hidden="true" />}
                        <span>{activeConv.isArchived ? 'Unarchive conversation' : 'Archive conversation'}</span>
                      </button>
                      {canManageInbox && (
                        <>
                          <div className="my-1 border-t border-line" />
                          <button
                            type="button"
                            onClick={() => {
                              setIsHeaderMenuOpen(false);
                              setClearModalConv(activeConv);
                            }}
                            className={menuItemClass}
                          >
                            <Trash2 className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                            <span>Clear chat history</span>
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setIsHeaderMenuOpen(false);
                              setBlockModalData({ conv: activeConv, isBlock: !activeConv.isBlocked });
                            }}
                            className={cn(menuItemClass, activeConv.isBlocked ? 'text-ink' : 'text-danger')}
                          >
                            {activeConv.isBlocked ? <ShieldCheck className="h-4 w-4 text-ink-muted" aria-hidden="true" /> : <Ban className="h-4 w-4" aria-hidden="true" />}
                            <span>{activeConv.isBlocked ? 'Unblock contact' : 'Block contact'}</span>
                          </button>
                        </>
                      )}
                    </div>
                  )}
                </div>

                <Button
                  size="icon"
                  variant="ghost"
                  onClick={() => setShowInfoPanel((prev) => !prev)}
                  aria-pressed={showInfoPanel}
                  aria-label="Customer details"
                  title="Customer details"
                  className={cn(showInfoPanel && 'bg-counter text-ink')}
                >
                  <Info className="h-4 w-4" aria-hidden="true" />
                </Button>
              </div>
            </header>

            {/* Who is answering, and the one action that changes it */}
            {handlingLine && (
              <div
                className={cn(
                  'flex shrink-0 flex-wrap items-center justify-between gap-x-3 gap-y-2 border-b border-line px-4 py-2 text-sm',
                  handlingLine.tone === 'danger' ? 'bg-danger-soft text-ink' : handlingLine.tone === 'warning' ? 'bg-warning-soft text-ink' : 'bg-paper text-ink'
                )}
                role="status"
                data-testid="inbox-handling-line"
              >
                <p className="min-w-0 flex-1">{handlingLine.text}</p>
                {handlingLine.action && (
                  <Button
                    type="button"
                    size="sm"
                    variant={handlingLine.tone === 'danger' ? 'outline' : isHumanMode ? 'outline' : 'default'}
                    onClick={handlingLine.action.onClick}
                    data-testid="inbox-handling-action"
                  >
                    {handlingLine.action.label}
                  </Button>
                )}
              </div>
            )}

            {isMessageSearchOpen && (
              <div className="relative shrink-0 border-b border-line bg-paper px-4 py-2">
                <div className="flex items-center gap-2">
                  <label className="sr-only" htmlFor="inbox-message-search">
                    Search this chat
                  </label>
                  <input
                    id="inbox-message-search"
                    ref={messageSearchInputRef}
                    type="text"
                    value={messageSearchQuery}
                    onChange={(e) => setMessageSearchQuery(e.target.value)}
                    placeholder="Search this chat"
                    className="control mt-0 flex-1"
                  />
                  {messageSearchQuery && (
                    <span className="shrink-0 text-sm tabular-nums text-ink-muted" aria-live="polite">
                      {messageSearchResultsQuery.data?.length ?? matchingMessageIds.size} match
                      {(messageSearchResultsQuery.data?.length ?? matchingMessageIds.size) === 1 ? '' : 'es'}
                    </span>
                  )}
                  <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    onClick={() => {
                      setIsMessageSearchOpen(false);
                      setMessageSearchQuery('');
                    }}
                    aria-label="Close search"
                    title="Close search"
                  >
                    <X className="h-4 w-4" aria-hidden="true" />
                  </Button>
                </div>

                {messageSearchQuery.trim().length > 0 && messageSearchResultsQuery.data && messageSearchResultsQuery.data.length > 0 && (
                  <ul className="relative z-30 mt-2 max-h-56 overflow-y-auto rounded-xl border border-line bg-paper py-1 shadow-raised">
                    {messageSearchResultsQuery.data.map((resMsg) => {
                      const isLoaded = sortedMessages.some((m) => m.id === resMsg.id);
                      return (
                        <li key={resMsg.id}>
                          <button
                            type="button"
                            onClick={() => handleJumpToSearchResult(resMsg)}
                            className="flex min-h-11 w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-counter"
                          >
                            <span className="min-w-0 flex-1">
                              <span className="block truncate text-ink">{resMsg.content}</span>
                              <span className="text-xs text-ink-muted">
                                {resMsg.sender === 'customer' ? 'Customer' : 'OrderPilot'} · {resMsg.timestamp}
                              </span>
                            </span>
                            <span className="shrink-0 text-sm font-medium text-accent-strong">{isLoaded ? 'Jump' : 'Load and jump'}</span>
                          </button>
                        </li>
                      );
                    })}
                  </ul>
                )}
              </div>
            )}

            {canManageInbox && isSelectionMode && (
              <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-line bg-paper px-4 py-2 text-sm">
                <div className="flex items-center gap-3 text-ink">
                  <span className="tabular-nums">
                    {selectedMessageIds.length} message(s) selected
                  </span>
                  <Button type="button" size="sm" variant="ghost" onClick={handleSelectAllMessages}>
                    {selectedMessageIds.length === sortedMessages.length ? 'Deselect all' : 'Select all'}
                  </Button>
                </div>
                <div className="flex items-center gap-2">
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => {
                      setIsSelectionMode(false);
                      setSelectedMessageIds([]);
                    }}
                  >
                    Cancel
                  </Button>
                  <Button size="sm" variant="destructive" disabled={selectedMessageIds.length === 0} onClick={() => setIsBulkDeleteModalOpen(true)}>
                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                    <span>Delete selected</span>
                  </Button>
                </div>
              </div>
            )}

            {/* Thread */}
            <div ref={messagesContainerRef} className="flex-1 space-y-2 overflow-y-auto px-3 py-4 sm:px-6" role="log" aria-label="Messages">
              {sortedMessages.length === 0 ? (
                <div className="flex h-full flex-col items-center justify-center space-y-1 p-8 text-center">
                  <p className="text-sm font-semibold text-ink">No messages yet</p>
                  <p className="max-w-xs text-sm text-ink-muted">
                    {activeConv.clearedAt ? 'Chat history was cleared. New messages will appear here.' : 'Messages from this customer will appear here.'}
                  </p>
                </div>
              ) : (
                sortedMessages.map((msg, index) => {
                  const isNew = !seenMessageIdsRef.current.has(msg.id);
                  const isMatch = matchingMessageIds.has(msg.id);
                  const isSelected = selectedMessageIds.includes(msg.id);
                  const day = messageDayLabel(msg.createdAt);
                  const previousDay = index > 0 ? messageDayLabel(sortedMessages[index - 1].createdAt) : null;
                  const dayHeading =
                    day && day !== previousDay ? (
                      <p className="py-2 text-center text-xs font-medium text-ink-muted" data-testid="inbox-day">
                        {day}
                      </p>
                    ) : null;
                  const selectToggle = canManageInbox && isSelectionMode && (
                    <button
                      type="button"
                      onClick={() => handleToggleSelectMessage(msg.id)}
                      aria-pressed={isSelected}
                      aria-label={isSelected ? 'Deselect message' : 'Select message'}
                      className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink-muted hover:bg-paper"
                    >
                      {isSelected ? <CheckSquare className="h-5 w-5 text-accent" aria-hidden="true" /> : <Square className="h-5 w-5" aria-hidden="true" />}
                    </button>
                  );

                  if (msg.isSystemEvent || msg.messageType === 'system_event') {
                    return (
                      <div key={msg.id}>
                        {dayHeading}
                        <div className={cn('flex items-center justify-center gap-2 py-1', isNew && 'message-rise-in')}>
                          {selectToggle}
                          <p className="text-center text-xs text-ink-muted">
                            {msg.content} <span className="tabular-nums">· {msg.timestamp}</span>
                          </p>
                        </div>
                      </div>
                    );
                  }

                  if (msg.sender === 'system' || msg.isSystemAlert) {
                    return (
                      <div key={msg.id}>
                        {dayHeading}
                        <div className={cn('flex items-start justify-center gap-2 py-1', isNew && 'message-rise-in')}>
                          {selectToggle}
                          <div className="group/sys relative w-full max-w-md rounded-xl border border-warning/30 bg-warning-soft p-3 text-sm text-ink" role="note">
                            <p className="font-semibold">{msg.senderName || 'System alert'}</p>
                            <p className="whitespace-pre-line leading-relaxed">{msg.content}</p>
                            <div className="mt-1 flex items-center justify-end gap-2 text-xs text-ink-muted">
                              <span className="tabular-nums">{msg.timestamp}</span>
                              <button
                                type="button"
                                onClick={() => handleCopyMessage(msg)}
                                className="rounded px-1 font-medium text-ink-muted hover:text-ink"
                                title="Copy text"
                                aria-label="Copy text"
                                data-compact=""
                              >
                                {copiedMessageId === msg.id ? 'Copied' : 'Copy'}
                              </button>
                            </div>
                          </div>
                        </div>
                      </div>
                    );
                  }

                  const isOutbound = msg.sender !== 'customer';
                  const author = messageAuthor(msg);
                  const hasMedia =
                    msg.mediaUrl ||
                    (msg.content &&
                      (msg.content.startsWith('http') || msg.content.startsWith('/storage/')) &&
                      /\.(jpeg|jpg|gif|png|webp)($|\?)/i.test(msg.content));
                  const mediaSrc = msg.mediaUrl || msg.content;

                  return (
                    <div key={msg.id}>
                      {dayHeading}
                      <div
                        id={`chat-msg-${msg.id}`}
                        className={cn('group flex items-end gap-2', isOutbound ? 'justify-end' : 'justify-start', isNew && 'message-rise-in')}
                        data-testid="inbox-message"
                        data-side={msg.sender === 'customer' ? 'customer' : msg.sender === 'operator' ? 'staff' : 'assistant'}
                      >
                        {!isOutbound && selectToggle}

                        <div
                          className={cn(
                            'group/bubble relative max-w-[85%] rounded-xl px-3.5 py-2 text-sm text-ink sm:max-w-md',
                            (isMatch || highlightedMessageId === msg.id) && 'ring-2 ring-warning ring-offset-2 ring-offset-counter',
                            isSelected && 'ring-2 ring-accent ring-offset-2 ring-offset-counter',
                            msg.sender === 'customer'
                              ? 'rounded-bl-sm border border-line bg-paper'
                              : msg.sender === 'operator'
                              ? 'rounded-br-sm bg-accent-soft'
                              : 'rounded-br-sm border border-line bg-counter'
                          )}
                        >
                          <span className="sr-only">{author.spoken}: </span>
                          {isOutbound && (
                            <span className="mb-0.5 block text-xs font-medium text-ink-muted" aria-hidden="true">
                              {author.visible}
                            </span>
                          )}

                          {msg.messageType === 'audio' || msg.mediaUrl?.includes('/voice_notes/') || msg.mediaUrl?.startsWith('data:audio') ? (
                            <div className="my-1 min-w-[220px] space-y-1.5">
                              <p className="flex items-center gap-1.5 text-sm font-medium text-ink">
                                <Mic className="h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true" />
                                Voice note
                              </p>
                              {msg.mediaUrl ? (
                                <SecureAudioPlayer mediaUrl={msg.mediaUrl} conversationId={activeConvId} />
                              ) : (
                                <span className="block text-xs text-ink-muted">Voice message received</span>
                              )}
                            </div>
                          ) : msg.messageType === 'document' || /\.(pdf|doc|docx|xls|xlsx|csv|txt)($|\?)/i.test(msg.mediaUrl || '') ? (
                            <div className="my-1 max-w-xs space-y-2">
                              <p className="flex items-center gap-2 text-sm font-medium text-ink">
                                <FileText className="h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true" />
                                <span className="truncate">{msg.content || 'Attached document'}</span>
                              </p>
                              {msg.mediaUrl && (
                                <SecureDocumentLink
                                  mediaUrl={msg.mediaUrl}
                                  fileName={msg.fileName || msg.content || 'Attached document'}
                                  conversationId={activeConvId}
                                />
                              )}
                            </div>
                          ) : hasMedia ? (
                            <div className="my-1 max-w-xs overflow-hidden rounded-lg border border-line bg-paper">
                              <SecureImagePreview mediaUrl={mediaSrc} alt="Attachment" conversationId={activeConvId} />
                              {msg.content && msg.mediaUrl && <p className="border-t border-line p-2 text-sm leading-relaxed whitespace-pre-line">{msg.content}</p>}
                            </div>
                          ) : (
                            <p className="whitespace-pre-line leading-relaxed">{msg.content}</p>
                          )}

                          <div className="mt-1 flex items-center justify-end gap-2 text-xs text-ink-muted">
                            <button
                              type="button"
                              onClick={() => handleCopyMessage(msg)}
                              className="-my-3.5 inline-flex min-h-11 min-w-11 items-center justify-center rounded px-1 font-medium hover:text-ink sm:my-0 sm:min-h-0 sm:min-w-0 sm:opacity-0 sm:focus-visible:opacity-100 sm:group-hover/bubble:opacity-100"
                              title="Copy text"
                              aria-label="Copy text"
                              data-compact=""
                            >
                              {copiedMessageId === msg.id ? 'Copied' : 'Copy'}
                            </button>
                            <span className="tabular-nums">{msg.timestamp}</span>
                            {isOutbound && <MessageStatusIcon status={msg.status} />}
                          </div>
                        </div>

                        {isOutbound && selectToggle}
                      </div>
                    </div>
                  );
                })
              )}
              <div ref={messagesEndRef} />

              {isViewingHistoryContext && (
                <div className="pointer-events-auto sticky bottom-2 z-20 flex justify-center">
                  <Button
                    type="button"
                    size="sm"
                    onClick={() => {
                      setIsViewingHistoryContext(false);
                      setExtraMessages([]);
                      scrollToBottom(true);
                    }}
                    className="shadow-raised"
                  >
                    <ArrowDown className="h-4 w-4" aria-hidden="true" />
                    <span>Back to the latest messages</span>
                  </Button>
                </div>
              )}
            </div>

            {/* Composer, pinned to the bottom */}
            <div className="shrink-0 border-t border-line bg-paper" style={{ paddingBottom: 'env(safe-area-inset-bottom)' }} data-testid="inbox-composer">
              {activeFailedDraft && (
                <div
                  role="region"
                  aria-label="Failed message recovery"
                  className="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-warning-soft px-4 py-2 text-sm"
                >
                  <p className="min-w-0 flex-1 truncate text-ink">
                    Not sent: <span className="text-ink-muted">"{activeFailedDraft.text || (activeFailedDraft.image ? activeFailedDraft.image.name : 'Attachment')}"</span>
                  </p>
                  <div className="flex shrink-0 items-center gap-1">
                    <Button type="button" size="sm" variant="outline" onClick={handleRestoreFailedDraft}>
                      Restore failed message
                    </Button>
                    <Button type="button" size="icon" variant="ghost" onClick={handleDismissFailedDraft} aria-label="Dismiss failed message">
                      <X className="h-4 w-4" aria-hidden="true" />
                    </Button>
                  </div>
                </div>
              )}

              {imagePreviewUrl && activeConv.isTest && (
                <div className="flex items-center justify-between gap-2 border-b border-line px-4 py-2">
                  <div className="flex min-w-0 items-center gap-2">
                    <img src={imagePreviewUrl} alt="Preview" className="h-10 w-10 rounded-lg border border-line object-cover" />
                    <div className="min-w-0 text-sm">
                      <span className="block max-w-xs truncate font-medium text-ink">{selectedImage?.name}</span>
                      <span className="text-xs text-ink-muted">Test chat attachment</span>
                    </div>
                  </div>
                  <Button type="button" size="icon" variant="ghost" onClick={clearImage} aria-label="Remove attachment">
                    <X className="h-4 w-4" aria-hidden="true" />
                  </Button>
                </div>
              )}

              <form onSubmit={handleSend} className="flex items-center gap-2 p-3">
                {activeConv.isTest && !isBlocked && (
                  <>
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
                      size="icon"
                      onClick={() => fileInputRef.current?.click()}
                      aria-label="Attach an image (test chat)"
                      title="Test chat: attach a payment receipt or image"
                    >
                      <Paperclip className="h-4 w-4" aria-hidden="true" />
                    </Button>
                  </>
                )}

                <label className="sr-only" htmlFor="inbox-composer-input">
                  Reply to {activeConv.customerName}
                </label>
                <input
                  id="inbox-composer-input"
                  ref={textInputRef}
                  type="text"
                  value={inputText}
                  disabled={isBlocked || (!isHumanMode && !activeConv.isTest)}
                  onChange={(e) => {
                    if (e.target.value !== inputTextRef.current) {
                      conversationClientMessageIdRef.current.delete(activeConv?.id || '');
                    }
                    inputTextRef.current = e.target.value;
                    setInputText(e.target.value);
                  }}
                  placeholder={
                    isBlocked
                      ? 'This contact is blocked'
                      : !isHumanMode && !activeConv.isTest
                      ? isAiPausedMode
                        ? 'The assistant is paused. Take over to reply'
                        : 'Take over to reply'
                      : isHumanMode
                      ? 'Type a reply'
                      : 'Simulate customer message (for example: Mujhe 2 burgers chahiye)'
                  }
                  className="control mt-0 h-11 flex-1 disabled:cursor-not-allowed disabled:bg-counter disabled:text-ink-subtle"
                />
                <Button
                  type="submit"
                  disabled={
                    isBlocked ||
                    (!isHumanMode && !activeConv.isTest) ||
                    (!inputText.trim() && !selectedImage) ||
                    (activeConv ? pendingSendConvIds.has(activeConv.id) : false)
                  }
                  className="h-11 shrink-0 sm:h-11"
                  data-testid="inbox-send"
                >
                  <Send className="h-4 w-4" aria-hidden="true" />
                  <span>{activeConv.isTest && !isHumanMode ? 'Simulate' : 'Send'}</span>
                </Button>
              </form>
            </div>
          </>
        ) : hasTargetParam ? (
          <div className="flex h-full flex-col items-center justify-center space-y-3 p-8 text-center">
            <div className="max-w-sm space-y-1">
              <p className="text-sm font-semibold text-ink">No chat found</p>
              <p className="text-sm text-ink-muted">There is no WhatsApp conversation with this contact in this workspace yet.</p>
            </div>
            <Button
              variant="outline"
              onClick={() => {
                const fallbackId = conversations[0]?.id || '';
                setActiveConvId(fallbackId);
                if (fallbackId) {
                  setSearchParams({ conversation: fallbackId }, { replace: true });
                } else {
                  setSearchParams({}, { replace: true });
                }
              }}
            >
              View recent chats
            </Button>
          </div>
        ) : (
          <div className="flex h-full items-center justify-center p-8 text-center text-sm text-ink-muted">{conversations.length > 0 ? 'Choose a chat to read and reply.' : null}</div>
        )}
      </section>

      {/* Customer details: a side panel on large screens, a full sheet on phones */}
      {showInfoPanel && (
        <aside
          aria-label="Customer details"
          className="fixed inset-0 z-30 flex w-full shrink-0 flex-col overflow-y-auto border-l border-line bg-paper lg:relative lg:inset-auto lg:w-[340px]"
          data-testid="inbox-customer-panel"
        >
          <div className="sticky top-0 z-10 flex items-center justify-between gap-2 border-b border-line bg-paper px-4 py-2">
            <h3 className="text-base font-semibold text-ink">Customer details</h3>
            <Button type="button" size="icon" variant="ghost" onClick={() => setShowInfoPanel(false)} aria-label="Close customer details" title="Close panel">
              <X className="h-5 w-5" aria-hidden="true" />
            </Button>
          </div>

          <div className="space-y-5 p-4">
            <section className="space-y-3">
              <div className="flex items-center gap-3">
                {profilePictureQuery.data?.profile_picture_url ? (
                  <img
                    src={profilePictureQuery.data.profile_picture_url}
                    alt={activeConv?.customerName || 'Customer'}
                    className="h-12 w-12 shrink-0 rounded-full border border-line object-cover"
                  />
                ) : (
                  <span className="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-counter text-sm font-semibold text-ink" aria-hidden="true">
                    {initialsOf(activeConv?.customerName || activeCustomer?.name)}
                  </span>
                )}
                <div className="min-w-0">
                  <p className="truncate font-semibold text-ink">{activeConv?.customerName || activeCustomer?.name || 'Customer'}</p>
                  <p className="text-sm tabular-nums text-ink-muted">{customerPhone}</p>
                  {/* Only a real presence state: the fallback repeats the phone number just above. */}
                  {presenceQuery.data &&
                    (['available', 'composing', 'recording'].includes(presenceQuery.data.presence) ||
                      (presenceQuery.data.presence === 'unavailable' && presenceQuery.data.last_seen_at)) && <p className="text-sm">{renderPresence()}</p>}
                </div>
              </div>
              {customerPhone && (
                <div className="flex flex-wrap gap-2">
                  <Button asChild variant="outline" size="sm">
                    <a href={`tel:${customerPhone.replace(/\s/g, '')}`}>
                      <Phone className="h-4 w-4" aria-hidden="true" />
                      Call
                    </a>
                  </Button>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => {
                      navigator.clipboard
                        ?.writeText(customerPhone)
                        .then(() => toast.success('Number copied'))
                        .catch(() => toast.error('Could not copy the number'));
                    }}
                  >
                    <Copy className="h-4 w-4" aria-hidden="true" />
                    Copy number
                  </Button>
                </div>
              )}
            </section>

            {activeCustomer && (
              <dl className="grid grid-cols-2 gap-3 border-y border-line py-3">
                <div>
                  <dt className="text-sm text-ink-muted">Total spent</dt>
                  <dd className="font-semibold tabular-nums text-ink">{formatPKR(activeCustomer.totalSpent)}</dd>
                </div>
                <div>
                  <dt className="text-sm text-ink-muted">{config.terminology.operationsLabel}</dt>
                  <dd className="font-semibold tabular-nums text-ink">{activeCustomer.totalOrders}</dd>
                </div>
              </dl>
            )}

            <section className="space-y-2" aria-label="Order in progress">
              <h4 className="text-sm font-semibold text-ink">Order in progress</h4>
              <ActiveOrderReceiptCard
                order={activeOrderQuery.data?.order || null}
                isLoading={activeOrderQuery.isLoading}
                onViewOrder={(orderId) => openOrderDetail(orderId)}
              />
            </section>

            {activeCustomer &&
              customerAdapter.renderInboxContext({
                customer: activeCustomer,
                // The order-in-progress card above already shows the active order: do not repeat it below.
                conversation: activeConv ? (activeOrderQuery.data?.order ? { ...activeConv, recentOrderNumber: undefined } : activeConv) : undefined,
                openOrderDetail,
                openBookingDetail,
                openAppointmentDetail,
                openInquiryDetail,
              })}
          </div>
        </aside>
      )}

      <ConfirmModal
        isOpen={Boolean(canManageInbox && clearModalConv)}
        onClose={() => setClearModalConv(null)}
        onConfirm={handleConfirmClearChat}
        title="Clear chat history?"
        description="This clears earlier messages from your OrderPilot inbox. New messages from this contact start a fresh conversation. It does not delete anything on the customer's WhatsApp."
        confirmText="Clear history"
        variant="danger"
      />

      <ConfirmModal
        isOpen={Boolean(canManageInbox && blockModalData)}
        onClose={() => setBlockModalData(null)}
        onConfirm={handleConfirmBlock}
        title={blockModalData?.isBlock ? `Block ${blockModalData.conv.customerName}?` : `Unblock ${blockModalData?.conv.customerName}?`}
        description={
          blockModalData?.isBlock
            ? 'The assistant stops replying and staff cannot send messages to this contact.'
            : 'The assistant and staff can message this contact again.'
        }
        confirmText={blockModalData?.isBlock ? 'Block contact' : 'Unblock contact'}
        variant={blockModalData?.isBlock ? 'danger' : 'primary'}
      />

      <ConfirmModal
        isOpen={Boolean(canManageInbox && isBulkDeleteModalOpen)}
        onClose={() => setIsBulkDeleteModalOpen(false)}
        onConfirm={handleConfirmBulkDelete}
        title="Delete selected messages?"
        description={`This hides ${selectedMessageIds.length} selected message(s) from your OrderPilot inbox. It does not delete them from the customer's WhatsApp.`}
        confirmText="Delete messages"
        variant="danger"
      />
    </div>
    </div>
  );
}
