import { useState, useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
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
    polling: true,
    filter: currentFilter,
    page: currentPage,
    perPage: 20,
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
      return <span className="text-emerald-600 font-semibold flex items-center gap-1">● Online</span>;
    }
    if (presence === 'composing') {
      return <span className="text-emerald-600 font-semibold italic animate-pulse">Typing...</span>;
    }
    if (presence === 'recording') {
      return <span className="text-emerald-600 font-semibold italic animate-pulse">Recording audio...</span>;
    }
    if (presence === 'unavailable' && last_seen_at) {
      return <span className="text-slate-400">Last seen {new Date(last_seen_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</span>;
    }
    return activeConv?.customerPhone ? `${activeConv.customerPhone} ${activeConv.area ? `• ${activeConv.area}` : ''}` : 'WhatsApp';
  };

  return (
    <div className="h-[calc(100vh-108px)] flex rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden relative">
      {/* LEFT PANEL (320px): Conversation List */}
      <div
        className={cn(
          'w-full sm:w-80 md:w-[320px] border-r border-slate-200/80 flex flex-col shrink-0 bg-slate-50/50',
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
              {canManageInbox && (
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
              )}
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200/60 shrink-0">
                {pagination?.total !== undefined ? pagination.total : conversations.length}
              </span>
            </div>
          </div>

          <SearchInput
            value={searchInput}
            onChange={(e) => setSearchInput(e.target.value)}
            placeholder="Search conversations..."
            className="h-9 text-xs"
          />

          {/* Filter Tabs Bar */}
          <div className="flex items-center gap-1 overflow-x-auto pb-0.5 scrollbar-none text-[11px]">
            {(['all', 'unread', 'pinned', 'archived', 'blocked'] as ConversationFilter[]).map(
              (f) => {
                const isActive = currentFilter === f;
                return (
                  <button
                    key={f}
                    type="button"
                    onClick={() => setCurrentFilter(f)}
                    className={cn(
                      'px-2.5 py-1 rounded-lg font-semibold capitalize transition-colors whitespace-nowrap',
                      isActive
                        ? 'bg-[#16A34A] text-white shadow-xs'
                        : 'bg-slate-100 text-slate-600 hover:bg-slate-200/70'
                    )}
                  >
                    {f}
                  </button>
                );
              }
            )}
          </div>
        </div>

        {/* Conversation items */}
        <div className="flex-1 overflow-y-auto divide-y divide-slate-100">
          {/* Background Polling / Sync Error Banner when conversations are already cached */}
          {isInboxError && conversations.length > 0 && (
            <div className="px-3 py-2 bg-amber-50 border-b border-amber-200/60 flex items-center justify-between gap-2 text-xs text-amber-800">
              <div className="flex items-center gap-1.5 min-w-0">
                <AlertCircle className="w-3.5 h-3.5 text-amber-600 shrink-0" />
                <span className="truncate text-[11px]">Sync issue: Unable to refresh conversations.</span>
              </div>
              <button
                type="button"
                onClick={() => refetchConversations()}
                className="text-[11px] font-semibold text-amber-900 underline hover:no-underline shrink-0"
              >
                Retry
              </button>
            </div>
          )}

          {/* Initial Loading State */}
          {isInboxLoading && conversations.length === 0 ? (
            <div className="p-8 text-center text-xs text-slate-400 space-y-2 flex flex-col items-center justify-center">
              <Loader2 className="w-6 h-6 animate-spin text-[#16A34A]" />
              <p className="font-semibold text-slate-600">Loading conversations...</p>
            </div>
          ) : isInboxError && conversations.length === 0 ? (
            /* API Failure without Cached Data */
            <div className="p-8 text-center text-xs text-slate-400 space-y-3 flex flex-col items-center justify-center">
              <AlertCircle className="w-8 h-8 text-amber-500 mx-auto" />
              <div className="space-y-1">
                <p className="font-semibold text-slate-700 text-sm">Unable to load conversations.</p>
                <p className="text-[11px] text-slate-500">Please check your connection and try again.</p>
              </div>
              <Button
                size="sm"
                variant="outline"
                onClick={() => refetchConversations()}
                className="h-8 px-3 text-xs font-semibold gap-1.5 rounded-lg border-slate-200 hover:bg-slate-50 text-slate-700"
              >
                <RefreshCw className="w-3.5 h-3.5" />
                <span>Retry</span>
              </Button>
            </div>
          ) : conversations.length === 0 ? (
            /* Successful Empty Response */
            <div className="p-8 text-center text-xs text-slate-400 space-y-1">
              <MessageSquare className="w-6 h-6 mx-auto text-slate-300 mb-1" />
              <p className="font-semibold text-slate-600">
                {debouncedSearch ? 'No matching conversations' : `No ${currentFilter} conversations`}
              </p>
              <p className="text-[11px]">
                {debouncedSearch
                  ? `No conversations match "${debouncedSearch}".`
                  : currentFilter === 'all'
                  ? 'No conversations found.'
                  : `Switch filters to view all conversations.`}
              </p>
            </div>
          ) : (
            conversations.map((conv) => {
              const isSelected = conv.id === activeConv?.id;
              const convIsHuman = conv.handlingMode === 'human' || conv.isTakeoverActive;
              const convIsPaused = conv.handlingMode === 'ai_paused' || conv.isAiPaused;
              const hasUnread = conv.unreadCount > 0 || conv.isManuallyUnread;
              const isMenuOpen = openMenuConvId === conv.id;

              return (
                <div
                  key={conv.id}
                  className={cn(
                    'group relative w-full text-left transition-colors flex items-start gap-3 p-3.5',
                    isSelected
                      ? 'bg-white shadow-xs border-l-4 border-l-[#16A34A]'
                      : 'hover:bg-slate-100/70'
                  )}
                >
                  <button
                    type="button"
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
                    className="flex-1 flex items-start gap-3 min-w-0 text-left"
                  >
                    {/* Avatar */}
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
                          conv.isBlocked
                            ? 'bg-rose-500'
                            : convIsHuman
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
                          {conv.isPinned && (
                            <Pin className="w-3 h-3 text-amber-500 fill-amber-500 shrink-0" />
                          )}
                          <span className="truncate">{conv.customerName}</span>
                          {conv.isTest && (
                            <span className="text-[9px] font-bold px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 border border-amber-300">
                              TEST
                            </span>
                          )}
                          {conv.isBlocked && (
                            <span className="text-[9px] font-bold px-1.5 py-0.2 rounded bg-rose-100 text-rose-700 border border-rose-300">
                              BLOCKED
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
                        {/* Unread Count Badge / Dot */}
                        {conv.unreadCount > 0 ? (
                          <span className="px-1.5 py-0.2 rounded-full bg-[#16A34A] text-white text-[10px] font-bold shrink-0">
                            {conv.unreadCount}
                          </span>
                        ) : conv.isManuallyUnread ? (
                          <span className="w-2.5 h-2.5 rounded-full bg-[#16A34A] shrink-0" title="Unread" />
                        ) : null}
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
                            conv.isBlocked
                              ? 'bg-rose-50 text-rose-700 border border-rose-200'
                              : convIsHuman
                              ? 'bg-status-warning-bg text-status-warning-text'
                              : convIsPaused
                              ? 'bg-slate-100 text-slate-700 border border-slate-300'
                              : 'bg-brand-primary-light text-brand-primary-hover'
                          )}
                        >
                          {conv.isBlocked
                            ? 'Blocked'
                            : convIsHuman
                            ? 'Operator'
                            : convIsPaused
                            ? 'AI Paused'
                            : 'AI Handled'}
                        </span>
                        {conv.recentOrderNumber && (
                          <span className="text-[10px] font-mono text-brand-muted">
                            {conv.recentOrderNumber}
                          </span>
                        )}
                      </div>
                    </div>
                  </button>

                  {/* 3-Dot Row Action Button */}
                  <div className="relative shrink-0" onClick={(e) => e.stopPropagation()}>
                    <button
                      type="button"
                      onClick={(e) => {
                        e.stopPropagation();
                        setOpenMenuConvId(isMenuOpen ? null : conv.id);
                      }}
                      className="p-1 rounded-md text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 opacity-0 group-hover:opacity-100 transition-opacity"
                      title="More options"
                    >
                      <MoreVertical className="w-4 h-4" />
                    </button>

                    {isMenuOpen && (
                      <div className="absolute right-0 top-7 z-40 w-44 bg-white rounded-xl shadow-lg border border-slate-200 py-1 text-xs animate-in fade-in zoom-in-95 duration-100">
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuConvId(null);
                            handleTogglePin(conv);
                          }}
                          className="w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                        >
                          {conv.isPinned ? (
                            <>
                              <PinOff className="w-3.5 h-3.5 text-amber-600" />
                              <span>Unpin Chat</span>
                            </>
                          ) : (
                            <>
                              <Pin className="w-3.5 h-3.5 text-amber-600" />
                              <span>Pin Chat</span>
                            </>
                          )}
                        </button>

                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuConvId(null);
                            handleToggleReadStatus(conv);
                          }}
                          className="w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                        >
                          {conv.isManuallyUnread || conv.unreadCount > 0 ? (
                            <>
                              <MailCheck className="w-3.5 h-3.5 text-blue-600" />
                              <span>Mark as Read</span>
                            </>
                          ) : (
                            <>
                              <Mail className="w-3.5 h-3.5 text-blue-600" />
                              <span>Mark as Unread</span>
                            </>
                          )}
                        </button>

                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuConvId(null);
                            handleToggleArchive(conv);
                          }}
                          className="w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                        >
                          {conv.isArchived ? (
                            <>
                              <ArchiveRestore className="w-3.5 h-3.5 text-indigo-600" />
                              <span>Unarchive Chat</span>
                            </>
                          ) : (
                            <>
                              <Archive className="w-3.5 h-3.5 text-indigo-600" />
                              <span>Archive Chat</span>
                            </>
                          )}
                        </button>

                        {canManageInbox && (
                          <>
                            <div className="my-1 border-t border-slate-100" />

                            <button
                              type="button"
                              onClick={() => {
                                setOpenMenuConvId(null);
                                setClearModalConv(conv);
                              }}
                              className="w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                            >
                              <Trash2 className="w-3.5 h-3.5 text-slate-500" />
                              <span>Clear Chat History</span>
                            </button>

                            <button
                              type="button"
                              onClick={() => {
                                setOpenMenuConvId(null);
                                setBlockModalData({
                                  conv,
                                  isBlock: !conv.isBlocked,
                                });
                              }}
                              className={cn(
                                'w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2',
                                conv.isBlocked ? 'text-emerald-700' : 'text-rose-700'
                              )}
                            >
                              {conv.isBlocked ? (
                                <>
                                  <ShieldCheck className="w-3.5 h-3.5 text-emerald-600" />
                                  <span>Unblock Contact</span>
                                </>
                              ) : (
                                <>
                                  <Ban className="w-3.5 h-3.5 text-rose-600" />
                                  <span>Block Contact</span>
                                </>
                              )}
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

        {/* Pagination Controls Toolbar */}
        {pagination && pagination.last_page > 1 && (
          <div className="p-2.5 border-t border-slate-200/80 bg-white flex items-center justify-between text-xs text-slate-600 shrink-0">
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => setCurrentPage((p) => Math.max(1, p - 1))}
              disabled={currentPage <= 1 || isInboxFetching}
              className="h-7 px-2 text-xs flex items-center gap-1 rounded-lg"
            >
              <ChevronLeft className="w-3.5 h-3.5" />
              <span>Prev</span>
            </Button>
            <span className="text-[11px] font-medium text-slate-500">
              Page {pagination.current_page} of {pagination.last_page}
            </span>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => setCurrentPage((p) => Math.min(pagination.last_page, p + 1))}
              disabled={currentPage >= pagination.last_page || isInboxFetching}
              className="h-7 px-2 text-xs flex items-center gap-1 rounded-lg"
            >
              <span>Next</span>
              <ChevronRight className="w-3.5 h-3.5" />
            </Button>
          </div>
        )}
      </div>

      {/* MIDDLE PANEL (Fluid): WhatsApp Chat Thread */}
      <div
        className={cn(
          'flex-1 flex flex-col min-w-0 bg-[#F0F2F5]/60 relative',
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

                {/* Customer Initials / Test Avatar */}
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
                    {activeConv.isPinned && (
                      <Pin className="w-3.5 h-3.5 text-amber-500 fill-amber-500 shrink-0" />
                    )}
                    {activeConv.isTest && (
                      <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 border border-amber-300 flex items-center gap-1 shrink-0">
                        <FlaskConical className="w-3 h-3 text-amber-600" />
                        TEST MODE
                      </span>
                    )}
                    {activeConv.isBlocked && (
                      <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-rose-100 text-rose-800 border border-rose-300 flex items-center gap-1 shrink-0">
                        <Ban className="w-3 h-3 text-rose-600" />
                        BLOCKED
                      </span>
                    )}
                    {activeConv.aiStatus === 'needs_attention' && (
                      <span className="text-[10px] font-bold px-2 py-0.5 rounded bg-red-100 text-red-700 border border-red-200 shrink-0">
                        Attention Required
                      </span>
                    )}
                  </h3>
                  <div className="text-[11px] text-slate-400 truncate">
                    {activeConv.customerPhone}
                    {activeConv.area ? ` • ${activeConv.area}` : ''}
                  </div>
                </div>
              </div>

              {/* Top Header Actions (Search, Multi-Select, AI Controls, More Menu, Info) */}
              <div className="flex items-center gap-1 sm:gap-1.5">
                {/* Message Search Toggle */}
                <Button
                  size="sm"
                  variant={isMessageSearchOpen ? 'default' : 'ghost'}
                  onClick={() => setIsMessageSearchOpen((prev) => !prev)}
                  className={cn(
                    'h-8 w-8 p-0 rounded-lg',
                    isMessageSearchOpen ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'
                  )}
                  title="Search inside this conversation"
                >
                  <Search className="w-4 h-4" />
                </Button>

                {/* Multi-Select Toggle */}
                {canManageInbox && (
                  <Button
                    size="sm"
                    variant={isSelectionMode ? 'default' : 'ghost'}
                    onClick={() => {
                      setIsSelectionMode((prev) => !prev);
                      setSelectedMessageIds([]);
                    }}
                    className={cn(
                      'h-8 w-8 p-0 rounded-lg',
                      isSelectionMode ? 'bg-[#16A34A] text-white' : 'text-slate-600 hover:bg-slate-100'
                    )}
                    title="Select messages to delete"
                  >
                    <CheckSquare className="w-4 h-4" />
                  </Button>
                )}

                {/* AI Handling Controls */}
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
                      <span className="hidden md:inline">Take Over</span>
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
                      <span className="hidden md:inline">Take Over</span>
                    </Button>
                    <Button
                      size="sm"
                      onClick={handleResumeAi}
                      className="h-8 px-2.5 text-xs font-semibold bg-[#16A34A] hover:bg-[#15803D] text-white rounded-lg"
                      title="Resume AI autonomous handling"
                    >
                      <Play className="w-3.5 h-3.5 mr-1" />
                      <span className="hidden md:inline">Resume AI</span>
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
                    <span className="hidden md:inline">Return to AI</span>
                  </Button>
                )}

                {/* Header 3-Dot Dropdown Menu */}
                <div className="relative" onClick={(e) => e.stopPropagation()}>
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={(e) => {
                      e.stopPropagation();
                      setIsHeaderMenuOpen((prev) => !prev);
                    }}
                    className="h-8 w-8 p-0 rounded-lg text-slate-600 hover:bg-slate-100"
                    title="Conversation options"
                  >
                    <MoreVertical className="w-4 h-4" />
                  </Button>

                  {isHeaderMenuOpen && (
                    <div className="absolute right-0 top-9 z-40 w-48 bg-white rounded-xl shadow-lg border border-slate-200 py-1 text-xs animate-in fade-in zoom-in-95 duration-100">
                      <button
                        type="button"
                        onClick={() => {
                          setIsHeaderMenuOpen(false);
                          handleTogglePin(activeConv);
                        }}
                        className="w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                      >
                        {activeConv.isPinned ? (
                          <>
                            <PinOff className="w-3.5 h-3.5 text-amber-600" />
                            <span>Unpin Conversation</span>
                          </>
                        ) : (
                          <>
                            <Pin className="w-3.5 h-3.5 text-amber-600" />
                            <span>Pin to Top</span>
                          </>
                        )}
                      </button>

                      <button
                        type="button"
                        onClick={() => {
                          setIsHeaderMenuOpen(false);
                          handleToggleReadStatus(activeConv);
                        }}
                        className="w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                      >
                        {activeConv.isManuallyUnread || activeConv.unreadCount > 0 ? (
                          <>
                            <MailCheck className="w-3.5 h-3.5 text-blue-600" />
                            <span>Mark as Read</span>
                          </>
                        ) : (
                          <>
                            <Mail className="w-3.5 h-3.5 text-blue-600" />
                            <span>Mark as Unread</span>
                          </>
                        )}
                      </button>

                      <button
                        type="button"
                        onClick={() => {
                          setIsHeaderMenuOpen(false);
                          handleToggleArchive(activeConv);
                        }}
                        className="w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                      >
                        {activeConv.isArchived ? (
                          <>
                            <ArchiveRestore className="w-3.5 h-3.5 text-indigo-600" />
                            <span>Unarchive Conversation</span>
                          </>
                        ) : (
                          <>
                            <Archive className="w-3.5 h-3.5 text-indigo-600" />
                            <span>Archive Conversation</span>
                          </>
                        )}
                      </button>

                      {canManageInbox && (
                        <>
                          <div className="my-1 border-t border-slate-100" />

                          <button
                            type="button"
                            onClick={() => {
                              setIsHeaderMenuOpen(false);
                              setClearModalConv(activeConv);
                            }}
                            className="w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                          >
                            <Trash2 className="w-3.5 h-3.5 text-slate-500" />
                            <span>Clear Chat History</span>
                          </button>

                          <button
                            type="button"
                            onClick={() => {
                              setIsHeaderMenuOpen(false);
                              setBlockModalData({
                                conv: activeConv,
                                isBlock: !activeConv.isBlocked,
                              });
                            }}
                            className={cn(
                              'w-full px-3 py-2 text-left hover:bg-slate-50 flex items-center gap-2',
                              activeConv.isBlocked ? 'text-emerald-700' : 'text-rose-700'
                            )}
                          >
                            {activeConv.isBlocked ? (
                              <>
                                <ShieldCheck className="w-3.5 h-3.5 text-emerald-600" />
                                <span>Unblock Contact</span>
                              </>
                            ) : (
                              <>
                                <Ban className="w-3.5 h-3.5 text-rose-600" />
                                <span>Block Contact</span>
                              </>
                            )}
                          </button>
                        </>
                      )}
                    </div>
                  )}
                </div>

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
              </div>
            </div>

            {/* In-Thread Message Search Bar */}
            {isMessageSearchOpen && (
              <div className="border-b border-slate-200 bg-slate-100 px-4 py-2 shrink-0 animate-in slide-in-from-top duration-150 relative">
                <div className="flex items-center gap-2">
                  <Search className="w-4 h-4 text-slate-400 shrink-0" />
                  <input
                    ref={messageSearchInputRef}
                    type="text"
                    value={messageSearchQuery}
                    onChange={(e) => setMessageSearchQuery(e.target.value)}
                    placeholder="Search in this chat..."
                    className="flex-1 bg-white px-3 py-1 text-xs rounded-lg border border-slate-200 outline-none focus:border-[#16A34A]"
                  />
                  {messageSearchQuery && (
                    <span className="text-[11px] font-semibold text-slate-500 shrink-0">
                      {(messageSearchResultsQuery.data?.length ?? matchingMessageIds.size)} match{((messageSearchResultsQuery.data?.length ?? matchingMessageIds.size) === 1) ? '' : 'es'}
                    </span>
                  )}
                  <button
                    type="button"
                    onClick={() => {
                      setIsMessageSearchOpen(false);
                      setMessageSearchQuery('');
                    }}
                    className="p-1 text-slate-400 hover:text-slate-700 rounded-md"
                    title="Close search"
                  >
                    <X className="w-4 h-4" />
                  </button>
                </div>

                {/* Search Results Dropdown (Click to Jump across full history) */}
                {messageSearchQuery.trim().length > 0 && messageSearchResultsQuery.data && messageSearchResultsQuery.data.length > 0 && (
                  <div className="mt-2 max-h-48 overflow-y-auto rounded-xl border border-slate-200 bg-white p-1 shadow-lg space-y-1 z-30 relative">
                    {messageSearchResultsQuery.data.map((resMsg) => {
                      const isLoaded = sortedMessages.some((m) => m.id === resMsg.id);
                      return (
                        <button
                          key={resMsg.id}
                          type="button"
                          onClick={() => handleJumpToSearchResult(resMsg)}
                          className="w-full text-left px-2.5 py-1.5 rounded-lg hover:bg-slate-50 flex items-center justify-between text-xs transition-colors group cursor-pointer"
                        >
                          <div className="min-w-0 flex-1 pr-2">
                            <p className="font-medium text-slate-800 truncate">{resMsg.content}</p>
                            <span className="text-[10px] text-slate-400">
                              {resMsg.sender === 'customer' ? 'Customer' : 'OrderPilot'} • {resMsg.timestamp}
                            </span>
                          </div>
                          <span className={cn(
                            'text-[10px] font-bold px-2 py-0.5 rounded shrink-0',
                            isLoaded ? 'bg-slate-100 text-slate-600 group-hover:bg-slate-200' : 'bg-emerald-100 text-emerald-800 group-hover:bg-emerald-200'
                          )}>
                            {isLoaded ? 'Jump' : 'Load & Jump'}
                          </span>
                        </button>
                      );
                    })}
                  </div>
                )}
              </div>
            )}

            {/* Selection Mode Actions Bar */}
            {canManageInbox && isSelectionMode && (
              <div className="px-4 py-2 bg-emerald-50 border-b border-emerald-200 flex items-center justify-between gap-2 shrink-0 animate-in slide-in-from-top duration-150">
                <div className="flex items-center gap-2 text-xs text-emerald-900 font-semibold">
                  <span>{selectedMessageIds.length} message(s) selected</span>
                  <button
                    type="button"
                    onClick={handleSelectAllMessages}
                    className="text-[11px] text-[#16A34A] hover:underline font-bold ml-2"
                  >
                    {selectedMessageIds.length === sortedMessages.length ? 'Deselect All' : 'Select All'}
                  </button>
                </div>
                <div className="flex items-center gap-2">
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => {
                      setIsSelectionMode(false);
                      setSelectedMessageIds([]);
                    }}
                    className="h-7 px-2 text-xs font-semibold text-slate-600 hover:bg-slate-200/60 rounded-lg"
                  >
                    Cancel
                  </Button>
                  <Button
                    size="sm"
                    disabled={selectedMessageIds.length === 0}
                    onClick={() => setIsBulkDeleteModalOpen(true)}
                    className="h-7 px-3 text-xs font-bold bg-rose-600 hover:bg-rose-700 text-white rounded-lg flex items-center gap-1"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                    <span>Delete Selected</span>
                  </Button>
                </div>
              </div>
            )}

            {/* Status Ribbon (Block / Alert / Simulation) */}
            {activeConv.isBlocked ? (
              <div className="px-4 py-2.5 text-xs font-bold bg-rose-50 border-b border-rose-200 text-rose-900 flex items-center justify-between shrink-0">
                <div className="flex items-center gap-2">
                  <Ban className="w-4 h-4 text-rose-600 shrink-0" />
                  <span>
                    <strong>CONVERSATION BLOCKED:</strong> AI responses and outbound messaging are disabled.
                  </span>
                </div>
                {canManageInbox && (
                  <Button
                    size="sm"
                    onClick={() =>
                      setBlockModalData({
                        conv: activeConv,
                        isBlock: false,
                      })
                    }
                    className="h-6 px-2 text-[11px] font-bold bg-rose-600 hover:bg-rose-700 text-white rounded"
                  >
                    Unblock Contact
                  </Button>
                )}
              </div>
            ) : activeConv.isTest ? (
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

            {/* Messages Stream */}
            <div
              ref={messagesContainerRef}
              className="flex-1 overflow-y-auto p-4 space-y-3"
            >
              {sortedMessages.length === 0 ? (
                <div className="h-full flex flex-col items-center justify-center text-center p-8 space-y-2 text-slate-400">
                  <MessageSquare className="w-8 h-8 text-slate-300" />
                  <p className="font-semibold text-slate-600 text-sm">No messages yet</p>
                  <p className="text-xs max-w-xs">
                    {activeConv.clearedAt
                      ? 'Chat history was cleared. New messages will appear here.'
                      : 'Send a message to start the conversation.'}
                  </p>
                </div>
              ) : (
                sortedMessages.map((msg) => {
                  const isNew = !seenMessageIdsRef.current.has(msg.id);
                  const isMatch = matchingMessageIds.has(msg.id);
                  const isSelected = selectedMessageIds.includes(msg.id);

                  // Internal Timeline System Event
                  if (msg.isSystemEvent || msg.messageType === 'system_event') {
                    return (
                      <div
                        key={msg.id}
                        className={cn(
                          'flex items-center justify-center my-2.5 px-4 group relative gap-2',
                          isNew && 'message-rise-in'
                        )}
                      >
                        {canManageInbox && isSelectionMode && (
                          <button
                            type="button"
                            onClick={() => handleToggleSelectMessage(msg.id)}
                            className="p-1 text-slate-400 hover:text-slate-700"
                          >
                            {isSelected ? (
                              <CheckSquare className="w-4 h-4 text-[#16A34A]" />
                            ) : (
                              <Square className="w-4 h-4 text-slate-300" />
                            )}
                          </button>
                        )}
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
                          'flex items-center justify-center my-2 group relative gap-2',
                          isNew && 'message-rise-in'
                        )}
                      >
                        {canManageInbox && isSelectionMode && (
                          <button
                            type="button"
                            onClick={() => handleToggleSelectMessage(msg.id)}
                            className="p-1 text-slate-400 hover:text-slate-700 shrink-0"
                          >
                            {isSelected ? (
                              <CheckSquare className="w-4 h-4 text-[#16A34A]" />
                            ) : (
                              <Square className="w-4 h-4 text-slate-300" />
                            )}
                          </button>
                        )}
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
                      id={`chat-msg-${msg.id}`}
                      className={cn(
                        'flex items-center gap-2 group relative',
                        isOutbound ? 'justify-end' : 'justify-start',
                        isNew && 'message-rise-in'
                      )}
                    >
                      {canManageInbox && isSelectionMode && !isOutbound && (
                        <button
                          type="button"
                          onClick={() => handleToggleSelectMessage(msg.id)}
                          className="p-1 text-slate-400 hover:text-slate-700 shrink-0"
                        >
                          {isSelected ? (
                            <CheckSquare className="w-4 h-4 text-[#16A34A]" />
                          ) : (
                            <Square className="w-4 h-4 text-slate-300" />
                          )}
                        </button>
                      )}

                      <div
                        className={cn(
                          'max-w-md rounded-2xl px-4 py-2.5 text-xs sm:text-sm shadow-subtle relative group/bubble transition-all',
                          (isMatch || highlightedMessageId === msg.id) && 'ring-2 ring-amber-400 ring-offset-2',
                          isSelected && 'ring-2 ring-[#16A34A]',
                          isOutbound
                            ? 'bg-[#DCFCE7] text-slate-900 rounded-tr-none'
                            : 'bg-white text-brand-slate rounded-tl-none border border-brand-border/60'
                        )}
                      >
                        {/* Floating Action Menu (Copy) */}
                        <div
                          className={cn(
                            'absolute -top-3 z-10 opacity-0 group-hover/bubble:opacity-100 focus-within:opacity-100 transition-opacity bg-white border border-brand-border shadow-md rounded-lg px-1 py-0.5 flex items-center gap-0.5',
                            isOutbound ? 'right-2' : 'left-2'
                          )}
                        >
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
                        {msg.messageType === 'audio' ||
                        msg.mediaUrl?.includes('/voice_notes/') ||
                        msg.mediaUrl?.startsWith('data:audio') ? (
                          <div className="my-1.5 p-2 rounded-xl bg-slate-100/90 border border-slate-200 space-y-1.5 min-w-[220px]">
                            <div className="flex items-center gap-1.5 font-semibold text-xs text-brand-navy">
                              <Mic className="w-3.5 h-3.5 text-brand-primary animate-pulse shrink-0" />
                              <span>Voice Note Recording</span>
                            </div>
                            {msg.mediaUrl ? (
                              <SecureAudioPlayer
                                mediaUrl={msg.mediaUrl}
                                conversationId={activeConvId}
                              />
                            ) : (
                              <span className="text-[11px] text-brand-muted block italic">
                                🎤 Voice message received
                              </span>
                            )}
                          </div>
                        ) : msg.messageType === 'document' ||
                          /\.(pdf|doc|docx|xls|xlsx|csv|txt)($|\?)/i.test(msg.mediaUrl || '') ? (
                          <div className="my-1.5 p-3 rounded-xl bg-slate-50 border border-slate-200/80 max-w-xs space-y-2">
                            <div className="flex items-center gap-2.5">
                              <div className="w-9 h-9 rounded-lg bg-blue-100 text-blue-700 flex items-center justify-center shrink-0">
                                <FileText className="w-5 h-5" />
                              </div>
                              <div className="min-w-0 flex-1">
                                <p className="text-xs font-semibold text-slate-900 truncate">
                                  {msg.content || 'Attached Document'}
                                </p>
                                <span className="text-[10px] text-slate-500 uppercase tracking-wider">
                                  Document / PDF
                                </span>
                              </div>
                            </div>
                            {msg.mediaUrl && (
                              <SecureDocumentLink
                                mediaUrl={msg.mediaUrl}
                                fileName={msg.fileName || msg.content || 'Attached Document'}
                                conversationId={activeConvId}
                              />
                            )}
                          </div>
                        ) : hasMedia ? (
                          <div className="my-1 rounded-xl overflow-hidden border border-brand-border/80 max-w-xs shadow-sm bg-slate-50">
                            <SecureImagePreview
                              mediaUrl={mediaSrc}
                              alt="Attachment"
                              conversationId={activeConvId}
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

                      {canManageInbox && isSelectionMode && isOutbound && (
                        <button
                          type="button"
                          onClick={() => handleToggleSelectMessage(msg.id)}
                          className="p-1 text-slate-400 hover:text-slate-700 shrink-0"
                        >
                          {isSelected ? (
                            <CheckSquare className="w-4 h-4 text-[#16A34A]" />
                          ) : (
                            <Square className="w-4 h-4 text-slate-300" />
                          )}
                        </button>
                      )}
                    </div>
                  );
                })
              )}
              <div ref={messagesEndRef} />

              {/* Floating "Jump to Latest" button when viewing historical context */}
              {isViewingHistoryContext && (
                <div className="sticky bottom-2 flex justify-center z-20 pointer-events-auto">
                  <button
                    type="button"
                    onClick={() => {
                      setIsViewingHistoryContext(false);
                      setExtraMessages([]);
                      scrollToBottom(true);
                    }}
                    className="flex items-center gap-1.5 px-3.5 py-1.5 rounded-full bg-slate-900 text-white text-xs font-semibold shadow-xl hover:bg-slate-800 transition-all cursor-pointer"
                  >
                    <ArrowDown className="w-3.5 h-3.5" />
                    <span>Viewing History • Jump to Latest</span>
                  </button>
                </div>
              )}
            </div>

            {/* Message Composer Section */}
            <div className="border-t border-brand-border bg-white">
              {/* Informational Banner when Blocked */}
              {isBlocked ? (
                <div className="px-4 py-3 bg-rose-50 border-b border-rose-200 flex items-center justify-between gap-3 text-xs">
                  <div className="flex items-center gap-2 text-rose-800 font-semibold min-w-0">
                    <Ban className="w-4 h-4 text-rose-600 shrink-0" />
                    <span>This conversation is blocked. Unblock contact to send messages.</span>
                  </div>
                  {canManageInbox && (
                    <Button
                      size="sm"
                      onClick={() =>
                        setBlockModalData({
                          conv: activeConv,
                          isBlock: false,
                        })
                      }
                      className="h-7 px-2.5 text-xs font-bold bg-rose-600 hover:bg-rose-700 text-white shrink-0"
                    >
                      Unblock Contact
                    </Button>
                  )}
                </div>
              ) : (
                !isHumanMode && (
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
                )
              )}

              {/* Recovery affordance for older failed message */}
              {activeFailedDraft && (
                <div
                  role="region"
                  aria-label="Failed message recovery"
                  className="px-3.5 py-2 bg-amber-50/90 border-b border-amber-200/80 flex items-center justify-between gap-3 text-xs"
                >
                  <div className="flex items-center gap-2 min-w-0 text-amber-900">
                    <AlertTriangle className="w-4 h-4 text-amber-600 shrink-0" />
                    <span className="font-medium truncate">
                      Failed message: <span className="font-normal italic">"{activeFailedDraft.text || (activeFailedDraft.image ? activeFailedDraft.image.name : 'Attachment')}"</span>
                    </span>
                  </div>
                  <div className="flex items-center gap-2 shrink-0">
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      onClick={handleRestoreFailedDraft}
                      className="h-6 px-2 text-[11px] font-semibold border-amber-300 text-amber-800 hover:bg-amber-100 bg-white shadow-none"
                    >
                      Restore Failed Message
                    </Button>
                    <button
                      type="button"
                      onClick={handleDismissFailedDraft}
                      aria-label="Dismiss failed message"
                      className="p-1 text-amber-700 hover:text-amber-900 rounded hover:bg-amber-100 transition-colors"
                    >
                      <X className="w-3.5 h-3.5" />
                    </button>
                  </div>
                </div>
              )}

              {/* Image Attachment Preview (Test Simulation Mode) */}
              {imagePreviewUrl && activeConv.isTest && (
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
                      <span className="text-[10px] text-amber-700 font-medium">
                        Test Mode Simulated Attachment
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
                      size="sm"
                      onClick={() => fileInputRef.current?.click()}
                      className="h-10 w-10 p-0 rounded-xl text-amber-700 hover:bg-amber-50 shrink-0"
                      title="Test Mode: Simulate payment receipt / image upload"
                    >
                      <Paperclip className="w-4 h-4" />
                    </Button>
                  </>
                )}

                <input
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
                      ? 'Conversation is blocked'
                      : !isHumanMode && !activeConv.isTest
                      ? isAiPausedMode
                          ? 'AI is paused. Take over to reply manually'
                          : 'Replies are disabled while AI is handling this conversation'
                      : isHumanMode
                      ? 'Type your message...'
                      : 'Simulate customer message (e.g. Mujhe 2 burgers chahiye)...'
                  }
                  className="flex-1 h-10 px-3.5 rounded-xl border border-brand-border text-xs sm:text-sm focus:border-brand-primary focus:ring-1 focus:ring-brand-primary outline-none disabled:bg-slate-100/70 disabled:text-slate-400 disabled:cursor-not-allowed"
                />
                <Button
                  type="submit"
                  size="sm"
                  disabled={
                    isBlocked ||
                    (!isHumanMode && !activeConv.isTest) ||
                    (!inputText.trim() && !selectedImage) ||
                    (activeConv ? pendingSendConvIds.has(activeConv.id) : false)
                  }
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
                const fallbackId = conversations[0]?.id || '';
                setActiveConvId(fallbackId);
                if (fallbackId) {
                  setSearchParams({ conversation: fallbackId }, { replace: true });
                } else {
                  setSearchParams({}, { replace: true });
                }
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

      {/* RIGHT PANEL (340px): Customer Context & Active Order Panel */}
      {showInfoPanel && (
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

          {/* Profile Header (Photo + Truthful Presence) */}
          <div className="text-center pb-4 border-b border-brand-border space-y-2">
            <div className="relative inline-block mx-auto">
              {profilePictureQuery.data?.profile_picture_url ? (
                <img
                  src={profilePictureQuery.data.profile_picture_url}
                  alt={activeConv?.customerName || 'Customer'}
                  className="w-16 h-16 rounded-full object-cover border-2 border-brand-primary/20 shadow-xs mx-auto"
                />
              ) : (
                <div className="w-16 h-16 rounded-full bg-brand-navy flex items-center justify-center text-white font-bold text-xl mx-auto">
                  {(activeConv?.customerName || activeCustomer?.name || 'C')
                    .split(' ')
                    .map((n) => n[0])
                    .join('')}
                </div>
              )}
              {presenceQuery.data?.presence === 'available' && (
                <span
                  className="absolute bottom-0 right-1 w-3.5 h-3.5 rounded-full bg-emerald-500 border-2 border-white"
                  title="Online on WhatsApp"
                />
              )}
            </div>

            <div>
              <h3 className="font-bold text-sm text-brand-navy">
                {activeConv?.customerName || activeCustomer?.name || 'Customer'}
              </h3>
              <p className="text-xs text-brand-muted">
                {activeConv?.customerPhone || activeCustomer?.phone || ''}
              </p>
            </div>

            {/* Truthful Presence indicator */}
            <div className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-slate-100 text-[11px] font-medium text-slate-600">
              {renderPresence()}
            </div>
          </div>

          {/* Quick Metrics */}
          {activeCustomer && (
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
          )}

          {/* Active Order Card Section */}
          <div className="space-y-1.5">
            <h4 className="text-xs font-bold text-brand-navy flex items-center gap-1.5 uppercase tracking-wider text-[11px]">
              <ShoppingBag className="w-3.5 h-3.5 text-brand-primary" />
              Active Order
            </h4>
            <ActiveOrderReceiptCard
              order={activeOrderQuery.data?.order || null}
              isLoading={activeOrderQuery.isLoading}
              onViewOrder={(orderId) => openOrderDetail(orderId)}
            />
          </div>

          {/* Vertical Customer Context via Adapter (Location, Delivery notes) */}
          {activeCustomer &&
            customerAdapter.renderInboxContext({
              customer: activeCustomer,
              conversation: activeConv || undefined,
              openOrderDetail,
              openBookingDetail,
              openAppointmentDetail,
              openInquiryDetail,
            })}
        </div>
      )}

      {/* MODAL: Clear Chat History Confirmation */}
      <ConfirmModal
        isOpen={Boolean(canManageInbox && clearModalConv)}
        onClose={() => setClearModalConv(null)}
        onConfirm={handleConfirmClearChat}
        title="Clear Chat History?"
        description="This will clear previous messages from your OrderPilot inbox view. Future messages from this contact will start a fresh conversation. Note: This does not delete chat history on the customer's WhatsApp device."
        confirmText="Clear History"
        variant="danger"
      />

      {/* MODAL: Block / Unblock Confirmation */}
      <ConfirmModal
        isOpen={Boolean(canManageInbox && blockModalData)}
        onClose={() => setBlockModalData(null)}
        onConfirm={handleConfirmBlock}
        title={
          blockModalData?.isBlock
            ? `Block ${blockModalData.conv.customerName}?`
            : `Unblock ${blockModalData?.conv.customerName}?`
        }
        description={
          blockModalData?.isBlock
            ? 'Blocking this conversation will stop AI auto-replies and prevent staff from sending messages to this contact.'
            : 'Unblocking this conversation will allow AI autonomous replies or staff manual messaging.'
        }
        confirmText={blockModalData?.isBlock ? 'Block Contact' : 'Unblock Contact'}
        variant={blockModalData?.isBlock ? 'danger' : 'primary'}
      />

      {/* MODAL: Bulk Delete Selected Messages Confirmation */}
      <ConfirmModal
        isOpen={Boolean(canManageInbox && isBulkDeleteModalOpen)}
        onClose={() => setIsBulkDeleteModalOpen(false)}
        onConfirm={handleConfirmBulkDelete}
        title="Delete Selected Messages?"
        description={`Are you sure you want to delete ${selectedMessageIds.length} selected message(s)? This will hide them from your OrderPilot inbox view. Note: This will not delete messages from the customer's WhatsApp device.`}
        confirmText="Delete Messages"
        variant="danger"
      />
    </div>
  );
}
